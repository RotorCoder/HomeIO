<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Window open/close advice from one inside sensor, the Outside sensor and the Open-Meteo forecast
class WindowRoutes {
    private $app;
    private $config;

    const TARGET = 72;           // °F; "near target" is TARGET ± 1
    const RANGE_LOW = 68;        // comfortable outside range when inside is near target
    const RANGE_HIGH = 76;
    const MARGIN = 3;            // outside must be this many °F better than inside
    const BUFFER = 1;            // °F an open answer may drift back before it closes
    const HUMIDITY_LIMIT = 60;   // outside RH above this always means close
    const HUMIDITY_REOPEN = 57;  // after a humidity close, RH must drop to this
    const RAIN_CHANCE = 50;      // % chance of rain in the next hour that means close
    const STALE_MINUTES = 120;
    const HOLD_MINUTES = 15;     // a new answer must hold this long before it shows
    const REPLAY_HOURS = 6;      // history replayed to settle the hold and buffers
    const WEATHER_MAX_AGE = 1800;
    const DEFAULT_INSIDE = 'Living Room';
    const OFFSET_FADE_HOURS = 12; // the sensor-vs-forecast correction fades out over this many hours
    const WEATHER_CACHE_VERSION = 2;

    public function __construct($app, $config) {
        $this->app = $app;
        $this->config = $config;
    }

    public function register() {
        $windows = $this;

        $this->app->get('/window-advice', function (Request $request, Response $response) use ($windows) {
            try {
                return sendSuccessResponse($response, $windows->advice(getDatabaseConnection($windows->config)));
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });

        $this->app->post('/window-settings', function (Request $request, Response $response) use ($windows) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                validateRequiredParams($data, ['inside_mac']);

                $pdo = getDatabaseConnection($windows->config);
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM thermometers WHERE mac = ?");
                $stmt->execute([$data['inside_mac']]);
                if (!$stmt->fetchColumn()) {
                    throw new Exception('Unknown sensor');
                }
                $windows->setSetting($pdo, 'window_inside_mac', $data['inside_mac']);
                return sendSuccessResponse($response, ['message' => 'Inside sensor saved']);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });
    }

    // Small key/value store for app settings and the weather cache
    private function ensureSettingsTable($pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
            name VARCHAR(64) PRIMARY KEY,
            value MEDIUMTEXT,
            updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");
    }

    private function getSetting($pdo, $name) {
        $this->ensureSettingsTable($pdo);
        $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = ?");
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    public function setSetting($pdo, $name, $value) {
        $this->ensureSettingsTable($pdo);
        $pdo->prepare("REPLACE INTO settings (name, value) VALUES (?, ?)")->execute([$name, $value]);
    }

    public function advice($pdo) {
        $sensors = $pdo->query("
            SELECT mac, COALESCE(display_name, name) AS name, temp, humidity, updated
            FROM thermometers ORDER BY COALESCE(display_name, name)
        ")->fetchAll(PDO::FETCH_ASSOC);

        $outside = null;
        $insideChoices = [];
        foreach ($sensors as $sensor) {
            if (preg_match('/outside|outdoor/i', $sensor['name'])) {
                $outside = $outside ?? $sensor;
            } else {
                $insideChoices[] = $sensor;
            }
        }

        $insideMac = $this->getSetting($pdo, 'window_inside_mac');
        $inside = null;
        foreach ($insideChoices as $sensor) {
            if ($sensor['mac'] === $insideMac || (!$insideMac && $sensor['name'] === self::DEFAULT_INSIDE)) {
                $inside = $sensor;
            }
        }
        $inside = $inside ?? ($insideChoices[0] ?? null);

        $weather = $this->weather($pdo);
        $result = [
            'inside' => $inside ? $this->sensorSummary($inside) : null,
            'outside' => $outside ? $this->sensorSummary($outside) : null,
            'sensors' => array_map(fn($s) => ['mac' => $s['mac'], 'name' => $s['name']], $insideChoices),
            'weather' => $weather ? $this->weatherSummary($weather) : null,
            'next_change' => null,
            'timeline' => [],
            'close_soon' => false,
            'settings' => [
                'target' => self::TARGET, 'range_low' => self::RANGE_LOW, 'range_high' => self::RANGE_HIGH,
                'humidity_limit' => self::HUMIDITY_LIMIT, 'margin' => self::MARGIN
            ]
        ];

        if (!$inside || !$outside) {
            $result['state'] = 'unknown';
            $result['reason'] = !$inside ? 'No inside sensor' : 'No Outside sensor';
            return $result;
        }

        $current = $this->replayHistory($pdo, $inside['mac'], $outside['mac'], $weather);
        $result['state'] = $current['state'];
        $result['reason'] = $current['reason'];

        if ($weather) {
            $timeline = $this->timeline($pdo, $current, $inside, $outside, $weather);
            $result['timeline'] = $timeline['hours'];
            $next = $timeline['next_change'];
            if ($next) {
                $result['next_change'] = $next;
                $minutes = (strtotime($next['time']) - time()) / 60;
                $result['close_soon'] = $current['state'] === 'open' && $next['state'] === 'close' && $minutes <= 60;
            }
        }
        return $result;
    }

    private function sensorSummary($sensor) {
        $minutes = (time() - strtotime($sensor['updated'])) / 60;
        return [
            'mac' => $sensor['mac'],
            'name' => $sensor['name'],
            'temp' => (float)$sensor['temp'],
            'humidity' => (float)$sensor['humidity'],
            'updated' => $sensor['updated'],
            'stale' => $minutes > self::STALE_MINUTES
        ];
    }

    // Walk the last few hours in 5-minute steps so the hold and buffers settle the same way on every request
    private function replayHistory($pdo, $insideMac, $outsideMac, $weather) {
        $stmt = $pdo->prepare("
            SELECT mac, UNIX_TIMESTAMP(timestamp) AS ts, temperature, humidity
            FROM thermometer_history
            WHERE mac IN (?, ?) AND timestamp >= DATE_SUB(NOW(), INTERVAL ? HOUR)
            ORDER BY timestamp
        ");
        $stmt->execute([$insideMac, $outsideMac, self::REPLAY_HOURS + 2]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $step = 300;
        $now = time();
        $start = $now - self::REPLAY_HOURS * 3600;
        $latest = [$insideMac => null, $outsideMac => null];
        $shown = null;
        $pending = null;
        $i = 0;

        for ($t = $start; $t <= $now + $step - 1; $t += $step) {
            $t = min($t, $now);
            while ($i < count($rows) && $rows[$i]['ts'] <= $t) {
                $latest[$rows[$i]['mac']] = $rows[$i];
                $i++;
            }
            $in = $latest[$insideMac];
            $out = $latest[$outsideMac];

            if (!$in || !$out || $t - $in['ts'] > self::STALE_MINUTES * 60 || $t - $out['ts'] > self::STALE_MINUTES * 60) {
                $staleName = (!$in || $t - $in['ts'] > self::STALE_MINUTES * 60) ? 'Inside' : 'Outside';
                $raw = ['state' => 'unknown', 'rule' => 'stale', 'reason' => "$staleName sensor hasn't reported for 2 hours"];
            } else {
                $rain = $weather ? $this->rainAt($weather, $t, $t >= $now - $step) : null;
                $raw = $this->evaluate((float)$in['temperature'], (float)$out['temperature'], (float)$out['humidity'], $rain, $shown);
            }

            // Stale data and rain show at once; anything else must hold for HOLD_MINUTES
            if (!$shown || in_array($raw['rule'], ['stale', 'rain'], true) || $raw['state'] === $shown['state']) {
                $shown = $raw;
                $pending = null;
            } elseif (!$pending || $pending['state'] !== $raw['state']) {
                $pending = $raw + ['since' => $t];
            } elseif ($t - $pending['since'] >= self::HOLD_MINUTES * 60) {
                $shown = $raw;
                $pending = null;
            } else {
                $pending = $raw + ['since' => $pending['since']];
            }
            if ($t === $now) break;
        }
        return $shown;
    }

    // The rules, first match wins. $previous is the answer currently shown, for the buffers.
    private function evaluate($inTemp, $outTemp, $outHumidity, $rain, $previous) {
        $wasOpen = $previous && $previous['state'] === 'open';
        $humidityLimit = ($previous && $previous['rule'] === 'humidity') ? self::HUMIDITY_REOPEN : self::HUMIDITY_LIMIT;
        $margin = $wasOpen ? self::MARGIN - self::BUFFER : self::MARGIN;
        $low = $wasOpen ? self::RANGE_LOW - self::BUFFER : self::RANGE_LOW;
        $high = $wasOpen ? self::RANGE_HIGH + self::BUFFER : self::RANGE_HIGH;
        $diff = round(abs($inTemp - $outTemp));

        if ($rain) {
            return ['state' => 'close', 'rule' => 'rain', 'reason' => $rain];
        }
        if ($outHumidity > $humidityLimit) {
            return ['state' => 'close', 'rule' => 'humidity', 'reason' => 'Outside humidity ' . round($outHumidity) . '%'];
        }
        if ($inTemp > self::TARGET + 1) {
            return $outTemp <= $inTemp - $margin
                ? ['state' => 'open', 'rule' => 'cool', 'reason' => "Outside is {$diff}° cooler"]
                : ['state' => 'close', 'rule' => 'cool', 'reason' => $outTemp > $inTemp ? 'Outside is warmer' : 'Outside isn\'t cool enough'];
        }
        if ($inTemp < self::TARGET - 1) {
            return $outTemp >= $inTemp + $margin
                ? ['state' => 'open', 'rule' => 'warm', 'reason' => "Outside is {$diff}° warmer"]
                : ['state' => 'close', 'rule' => 'warm', 'reason' => $outTemp < $inTemp ? 'Outside is colder' : 'Outside isn\'t warm enough'];
        }
        return ($outTemp >= $low && $outTemp <= $high)
            ? ['state' => 'open', 'rule' => 'fresh', 'reason' => 'Comfortable outside (' . round($outTemp) . '°)']
            : ['state' => 'close', 'rule' => 'fresh', 'reason' => $outTemp < $low ? 'Too cold outside' : 'Too warm outside'];
    }

    // Rain reason at time $t, or null. Now also counts the chance of rain in the next hour.
    private function rainAt($weather, $t, $isNow) {
        if ($isNow && ($weather['current']['precipitation'] ?? 0) > 0) {
            return 'Raining';
        }
        // Open-Meteo hourly values cover the hour before their timestamp
        $slot = $this->hourIndex($weather, (int)ceil($t / 3600) * 3600);
        if ($slot === null) return null;
        if (($weather['hourly']['precipitation'][$slot] ?? 0) > 0) {
            return 'Rain';
        }
        $chance = $weather['hourly']['precipitation_probability'][$slot] ?? 0;
        if ($isNow && $chance >= self::RAIN_CHANCE) {
            return "Rain likely ({$chance}% next hour)";
        }
        return null;
    }

    private function hourIndex($weather, $ts) {
        $key = date('Y-m-d\TH:00', $ts);
        $index = array_search($key, $weather['hourly']['time'], true);
        return $index === false ? null : $index;
    }

    // Hourly chart data from midnight today to the end of the day after tomorrow, each hour with its answer.
    // Past hours use the sensors' hourly averages; the current hour is the answer shown now; later hours use
    // the forecast, shifted by how far it is off from the Outside sensor right now (fading out over
    // OFFSET_FADE_HOURS) and with inside assumed to stay where it is. The first forecast change is next_change.
    private function timeline($pdo, $current, $inside, $outside, $weather) {
        $hourly = $weather['hourly'];
        $now = time();
        $midnight = strtotime('today');

        $stmt = $pdo->prepare("
            SELECT mac, UNIX_TIMESTAMP(DATE_FORMAT(timestamp, '%Y-%m-%d %H:00:00')) AS hour,
                   AVG(temperature) AS temp, AVG(humidity) AS humidity
            FROM thermometer_history
            WHERE mac IN (?, ?) AND timestamp >= FROM_UNIXTIME(?)
            GROUP BY mac, hour
        ");
        $stmt->execute([$inside['mac'], $outside['mac'], $midnight]);
        $actual = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $actual[$row['mac']][(int)$row['hour']] = $row;
        }

        $inTemp = (float)$inside['temp'];
        $outTemp = (float)$outside['temp'];
        $outHumidity = (float)$outside['humidity'];
        $nowSlot = $this->hourIndex($weather, (int)ceil($now / 3600) * 3600);
        $tempOffset = $outTemp - ($weather['current']['temperature_2m'] ?? ($nowSlot !== null ? $hourly['temperature_2m'][$nowSlot] : $outTemp));
        $humidityOffset = $outHumidity - ($weather['current']['relative_humidity_2m'] ?? ($nowSlot !== null ? $hourly['relative_humidity_2m'][$nowSlot] : $outHumidity));

        $hours = [];
        $next = null;
        $shown = null;
        for ($ts = $midnight; $ts < strtotime('+3 days', $midnight); $ts += 3600) {
            $point = ['time' => date('Y-m-d H:i:s', $ts), 'forecast' => $ts > $now, 'rain_chance' => null];

            if ($ts + 3600 <= $now) {
                $in = $actual[$inside['mac']][$ts] ?? null;
                $out = $actual[$outside['mac']][$ts] ?? null;
                if (!$in || !$out) {
                    $hours[] = $point + ['inside_temp' => null, 'outside_temp' => null, 'outside_humidity' => null, 'state' => 'unknown'];
                    $shown = null;
                    continue;
                }
                // Hourly precipitation covers the hour before its timestamp
                $slot = $this->hourIndex($weather, $ts + 3600);
                $rain = ($slot !== null && ($hourly['precipitation'][$slot] ?? 0) > 0) ? 'Rain' : null;
                $shown = $this->evaluate((float)$in['temp'], (float)$out['temp'], (float)$out['humidity'], $rain, $shown);
                $hours[] = $point + [
                    'inside_temp' => round((float)$in['temp'], 1),
                    'outside_temp' => round((float)$out['temp'], 1),
                    'outside_humidity' => round((float)$out['humidity']),
                    'state' => $shown['state']
                ];
            } elseif ($ts <= $now) {
                $shown = $current;
                $hours[] = $point + ['inside_temp' => $inTemp, 'outside_temp' => $outTemp, 'outside_humidity' => round($outHumidity), 'state' => $current['state']];
            } else {
                $slot = $this->hourIndex($weather, $ts);
                if ($slot === null) continue;
                $fade = max(0, 1 - ($ts - $now) / 3600 / self::OFFSET_FADE_HOURS);
                $temp = $hourly['temperature_2m'][$slot] + $tempOffset * $fade;
                $humidity = max(0, min(100, $hourly['relative_humidity_2m'][$slot] + $humidityOffset * $fade));
                $chance = $hourly['precipitation_probability'][$slot] ?? 0;
                $rain = ($hourly['precipitation'][$slot] ?? 0) > 0 ? 'Rain forecast'
                    : ($chance >= self::RAIN_CHANCE ? "Rain likely ({$chance}%)" : null);

                $state = 'unknown';
                if ($current['state'] !== 'unknown') {
                    $raw = $this->evaluate($inTemp, $temp, $humidity, $rain, $shown);
                    if (!$next && $raw['state'] !== $shown['state']) {
                        $next = [
                            'state' => $raw['state'],
                            'time' => $point['time'],
                            'reason' => $raw['reason'],
                            'outside_temp' => round($temp),
                            'outside_humidity' => round($humidity)
                        ];
                    }
                    $shown = $raw;
                    $state = $raw['state'];
                }
                $point['rain_chance'] = $chance;
                $hours[] = $point + [
                    'inside_temp' => $inTemp,
                    'outside_temp' => round($temp, 1),
                    'outside_humidity' => round($humidity),
                    'state' => $state
                ];
            }
        }
        return ['hours' => $hours, 'next_change' => $next];
    }

    private function weatherSummary($weather) {
        $slot = $this->hourIndex($weather, (int)ceil(time() / 3600) * 3600);
        return [
            'temp' => $weather['current']['temperature_2m'] ?? null,
            'humidity' => $weather['current']['relative_humidity_2m'] ?? null,
            'precipitation' => $weather['current']['precipitation'] ?? null,
            'rain_chance' => $slot !== null ? ($weather['hourly']['precipitation_probability'][$slot] ?? null) : null,
            'fetched' => date('Y-m-d H:i:s', $weather['fetched'])
        ];
    }

    // Open-Meteo forecast, cached in settings for 30 minutes; a failed fetch falls back to a cache up to 3 hours old
    private function weather($pdo) {
        $location = $this->config['weather_location'] ?? null;
        if (!$location || (!$location['lat'] && !$location['lon'])) return null;

        $cached = json_decode($this->getSetting($pdo, 'weather_cache') ?? 'null', true);
        if ($cached && ($cached['v'] ?? 1) === self::WEATHER_CACHE_VERSION && time() - $cached['fetched'] < self::WEATHER_MAX_AGE) {
            return $cached;
        }

        $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
            'latitude' => $location['lat'],
            'longitude' => $location['lon'],
            'current' => 'temperature_2m,relative_humidity_2m,precipitation',
            'hourly' => 'temperature_2m,relative_humidity_2m,precipitation_probability,precipitation',
            'temperature_unit' => 'fahrenheit',
            'timezone' => date_default_timezone_get(),
            'past_days' => 1,
            'forecast_days' => 3
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = $status === 200 ? json_decode($body, true) : null;
        if (!$data || empty($data['hourly']['time'])) {
            return ($cached && time() - $cached['fetched'] < 3 * 3600) ? $cached : null;
        }

        $weather = ['v' => self::WEATHER_CACHE_VERSION, 'fetched' => time(), 'current' => $data['current'] ?? [], 'hourly' => $data['hourly']];
        $this->setSetting($pdo, 'weather_cache', json_encode($weather));
        return $weather;
    }
}

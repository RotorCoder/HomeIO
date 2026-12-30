<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

const WEATHER_MAX_AGE = 1800;      // seconds a cached forecast is used before fetching again
const WEATHER_STALE_LIMIT = 10800; // a failed fetch falls back to a cache up to this old
const WEATHER_CACHE_VERSION = 3;   // bump when the requested fields change

// Open-Meteo forecast for $config['weather_location'], cached in settings. Shared by the weather page
// and the window indicator. Returns null when no location is set or nothing could be fetched.
function fetchWeather($pdo, $config) {
    $location = $config['weather_location'] ?? null;
    if (!$location || (!$location['lat'] && !$location['lon'])) return null;

    $cached = json_decode(getSetting($pdo, 'weather_cache') ?? 'null', true);
    if ($cached && ($cached['v'] ?? 1) === WEATHER_CACHE_VERSION && time() - $cached['fetched'] < WEATHER_MAX_AGE) {
        return $cached;
    }

    $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
        'latitude' => $location['lat'],
        'longitude' => $location['lon'],
        'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,precipitation,weather_code,'
            . 'cloud_cover,wind_speed_10m,wind_gusts_10m,wind_direction_10m,is_day',
        'hourly' => 'temperature_2m,relative_humidity_2m,apparent_temperature,precipitation_probability,'
            . 'precipitation,weather_code,wind_speed_10m,is_day',
        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,precipitation_probability_max,'
            . 'sunrise,sunset,wind_speed_10m_max,wind_gusts_10m_max,uv_index_max',
        'temperature_unit' => 'fahrenheit',
        'wind_speed_unit' => 'mph',
        'precipitation_unit' => 'inch',
        'timezone' => date_default_timezone_get(),
        'past_days' => 1,
        'forecast_days' => 7
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = $status === 200 ? json_decode($body, true) : null;
    if (!$data || empty($data['hourly']['time'])) {
        return ($cached && time() - $cached['fetched'] < WEATHER_STALE_LIMIT) ? $cached : null;
    }

    $weather = [
        'v' => WEATHER_CACHE_VERSION,
        'fetched' => time(),
        'current' => $data['current'] ?? [],
        'hourly' => $data['hourly'],
        'daily' => $data['daily'] ?? []
    ];
    setSetting($pdo, 'weather_cache', json_encode($weather));
    return $weather;
}

// The water reaching the ground each of the last 31 days, today so far, in inches: days [{day, rain, melt, snow}] (snow: how deep it
// fell), and blocks, the same for each 6 hours of the last 8 days ({at: '2026-12-28 06', ...}). For the sump pump's 90, 30 and 7-day graphs. Open-Meteo has no snowmelt, so it's estimated, by the hour, as the usual
// degree-day method does: the snow lying (as water; from 92 days back, so what's on the ground is known for all but the oldest few of the 90) melts
// MELT_INCHES_PER_DEGREE_DAY for each °F above freezing. Cached an hour; an old copy is better than none,
// and after a failed try the next is RAIN_HISTORY_RETRY later, so a graph never waits on a weather service that's down.
const MELT_INCHES_PER_DEGREE_DAY = 0.06;
const RAIN_HISTORY_AGE = 3600;
const RAIN_HISTORY_RETRY = 300;
function fetchRainAndMelt($pdo, $config) {
    $location = $config['weather_location'] ?? null;
    if (!$location || (!$location['lat'] && !$location['lon'])) return null;
    $cached = json_decode(getSetting($pdo, 'rain_history') ?? 'null', true);
    $old = !empty($cached['days']) ? ['days' => $cached['days'], 'blocks' => $cached['blocks'] ?? []] : null;
    if ($cached && ((isset($cached['blocks']) && count($cached['days'] ?? []) > 31 && time() - $cached['fetched'] < RAIN_HISTORY_AGE) || time() - ($cached['failed'] ?? 0) < RAIN_HISTORY_RETRY)) return $old;
    $ch = curl_init('https://api.open-meteo.com/v1/forecast?' . http_build_query([
        'latitude' => $location['lat'], 'longitude' => $location['lon'],
        'hourly' => 'temperature_2m,precipitation,rain,showers,snowfall', 'temperature_unit' => 'fahrenheit', 'precipitation_unit' => 'inch',
        'timezone' => date_default_timezone_get(), 'past_days' => 92, 'forecast_days' => 1]));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
    $body = curl_exec($ch);
    $hourly = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 ? (json_decode((string)$body, true)['hourly'] ?? null) : null;
    curl_close($ch);
    if (empty($hourly['time'])) {
        setSetting($pdo, 'rain_history', json_encode(['fetched' => $cached['fetched'] ?? 0, 'failed' => time()] + ($old ?? [])));
        return $old;
    }
    $days = $blocks = [];
    $lying = 0.0;  // snow on the ground, as inches of water
    $now = date('Y-m-d\TH:i');
    foreach ($hourly['time'] as $i => $time) {
        if ($time > $now) break;  // the rest of today is a forecast
        $value = fn($key) => (float)($hourly[$key][$i] ?? 0);
        $rain = $value('rain') + $value('showers');
        $lying += max(0, $value('precipitation') - $rain);
        $melt = isset($hourly['temperature_2m'][$i]) ? min($lying, max(0, $hourly['temperature_2m'][$i] - 32) * MELT_INCHES_PER_DEGREE_DAY / 24) : 0;
        $lying -= $melt;
        $day = substr($time, 0, 10);
        $block = sprintf('%s %02d', $day, intdiv((int)substr($time, 11, 2), 6) * 6);
        $days[$day] ??= ['day' => $day, 'rain' => 0.0, 'melt' => 0.0, 'snow' => 0.0];
        $blocks[$block] ??= ['at' => $block, 'rain' => 0.0, 'melt' => 0.0, 'snow' => 0.0];
        foreach (['rain' => $rain, 'melt' => $melt, 'snow' => $value('snowfall')] as $key => $amount) {
            $days[$day][$key] += $amount;
            $blocks[$block][$key] += $amount;
        }
    }
    $rounded = fn($rows, $last) => array_map(fn($r) => ['rain' => round($r['rain'], 2), 'melt' => round($r['melt'], 2), 'snow' => round($r['snow'], 1)] + $r,
        array_slice(array_values($rows), -$last));
    $history = ['days' => $rounded($days, 90), 'blocks' => $rounded($blocks, 32)];
    setSetting($pdo, 'rain_history', json_encode(['fetched' => time()] + $history));
    return $history;
}

class WeatherRoutes {
    private $app;
    private $config;

    public function __construct($app, $config) {
        $this->app = $app;
        $this->config = $config;
    }

    public function register() {
        $config = $this->config;

        // Current conditions, the next 48 hours and the next 7 days, plus the Outside sensor for comparison
        $this->app->get('/rain-history', function (Request $request, Response $response) use ($config) {
            try {
                return sendSuccessResponse($response, fetchRainAndMelt(getDatabaseConnection($config), $config) ?? ['days' => null]);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });

        $this->app->get('/weather', function (Request $request, Response $response) use ($config) {
            try {
                $pdo = getDatabaseConnection($config);
                $weather = fetchWeather($pdo, $config);
                if (!$weather) {
                    throw new Exception('Weather forecast unavailable');
                }

                // Hourly from the start of the current hour, 48 entries
                $hourly = $weather['hourly'];
                $start = array_search(date('Y-m-d\TH:00'), $hourly['time'], true);
                $start = $start === false ? 0 : $start;
                $hours = [];
                foreach (array_keys($hourly) as $field) {
                    $hours[$field] = array_slice($hourly[$field], $start, 48);
                }

                // Daily from today (the first day is yesterday because of past_days)
                $days = [];
                $daily = $weather['daily'];
                $today = array_search(date('Y-m-d'), $daily['time'] ?? [], true);
                if ($today !== false) {
                    foreach (array_keys($daily) as $field) {
                        $days[$field] = array_slice($daily[$field], $today, 7);
                    }
                }

                $outside = null;
                $hidden = hiddenSensorMacs($pdo);
                foreach ($pdo->query("SELECT mac, COALESCE(display_name, name) AS name, temp, humidity, updated FROM thermometers") as $sensor) {
                    if (preg_match('/outside|outdoor/i', $sensor['name']) && !in_array($sensor['mac'], $hidden, true)) {
                        $outside = [
                            'temp' => (float)$sensor['temp'],
                            'humidity' => (float)$sensor['humidity'],
                            'updated' => $sensor['updated']
                        ];
                        break;
                    }
                }

                return sendSuccessResponse($response, [
                    'location' => $config['weather_location']['name'] ?? null,
                    'current' => $weather['current'],
                    'hourly' => $hours,
                    'daily' => $days,
                    'outside' => $outside,
                    'fetched' => date('Y-m-d H:i:s', $weather['fetched'])
                ]);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });
    }
}

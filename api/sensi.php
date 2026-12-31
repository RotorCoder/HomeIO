<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

require_once __DIR__ . '/../shared/sensi.php';
require_once __DIR__ . '/../shared/thermostat_timeline.php';

const SENSI_MODES = ['off', 'heat', 'cool', 'auto', 'aux'];
const SENSI_FAN_MODES = ['auto', 'on'];
const SENSI_SETPOINT_RANGES = ['heat' => [62, 72], 'cool' => [68, 78]];  // matches the card's temperature picker
const SENSI_RESUME_DELAY = 3;  // seconds between the Off and the mode coming back when ending a hold

// Thermostats for the room cards, with whether the sensi-monitor service is currently connected
function queryThermostats($pdo) {
    ensureSensiTable($pdo);
    if (function_exists('ensureSensorRooms')) ensureSensorRooms($pdo);
    $heartbeat = (int)(getSetting($pdo, 'sensi_heartbeat') ?? 0);
    // (the public demo has no sensi-monitor service to lose: its made-up thermostat is always connected; shared/demo.php)
    $connected = time() - $heartbeat < SENSI_HEARTBEAT_SECONDS || (function_exists('demoMode') && demoMode());
    $rows = $pdo->query("
        SELECT id, name, model, temp, humidity, scale, mode, heat_set, cool_set, fan, running, online, rooms, updated, state,
               fan_off_at, fan_timer_minutes, sensor_room, sensor_rooms
        FROM sensi_thermostats ORDER BY name
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['online'] = (bool)$row['online'] && $connected;
        $row['connected'] = $connected;
        $row['rooms'] = json_decode($row['rooms'] ?: '[]', true) ?: [];
        // The rooms whose headers show its reading (sensor_room: the first, for older pages)
        $row['sensor_rooms'] = sensorRoomList($row['sensor_rooms'] ?? '[]');
        $row['sensor_room'] = $row['sensor_rooms'][0] ?? null;
        $row['fan_timer_minutes'] = $row['fan_timer_minutes'] !== null ? (int)$row['fan_timer_minutes'] : SENSI_FAN_TIMER_SECONDS / 60;

        // A hold overrides the schedule: "temporary" until hold_end (the next scheduled change), or permanent
        $state = json_decode($row['state'] ?: '{}', true) ?: [];
        $holdMode = $state['hold_mode'] ?? 'off';
        $holdEnd = (int)($state['hold_end'] ?? 0);
        $row['hold'] = null;
        if ($holdMode === 'temporary' && $holdEnd > time()) {
            $row['hold'] = 'temporary';
        } elseif ($holdMode !== 'off' && $holdMode !== 'temporary' && $holdMode !== '') {
            $row['hold'] = 'permanent';
        }
        $row['hold_end'] = $row['hold'] === 'temporary' ? $holdEnd : null;
        $row['fan_until'] = $row['fan'] === 'on' && $row['fan_off_at'] ? (int)$row['fan_off_at'] : null;
        unset($row['fan_off_at']);
        unset($row['state']);
    }
    return $rows;
}

class SensiRoutes {
    private $app;
    private $config;

    public function __construct($app, $config) {
        $this->app = $app;
        $this->config = $config;
    }

    public function register() {
        $config = $this->config;

        $this->app->get('/thermostats', function (Request $request, Response $response) use ($config) {
            try {
                return sendSuccessResponse($response, ['thermostats' => queryThermostats(getDatabaseConnection($config))]);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });

        // action: setpoint (value °), mode (off/heat/cool/auto/aux), fan (auto/on) or resume (ends a hold).
        // Queued for sensi-monitor, which sends it over its open connection; the row is updated straight away
        // so the card reacts at once.
        $this->app->post('/thermostat-command', function (Request $request, Response $response) use ($config) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                validateRequiredParams($data, ['id', 'action', 'value']);
                $pdo = getDatabaseConnection($config);
                ensureSensiTable($pdo);

                $stmt = $pdo->prepare("SELECT * FROM sensi_thermostats WHERE id = ?");
                $stmt->execute([$data['id']]);
                $thermostat = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$thermostat) {
                    throw new Exception('Thermostat not found');
                }

                $value = $data['value'];
                switch ($data['action']) {
                    case 'setpoint':
                        $mode = $thermostat['mode'] === 'aux' ? 'heat' : $thermostat['mode'];
                        if (!in_array($mode, ['heat', 'cool'], true)) {
                            throw new Exception('Switch to Heat or Cool to change the temperature');
                        }
                        $value = (int)$value;
                        [$low, $high] = SENSI_SETPOINT_RANGES[$mode];
                        if ($value < $low || $value > $high) {
                            throw new Exception(ucfirst($mode) . " temperature must be between $low and $high");
                        }
                        $event = ['set_temperature', ['target_temp' => $value, 'mode' => $mode, 'scale' => $thermostat['scale'] ?: 'f']];
                        $column = $mode === 'heat' ? 'heat_set' : 'cool_set';
                        break;
                    case 'mode':
                        if (!in_array($value, SENSI_MODES, true)) {
                            throw new Exception('Invalid mode');
                        }
                        $event = ['set_operating_mode', ['value' => $value]];
                        $column = 'mode';
                        break;
                    case 'fan':
                        if (!in_array($value, SENSI_FAN_MODES, true)) {
                            throw new Exception('Invalid fan mode');
                        }
                        $event = ['set_fan_mode', ['value' => $value]];
                        $column = 'fan';
                        break;
                    case 'resume':
                        // Sensi has no known "resume schedule" command, but switching the mode to Off and back
                        // ends a hold. The second command waits a few seconds so the thermostat takes the first.
                        $mode = $thermostat['mode'];
                        if (!in_array($mode, ['heat', 'cool', 'aux'], true)) {
                            throw new Exception('Only a Heat or Cool hold can be ended');
                        }
                        $queue = $pdo->prepare("
                            INSERT INTO command_queue (device, model, command, brand, not_before)
                            VALUES (?, 'sensi', ?, 'sensi', UNIX_TIMESTAMP() + ?)
                        ");
                        foreach ([['off', 0], [$mode, SENSI_RESUME_DELAY]] as [$step, $delay]) {
                            $queue->execute([$thermostat['id'], json_encode(['set_operating_mode', ['value' => $step, 'icd_id' => $thermostat['id']]]), $delay]);
                        }
                        $pdo->prepare("UPDATE sensi_thermostats SET state = JSON_SET(COALESCE(state, '{}'), '$.hold_mode', 'off') WHERE id = ?")
                            ->execute([$thermostat['id']]);
                        wakeCommandProcessor('sensi');
                        logActivity($pdo, 'user', requestUser($request), 'thermostat', $thermostat['id'], $thermostat['name'], ['name' => 'resume']);
                        return sendSuccessResponse($response, ['message' => 'Resuming the schedule']);
                    default:
                        throw new Exception('Invalid action');
                }
                $event[1]['icd_id'] = $thermostat['id'];

                $pdo->prepare("INSERT INTO command_queue (device, model, command, brand) VALUES (?, 'sensi', ?, 'sensi')")
                    ->execute([$thermostat['id'], json_encode($event)]);
                $pdo->prepare("UPDATE sensi_thermostats SET $column = ? WHERE id = ?")->execute([$value, $thermostat['id']]);
                if ($column === 'fan') {
                    // Fan On runs for its timer (the thermostat's settings), then sensi-monitor puts it back to Auto
                    $pdo->prepare("UPDATE sensi_thermostats SET fan_off_at = IF(? = 'on', " . SENSI_FAN_OFF_AT_SQL . ", NULL) WHERE id = ?")
                        ->execute([$value, $thermostat['id']]);
                }
                wakeCommandProcessor('sensi');
                logActivity($pdo, 'user', requestUser($request), 'thermostat', $thermostat['id'], $thermostat['name'],
                    ['name' => $data['action'], 'value' => $value]);

                return sendSuccessResponse($response, ['message' => 'Thermostat command queued']);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });

        // The Activity tab's graphs: when it was heating, cooling, running the fan and on hold (shared/thermostat_timeline.php).
        // days: 1, 7, 30 or 90, or hours=1; or a chosen period.
        $this->app->get('/thermostat-timeline', function (Request $request, Response $response) use ($config) {
            try {
                $params = $request->getQueryParams();
                validateRequiredParams($params, ['id']);
                $period = historyPeriod($params, activityRangeSeconds($params));
                $pdo = getDatabaseConnection($config);
                ensureSensiTable($pdo);
                return sendSuccessResponse($response, thermostatTimeline($pdo, (string)$params['id'], $period)
                    + ['costs' => efficiencySettings($pdo) + ['btu_per_ccf' => BTU_PER_CCF]]);  // what an hour of each costs (shared/efficiency.php)
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });

        // Readings from sensi_history for the chart, averaged into buckets so a month stays light, plus how long
        // heat, cool and the fan ran. hours: 1, 24, 168 (7 days), 720 (30 days) or 2160 (90 days); 8760 (a year): by the month.
        $this->app->get('/thermostat-history', function (Request $request, Response $response) use ($config) {
            try {
                $params = $request->getQueryParams();
                validateRequiredParams($params, ['id']);
                $hours = (int)($params['hours'] ?? 24);
                if ($hours === 8760) {  // by the month (shared/year_history.php)
                    require_once __DIR__ . '/../shared/year_history.php';
                    $pdo = getDatabaseConnection($config);
                    ensureSensiTable($pdo);
                    return sendSuccessResponse($response, thermostatYear($pdo, (string)$params['id'], historyPeriod($params, $hours * 3600)));
                }
                $bucket = [1 => 30, 24 => 60, 168 => 600, 720 => 1800, 2160 => 3600][$hours] ?? null;
                if (!$bucket) {
                    throw new Exception('hours must be 1, 24, 168, 720, 2160 or 8760');
                }
                $period = historyPeriod($params, $hours * 3600);
                $pdo = getDatabaseConnection($config);
                ensureSensiTable($pdo);

                $stmt = $pdo->prepare("
                    SELECT FLOOR(UNIX_TIMESTAMP(recorded_at) / :bucket) * :bucket2 AS t,
                           ROUND(AVG(temp), 1) AS temp,
                           ROUND(AVG(humidity)) AS humidity,
                           MAX(set_temp) AS set_temp,
                           MAX(heat_demand > 0 OR aux_demand > 0) AS heat,
                           MAX(cool_demand > 0) AS cool,
                           MAX(fan_demand > 0) AS fan
                    FROM sensi_history
                    WHERE thermostat_id = :id AND recorded_at >= :from AND recorded_at < :to
                    GROUP BY t ORDER BY t
                ");
                $stmt->execute(['bucket' => $bucket, 'bucket2' => $bucket, 'id' => $params['id'], 'from' => $period['from'], 'to' => $period['to']]);
                $points = array_map(fn($r) => [
                    't' => (int)$r['t'],
                    'temp' => $r['temp'] !== null ? (float)$r['temp'] : null,
                    'humidity' => $r['humidity'] !== null ? (int)$r['humidity'] : null,
                    'set_temp' => $r['set_temp'] !== null ? (int)$r['set_temp'] : null,
                    'heat' => (bool)$r['heat'],
                    'cool' => (bool)$r['cool'],
                    'fan' => (bool)$r['fan']
                ], $stmt->fetchAll(PDO::FETCH_ASSOC));

                // Run time: each reading counts until the next one, capped so a gap (service down) isn't counted
                $stmt = $pdo->prepare("
                    SELECT COALESCE(SUM(IF(heat_demand > 0 OR aux_demand > 0, gap, 0)), 0) AS heat,
                           COALESCE(SUM(IF(cool_demand > 0, gap, 0)), 0) AS cool,
                           COALESCE(SUM(IF(fan_demand > 0, gap, 0)), 0) AS fan,
                           ROUND(AVG(temp), 1) AS avg_temp,
                           MIN(recorded_at) AS since
                    FROM (
                        SELECT heat_demand, aux_demand, cool_demand, fan_demand, temp, recorded_at,
                               LEAST(COALESCE(TIMESTAMPDIFF(SECOND, recorded_at,
                                   LEAD(recorded_at) OVER (ORDER BY recorded_at)), 30), 120) AS gap
                        FROM sensi_history
                        WHERE thermostat_id = ? AND recorded_at >= ? AND recorded_at < ?
                    ) readings
                ");
                $stmt->execute([$params['id'], $period['from'], $period['to']]);
                $summary = $stmt->fetch(PDO::FETCH_ASSOC);

                return sendSuccessResponse($response, [
                    'points' => $points,
                    'bucket' => $bucket,
                    'summary' => [
                        'heat_seconds' => (int)$summary['heat'],
                        'cool_seconds' => (int)$summary['cool'],
                        'fan_seconds' => (int)$summary['fan'],
                        'avg_temp' => $summary['avg_temp'] !== null ? (float)$summary['avg_temp'] : null,
                        'since' => $summary['since']
                    ]
                ]);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });

        $this->app->post('/thermostat-settings', function (Request $request, Response $response) use ($config) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                validateRequiredParams($data, ['id']);
                $pdo = getDatabaseConnection($config);
                ensureSensiTable($pdo);
                if (isset($data['rooms']) && is_array($data['rooms'])) {
                    $rooms = array_values(array_unique(array_map('intval', $data['rooms'])));
                    $pdo->prepare("UPDATE sensi_thermostats SET rooms = ? WHERE id = ?")->execute([json_encode($rooms), $data['id']]);
                }
                // The rooms whose headers show its reading, like a thermometer's: a list, or one room ('' for none)
                if (array_key_exists('sensor_rooms', $data) && is_array($data['sensor_rooms'])) {
                    saveSensorRooms($pdo, 'thermostat', $data['id'], $data['sensor_rooms']);
                } elseif (array_key_exists('sensor_room', $data)) {
                    saveSensorRooms($pdo, 'thermostat', $data['id'], $data['sensor_room'] ? [$data['sensor_room']] : []);
                }
                // How long Fan On runs before going back to Auto: minutes, 0 = until switched back
                if (isset($data['fan_timer_minutes'])) {
                    $minutes = (int)$data['fan_timer_minutes'];
                    if ($minutes < 0 || $minutes > 720) throw new Exception('The fan timer runs up to 12 hours');
                    $stmt = $pdo->prepare("UPDATE sensi_thermostats SET fan_timer_minutes = ? WHERE id = ? AND NOT (fan_timer_minutes <=> ?)");
                    $stmt->execute([$minutes, $data['id'], $minutes]);
                    if ($stmt->rowCount()) {
                        // Changed while the fan is on: its timer runs the new length from now
                        $pdo->prepare("UPDATE sensi_thermostats SET fan_off_at = IF(fan = 'on', " . SENSI_FAN_OFF_AT_SQL . ", NULL) WHERE id = ?")
                            ->execute([$data['id']]);
                    }
                }
                return sendSuccessResponse($response, ['message' => 'Thermostat updated']);
            } catch (Exception $e) {
                return sendErrorResponse($response, $e);
            }
        });
    }
}

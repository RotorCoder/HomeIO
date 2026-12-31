<?php
// The thermostat's Activity tab (js/activity.js drawPlugActivity): when it was heating, cooling, running the fan and on hold,
// as stretches of Unix time [[from, to], ...], from sensi_history (a reading about every 30 seconds).

const THERMOSTAT_READING_GAP = 120;   // a reading counts until the next, at most this long (as the History tab's run times)
const THERMOSTAT_MISSING_GAP = 600;   // without a reading this long: shown as "No readings"

function thermostatTimeline($pdo, $id, $period) {  // period: shared/history_period.php
    ['start' => $start, 'end' => $end, 'from' => $from, 'to' => $to] = $period;
    // Only the readings where something changed (or after a gap), each with the time of the one before it: 90 days are
    // a quarter of a million readings
    $stmt = $pdo->prepare("
        SELECT t, before_t, state FROM (
            SELECT t, state, LAG(t) OVER w AS before_t, LAG(state) OVER w AS before_state FROM (
                SELECT id, UNIX_TIMESTAMP(recorded_at) AS t,
                       IF(COALESCE(online, 1) = 0, 16, (heat_demand > 0 OR aux_demand > 0) + 2 * (cool_demand > 0) + 4 * (fan_demand > 0)
                          + 8 * (COALESCE(hold, 'off') NOT IN ('off', ''))) AS state
                FROM sensi_history WHERE thermostat_id = ? AND recorded_at >= ? AND recorded_at < ?
            ) readings WINDOW w AS (ORDER BY t, id)
        ) changes WHERE before_t IS NULL OR state <> before_state OR t - before_t > " . THERMOSTAT_READING_GAP . " ORDER BY t");
    $stmt->execute([$id, $from, $to]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT UNIX_TIMESTAMP(MAX(recorded_at)) FROM sensi_history WHERE thermostat_id = ? AND recorded_at >= ? AND recorded_at < ?");
    $stmt->execute([$id, $from, $to]);
    $last = (int)$stmt->fetchColumn();

    $out = ['heating' => [], 'cooling' => [], 'fan' => [], 'fan_only' => [], 'hold' => [], 'offline' => []];
    $add = function ($key, $a, $b) use (&$out) {
        if ($b <= $a) return;
        $n = count($out[$key]);
        if ($n && $out[$key][$n - 1][1] >= $a) $out[$key][$n - 1][1] = max($b, $out[$key][$n - 1][1]);
        else $out[$key][] = [$a, $b];
    };
    foreach ($rows as $i => $row) {
        $t = (int)$row['t'];
        $before = $row['before_t'] !== null ? (int)$row['before_t'] : $start;
        if ($t - $before > THERMOSTAT_MISSING_GAP) $add('offline', $before, $t);
        // It holds until the next change; into a gap, or after the last reading, only a little longer
        $next = $rows[$i + 1] ?? null;
        $until = $next ? min((int)$next['t'], (int)$next['before_t'] + THERMOSTAT_READING_GAP) : min($end, $last + THERMOSTAT_READING_GAP);
        $state = (int)$row['state'];
        if ($state & 16) $add('offline', $t, $until);
        if ($state & 1) $add('heating', $t, $until);
        if ($state & 2) $add('cooling', $t, $until);
        if ($state & 4) $add('fan', $t, $until);
        if (($state & 7) === 4) $add('fan_only', $t, $until);
        if ($state & 8) $add('hold', $t, $until);
    }
    if (!$rows) $last = $start;
    if ($end - $last > THERMOSTAT_MISSING_GAP) $add('offline', $last, $end);
    return ['kind' => 'thermostat', 'since' => $start, 'until' => $end] + $out;
}

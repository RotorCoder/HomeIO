<?php
// history_period.php - The stretch of time a history request is about. Without start and end: the last $seconds, up to now. With them
// (Unix time; js/date-range.js, a chosen day, week or month): that stretch, as far as it has got. Every history API takes both.
// {start, end: Unix time; from, to: the same for SQL (from <= time < to); chosen: a stretch was asked for; complete: it's over}
const HISTORY_PERIOD_MAX_DAYS = 370;

function historyPeriod(array $params, int $seconds): array {
    $now = time();
    $chosen = isset($params['start'], $params['end']);
    [$start, $end] = [$now - $seconds, $now + 1];  // (what was recorded this very second counts)
    if ($chosen) {
        [$start, $end] = [(int)$params['start'], (int)$params['end']];
        if ($start < 946684800 || $end <= $start || $start > $now || $end - $start > HISTORY_PERIOD_MAX_DAYS * 86400) {
            throw new Exception('start and end must be a past period of at most ' . HISTORY_PERIOD_MAX_DAYS . ' days');
        }
    }
    $complete = $chosen && $end <= $now;
    if (!$complete) $end = $now + 1;
    return ['start' => $start, 'end' => $end, 'from' => date('Y-m-d H:i:s', $start), 'to' => date('Y-m-d H:i:s', $end),
            'chosen' => $chosen, 'complete' => $complete];
}

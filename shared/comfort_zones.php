<?php
// shared/comfort_zones.php - Where each comfort zone starts, for everything that colors a reading or shades a graph
// (js/comfort-zones.js). One set for the house, changed in Sensors > Config by administrators (settings comfort_zones).
//   temp      °F where Cold, Cool, Comfortable, Warm and Hot start (Freezing is below the first)
//   humidity  %: dry (orange) from, slightly dry (yellow) from, comfortable from, comfortable to, slightly humid (yellow)
//             to, humid (orange) to; red outside them
//   battery   %: fair (orange) from, good (green) from; low (red) below (sensors' batteries)
//   signal    dBm: OK (orange) from, strong (green) from; weak (red) below, about where readings
//             start going missing: 14 days of history to 2026-12-24 had 56+ of 60 an hour at -94, 47 at -96, 8 at -98
//             (Bluetooth sensors). wifi: the same for the air
//             conditioners' Wi-Fi. link: a Zigbee sensor's link quality (0-255), fair and good from
const COMFORT_ZONE_DEFAULTS = ['temp' => [32, 62, 67, 76, 82], 'humidity' => [31, 38, 45, 55, 62, 69], 'battery' => [10, 20],
                                'signal' => [-95, -75], 'wifi' => [-70, -60], 'link' => [80, 150]];
const COMFORT_ZONE_NAMES = [
    'temp' => ['Cold', 'Cool', 'Comfortable', 'Warm', 'Hot'],
    'humidity' => ['Dry', 'Slightly dry', 'Comfortable from', 'Comfortable to', 'Slightly humid', 'Humid'],
    'battery' => ['Battery fair', 'Battery good'],
    'signal' => ['Bluetooth OK', 'Bluetooth strong'],
    'wifi' => ['Wi-Fi OK', 'Wi-Fi strong'],
    'link' => ['Zigbee fair', 'Zigbee good'],
];
const COMFORT_ZONE_RANGE = ['temp' => [-40, 130], 'humidity' => [0, 100], 'battery' => [1, 100],
                             'signal' => [-120, -20], 'wifi' => [-120, -20], 'link' => [1, 255]];

function comfortZones($pdo) {
    $stmt = $pdo->prepare("SELECT value FROM settings WHERE name = 'comfort_zones'");
    $stmt->execute();
    $saved = json_decode((string)$stmt->fetchColumn(), true) ?: [];
    $zones = COMFORT_ZONE_DEFAULTS;
    foreach ($zones as $kind => $limits) {
        if (is_array($saved[$kind] ?? null) && count($saved[$kind]) === count($limits)) $zones[$kind] = array_map('intval', array_values($saved[$kind]));
    }
    return $zones;
}

// {temp: [5 limits], humidity: [6], battery, signal, wifi, link: [2]}: whole numbers, each higher than the one before. A kind that isn't
// sent stays as it is.
function saveComfortZones($pdo, array $data) {
    $zones = comfortZones($pdo);
    if (!array_intersect_key($data, $zones)) throw new Exception('Nothing to save');
    foreach (COMFORT_ZONE_DEFAULTS as $kind => $limits) {
        if (!array_key_exists($kind, $data)) continue;
        $given = array_values((array)($data[$kind] ?? []));
        $names = COMFORT_ZONE_NAMES[$kind];
        [$min, $max] = COMFORT_ZONE_RANGE[$kind];
        if (count($given) !== count($limits)) throw new Exception('Every limit needs a number');
        foreach ($given as $i => $value) {
            if (filter_var($value, FILTER_VALIDATE_INT) === false) throw new Exception("{$names[$i]}: a whole number");
            if ($value < $min || $value > $max) throw new Exception("{$names[$i]}: $min to $max");
            if ($i && (int)$value <= (int)$given[$i - 1]) throw new Exception("{$names[$i]} must be higher than {$names[$i - 1]}");
        }
        $zones[$kind] = array_map('intval', $given);
    }
    $pdo->prepare("INSERT INTO settings (name, value) VALUES ('comfort_zones', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([json_encode($zones)]);
    return $zones;
}

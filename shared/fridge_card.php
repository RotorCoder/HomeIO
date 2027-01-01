<?php
// fridge_card.php - The Refrigerator card (js/fridge.js): the sensors inside the refrigerator and its freezer, and the
// rooms showing the card. settings fridge_card: {fridge: mac, freezer: mac, rooms: [ids], limits: {fridge, freezer}}.

const FRIDGE_SPACES = ['freezer', 'fridge'];
// Each one's zones, °F: cold (orange) from, good (green) from, good up to, warm (orange) up to; red outside them. The same
// defaults as js/comfort-zones.js
const FRIDGE_LIMIT_DEFAULTS = ['fridge' => [29, 32, 40, 43], 'freezer' => [-10, -5, 5, 10]];
const FRIDGE_LIMIT_NAMES = ['Cold from', 'Good from', 'Good up to', 'Warm up to'];
const FRIDGE_LIMIT_RANGE = [-40, 100];
const FRIDGE_STALE_SECONDS = 900;  // no reading for longer than this: the card says so

// The card, with each sensor's reading as it is now. Whole degrees, and "stale" rather than a time: the page is only
// redrawn when something it shows has changed
function fridgeCard($pdo) {
    $saved = json_decode(getSetting($pdo, 'fridge_card') ?? '', true) ?: [];
    $card = ['rooms' => array_values(array_map('intval', $saved['rooms'] ?? [])),
             'limits' => array_replace(FRIDGE_LIMIT_DEFAULTS, $saved['limits'] ?? [])];
    $stmt = $pdo->prepare("SELECT mac, COALESCE(NULLIF(display_name, ''), name) AS name, ROUND(temp) AS temp,
                                  (updated IS NULL OR updated < NOW() - INTERVAL " . FRIDGE_STALE_SECONDS . " SECOND) AS stale
                           FROM thermometers WHERE mac = ?");
    foreach (FRIDGE_SPACES as $space) {
        $card[$space] = null;
        if (empty($saved[$space])) continue;
        $stmt->execute([$saved[$space]]);
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $card[$space] = ['mac' => $row['mac'], 'name' => $row['name'],
                             'temp' => $row['temp'] === null ? null : (int)$row['temp'], 'stale' => (bool)$row['stale']];
        }
    }
    return $card;
}

// Change the card: fridge / freezer (a sensor's address, or '' for none), rooms and/or limits
// ({fridge / freezer: [4 whole numbers, each higher than the one before]})
function saveFridgeCard($pdo, array $data) {
    $next = json_decode(getSetting($pdo, 'fridge_card') ?? '', true) ?: [];
    $exists = $pdo->prepare("SELECT 1 FROM thermometers WHERE mac = ?");
    foreach (FRIDGE_SPACES as $space) {
        if (!array_key_exists($space, $data)) continue;
        $mac = (string)($data[$space] ?? '');
        if ($mac !== '') {
            $exists->execute([$mac]);
            if (!$exists->fetchColumn()) throw new Exception('That sensor was not found');
        }
        $next[$space] = $mac === '' ? null : $mac;
    }
    if (!empty($next['fridge']) && $next['fridge'] === ($next['freezer'] ?? null)) {
        throw new Exception('The refrigerator and freezer need different sensors');
    }
    if (array_key_exists('rooms', $data)) {
        if (!is_array($data['rooms'])) throw new Exception('Invalid rooms');
        $next['rooms'] = array_values(array_unique(array_map('intval', $data['rooms'])));
    }
    if (array_key_exists('limits', $data)) {
        $given = is_array($data['limits']) ? array_intersect_key($data['limits'], FRIDGE_LIMIT_DEFAULTS) : [];
        if (!$given) throw new Exception('Nothing to save');
        [$min, $max] = FRIDGE_LIMIT_RANGE;
        foreach ($given as $space => $limits) {
            $limits = is_array($limits) ? array_values($limits) : [];
            if (count($limits) !== count(FRIDGE_LIMIT_NAMES)) throw new Exception('Every limit needs a number');
            foreach ($limits as $i => $value) {
                $name = FRIDGE_LIMIT_NAMES[$i];
                if (filter_var($value, FILTER_VALIDATE_INT) === false) throw new Exception("$name: a whole number");
                if ($value < $min || $value > $max) throw new Exception("$name: $min to $max");
                if ($i && (int)$value <= (int)$limits[$i - 1]) throw new Exception("$name must be higher than " . FRIDGE_LIMIT_NAMES[$i - 1]);
            }
            $next['limits'][$space] = array_map('intval', $limits);
        }
    }
    setSetting($pdo, 'fridge_card', json_encode($next));
    return fridgeCard($pdo);
}

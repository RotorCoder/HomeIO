<?php
// fridge_card.php - The Refrigerator card (js/fridge.js): the sensors inside the refrigerator and its freezer, and the
// rooms showing the card. settings fridge_card: {fridge: mac, freezer: mac, rooms: [ids]}.

const FRIDGE_SPACES = ['freezer', 'fridge'];
const FRIDGE_STALE_SECONDS = 900;  // no reading for longer than this: the card says so

// The card, with each sensor's reading as it is now. Whole degrees, and "stale" rather than a time: the page is only
// redrawn when something it shows has changed
function fridgeCard($pdo) {
    $saved = json_decode(getSetting($pdo, 'fridge_card') ?? '', true) ?: [];
    $card = ['rooms' => array_values(array_map('intval', $saved['rooms'] ?? []))];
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

// Change the card: fridge / freezer (a sensor's address, or '' for none) and/or rooms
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
    setSetting($pdo, 'fridge_card', json_encode($next));
    return fridgeCard($pdo);
}

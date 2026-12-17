<?php
// generator.php - The whole-house Generac generator, as far as HomeIO can see it on the home network: its Mobile Link
// Wi-Fi module ("grm", on the Garage AP) in the router's client list (/var/lib/homeio-unifi/clients.json, refreshed
// every minute by homeio-unifi-clients). Generac's own data (running, exercise, alarms, maintenance) is cloud-only and
// Generac blocks third-party access to it, so those alerts come from the Mobile Link app itself. HomeIO watches for the
// module dropping off Wi-Fi (scripts/ups_monitor.php) and shows its connection on the Server page.

const GENERATOR_MAC = 'c0:49:ef:9e:9e:18';
const GENERATOR_CLIENTS_FILE = '/var/lib/homeio-unifi/clients.json';
const GENERATOR_LIST_STALE = 300;  // a client list older than this proves nothing: never alert on it

// {online, fresh, signal, ap, ip, connected_since} for the generator's Wi-Fi module, ['known' => false] if the router
// has never listed it, or null if the client list can't be read
function generatorWifi() {
    $raw = @file_get_contents(GENERATOR_CLIENTS_FILE);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || !isset($data['clients'])) return null;
    $fresh = time() - (int)($data['generated'] ?? 0) <= GENERATOR_LIST_STALE;
    foreach ($data['clients'] as $c) {
        if (strtolower($c['mac'] ?? '') !== GENERATOR_MAC) continue;
        return [
            'known' => true,
            'fresh' => $fresh,
            'online' => !empty($c['online']),
            'signal' => isset($c['signal']) ? (int)$c['signal'] : null,
            'ap' => $c['uplink'] ?? null,
            'ip' => $c['ip'] ?? null,
            'connected_since' => !empty($c['online']) && !empty($c['since']) ? (int)$c['since'] : null,
            'last_seen' => isset($c['last_seen']) ? (int)$c['last_seen'] : null,
        ];
    }
    return ['known' => false, 'fresh' => $fresh, 'online' => false];
}

<?php
// bluetooth.php - The server's Bluetooth adapters (the built-in Intel and the TP-Link USB dongle on its extension), which
// the Govee thermometer and remote receivers (/opt/homeio-ble) listen on. The dongle sometimes fails to start at boot
// (its chip stops answering; a USB reset doesn't help, unplugging it does), so scripts/ups_monitor.php checks them every
// minute: one that's present but not working, or a previously working one gone, for BT_ALERT_SECONDS is a System alert.

const BT_ALERT_SECONDS = 180;

// name => {up, address, product} for each adapter the kernel has (hci0, hci1, ...)
function bluetoothAdapters() {
    $out = [];
    foreach (glob('/sys/class/bluetooth/hci*') ?: [] as $dir) {
        $name = basename($dir);
        if (str_contains($name, ':')) continue;
        $info = (string)shell_exec('timeout 5 hciconfig ' . escapeshellarg($name) . ' 2>&1');
        preg_match('/BD Address: ([0-9A-F:]{17})/', $info, $m);
        $address = $m[1] ?? null;
        // The USB device the adapter is (its interface's parent): its own name, or by maker for the nameless built-in one
        $usb = ($iface = realpath("$dir/device")) ? dirname($iface) : null;
        $product = $usb && is_file("$usb/product") ? trim((string)@file_get_contents("$usb/product")) : null;
        if (!$product && $usb && trim((string)@file_get_contents("$usb/idVendor")) === '8087') $product = 'Built-in Intel Bluetooth';
        $out[$name] = ['up' => str_contains($info, 'UP RUNNING') && $address && $address !== '00:00:00:00:00:00',
                       'address' => $address, 'product' => $product ?: 'Bluetooth adapter'];
    }
    return $out;
}

// Once a minute from the UPS monitor: alerts once per problem (held, like every alert, for the first minutes after a
// boot - shared/notify.php - so a dongle that comes up late says nothing), and again when it's working again
function bluetoothWatch($pdo, $log) {
    $now = time();
    // Keyed by the adapter's product, not hciN: the kernel renumbers adapters on a replug or a new server, and a stale
    // "hci2" must not read as a lost dongle (2026-12-17 hardware swap)
    $adapters = [];
    foreach (bluetoothAdapters() as $name => $a) {
        $key = $a['product'];
        if (isset($adapters[$key])) $key .= ' ' . ($a['address'] ?: $name);  // two of the same model
        $adapters[$key] = $a + ['name' => $name];
    }
    $known = notifySetting($pdo, 'bt_adapters_seen') ?: [];      // product => true, every adapter seen working
    $state = notifySetting($pdo, 'bt_adapter_problems') ?: [];   // product => {since, alerted}
    $changed = false;
    foreach ($adapters as $key => $a) {
        if ($a['up'] && empty($known[$key])) { $known[$key] = true; $changed = true; }
    }
    if ($changed) notifySaveSetting($pdo, 'bt_adapters_seen', $known);
    $keys = array_unique(array_merge(array_keys($known), array_keys($adapters)));
    $newState = $state;
    foreach ($keys as $key) {
        $label = $key . (isset($adapters[$key]) ? " ({$adapters[$key]['name']})" : '');
        $problem = !isset($adapters[$key]) ? 'has disappeared (unplugged, or the USB connection failed)'
                 : (!$adapters[$key]['up'] ? "isn't working (it didn't start)" : null);
        $s = $state[$key] ?? null;
        if (!$problem) {
            if (!empty($s['alerted'])) {
                $log->logInfoMsg("$label working again");
                sendNotification("$label back online", "$label is working again; the Govee sensors it hears report as usual.", 2, ['white_check_mark'], 'system');
            }
            unset($newState[$key]);
            continue;
        }
        $s = $s ?: ['since' => $now, 'alerted' => false];
        if (empty($s['alerted']) && $now - $s['since'] >= BT_ALERT_SECONDS) {
            $s['alerted'] = true;
            $log->logErrorMsg("$label $problem");
            sendNotification("$label offline", "$label $problem. Govee thermometers only it can hear won't report until it's back. "
                . 'Unplug it, wait 5 seconds and plug it back in: the receivers pick it up again within a minute.', 3, ['warning', 'satellite_antenna'], 'system');
        }
        $newState[$key] = $s;
    }
    if ($newState !== $state) notifySaveSetting($pdo, 'bt_adapter_problems', $newState);
}

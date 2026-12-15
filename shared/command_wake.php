<?php
// Wake-up signal from whatever queues a command to that brand's command processor.
// Each processor waits on a loopback UDP port; queueing a command sends it one byte so it checks the queue at once.

const COMMAND_WAKE_PORTS = ['govee' => 47811, 'hue' => 47812, 'vesync' => 47813, 'sensi' => 47814, 'kasa' => 47815, 'zigbee' => 47816, 'lg' => 47817, 'midea' => 47818];

// Wake the processor for $brand, or all of them when the brand isn't known (e.g. INSERT ... SELECT from devices).
// Fire and forget: a processor that isn't listening still finds the command on its next 100 ms check.
function wakeCommandProcessor($brand = null) {
    $brand = $brand ? strtolower($brand) : null;
    $ports = isset(COMMAND_WAKE_PORTS[$brand]) ? [COMMAND_WAKE_PORTS[$brand]] : array_values(COMMAND_WAKE_PORTS);
    foreach ($ports as $port) {
        $socket = @stream_socket_client("udp://127.0.0.1:$port", $errno, $errstr, 0);
        if ($socket) {
            @fwrite($socket, '!');
            fclose($socket);
        }
    }
}

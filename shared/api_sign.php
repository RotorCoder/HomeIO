<?php
// shared/api_sign.php - Signed requests to the HomeIO API (zero trust, 2026-12-19). Callers on this server
// (api-proxy.php, index.php, the background processors and updaters) don't send a reusable key: each request carries an
// HMAC-SHA256, made with a secret from config.php ($config['api_signing_keys'], id => secret), over
//   METHOD \n path?query \n unix time \n SHA-256 of the body \n the identity headers (X-HomeIO-User, -Rooms, -Cameras,
//   -Hidden-Pages, -Room-Order: name:value lines, in that order, only those sent)
// The API (api/index.php validateApiRequest) recomputes it and refuses a request that's wrong, altered (including
// its scope headers) or more than API_SIGNATURE_MAX_AGE seconds old. The API is reachable from this server only
// (127.0.0.1; Apache denies /homeio/api/ to everyone else). To rotate: add a new id => secret, point
// api_signing_key_id at it, restart the services that call the API, then remove the old one.

const API_SIGNATURE_MAX_AGE = 60;
const API_SIGNED_HEADERS = ['X-HomeIO-User', 'X-HomeIO-Rooms', 'X-HomeIO-Cameras', 'X-HomeIO-Hidden-Pages', 'X-HomeIO-Room-Order'];

// The string both sides sign. $identity: header name => value (only the ones present)
function apiSignatureBase(string $method, string $pathAndQuery, int $time, string $body, array $identity) {
    $lines = [strtoupper($method), $pathAndQuery, (string)$time, hash('sha256', $body)];
    foreach (API_SIGNED_HEADERS as $name) {
        if (isset($identity[$name])) $lines[] = strtolower($name) . ':' . $identity[$name];
    }
    return implode("\n", $lines);
}

// Headers for a request to $url: the caller's own (["Name: value", ...]) plus the key id, time and signature
function apiSignedHeaders(string $method, string $url, string $body = '', array $headers = []) {
    global $config;
    $keyId = $config['api_signing_key_id'] ?? '';
    $secret = $config['api_signing_keys'][$keyId] ?? '';
    if ($keyId === '' || strlen($secret) < 32) throw new RuntimeException('HomeIO API signing key missing from config.php');
    $pathAndQuery = preg_replace('#^[a-z]+://[^/]+#i', '', $url);
    $identity = [];
    foreach ($headers as $line) {
        [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
        foreach (API_SIGNED_HEADERS as $signed) {
            if (strcasecmp($name, $signed) === 0 && $value !== '') $identity[$signed] = $value;
        }
    }
    $time = time();
    $signature = hash_hmac('sha256', apiSignatureBase($method, $pathAndQuery, $time, $body, $identity), $secret);
    return array_merge($headers, ["X-HomeIO-Key-Id: $keyId", "X-HomeIO-Timestamp: $time", "X-HomeIO-Signature: $signature"]);
}

// The API's check. Returns null when the request is good, else the reason it isn't
function apiCheckSignature(string $method, string $pathAndQuery, string $body, callable $header) {
    global $config;
    $keyId = $header('X-HomeIO-Key-Id');
    $time = $header('X-HomeIO-Timestamp');
    $signature = strtolower($header('X-HomeIO-Signature'));
    if ($keyId === '' || $time === '' || $signature === '') return 'unsigned';
    $secret = $config['api_signing_keys'][$keyId] ?? '';
    if (strlen($secret) < 32) return 'unknown key';
    if (!ctype_digit($time) || abs(time() - (int)$time) > API_SIGNATURE_MAX_AGE) return 'expired';
    $identity = [];
    foreach (API_SIGNED_HEADERS as $name) {
        $value = $header($name);
        if ($value !== '') $identity[$name] = $value;
    }
    $expected = hash_hmac('sha256', apiSignatureBase($method, $pathAndQuery, (int)$time, $body, $identity), $secret);
    return hash_equals($expected, $signature) ? null : 'bad signature';
}

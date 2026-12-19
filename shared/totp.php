<?php
// totp.php - Two-factor sign-in for HomeIO users (2026-12-19): a 6-digit code from an authenticator app (RFC 6238
// TOTP: SHA-1, 30-second steps, the codes either side of now accepted for clock drift), or one of ten one-time backup
// codes. A code can't be used twice (users.totp_last_step). The secret is stored encrypted (libsodium secretbox, key in
// config/totp.config.php, not in git); backup codes only as password hashes.
// Used by login.php (the second step), account-2fa.php (set up / turn off / new backup codes) and Users (admin off).

const TOTP_STEP = 30;
const TOTP_DIGITS = 6;
const TOTP_WINDOW = 1;           // steps either side of now
const TOTP_BACKUP_CODES = 10;
const TOTP_ISSUER = 'HomeIO';

function totpKey() {
    static $key = null;
    if ($key === null) {
        $config = include __DIR__ . '/../config/totp.config.php';
        $key = sodium_hex2bin($config['key']);
    }
    return $key;
}

function totpEncrypt(string $secret) {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($secret, $nonce, totpKey()));
}

function totpDecrypt(?string $stored) {
    if (!$stored) return null;
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                                          substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), totpKey());
    return $plain === false ? null : $plain;
}

// A new secret: 20 random bytes as base32 (what authenticator apps take)
function totpNewSecret() {
    return totpBase32Encode(random_bytes(20));
}

function totpBase32Encode(string $bytes) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function totpBase32Decode(string $text) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $text))) as $c) {
        $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

// The code for a 30-second step
function totpCode(string $secret, int $step) {
    $hash = hash_hmac('sha1', pack('J', $step), totpBase32Decode($secret), true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string)($value % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

// The step a code matches (within the window, and later than $lastStep), or null
function totpMatch(string $secret, string $code, ?int $lastStep = null) {
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== TOTP_DIGITS) return null;
    $now = intdiv(time(), TOTP_STEP);
    for ($step = $now - TOTP_WINDOW; $step <= $now + TOTP_WINDOW; $step++) {
        if ($lastStep !== null && $step <= $lastStep) continue;
        if (hash_equals(totpCode($secret, $step), $code)) return $step;
    }
    return null;
}

// The otpauth:// link the QR code holds
function totpUri(string $secret, string $username) {
    return 'otpauth://totp/' . rawurlencode(TOTP_ISSUER . ':' . $username) . '?' . http_build_query(
        ['secret' => $secret, 'issuer' => TOTP_ISSUER, 'algorithm' => 'SHA1', 'digits' => TOTP_DIGITS, 'period' => TOTP_STEP]);
}

// An SVG QR code of the link (segno in /opt/homeio-qr; the link goes in on stdin, never on a command line)
function totpQrSvg(string $uri) {
    $process = proc_open(['/opt/homeio-qr/venv/bin/python', '/opt/homeio-qr/qr_svg.py'],
                         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) return null;
    fwrite($pipes[0], $uri);
    fclose($pipes[0]);
    $svg = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($process) === 0 && str_starts_with($svg, '<svg') ? $svg : null;
}

function totpUser(PDO $pdo, int $userId) {
    $stmt = $pdo->prepare("SELECT id, username, totp_secret, totp_enabled, totp_last_step FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function totpEnabled(PDO $pdo, int $userId) {
    $user = totpUser($pdo, $userId);
    return $user && $user['totp_enabled'] && $user['totp_secret'];
}

// Check a sign-in code: an authenticator code (then remembered so it can't be used again) or an unused backup code
// (then used up). Returns 'code', 'backup' or null.
function totpVerifyLogin(PDO $pdo, int $userId, string $input) {
    $user = totpUser($pdo, $userId);
    if (!$user || !$user['totp_enabled']) return null;
    $secret = totpDecrypt($user['totp_secret']);
    if ($secret !== null) {
        $step = totpMatch($secret, $input, $user['totp_last_step'] === null ? null : (int)$user['totp_last_step']);
        if ($step !== null) {
            $pdo->prepare("UPDATE users SET totp_last_step = ? WHERE id = ?")->execute([$step, $userId]);
            return 'code';
        }
    }
    $backup = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $input));
    if (strlen($backup) === 10) {
        $stmt = $pdo->prepare("SELECT id, code_hash FROM user_backup_codes WHERE user_id = ? AND used_at IS NULL");
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (password_verify($backup, $row['code_hash'])) {
                $pdo->prepare("UPDATE user_backup_codes SET used_at = NOW() WHERE id = ?")->execute([$row['id']]);
                return 'backup';
            }
        }
    }
    return null;
}

// Ten new backup codes (shown once as "xxxxx-xxxxx"; the old ones stop working)
function totpNewBackupCodes(PDO $pdo, int $userId) {
    $pdo->prepare("DELETE FROM user_backup_codes WHERE user_id = ?")->execute([$userId]);
    $codes = [];
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';  // no look-alikes (0/o, 1/l/i)
    for ($i = 0; $i < TOTP_BACKUP_CODES; $i++) {
        $code = '';
        for ($j = 0; $j < 10; $j++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $pdo->prepare("INSERT INTO user_backup_codes (user_id, code_hash) VALUES (?, ?)")->execute([$userId, password_hash($code, PASSWORD_DEFAULT)]);
        $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
    }
    return $codes;
}

function totpBackupCodesLeft(PDO $pdo, int $userId) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user_backup_codes WHERE user_id = ? AND used_at IS NULL");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

// Turn it on, with the secret confirmed by a code from the app
function totpEnable(PDO $pdo, int $userId, string $secret, int $step) {
    $pdo->prepare("UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?")
        ->execute([totpEncrypt($secret), $step, $userId]);
    return totpNewBackupCodes($pdo, $userId);
}

function totpDisable(PDO $pdo, int $userId) {
    $pdo->prepare("UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = NULL WHERE id = ?")->execute([$userId]);
    $pdo->prepare("DELETE FROM user_backup_codes WHERE user_id = ?")->execute([$userId]);
}

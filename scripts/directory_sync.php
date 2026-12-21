<?php
// scripts/directory_sync.php - Joiner/mover/leaver for accounts that sign in through Keycloak (2026-12-20). Every 5
// minutes (/etc/cron.d/homeio-directory-sync, as www-data) HomeIO asks Keycloak - read-only, as its service client
// homeio-directory - who is in the "HomeIO Users" and "HomeIO Admins" groups (from Active Directory, through Keycloak's
// LDAPS federation), and for each HomeIO account linked to a Keycloak user (users.oidc_sub):
//   - left HomeIO Users, disabled in AD, or gone: the account is turned off (users.disabled_at), every session and
//     remember-me token of it ends, and administrators get a Security alert (the leaver);
//   - back in the group and enabled: an account this sync turned off is turned on again (never one an admin turned off);
//   - in HomeIO Admins or not: is_admin follows it (the mover; sign-in does the same, this catches it between sign-ins).
// New people get their account at their first Keycloak sign-in (shared/oidc.php oidcProvision: the joiner).
// Local accounts (no Keycloak link) are never touched. Fail-safe: if Keycloak can't be asked, or the answer would turn
// off every linked account or more than half of them at once, nothing changes and an alert says why.
//   php directory_sync.php [--dry-run]
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../shared/oidc.php';
require_once __DIR__ . '/../shared/notify.php';

const SYNC_ADMINS_GROUP = 'HomeIO Admins';
$dry = in_array('--dry-run', $argv, true);
$c = oidcConfig();
if (!$c) exit(0);
$log = fn($m) => print(date('Y-m-d H:i:s ') . $m . "\n");

function kcAdmin(array $c, $token, $path) {
    $base = preg_replace('#/realms/([^/]+)$#', '/admin/realms/$1', $c['internal_issuer']);
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json']]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode((string)$body, true);
    if ($code !== 200 || !is_array($json)) throw new RuntimeException("Keycloak $path: HTTP $code");
    return $json;
}

// Members of a group (by its exact name): [keycloak user id => enabled]
function kcGroupMembers(array $c, $token, $name) {
    $match = array_values(array_filter(kcAdmin($c, $token, '/groups?exact=true&search=' . rawurlencode($name)), fn($g) => $g['name'] === $name));
    if (!$match) throw new RuntimeException("Keycloak has no group \"$name\"");
    $members = [];
    for ($first = 0; ; $first += 200) {
        $page = kcAdmin($c, $token, "/groups/{$match[0]['id']}/members?briefRepresentation=true&first=$first&max=200");
        foreach ($page as $u) $members[$u['id']] = !empty($u['enabled']);
        if (count($page) < 200) break;
    }
    return $members;
}

try {
    $secret = trim((string)@file_get_contents($c['directory_secret_file'] ?? '/etc/homeio/oidc-directory-secret'));
    $token = oidcHttp(oidcInternalUrl($c, oidcDiscovery($c)['token_endpoint']), ['grant_type' => 'client_credentials'],
        rawurlencode($c['directory_client_id'] ?? 'homeio-directory') . ':' . rawurlencode($secret))['access_token'] ?? null;
    if (!$token) throw new RuntimeException('no token');
    $users = kcGroupMembers($c, $token, OIDC_USERS_GROUP);
    $admins = kcGroupMembers($c, $token, SYNC_ADMINS_GROUP);
} catch (Throwable $e) {
    $log('directory sync skipped: ' . $e->getMessage());
    // Said once per hour at most, so a Keycloak restart isn't an alert storm
    $flag = sys_get_temp_dir() . '/homeio-directory-sync-failed';
    if (!file_exists($flag) || filemtime($flag) < time() - 3600) {
        @touch($flag);
        if (!$dry) sendNotification('Directory sync failed', 'HomeIO couldn\'t ask Keycloak who is in HomeIO Users (' . $e->getMessage()
            . '), so nobody\'s access changed. It tries again every 5 minutes.', 3, ['warning'], 'security');
    }
    exit(1);
}
@unlink(sys_get_temp_dir() . '/homeio-directory-sync-failed');

$pdo = authDb();
$linked = $pdo->query("SELECT id, username, is_admin, oidc_sub, oidc_ad_guid, disabled_at, disabled_reason FROM users WHERE oidc_sub IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);

// A linked account whose Keycloak id isn't among the members may just have a new id (Keycloak re-imported the user from
// AD): find the Keycloak user by name, and if its LDAP_ID is the same AD objectGUID, move the link instead of turning it off
foreach ($linked as &$u) {
    if (array_key_exists($u['oidc_sub'], $users) || !$u['oidc_ad_guid']) continue;
    try {
        foreach (kcAdmin($c, $token, '/users?exact=true&username=' . rawurlencode($u['username'])) as $k) {
            if (strtolower((string)($k['attributes']['LDAP_ID'][0] ?? '')) === $u['oidc_ad_guid'] && $k['id'] !== $u['oidc_sub']) {
                $log("relink {$u['username']}: new Keycloak id for the same AD account");
                if (!$dry) $pdo->prepare("UPDATE users SET oidc_sub = ? WHERE id = ?")->execute([$k['id'], $u['id']]);
                $u['oidc_sub'] = $k['id'];
            }
        }
    } catch (Throwable $e) {
        $log("relink check for {$u['username']} failed: " . $e->getMessage());
    }
}
unset($u);
$off = $on = $admin = [];
foreach ($linked as $u) {
    $member = array_key_exists($u['oidc_sub'], $users);
    $enabled = $member && $users[$u['oidc_sub']];
    if (!$u['disabled_at'] && !$enabled) $off[] = $u + ['why' => $member ? 'disabled in Active Directory' : 'no longer in HomeIO Users'];
    if ($u['disabled_at'] && $enabled && str_starts_with((string)$u['disabled_reason'], 'directory:')) $on[] = $u;
    $wantAdmin = isset($admins[$u['oidc_sub']]) && $enabled ? 1 : 0;
    if ($enabled && (int)$u['is_admin'] !== $wantAdmin) $admin[] = $u + ['want' => $wantAdmin];
}

// Fail-safe: a sudden mass leave is far more likely a directory problem than real
$active = count(array_filter($linked, fn($u) => !$u['disabled_at']));
if ($off && ($active >= 2 && count($off) === $active || $active >= 4 && count($off) > $active / 2)) {
    $log('refused: would turn off ' . count($off) . " of $active accounts");
    if (!$dry) sendNotification('Directory sync held back', 'The directory says ' . count($off) . " of $active Keycloak accounts ("
        . implode(', ', array_column($off, 'username')) . ') should be turned off. That looks like a directory problem, so nothing was changed. '
        . 'If it\'s real, turn them off in Users.', 4, ['warning'], 'security');
    exit(1);
}

// ...and the same for administrators: never remove every linked administrator at once
$linkedAdmins = count(array_filter($linked, fn($u) => !$u['disabled_at'] && $u['is_admin']));
$demoted = count(array_filter($admin, fn($u) => !$u['want']));
if ($linkedAdmins > 0 && $demoted === $linkedAdmins) {
    $log("held back: would remove all $linkedAdmins linked administrators");
    $admin = array_values(array_filter($admin, fn($u) => $u['want']));
    if (!$dry) sendNotification('Directory sync held back', 'The directory says no Keycloak account is in HomeIO Admins any more. '
        . 'That looks like a directory problem, so nobody\'s administrator rights were removed.', 4, ['warning'], 'security');
}

foreach ($off as $u) {
    $log("turn off {$u['username']}: {$u['why']}");
    if ($dry) continue;
    $pdo->prepare("UPDATE users SET disabled_at = NOW(), disabled_reason = ? WHERE id = ?")->execute(['directory: ' . $u['why'], $u['id']]);
    $ended = sessionsEndAll((int)$u['id'], 'account_disabled', 'directory sync');
    authLogHistory($u['username'], '127.0.0.1', 'account_disabled');
    sendNotification('HomeIO account turned off', "{$u['username']} was turned off: {$u['why']}. "
        . ($ended ? "Their $ended signed-in device" . ($ended === 1 ? ' was' : 's were') . ' signed out.' : 'They weren\'t signed in anywhere.'),
        3, ['bust_in_silhouette', 'no_entry'], 'security');
}
foreach ($on as $u) {
    $log("turn on {$u['username']}: back in HomeIO Users");
    if ($dry) continue;
    $pdo->prepare("UPDATE users SET disabled_at = NULL, disabled_reason = NULL WHERE id = ?")->execute([$u['id']]);
    authLogHistory($u['username'], '127.0.0.1', 'account_enabled');
    sendNotification('HomeIO account turned on', "{$u['username']} is back in HomeIO Users, so their account works again.", 3,
        ['bust_in_silhouette'], 'security');
}
foreach ($admin as $u) {
    $log(($u['want'] ? 'make admin: ' : 'remove admin: ') . $u['username']);
    if ($dry) continue;
    $pdo->prepare("UPDATE users SET is_admin = ? WHERE id = ?")->execute([$u['want'], $u['id']]);
    sendNotification($u['want'] ? 'Administrator added' : 'Administrator removed', "{$u['username']} " . ($u['want']
        ? 'joined HomeIO Admins in the directory, so they\'re now a HomeIO administrator.'
        : 'left HomeIO Admins in the directory, so they\'re no longer a HomeIO administrator.'), 4, ['key'], 'security');
}
if ($off || $on || $admin || $dry) $log(sprintf('%d linked, %d in HomeIO Users: %d off, %d on, %d admin changes%s',
    count($linked), count($users), count($off), count($on), count($admin), $dry ? ' (dry run)' : ''));

<?php
// csp-report.php - Where browsers report Content-Security-Policy violations (.htaccess report-uri): something tried to
// run inline script, eval, or load from elsewhere. Each one is logged (Apache error log, "HomeIO CSP"): either a page
// HomeIO still needs to fix, or an injection attempt the policy blocked. Nothing is stored; replies 204.
http_response_code(204);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') exit;
$body = (string)file_get_contents('php://input', false, null, 0, 8192);
$data = json_decode($body, true);
$r = $data['csp-report'] ?? ($data[0]['body'] ?? null);  // report-uri format, or the Reporting API's
if (!is_array($r)) exit;
$field = fn($a, $b) => substr(preg_replace('/[^\x20-\x7e]/', '?', (string)($r[$a] ?? $r[$b] ?? '')), 0, 200);
error_log(sprintf('HomeIO CSP violation: %s blocked %s on %s (%s:%s) sample "%s"',
    $field('violated-directive', 'effectiveDirective'), $field('blocked-uri', 'blockedURL'), $field('document-uri', 'documentURL'),
    $field('source-file', 'sourceFile'), $field('line-number', 'lineNumber'), $field('script-sample', 'sample')));

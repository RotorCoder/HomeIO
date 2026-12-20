<?php
// oidc-done.php - Where a Keycloak step-up (js/reauth.js "Confirm with Keycloak") ends, in its own window: it closes
// itself; the page that asked sees the confirmation and carries on.
require_once __DIR__ . '/auth.php';
header('Cache-Control: no-store');
?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Confirmed - HomeIO</title><style>body{background:#181818;color:#e6e6e6;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;
display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0}</style></head>
<body><p>Confirmed. You can close this window.</p><script>setTimeout(() => window.close(), 300);</script></body></html>

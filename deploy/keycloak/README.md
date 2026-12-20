# Keycloak (OpenID Connect identity provider)

HomeIO can sign people in through Keycloak 26.8 (Authorization Code flow with PKCE S256, confidential client).
It runs in Docker on the HomeIO server.

- **Files:** `/opt/keycloak` (root 700). `docker-compose.yml` is a copy of the file in this folder. `.env` holds
  `KC_DB_PASSWORD`, `KC_BOOTSTRAP_ADMIN_USERNAME` and `KC_BOOTSTRAP_ADMIN_PASSWORD`; it never goes in git.
- **Listening:** 127.0.0.1:8180 for HTTP and 9180 for management/health only. Apache serves it at
  `https://rotorcoder.com/auth/`:
  ```apache
  # in the rotorcoder.com :443 vhost, after the other admin-gate rules
  RewriteCond %{REQUEST_URI} ^/auth/(admin|realms/master)(/|$) [NC]
  RewriteCond "${homeiogate:x%{HTTP_COOKIE}}" !=ok
  RewriteRule ^ https://rotorcoder.com/homeio/admin-gate.php?to=keycloak [R=302,L]
  RequestHeader set X-Forwarded-Proto "https" "expr=%{REQUEST_URI} =~ m#^/auth/#"
  ProxyPass /auth/ http://127.0.0.1:8180/auth/
  ProxyPassReverse /auth/ http://127.0.0.1:8180/auth/
  ```
  `site-offline-except-homeio.inc` also needs `RewriteCond %{REQUEST_URI} !^/auth(/|$)`.
  The `homeio` realm's sign-in pages are public. The admin console and the `master` realm also need HomeIO's admin
  gate (admin + fresh MFA).
- **Database:** the local MariaDB database `keycloak`, with its own account `keycloak@localhost` / `@127.0.0.1` that
  has rights to that database only.
- **Realm `homeio`:**
  - No self-registration.
  - Brute-force lockout.
  - 12-character password policy.
  - TOTP and passkeys (RP ID `rotorcoder.com`).
  - 5-minute access tokens with refresh-token rotation.
  - Sign-in and admin events kept for 90 days.
  - Realm role `homeio-admin`, which becomes HomeIO's administrator flag.
- **Client `homeio`:**
  - Confidential, standard flow only, PKCE S256.
  - Redirect `https://rotorcoder.com/homeio/oidc-callback.php`.
  - `fullScopeAllowed=false`: only `homeio-admin` can appear in its tokens, as a `roles` claim.
  - Its secret is in `/opt/keycloak/homeio-client-secret` (root 600) and copied to HomeIO's
    `/etc/homeio/oidc-client-secret`.
- **Updates:** `homeio-docker-update` (weekly) installs 26.8.x patch releases only. It dumps the `keycloak` database
  first, checks `/auth/health/ready`, and rolls back (image and database) if the new version isn't healthy.

# Keycloak (OpenID Connect identity provider)

HomeIO can sign people in through Keycloak 26.8 (Authorization Code flow with PKCE S256, confidential client).
It runs in Docker on the HomeIO server.

- **Files:** `/opt/keycloak` (root 700). `docker-compose.yml` is a copy of the file in this folder. `.env` holds
  `KC_DB_PASSWORD` and never goes in git.
- **Administrators** (since 2026-12-20; the temporary bootstrap admin was deleted):
  - People: master-realm user `sjones`, with the `admin` role, TOTP required, a 14+ character password and a
    15-minute idle timeout. Brute-force protection and admin events are on.
  - Automation: the master-realm client `homeio-kcadm` (client credentials, secret in
    `/opt/keycloak/kcadm-client-secret`). Run
    `kcadm.sh config credentials --server http://127.0.0.1:8180/auth --realm master --client homeio-kcadm --secret ...`.
  - Read-only directory access for HomeIO: the `homeio` realm client `homeio-directory` (view/query users and groups;
    secret in `/etc/homeio/oidc-directory-secret`).
  - Keycloak 26.8 accepts admin-API tokens only with the admin API as audience, so service clients need the
    `kc-admin-api` client scope.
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

## HomeIO as the OIDC client

The code is `shared/oidc.php`, `oidc-login.php`, `oidc-callback.php`, `oidc-backchannel-logout.php` and `oidc-done.php`.
The settings are in `$config['oidc']` (see `config.php.template`).

The schema it needs was applied by hand on 2026-12-20:

```sql
ALTER TABLE users ADD COLUMN oidc_sub VARCHAR(64) NULL DEFAULT NULL, ADD UNIQUE INDEX uniq_oidc_sub (oidc_sub);
ALTER TABLE login_history MODIFY result enum('success','bad_password','unknown_user','blocked','password_ok',
  '2fa_failed','2fa_on','2fa_off','passkey','passkey_failed','passkey_added','passkey_removed','reauth','reauth_failed',
  'oidc','oidc_failed','oidc_linked','oidc_no_account','oidc_logout') NOT NULL;
-- oidc_sessions is created by shared/oidc.php on first use
```

Keycloak setup for the client:

- **AMR values:** the browser flow's Username Password Form, OTP Form and WebAuthn Authenticator executions each have an
  authenticator config with `default.reference.value` set to `pwd`, `otp` and `hwk`. The client has an `amr` protocol
  mapper. HomeIO counts a sign-in whose `amr` includes `otp` or `hwk` as its step-up MFA.
- **Second factor:** `CONFIGURE_TOTP` is a default required action, so every new user sets up a second factor.
  WebAuthn is an alternative to OTP.
- **Back-channel logout URL:** `http://127.0.0.1/homeio/oidc-backchannel-logout.php`, over the loopback vhost
  (`apache-homeio-loopback-vhost.conf`).

## User federation: Samba AD

The realm's user source is the AD domain in `deploy/samba-ad`, configured as the LDAP provider `homeio-ad`:

- **Connection:** vendor AD, `ldaps://dc1.ad.rotorcoder.com:1636`, using the truststore. The bind DN is
  `CN=keycloak-svc,CN=Users,...`.
- **Users:** `OU=Users,OU=HomeIO`, filtered to `memberOf=HomeIO Users`. Usernames come from `sAMAccountName`.
- **Mode:** `WRITABLE`, so password changes made in Keycloak go to AD. Users are imported, with a changed-user sync
  every 5 minutes and a full sync daily.
- **Groups:** the `homeio-groups` mapper (read-only) imports the groups in `OU=Groups,OU=HomeIO`. The Keycloak group
  `HomeIO Admins` has the realm role `homeio-admin`.
- **User profile:** email, first name and last name are optional, since AD accounts needn't have them.
- **Second factor:** TOTP and passkeys stay in Keycloak, not AD.

## Provisioning (joiner / mover / leaver)

- **Groups claim:** the `homeio` client has a `groups` mapper (group membership, short names) for the ID token.
  `shared/oidc.php` `oidcProvision` creates a HomeIO account at first sign-in for members of `HomeIO Users`, with no
  rooms or cameras.
- **Directory sync:** `scripts/directory_sync.php` runs every 5 minutes (`/etc/cron.d/homeio-directory-sync`, from
  `deploy/cron-homeio-directory-sync`, as www-data). It reads the `HomeIO Users` and `HomeIO Admins` members through
  the read-only service client `homeio-directory`. Then it turns linked accounts off or on (`users.disabled_at`) and
  sets `is_admin`. It holds back, and alerts, when the answer looks like a directory fault.
- **Schema** (applied by hand 2026-12-20, in `homeio` and `homeio_demo`): table `auth_sessions` (see
  `shared/sessions.php`); `users.disabled_at`, `disabled_reason` and `provisioned_by`; and the `login_history.result`
  values `oidc_provisioned`, `account_disabled`, `account_enabled`, `disabled` and `session_ended`.
  `oidc_sessions` was dropped (`auth_sessions.oidc_sid` replaces it).

## One login (2026-12-20)

People have one identity: their AD account. It signs in to HomeIO, the admin tools behind HomeIO's gate, and the
Keycloak admin console.

- **Admin console:** `https://rotorcoder.com/auth/admin/homeio/console/`, which is the `homeio` realm's own console
  (HomeIO's admin gate target `keycloak`). The Keycloak group `HomeIO Admins`, from AD, has `realm-management` /
  `realm-admin`.
- **Master realm:** no people. Only the automation client `homeio-kcadm` remains, which is also the emergency way in.
  To add a master admin again, run `kc.sh bootstrap-admin user` in the container.
- **Writing to AD:**
  - The LDAP provider has `syncRegistrations=true`, so people created in the console are created in AD under
    `OU=Users,OU=HomeIO`.
  - The `homeio-groups` mapper is `LDAP_ONLY`, so group changes made in the console are written to AD.
  - No custom user filter: all of `OU=Users,OU=HomeIO` is visible to Keycloak. HomeIO itself refuses anyone without
    `HomeIO Users` in the token's `groups` (`oidc-callback.php`).
- **Stable link:** the `ad_guid` claim (user attribute `LDAP_ID` = AD objectGUID) goes into the ID token. HomeIO
  stores it in `users.oidc_ad_guid`. If Keycloak ever re-imports someone under a new id, sign-in and the directory sync
  move the link by GUID instead of locking them out.
- **Never** run `user-storage/<id>/remove-imported-users`. It re-imports everyone under new ids and deletes their
  Keycloak-held authenticators (TOTP, passkeys). To delete a test user, delete that one user.

## Sign-in theme

`themes/homeio` is mounted at `/opt/keycloak/themes/homeio`, and realm `homeio` has `loginTheme=homeio`. It is
Keycloak's own `keycloak.v2` theme with one change: in authenticator setup (`login-config-totp.ftl`), phones get the
key with **Copy key** and **Open authenticator app** (an `otpauth://` link) instead of the QR code. Computers keep the
QR code. Keycloak caches themes, so restart the container after changing them.

## Sign-in flow: passkey or password + code (2026-12-20)

The realm's browser flow is `homeio-signin`. The old `browser` flow is kept for rollback:
`kcadm.sh update realms/homeio -s browserFlow=browser`.

```
Cookie                                   ALTERNATIVE
homeio-signin-forms                      ALTERNATIVE
  Username Form                          REQUIRED
  homeio-signin-method                   REQUIRED
    WebAuthn Passwordless Authenticator  ALTERNATIVE  (amr hwk; offered only to people with a passkey; "Try another way")
    homeio-password-and-code             ALTERNATIVE
      Password Form                      REQUIRED     (amr pwd)
      OTP Form                           REQUIRED     (amr otp; set up on first sign-in)
```

People add a passkey in their account console (Account security › Signing in › Passkey). HomeIO's
`$config['oidc']['only'] = true` makes Keycloak the only way in (`auth.php` `authKeycloakOnly`). To turn local
sign-in back on in an emergency, set it to false on the server.

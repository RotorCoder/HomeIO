# Samba Active Directory (HomeIO's user directory)

A Samba 4.22 AD domain controller, built from Debian trixie's packages, in Docker at `/opt/samba-ad` (root 700).
Keycloak (`deploy/keycloak`) federates it over LDAPS: people sign in to Keycloak with their AD password, and Keycloak
signs them in to HomeIO with OpenID Connect.

- **Domain:** realm `AD.ROTORCODER.COM`, NetBIOS `ROTORCODER`, DC `dc1.ad.rotorcoder.com`. Provisioned by
  `entrypoint.sh` on the first start: RFC2307, internal DNS, NetBIOS off, SMB file service off.
- **Network:**
  - It has its own bridge `br-samba` (172.31.0.0/24) with no route out. Docker's iptables integration is off, and
    nftables has no forward or NAT rule for it.
  - Only LDAPS is published, on `127.0.0.1:1636`. Nothing on the LAN or the internet reaches it.
  - The image build alone uses the host network, to fetch Debian packages.
- **TLS:** HomeIO's own CA in `tls/` (`ca.crt`, 10 years). `dc.crt` is for `dc1.ad.rotorcoder.com` (5 years, renew
  before 2031-12). Keycloak trusts `ca.crt` (`KC_TRUSTSTORE_PATHS`) and resolves the DC's name to 127.0.0.1
  (`extra_hosts`). Strong auth is required: no simple binds without TLS.
- **Policy:**
  - Passwords must be 12+ characters, meet complexity, and not repeat the last 5.
  - 10 bad tries lock the account for 15 minutes.
- **Objects:**
  - `OU=HomeIO` contains `OU=Users` (people) and `OU=Groups`.
  - **HomeIO Users:** only its members can sign in through Keycloak (the federation's search filter).
  - **HomeIO Admins:** mapped to the Keycloak role `homeio-admin`, which makes the person a HomeIO administrator.
  - `keycloak-svc` (in `CN=Users`) is Keycloak's bind account. It is in Account Operators, so Keycloak can write
    password changes back to AD. Its password is in `secrets/keycloak_bind_password`.
- **Secrets:** `secrets/` (root 600) holds the Administrator and bind passwords. They are never in git.
- **Add a person:**
  ```sh
  docker exec samba-ad samba-tool user create <name> '<temporary password>' --userou=OU=Users,OU=HomeIO --must-change-at-next-login
  docker exec samba-ad samba-tool group addmembers 'HomeIO Users' <name>
  ```
  Then add `'HomeIO Admins'` if they're an administrator. HomeIO also needs an account with the same username (Users).
  It is linked on their first Keycloak sign-in. At that sign-in Keycloak makes them change the password (written back
  to AD) and set up an authenticator app.
- **Disable a person:** `samba-tool user disable <name>`. Keycloak refuses them at the next sign-in.
- **Backups:** `homeio-db-backup` (nightly) runs `samba-tool domain backup offline` into `data/lib/backups`, keeping 14.
  The newest goes off-site with the encrypted B2 package, along with `tls/` and `secrets/`.
- **Updates:** `homeio-docker-update` (weekly) rebuilds the image with `--pull --no-cache`. If any Debian package
  version changed, it copies `data/`, recreates the container, checks LDAPS and the directory, and rolls back if
  either fails. It stays on Samba 4.22.x (policy `patch`).

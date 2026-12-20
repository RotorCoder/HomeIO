# Server page back end (Configuration > Server, js/server.js)

Reference copies of what runs as root, outside the web-writable tree. Install with:

    sudo install -m 755 homeio-security-scan homeio-apt-upgrade /usr/local/sbin/
    sudo install -m 644 homeio-security-scan.service homeio-security-scan.timer homeio-apt-upgrade@.service /etc/systemd/system/
    sudo install -m 440 sudoers-homeio-security /etc/sudoers.d/homeio-security
    sudo apt-get install debsecan needrestart   # plus composer in /usr/local/bin for the PHP library audit
    sudo systemctl daemon-reload && sudo systemctl enable --now homeio-security-scan.timer

- `homeio-security-scan`: writes /var/lib/homeio-security/report.json (CVEs via debsecan, pending apt updates,
  composer audit, Docker images, reboot/restart needs via needrestart). Every 6 hours, and on Check now.
- `homeio-apt-upgrade security|all`: installs updates, restarts services using old libraries, rescans.

## Automatic security updates (2026-12-20)

`homeio-apt-upgrade-auto.timer` runs `homeio-apt-upgrade auto` every 5 minutes (and 5 minutes after boot; a published
fix tells attackers what to exploit, so the gap is kept short): it checks the
Debian security archive and, when something is new, installs it like the Server page's "Install security updates"
(needrestart restarts the services using the old code; the scan reruns), then `scripts/security_update_alert.php` sends
a Security alert with what went in and whether a server restart is needed. A check with nothing new leaves no trace.
The server is never restarted automatically. Install: copy the timer to `/etc/systemd/system/`, then
`systemctl enable --now homeio-apt-upgrade-auto.timer`.

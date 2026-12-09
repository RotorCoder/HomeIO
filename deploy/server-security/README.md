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

# Backups

- homeio-db-backup (3:15): complete MariaDB dump to /var/backups/homeio (14 kept), verified, retried, alert on failure.
- homeio-offsite-backup (3:45): the newest dump + configs (HomeIO, Zigbee2MQTT with coordinator backup, Frigate,
  Neolink, go2rtc, Mosquitto, UniFi autobackups, firewall, Apache, certificates, services, sudo, cron, scripts) as one
  tar.gz, encrypted with rclone crypt and uploaded to Backblaze B2 (remote b2crypt in /root/.config/rclone/rclone.conf).
  The B2 key is limited to the backup bucket and cannot delete, only hide; the lifecycle rule hides files after 31 days
  and deletes hidden ones after 30 more, so a hidden (or attacked) backup stays recoverable for 30 days.
  Restore: rclone copy b2crypt:daily/<file> . (needs the crypt password and salt, kept by the owner).
- homeio-backup-report (.service, started by its .path unit whenever a backup finishes or fails): lists every copy here
  and on B2, and what the newest package holds, into /var/lib/homeio-backups/report.json for the Server page's Backups
  tab. Read-only.

# Frigate (camera recordings and object detection) for HomeIO

Reference copies; the live files are /opt/frigate/docker-compose.yml, /opt/frigate/config/config.yml (Frigate may
rewrite its layout), /etc/systemd/system/frigate-monitor.service and /etc/sudoers.d/homeio-frigate.
/opt/frigate/.env (root, 600) holds FRIGATE_DRIVEWAY_USER / FRIGATE_DRIVEWAY_PASSWORD, the password not URL-encoded.

- Records full-quality video with sound on motion (14 days; events 30 days) to /srv/cameras/frigate, detects people,
  cars, dogs and cats on the Intel iGPU (OpenVINO). Web UI with login: https://<server>:8971 (LAN only).
- Its own Docker network br-frigate (172.30.0.0/24). Docker's iptables integration is off on this server, so
  /etc/nftables.conf allows br-frigate to reach tcp 1883 (MQTT) and 8555 (go2rtc), forwards it to the Driveway camera's
  554, NATs 172.30.0.0/24 outbound, and lets the LAN reach 8971. Never `nft -f` that file live: it flushes Docker's rules.
- HomeIO: frigate.php (footage through HomeIO's login) + js/frigate.js (the Footage viewer); camera alerts by
  scripts/frigate_monitor.php (frigate-monitor.service) to the Notifications category Cameras.

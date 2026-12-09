# Low-latency live camera view (js/live-video.js, scripts/live_ws_relay.py)

The browser opens wss://<site>/homeio/live-ws?id=<camera>&quality=<sub|main>. The relay (homeio-live-ws.service,
127.0.0.1:1988, user www-data) checks the viewer's login by calling camera-live.php?register=1 with their cookie on
the loopback address, then relays go2rtc's MSE WebSocket (/api/ws). The page plays it with MediaSource at the live
edge (about 0.2-0.3 s of buffer), falling back to the plain MP4 stream (camera-live.php) when it can't.

Server setup:
- python3-websockets (apt); this unit in /etc/systemd/system; a2enmod proxy_wstunnel
- in the rotorcoder.com HTTPS vhost:   ProxyPass /homeio/live-ws ws://127.0.0.1:1988/live-ws   and   ProxyTimeout 3600
- in 000-homeio-loopback-api.conf:     <Location /homeio/camera-live.php> Require ip 127.0.0.1 </Location>
- .htaccess: no HTTPS redirect for 127.0.0.1, and the CSP allows media-src blob: and connect-src 'self'
- Neolink (/opt/neolink/neolink.toml) buffer_size = 6 frames, so the bridged cameras aren't held back

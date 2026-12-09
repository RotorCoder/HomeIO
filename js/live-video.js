// js/live-video.js - Low-latency live camera video: go2rtc's MSE stream (fragmented MP4 as it's made) over a
// WebSocket (wss://<site>/homeio/live-ws, scripts/live_ws_relay.py, which checks the HomeIO login), played with
// MediaSource and kept at the live edge, so the picture is well under a second behind the camera's own stream.
// Browsers without MediaSource, or a stream that won't start, fall back to the plain MP4 stream (camera-live.php),
// which a browser buffers a second or two of.

const LIVE_CODECS = ['avc1.640029', 'avc1.64002A', 'avc1.640033', 'hvc1.1.6.L153.B0', 'mp4a.40.2', 'mp4a.40.5'];
const LIVE_MAX_LAG = 0.8;      // seconds behind the newest frame before jumping ahead to it
const LIVE_CATCH_UP_LAG = 0.3; // behind more than this: play a little faster to close the gap
const LIVE_KEEP_SECONDS = 6;   // video kept behind the playing point (older is dropped, so memory stays flat)

function liveFallbackUrl(cameraId, quality) {
    return `camera-live.php?id=${encodeURIComponent(cameraId)}&quality=${quality}`;
}

function attachLiveVideo(video, cameraId, quality) {
    const MS = window.ManagedMediaSource || window.MediaSource;
    if (!MS || !window.WebSocket) {
        video.src = liveFallbackUrl(cameraId, quality);
        return;
    }
    const live = { ws: null, sb: null, queue: [], gotData: false, done: false };
    video._live = live;
    const source = new MS();
    if (window.ManagedMediaSource) video.disableRemotePlayback = true;  // Safari's ManagedMediaSource wants this
    live.url = URL.createObjectURL(source);
    video.src = live.url;

    const fallBack = () => {
        if (live.done) return;
        detachLiveVideo(video);
        if (video.isConnected) video.src = liveFallbackUrl(cameraId, quality);
    };

    const pump = () => {
        const sb = live.sb;
        if (!sb || sb.updating || live.done) return;
        if (live.queue.length) {
            const chunks = live.queue.splice(0);
            const size = chunks.reduce((n, c) => n + c.byteLength, 0);
            const data = new Uint8Array(size);
            let at = 0;
            for (const c of chunks) { data.set(new Uint8Array(c), at); at += c.byteLength; }
            try { sb.appendBuffer(data); } catch (e) { fallBack(); }
            return;
        }
        // drop what's well behind the playing point
        const b = sb.buffered;
        if (b.length && video.currentTime - b.start(0) > LIVE_KEEP_SECONDS * 2) {
            try { sb.remove(b.start(0), video.currentTime - LIVE_KEEP_SECONDS); } catch (e) { /* next time */ }
        }
    };

    const keepLive = () => {
        if (live.done) return;
        const b = video.buffered;
        if (!b.length) return;
        const end = b.end(b.length - 1);
        const lag = end - video.currentTime;
        if (lag > LIVE_MAX_LAG) video.currentTime = end - 0.1;
        video.playbackRate = lag > LIVE_CATCH_UP_LAG ? 1.15 : 1;
        if (video.paused && video.readyState >= 2) video.play().catch(() => {});
    };

    source.addEventListener('sourceopen', () => {
        const base = location.pathname.replace(/[^/]*$/, '');
        const ws = new WebSocket(`${location.protocol === 'https:' ? 'wss' : 'ws'}://${location.host}${base}live-ws?`
            + new URLSearchParams({ id: cameraId, quality }));
        ws.binaryType = 'arraybuffer';
        live.ws = ws;
        ws.onopen = () => {
            const codecs = LIVE_CODECS.filter(c => MS.isTypeSupported(`video/mp4; codecs="${c}"`)).join();
            ws.send(JSON.stringify({ type: 'mse', value: codecs }));
        };
        ws.onmessage = event => {
            if (!video.isConnected) return detachLiveVideo(video);  // the card went away
            if (typeof event.data === 'string') {
                let msg = {};
                try { msg = JSON.parse(event.data); } catch (e) { /* ignore */ }
                if (msg.type === 'mse' && !live.sb) {
                    try {
                        live.sb = source.addSourceBuffer(msg.value);
                        live.sb.mode = 'segments';
                        live.sb.addEventListener('updateend', () => { pump(); keepLive(); });
                    } catch (e) {
                        fallBack();  // a codec this browser can't take after all
                    }
                } else if (msg.type === 'error') {
                    fallBack();
                }
                return;
            }
            live.gotData = true;
            live.queue.push(event.data);
            pump();
        };
        ws.onclose = () => {
            if (!live.gotData) fallBack();  // never started (relay down, no login): the plain stream instead
        };
    }, { once: true });
    video.addEventListener('timeupdate', keepLive);
}

// Close the WebSocket and free the MediaSource (call before removing the video)
function detachLiveVideo(video) {
    const live = video._live;
    if (!live || live.done) return;
    live.done = true;
    try { live.ws && live.ws.close(); } catch (e) { /* closed */ }
    if (live.url) URL.revokeObjectURL(live.url);
    video._live = null;
}

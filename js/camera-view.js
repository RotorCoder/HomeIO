// js/camera-view.js - The camera wall (camera-view.php): a paired screen showing its cameras live. Moved out of the page
// so the Content-Security-Policy can forbid inline JavaScript; the page passes its data as JSON (#camera-view-data).
const VIEW_DATA = JSON.parse(document.getElementById('camera-view-data').textContent);
const CAMERAS = VIEW_DATA.cameras;
const SHOW_LABEL = VIEW_DATA.show_label;
const FORCE_QUALITY = VIEW_DATA.force_quality;
const LIVE_TIMEOUT_MS = 15000;    // no picture in this time: try the next way
const RETRY_MS = 20000;           // after falling back to pictures, try live video again this often
const STALL_MS = 20000;           // live video that stops moving this long is restarted
const STATUS_MS = 5000;           // privacy (and a revoked pairing) checked this often
const EYE_OFF = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3l18 18M10.6 10.6a2 2 0 002.8 2.8M9.9 5.1A9.8 9.8 0 0112 5c5 0 9 4.5 10 7-.4 1-1.2 2.4-2.4 3.7M6.6 6.6C4.4 8 2.8 10.2 2 12c1 2.5 5 7 10 7 1.8 0 3.5-.6 4.9-1.4"/></svg>';

const canH265 = (() => { const v = document.createElement('video');
    return ['video/mp4; codecs="hvc1.1.6.L153.B0"', 'video/mp4; codecs="hev1.1.6.L153.B0"'].some(t => v.canPlayType(t) !== ''); })();
const grid = document.getElementById('grid');
// As many columns as make the tiles squarest on this screen
const cols = CAMERAS.length === 1 ? 1 : Math.ceil(Math.sqrt(CAMERAS.length * (innerWidth / innerHeight) / (16 / 9)));
grid.style.gridTemplateColumns = `repeat(${Math.max(1, Math.min(cols, CAMERAS.length))}, 1fr)`;

const tiles = CAMERAS.map(camera => {
    const el = document.createElement('div');
    el.className = 'tile';
    el.innerHTML = `${SHOW_LABEL ? `<span class="label"></span>` : ''}<span class="status"></span>`;
    if (SHOW_LABEL) el.querySelector('.label').textContent = camera.name;
    grid.appendChild(el);
    return { camera, el, session: 0, timers: [] };
});

function clearTile(tile) {
    tile.session++;
    tile.timers.forEach(clearTimeout);
    tile.timers.forEach(clearInterval);
    tile.timers = [];
    tile.el.querySelectorAll('video').forEach(v => { detachLiveVideo(v); v.pause(); v.removeAttribute('src'); v.load(); v.remove(); });
    tile.el.querySelectorAll('img, .cover').forEach(e => e.remove());
    tile.el.querySelector('.status').textContent = '';
}

function startTile(tile, quality) {
    clearTile(tile);
    const { camera } = tile;
    if (camera.privacy) {
        const until = camera.privacy.until ? ` until ${new Date(camera.privacy.until * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}` : '';
        tile.el.insertAdjacentHTML('afterbegin', `<div class="cover">${EYE_OFF}<span>Privacy on${until}</span></div>`);
        return;
    }
    if (!camera.live) return startPictures(tile, false);
    quality = quality || FORCE_QUALITY || (camera.main_h264 || canH265 ? 'main' : 'sub');
    const session = tile.session;
    const video = document.createElement('video');
    video.muted = true; video.autoplay = true; video.playsInline = true;
    video.setAttribute('playsinline', '');
    if (camera.saved) video.poster = `camera-snapshots.php?id=${encodeURIComponent(camera.id)}&latest=1&t=${Date.now()}`;
    tile.el.prepend(video);
    let playing = false, lastTime = -1, lastMove = Date.now();
    const fail = () => {
        if (tile.session !== session) return;
        if (quality === 'main') return startTile(tile, 'sub');   // the full stream won't play here: the small one
        startPictures(tile, true);
    };
    video.addEventListener('playing', () => { playing = true; });
    video.addEventListener('error', fail);
    video.addEventListener('ended', fail);
    tile.timers.push(setTimeout(() => { if (!playing) fail(); }, LIVE_TIMEOUT_MS));
    tile.timers.push(setInterval(() => {  // a picture that froze (the stream went quiet without closing): start over
        if (!playing) return;
        if (video.currentTime !== lastTime) { lastTime = video.currentTime; lastMove = Date.now(); return; }
        if (Date.now() - lastMove > STALL_MS) startTile(tile, quality);
    }, 2000));
    attachLiveVideo(video, camera.id, quality);
    video.play().catch(() => {});
}

// Pictures instead of video: the newest saved one (or one from the camera), each as soon as the last has loaded.
// After a live failure, live video is tried again every RETRY_MS.
function startPictures(tile, retryLive) {
    clearTile(tile);
    const { camera } = tile;
    const session = tile.session;
    const img = document.createElement('img');
    img.alt = camera.name;
    tile.el.prepend(img);
    const next = () => { if (tile.session === session) tile.timers.push(setTimeout(load, camera.saved ? 500 : 1000)); };
    const load = () => {
        if (tile.session !== session) return;
        const loader = new Image();
        loader.onload = () => { if (tile.session !== session) return; img.src = loader.src; tile.el.querySelector('.status').textContent = ''; next(); };
        loader.onerror = () => { if (tile.session !== session) return; tile.el.querySelector('.status').textContent = 'Not answering'; next(); };
        loader.src = camera.saved ? `camera-snapshots.php?id=${encodeURIComponent(camera.id)}&latest=1&t=${Date.now()}`
                                  : `camera-snapshot.php?id=${encodeURIComponent(camera.id)}&t=${Date.now()}`;
    };
    load();
    if (retryLive && camera.live) tile.timers.push(setTimeout(() => startTile(tile), RETRY_MS));
}

// Privacy turned on or off, or this screen unpaired
async function checkStatus() {
    if (document.hidden) return;
    try {
        const response = await fetch(`camera-view.php?status=1&t=${Date.now()}`, { cache: 'no-store' });
        if (response.status === 401) return location.reload();  // unpaired: the pairing form
        const data = await response.json();
        tiles.forEach(tile => {
            const privacy = data.privacy?.[tile.camera.id] || null;
            if (JSON.stringify(privacy) !== JSON.stringify(tile.camera.privacy)) {
                tile.camera.privacy = privacy;
                startTile(tile);
            }
        });
    } catch (e) { /* offline for a moment: next time */ }
}

tiles.forEach(tile => startTile(tile));
setInterval(checkStatus, STATUS_MS);
// Screen off or the tab hidden: stop streaming (a sleeping tablet can hold a stream open without reading it)
document.addEventListener('visibilitychange', () => {
    if (document.hidden) tiles.forEach(clearTile);
    else { checkStatus(); tiles.forEach(tile => startTile(tile)); }
});
// A tap anywhere: the browser's full screen (where it allows it)
document.addEventListener('click', () => { if (!document.fullscreenElement) document.documentElement.requestFullscreen?.().catch(() => {}); });

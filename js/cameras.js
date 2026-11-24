// js/cameras.js
// Cameras page. The grid plays each camera's small H.264 stream live (camera-live.php?quality=sub, relayed by
// go2rtc), which every browser can play. Tapping a camera shows it full size: its full stream
// (quality=main, H.265 on the Driveway camera) where the browser can play H.265, otherwise a snapshot
// refreshed every 1.5 s (camera-snapshot.php?size=small, 2560x720). Any camera whose live video fails falls back to
// snapshots. Everything stops when the page closes, so no stream is left running.

const CAMERA_SNAPSHOT_MS = 1500;
const CAMERA_LIVE_TIMEOUT_MS = 15000;

let cameraList = [];
let cameraTimers = {};

// Whether this browser can play H.265 video in an MP4 (Chrome/Edge with hardware support, Safari)
function cameraCanPlayH265() {
    const video = document.createElement('video');
    return ['video/mp4; codecs="hvc1.1.6.L153.B0"', 'video/mp4; codecs="hev1.1.6.L153.B0"']
        .some(type => video.canPlayType(type) !== '');
}

async function showCameras() {
    document.getElementById('cameras-popup').style.display = 'block';
    const grid = document.getElementById('cameras-grid');
    grid.classList.remove('has-full');
    grid.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading cameras...</div>';
    try {
        const response = await apiFetch('cameras');
        if (!response.success) throw new Error(response.error || 'Failed to load cameras');
        cameraList = response.cameras || [];
    } catch (error) {
        grid.innerHTML = `<div class="camera-message">${escapeHtml(error.message)}</div>`;
        return;
    }
    if (!cameraList.length) {
        grid.innerHTML = '<div class="camera-message">No cameras are set up. Add them to $config[\'cameras\'] in config.php.</div>';
        return;
    }

    grid.innerHTML = cameraList.map(camera => `
        <figure class="camera-card" data-id="${escapeHtml(camera.id)}">
            <div class="camera-view" role="button" tabindex="0" title="Show full size"
                 onclick="toggleCameraFull(this.closest('.camera-card'))"
                 onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); toggleCameraFull(this.closest('.camera-card')); }">
                ${camera.configured ? '' : '<div class="camera-message">Camera login not set up in config.php</div>'}
            </div>
            <figcaption>
                <span class="camera-name">${escapeHtml(camera.name)}</span>
                <span class="camera-status"></span>
            </figcaption>
        </figure>`).join('');

    grid.querySelectorAll('.camera-card').forEach(card => {
        const camera = cameraList.find(c => c.id === card.dataset.id);
        if (camera && camera.configured) startCamera(card);
    });
}

function hideCameras() {
    document.getElementById('cameras-popup').style.display = 'none';
    document.querySelectorAll('#cameras-grid .camera-card').forEach(stopCamera);
    document.getElementById('cameras-grid').innerHTML = '';
}

function setCameraStatus(card, text, live = false) {
    const status = card.querySelector('.camera-status');
    status.textContent = text;
    status.classList.toggle('live', live);
}

// Frames take the camera's own shape (the Driveway camera is a 32:9 panorama)
function setCameraShape(card, width, height) {
    // go2rtc streams start with a 128x96 placeholder size; the real one follows in a "resize" event
    if (width > 0 && height > 0 && !(width === 128 && height === 96)) {
        card.classList.toggle('wide', width / height > 2.5);  // panoramas get a whole row
        card.querySelector('.camera-view').style.setProperty('--camera-ratio', `${width} / ${height}`);
    }
}

// What a card shows depends on whether it's full size: live sub stream in the grid; full size, the main
// stream if H.265 plays here, otherwise snapshots
function startCamera(card) {
    stopCamera(card);
    const full = card.classList.contains('full');
    const camera = cameraList.find(c => c.id === card.dataset.id);
    if (!camera?.live || (full && !cameraCanPlayH265())) {
        startCameraSnapshots(card, 'small');
    } else {
        startCameraLive(card, full ? 'main' : 'sub');
    }
}

function stopCamera(card) {
    clearTimeout(cameraTimers[card.dataset.id]);
    delete cameraTimers[card.dataset.id];
    card.dataset.session = String(Number(card.dataset.session || 0) + 1);  // ends older callbacks
    card.querySelectorAll('.camera-view video').forEach(video => {
        video.pause();
        video.removeAttribute('src');  // closes the stream, so the server stops reading the camera
        video.load();
        video.remove();
    });
    card.querySelectorAll('.camera-view img').forEach(img => img.remove());
}

function startCameraLive(card, quality) {
    const id = card.dataset.id;
    const session = card.dataset.session;
    const view = card.querySelector('.camera-view');
    const video = document.createElement('video');
    video.muted = true;
    video.autoplay = true;
    video.playsInline = true;
    video.setAttribute('playsinline', '');
    video.poster = `camera-snapshot.php?id=${encodeURIComponent(id)}&size=small&t=${Date.now()}`;
    setCameraStatus(card, 'Connecting…');

    const fallBack = () => {
        if (card.dataset.session !== session) return;  // already stopped or switched
        stopCamera(card);
        startCameraSnapshots(card, 'small');
    };
    ['loadedmetadata', 'resize', 'playing'].forEach(type =>
        video.addEventListener(type, () => {
            if (card.dataset.session === session) setCameraShape(card, video.videoWidth, video.videoHeight);
        }));
    video.addEventListener('playing', () => {
        if (card.dataset.session === session) setCameraStatus(card, quality === 'main' ? 'Live · full quality' : 'Live', true);
    });
    video.addEventListener('error', fallBack);
    video.addEventListener('ended', fallBack);
    // No picture in time (e.g. a stream this browser can't play): use snapshots
    setTimeout(() => { if (video.readyState < 2) fallBack(); }, CAMERA_LIVE_TIMEOUT_MS);

    video.src = `camera-live.php?id=${encodeURIComponent(id)}&quality=${quality}`;
    view.prepend(video);
    video.play().catch(() => { /* muted autoplay is allowed; real failures fall back above */ });
}

// A new snapshot once the last one has loaded (never piling up requests); slower while the tab is hidden
function startCameraSnapshots(card, size) {
    const id = card.dataset.id;
    const session = card.dataset.session;
    const view = card.querySelector('.camera-view');
    const img = document.createElement('img');
    img.alt = `${card.querySelector('.camera-name').textContent} camera`;
    view.prepend(img);

    const next = () => {
        cameraTimers[id] = setTimeout(load, document.hidden ? 5000 : CAMERA_SNAPSHOT_MS);
    };
    const load = () => {
        if (card.dataset.session !== session) return;
        if (document.hidden) return next();
        const loader = new Image();
        loader.onload = () => {
            if (card.dataset.session !== session) return;
            img.src = loader.src;
            setCameraShape(card, loader.naturalWidth, loader.naturalHeight);
            setCameraStatus(card, `Snapshot ${new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' })}`);
            next();
        };
        loader.onerror = () => {
            if (card.dataset.session !== session) return;
            setCameraStatus(card, 'Camera not answering');
            next();
        };
        loader.src = `camera-snapshot.php?id=${encodeURIComponent(id)}&size=${size}&t=${Date.now()}`;
    };
    load();
}

function toggleCameraFull(card) {
    const full = !card.classList.contains('full');
    const grid = document.getElementById('cameras-grid');
    grid.querySelectorAll('.camera-card.full').forEach(other => {
        if (other !== card) {
            other.classList.remove('full');
            startCamera(other);
        }
    });
    card.classList.toggle('full', full);
    grid.classList.toggle('has-full', full);
    startCamera(card);
}

document.addEventListener('keydown', event => {
    const full = document.querySelector('#cameras-grid .camera-card.full');
    if (event.key === 'Escape' && full) toggleCameraFull(full);
});

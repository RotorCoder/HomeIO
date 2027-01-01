// js/cameras.js
// Cameras page and room cards. The page plays each camera's small H.264 stream live (camera-live.php?quality=sub,
// relayed by go2rtc). Clicking a camera, there or in a room, opens it full screen: its full stream
// (quality=main, H.265 on the Driveway camera) where the browser can play it, then the small stream, then
// snapshots (camera-snapshot.php). Room cards are snapshots, refreshed only while on screen.

const CAMERA_SNAPSHOT_MS = 300;   // a camera asked directly: the next picture right after the last loads
// Cameras the server saves snapshots from continuously show the newest saved one instead of asking the camera
// (camera-snapshots.php?latest=1), checked this often: as fast as the capture, and viewers add no camera load
const CAMERA_SAVED_MS = 500;

// The picture URL for a snapshot-only camera: its newest saved snapshot when it has them (direct: ask the camera,
// e.g. once the saved ones have gone stale)
function cameraPictureUrl(id, size, direct = false) {
    const camera = cameraList.find(c => c.id === id);
    if (camera?.snapshots && !direct) return `camera-snapshots.php?id=${encodeURIComponent(camera.source || id)}&latest=1&t=${Date.now()}`;
    return `camera-snapshot.php?id=${encodeURIComponent(cameraSource(id))}&size=${size}&t=${Date.now()}`;
}

function cameraHasSaved(id) {
    return Boolean(cameraList.find(c => c.id === id)?.snapshots);
}

// Camera Settings > Privacy: a camera (or a view of it) whose live picture is hidden from everyone right now. The
// server refuses its picture too (shared/camera_privacy.php); this just keeps the page from asking.
function cameraPrivacy(id) {
    const privacy = cameraList.find(c => c.id === id)?.privacy;
    return privacy && (!privacy.until || privacy.until * 1000 > Date.now()) ? privacy : null;
}

function cameraPrivacyText(privacy) {
    return privacy.until
        ? `Privacy on until ${new Date(privacy.until * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`
        : 'Privacy on';
}

function cameraPrivacyHtml(privacy) {
    return `<div class="camera-privacy-cover"><i class="fas fa-eye-slash"></i><span>${escapeHtml(cameraPrivacyText(privacy))}</span></div>`;
}

// Saved snapshots are announced as they're written (scripts/camera_snapshot_capture.py, over the live connection in
// js/api-secure.js), so while that's connected a picture is fetched as soon as there's a new one and not otherwise
// (a camera that went quiet is still checked every CAMERA_FRAME_FALLBACK_MS). Without it, every CAMERA_SAVED_MS.
const CAMERA_FRAME_FALLBACK_MS = 5000;
const cameraFrameAt = new Map();  // camera source id -> when its newest snapshot was announced (ms)

function cameraFramesLive(id) {
    return cameraHasSaved(id) && typeof liveEventsOpen === 'function' && liveEventsOpen();
}

// Whether there's nothing new to fetch for this camera since a fetch that started at `since` (ms)
function cameraNoNewFrame(id, since) {
    if (!since || !cameraFramesLive(id)) return false;
    return (cameraFrameAt.get(cameraSource(id)) || 0) <= since && Date.now() - since < CAMERA_FRAME_FALLBACK_MS;
}

if (typeof liveHandlers !== 'undefined') {
    liveHandlers.camera = body => {
        cameraFrameAt.set(body.id, Date.now());
        refreshCameraRoomCards();  // room cards fetch it now
    };
    // Frigate saw something alert-worthy (scripts/frigate_monitor.php): a banner, tap to watch that camera
    liveHandlers.detection = body => showDetectionBanner(body);
}

const DETECTION_BANNER_MS = 15000;
const DETECTION_ICONS = { person: 'fa-person', car: 'fa-car-side', dog: 'fa-dog', cat: 'fa-cat' };

function showDetectionBanner(detection) {
    if (!detection?.text) return;
    // A user who sees only some rooms gets only their rooms' cameras (the server leaves the others out)
    if (typeof userRoomsLimited === 'function' && userRoomsLimited() && !cameraList.some(c => c.id === detection.camera)) return;
    document.getElementById('detection-banner')?.remove();
    const banner = document.createElement('div');
    banner.id = 'detection-banner';
    banner.className = 'detection-banner';
    banner.setAttribute('role', 'status');
    const camera = cameraList.find(c => c.id === detection.camera);
    banner.innerHTML = `
        <i class="fas ${DETECTION_ICONS[detection.objects?.[0]] || 'fa-eye'}"></i>
        <span class="detection-text">${escapeHtml(detection.text)}</span>
        ${camera?.configured ? '<button type="button" class="detection-view">View</button>' : ''}
        <button type="button" class="detection-close" aria-label="Dismiss"><i class="fas fa-times"></i></button>`;
    const close = () => banner.remove();
    banner.querySelector('.detection-close').addEventListener('click', close);
    banner.querySelector('.detection-view')?.addEventListener('click', () => {
        close();
        openCameraViewer(detection.camera);
    });
    document.body.appendChild(banner);
    setTimeout(close, DETECTION_BANNER_MS);
}
const CAMERA_LIVE_TIMEOUT_MS = 15000;

let cameraList = [];

// Whether this browser can play H.265 video in an MP4 (Chrome/Edge with hardware support, Safari)
function cameraCanPlayH265() {
    const video = document.createElement('video');
    return ['video/mp4; codecs="hvc1.1.6.L153.B0"', 'video/mp4; codecs="hev1.1.6.L153.B0"']
        .some(type => video.canPlayType(type) !== '');
}

async function showCameras() {
    document.getElementById('cameras-popup').style.display = 'block';
    cameraRoomStopAll();
    const grid = document.getElementById('cameras-grid');
    grid.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading cameras...</div>';
    try {
        const response = await apiFetch('cameras');
        if (!response.success) throw new Error(response.error || 'Failed to load cameras');
        cameraList = response.cameras || [];
    } catch (error) {
        grid.innerHTML = `<div class="camera-message">${escapeHtml(error.message)}</div>`;
        return;
    }
    if (!cameraList.some(c => !c.view)) {
        grid.innerHTML = '<div class="camera-message">No cameras are set up. Add them to $config[\'cameras\'] in config.php.</div>';
        return;
    }

    grid.innerHTML = cameraList.filter(camera => !camera.view).map(camera => `
        <figure class="camera-card" data-id="${escapeHtml(camera.id)}">
            <div class="camera-view" role="button" tabindex="0" title="Full screen"
                 data-onclick="openCameraViewer(this.closest('.camera-card').dataset.id)"
                 data-onkeydown="if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openCameraViewer(this.closest('.camera-card').dataset.id); }">
                ${camera.configured ? '' : '<div class="camera-message">Camera login not set up in config.php</div>'}
            </div>
            <figcaption>
                <span class="camera-name">${escapeHtml(camera.name)}</span>
                <span class="camera-caption-right">
                    <span class="camera-status"></span>
                    ${camera.recordings ? `<button type="button" class="camera-rec-btn" title="Recordings uploaded by this camera"
                            data-onclick="showCameraRecordings(this.closest('.camera-card').dataset.id)"><i class="fas fa-folder-open"></i><span>Recordings</span></button>` : ''}
                    ${camera.footage ? `<button type="button" class="camera-rec-btn" title="Video recorded on motion, and what was seen (Frigate)"
                            data-onclick="showCameraFootage(this.closest('.camera-card').dataset.id)"><i class="fas fa-film"></i><span>Footage</span></button>` : ''}
                    ${camera.snapshot_history ? `<button type="button" class="camera-rec-btn" title="Snapshots saved every few seconds"
                            data-onclick="showCameraSnapshots(this.closest('.camera-card').dataset.id)"><i class="fas fa-images"></i><span>Snapshots</span></button>` : ''}
                </span>
            </figcaption>
        </figure>`).join('');

    grid.querySelectorAll('.camera-card').forEach(card => {
        setCameraShape(card, ...cameraRatio(card.dataset.id));
        card.querySelector('.camera-view').style.setProperty('--zoom-transform', cameraZoomTransform(card.dataset.id));
        const camera = cameraList.find(c => c.id === card.dataset.id);
        if (camera && camera.configured) startCamera(card);
    });
}

function hideCameras() {
    closeCameraRecordings();
    document.getElementById('cameras-popup').style.display = 'none';
    document.querySelectorAll('#cameras-grid .camera-card').forEach(stopCamera);
    document.getElementById('cameras-grid').innerHTML = '';
}

function setCameraStatus(card, text, live = false) {
    const status = card.querySelector('.camera-status');
    status.textContent = text;
    status.classList.toggle('live', live);
}

// The camera whose picture a card shows: itself, or for a view the camera it's a view of
function cameraSource(id) {
    return cameraList.find(c => c.id === id)?.source || id;
}

// A camera's picture shape as [width, height]: what this browser last saw, else config.php's 'aspect', else
// 16:9. Cards start at it, so they don't change size when the first picture arrives.
function cameraRatio(id) {
    let saved = null;
    try { saved = localStorage.getItem(`cameraRatio:${cameraSource(id)}`); } catch (e) { /* storage blocked */ }
    const text = saved || cameraList.find(c => c.id === id)?.aspect || '16/9';
    const [w, h] = text.split('/').map(Number);
    return w > 0 && h > 0 ? [w, h] : [16, 9];
}

function rememberCameraRatio(id, width, height) {
    try { localStorage.setItem(`cameraRatio:${cameraSource(id)}`, `${width}/${height}`); } catch (e) { /* storage blocked */ }
}

// Frames take the camera's own shape (the Driveway camera is a 32:9 panorama)
function setCameraShape(card, width, height) {
    // go2rtc streams start with a 128x96 placeholder size; the real one follows in a "resize" event
    if (width > 0 && height > 0 && !(width === 128 && height === 96)) {
        card.classList.toggle('wide', width / height > 2.5);  // panoramas get a whole row
        card.querySelector('.camera-view').style.setProperty('--camera-ratio', `${width} / ${height}`);
        rememberCameraRatio(card.dataset.id, width, height);
    }
}

// Live sub stream on the page; full screen tries the main stream first; cameras without RTSP use snapshots
function startCamera(card) {
    stopCamera(card);
    const camera = cameraList.find(c => c.id === card.dataset.id);
    const privacy = cameraPrivacy(card.dataset.id);
    card.classList.toggle('camera-private', Boolean(privacy));
    if (privacy) {
        card.querySelector('.camera-view').insertAdjacentHTML('afterbegin', cameraPrivacyHtml(privacy));
        setCameraStatus(card, '');
        return;
    }
    if (!camera?.live) {
        startCameraSnapshots(card, 'small');
    } else {
        // The full-quality stream wherever this browser can play it: H.264 anywhere (main_h264), H.265 where supported
        startCameraLive(card, camera.main_h264 || cameraCanPlayH265() ? 'main' : 'sub');
    }
}

function stopCamera(card) {
    clearTimeout(card.cameraTimer);
    card.dataset.session = String(Number(card.dataset.session || 0) + 1);  // ends older callbacks
    card.querySelectorAll('.camera-view video').forEach(video => {
        detachLiveVideo(video);
        video.pause();
        video.removeAttribute('src');  // closes the stream, so the server stops reading the camera
        video.load();
        video.remove();
    });
    card.querySelectorAll('.camera-view img, .camera-view .camera-privacy-cover').forEach(el => el.remove());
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
    video.poster = cameraPictureUrl(id, 'small');
    setCameraStatus(card, 'Connecting…');
    // Until the video plays, the picture behind it is the newest saved snapshot, kept current (cameras that
    // capture snapshots; others show one snapshot from the camera)
    if (cameraHasSaved(id)) {
        let posterAt = Date.now();
        const poster = setInterval(() => {
            if (card.dataset.session !== session || !video.isConnected || video.readyState >= 2) return clearInterval(poster);
            if (cameraNoNewFrame(id, posterAt)) return;  // nothing new to show yet
            posterAt = Date.now();
            video.poster = cameraPictureUrl(id, 'small');
        }, cameraFramesLive(id) ? 100 : CAMERA_SAVED_MS);
    }

    const fallBack = () => {
        if (card.dataset.session !== session) return;  // already stopped or switched
        stopCamera(card);
        if (quality === 'main') {
            startCameraLive(card, 'sub');
        } else {
            startCameraSnapshots(card, 'small');
        }
    };
    ['loadedmetadata', 'resize', 'playing'].forEach(type =>
        video.addEventListener(type, () => {
            if (card.dataset.session === session) setCameraShape(card, video.videoWidth, video.videoHeight);
        }));
    video.addEventListener('playing', () => {
        if (card.dataset.session === session) setCameraStatus(card, quality === 'main' ? 'Live' : 'Live · lower quality', true);  // only a drop is worth a note
    });
    video.addEventListener('error', fallBack);
    video.addEventListener('ended', fallBack);
    // No picture in time (e.g. a stream this browser can't play): use snapshots
    setTimeout(() => { if (video.readyState < 2) fallBack(); }, CAMERA_LIVE_TIMEOUT_MS);

    attachLiveVideo(video, cameraSource(id), quality);  // low-latency WebSocket stream (js/live-video.js)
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

    let fetchedAt = 0;
    const next = () => {
        card.cameraTimer = setTimeout(load, document.hidden ? 5000
            : (cameraHasSaved(id) ? (cameraFramesLive(id) ? 50 : CAMERA_SAVED_MS) : CAMERA_SNAPSHOT_MS));
    };
    const load = (direct = false) => {
        if (card.dataset.session !== session) return;
        if (document.hidden) return next();
        if (direct !== true && cameraNoNewFrame(id, fetchedAt)) return next();  // nothing new yet: look again shortly
        fetchedAt = Date.now();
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
            if (!direct && cameraHasSaved(id)) return load(true);  // no recent saved snapshot: ask the camera
            setCameraStatus(card, 'Camera not answering');
            next();
        };
        loader.src = cameraPictureUrl(id, size, direct);
    };
    load();
}

// Full screen: one camera over everything (the browser's own full screen on computers)
function openCameraViewer(id) {
    const camera = cameraList.find(c => c.id === id);
    if (camera?.demo_video) return openDemoCameraViewer(camera);  // the public demo: its clip, full screen
    if (!camera || !camera.configured || cameraPrivacy(id)) return;
    closeCameraViewer();
    document.querySelectorAll('#cameras-grid .camera-card').forEach(stopCamera);  // resumes on close
    cameraRoomStopAll();  // one stream at a time; room cards resume on close

    const viewer = document.createElement('div');
    viewer.id = 'camera-viewer';
    viewer.className = 'camera-viewer';
    viewer.innerHTML = `
        <figure class="camera-card full" data-id="${escapeHtml(camera.id)}">
            <div class="camera-view" title="Pinch, scroll or double-tap to zoom"></div>
            <figcaption>
                <span class="camera-name">${escapeHtml(camera.name)}</span>
                <span class="camera-status"></span>
            </figcaption>
        </figure>
        <button type="button" class="camera-viewer-close" data-onclick="closeCameraViewer()" aria-label="Close"><i class="fas fa-times"></i></button>`;
    document.body.appendChild(viewer);
    setupCameraZoom(viewer.querySelector('.camera-view'), camera.id);
    viewer.addEventListener('fullscreenchange', () => {
        if (document.fullscreenElement !== viewer) closeCameraViewer();  // Esc or the browser's own exit
    });
    // Browser full screen on computers only: on phones Chrome shows a "To exit full screen..." notice that a
    // page can't hide, so there the viewer just covers the page
    if (!window.matchMedia('(pointer: coarse)').matches) {
        setCameraShape(viewer.querySelector('.camera-card'), ...cameraRatio(camera.id));
    viewer.requestFullscreen?.().catch(() => { /* it still covers the page */ });
    }
    startCamera(viewer.querySelector('.camera-card'));
}

// Zoom in the full-screen view: pinch or mouse wheel zooms around that spot, one finger or the mouse drags
// once zoomed, and a double tap or double click zooms in (or back out). The picture (live video or snapshot,
// whichever is showing) is scaled with a CSS transform, and always kept covering the view.
const CAMERA_MAX_ZOOM = 6;

// A camera's or view's zoom, saved on the server so its cards show the same area everywhere (and two cards of
// one camera can show different areas): s = scale, (u, v) = the point of the picture (0-1 across and down) at
// the middle of the view
function cameraZoomGet(id) {
    const zoom = cameraList.find(c => c.id === id)?.zoom;
    if (zoom && zoom.s > 1) return { s: Math.min(CAMERA_MAX_ZOOM, zoom.s), u: zoom.u, v: zoom.v };
    return { s: 1, u: 0.5, v: 0.5 };
}

const cameraZoomSaveTimers = {};
function cameraZoomSet(id, zoom) {
    const camera = cameraList.find(c => c.id === id);
    if (camera) camera.zoom = zoom.s > 1.01 ? zoom : null;
    applyCameraZoomToCards(id);
    // Saved once the pinching or scrolling pauses
    clearTimeout(cameraZoomSaveTimers[id]);
    cameraZoomSaveTimers[id] = setTimeout(() => {
        apiFetch('camera-zoom', { method: 'POST', body: JSON.stringify({ id, zoom: camera?.zoom || null }) })
            .catch(error => console.error('Saving camera zoom failed:', error));
    }, 600);
}

// The zoom as a transform for a card, whose picture fills it exactly; percentages so card size doesn't matter
function cameraZoomTransform(id) {
    const { s, u, v } = cameraZoomGet(id);
    if (s <= 1.01) return 'none';
    const fit = (t, center) => Math.min(0, Math.max(1 - s, 0.5 - center * s)) * 100;
    return `translate(${fit(0, u)}%, ${fit(0, v)}%) scale(${s})`;
}

// Room cards and Cameras page cards for this camera show its zoom
function applyCameraZoomToCards(id) {
    const transform = cameraZoomTransform(id);
    cameraRoomCards.forEach((card, key) => {
        if (key.split('|')[0] === id) card.style.setProperty('--zoom-transform', transform);
    });
    document.querySelectorAll('#cameras-grid .camera-card').forEach(card => {
        if (card.dataset.id === id) card.querySelector('.camera-view').style.setProperty('--zoom-transform', transform);
    });
}

function setupCameraZoom(view, id) {
    const zoom = { s: 1, x: 0, y: 0 };
    const pointers = new Map();
    let pinch = null;
    let lastTap = 0;
    let lastPointerType = 'mouse';

    // Where the picture sits in the view (it's fitted inside, with black bars on two sides)
    const pictureBox = () => {
        const w = view.clientWidth, h = view.clientHeight;
        const media = view.querySelector('video, img');
        let [pw, ph] = cameraRatio(id);
        if (media?.videoWidth) [pw, ph] = [media.videoWidth, media.videoHeight];
        else if (media?.naturalWidth) [pw, ph] = [media.naturalWidth, media.naturalHeight];
        const ratio = pw / ph;
        const width = w / h > ratio ? h * ratio : w;
        const height = w / h > ratio ? h : w / ratio;
        return { w, h, left: (w - width) / 2, top: (h - height) / 2, width, height };
    };
    const apply = (save = true) => {
        const w = view.clientWidth, h = view.clientHeight;
        zoom.s = Math.min(CAMERA_MAX_ZOOM, Math.max(1, zoom.s));
        zoom.x = Math.min(0, Math.max(w * (1 - zoom.s), zoom.x));
        zoom.y = Math.min(0, Math.max(h * (1 - zoom.s), zoom.y));
        view.style.setProperty('--zoom-transform', `translate(${zoom.x}px, ${zoom.y}px) scale(${zoom.s})`);
        view.classList.toggle('zoomed', zoom.s > 1.01);
        if (save) {
            const box = pictureBox();
            const clamp = n => Math.min(1, Math.max(0, n));
            cameraZoomSet(id, {
                s: zoom.s,
                u: clamp(((w / 2 - zoom.x) / zoom.s - box.left) / box.width),
                v: clamp(((h / 2 - zoom.y) / zoom.s - box.top) / box.height)
            });
        }
    };
    // Start at the zoom saved for this camera
    const restore = () => {
        const saved = cameraZoomGet(id);
        const box = pictureBox();
        zoom.s = saved.s;
        zoom.x = box.w / 2 - (box.left + saved.u * box.width) * saved.s;
        zoom.y = box.h / 2 - (box.top + saved.v * box.height) * saved.s;
        apply(false);
    };
    // Zoom to scale s, keeping the point (cx, cy) of the view where it is
    const zoomAt = (s, cx, cy) => {
        const next = Math.min(CAMERA_MAX_ZOOM, Math.max(1, s));
        zoom.x = cx - (cx - zoom.x) * (next / zoom.s);
        zoom.y = cy - (cy - zoom.y) * (next / zoom.s);
        zoom.s = next;
        apply();
    };
    const local = event => {
        const rect = view.getBoundingClientRect();
        return [event.clientX - rect.left, event.clientY - rect.top];
    };

    view.addEventListener('wheel', event => {
        event.preventDefault();
        zoomAt(zoom.s * Math.exp(-event.deltaY * 0.0015), ...local(event));
    }, { passive: false });

    view.addEventListener('dblclick', event => {
        if (lastPointerType === 'touch') return;  // touch has its own double tap below; don't zoom twice
        zoomAt(zoom.s > 1.01 ? 1 : 2.5, ...local(event));
    });

    view.addEventListener('pointerdown', event => {
        lastPointerType = event.pointerType;
        view.setPointerCapture(event.pointerId);
        pointers.set(event.pointerId, local(event));
        if (pointers.size === 2) {
            const [a, b] = [...pointers.values()];
            pinch = { d: Math.hypot(a[0] - b[0], a[1] - b[1]), s: zoom.s };
        }
        // Double tap on touch screens (where dblclick isn't reliable)
        if (event.pointerType === 'touch' && pointers.size === 1) {
            if (Date.now() - lastTap < 300) {
                zoomAt(zoom.s > 1.01 ? 1 : 2.5, ...local(event));
                lastTap = 0;
            } else {
                lastTap = Date.now();
            }
        }
    });

    view.addEventListener('pointermove', event => {
        if (!pointers.has(event.pointerId)) return;
        const before = pointers.get(event.pointerId);
        const now = local(event);
        pointers.set(event.pointerId, now);
        if (pointers.size === 2 && pinch) {
            const [a, b] = [...pointers.values()];
            const distance = Math.hypot(a[0] - b[0], a[1] - b[1]);
            if (pinch.d > 0) zoomAt(pinch.s * distance / pinch.d, (a[0] + b[0]) / 2, (a[1] + b[1]) / 2);
        } else if (pointers.size === 1 && zoom.s > 1.01) {
            zoom.x += now[0] - before[0];
            zoom.y += now[1] - before[1];
            apply();
        }
    });

    const release = event => {
        pointers.delete(event.pointerId);
        if (pointers.size < 2) pinch = null;
    };
    view.addEventListener('pointerup', release);
    view.addEventListener('pointercancel', release);
    const resized = () => apply(false);
    window.addEventListener('resize', resized);
    view.cameraZoomCleanup = () => window.removeEventListener('resize', resized);
    restore();
    // The real picture size arrives with the picture; place the saved zoom again on it
    view.addEventListener('loadedmetadata', restore, { capture: true, once: true });
    view.addEventListener('load', restore, { capture: true, once: true });
}

function closeCameraViewer() {
    const viewer = document.getElementById('camera-viewer');
    if (!viewer) return;
    viewer.id = '';
    viewer.querySelector('.camera-view').cameraZoomCleanup?.();
    stopCamera(viewer.querySelector('.camera-card'));
    if (document.fullscreenElement === viewer) document.exitFullscreen().catch(() => {});
    viewer.remove();
    document.querySelectorAll('#cameras-grid .camera-card').forEach(card => {
        if (cameraList.find(c => c.id === card.dataset.id)?.configured) startCamera(card);
    });
}

document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closeCameraViewer();
});

// Room cards. The dashboard redraws every room whenever anything changes, so the same elements are put
// back each time rather than rebuilt, which would blank the pictures.
const CAMERA_CARD_MS = 500;
const cameraRoomCards = new Map();   // "camera|room" -> card

function setCameras(list) {
    if (!Array.isArray(list)) return;
    // A zoom being changed right now keeps its newer value until it's saved
    list.forEach(camera => {
        if (cameraZoomSaveTimers[camera.id]) camera.zoom = cameraList.find(c => c.id === camera.id)?.zoom ?? camera.zoom;
    });
    const wasPrivate = new Map(cameraList.map(c => [c.id, Boolean(cameraPrivacy(c.id))]));
    cameraList = list;
    cameraZoomMoveToServer();
    cameraPrivacyChanged(wasPrivate);
}

// Privacy turned on or off (here or on another device): the Cameras page and an open full-screen camera follow at
// once; room and map cards do on their next refresh (within half a second)
function cameraPrivacyChanged(wasPrivate) {
    const changed = id => wasPrivate.has(id) && wasPrivate.get(id) !== Boolean(cameraPrivacy(id));
    const viewer = document.getElementById('camera-viewer');
    if (viewer && changed(viewer.querySelector('.camera-card')?.dataset.id) && cameraPrivacy(viewer.querySelector('.camera-card').dataset.id)) {
        closeCameraViewer();
    }
    if (document.getElementById('cameras-popup')?.style.display === 'block' && !document.hidden) {
        document.querySelectorAll('#cameras-grid .camera-card').forEach(card => {
            if (changed(card.dataset.id) && cameraList.find(c => c.id === card.dataset.id)?.configured) startCamera(card);
        });
    }
    if (document.getElementById('camera-privacy-list')) drawCameraPrivacy();
}

// Privacy that runs out while nobody changes anything else: the next dashboard push brings it, but look each
// minute too, so a cover never outlasts its time
setInterval(() => {
    if (!cameraList.some(c => c.privacy)) return;
    const was = new Map(cameraList.map(c => [c.id, Boolean(c.privacy)]));
    cameraPrivacyChanged(was);
}, 60000);

// Zoom used to be kept in each browser; move what this browser has to the server once
function cameraZoomMoveToServer() {
    cameraList.forEach(camera => {
        let saved = null;
        try { saved = JSON.parse(localStorage.getItem(`cameraZoom:${camera.id}`) || 'null'); } catch (e) { /* none */ }
        if (!saved) return;
        try { localStorage.removeItem(`cameraZoom:${camera.id}`); } catch (e) { /* storage blocked */ }
        if (!camera.zoom && saved.s > 1.01) cameraZoomSet(camera.id, saved);
    });
}

function cameraRoomCard(camera, roomId) {
    const key = `${camera.id}|${roomId}`;
    let card = cameraRoomCards.get(key);
    if (!card) {
        card = document.createElement('div');
        card.className = 'device-card camera-room-card';
        card.id = `camera-${camera.id}`;
        card.tabIndex = 0;
        card.setAttribute('role', 'button');
        card.innerHTML = `
            <img alt="" hidden>
            <div class="camera-room-info">
                <div class="device-icon"><i class="fas fa-video"></i></div>
                <div class="device-details"><h3></h3></div>
                <span class="camera-status"></span>
            </div>
            <button type="button" class="camera-rec-btn" title="Video recorded on motion, and what was seen (Frigate)" hidden><i class="fas fa-film"></i><span>Footage</span></button>`;
        card.querySelector('.camera-rec-btn').addEventListener('click', event => {
            event.stopPropagation();  // the rest of the card opens the camera full screen
            showCameraFootage(camera.id);
        });
        card.addEventListener('click', () => openCameraViewer(camera.id));
        card.addEventListener('keydown', event => {
            if (event.target !== card) return;  // its Footage button
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openCameraViewer(camera.id);
            }
        });
        cameraRoomCards.set(key, card);
        card.style.setProperty('--zoom-transform', cameraZoomTransform(camera.id));
        if (camera.demo_video) {
            // The public demo (shared/demo.php): a short open-licensed clip, looping, in place of the live picture
            card.dataset.demo = '1';
            card.classList.add('live');
            const video = document.createElement('video');
            Object.assign(video, { muted: true, autoplay: true, loop: true, playsInline: true, src: camera.demo_video });
            video.setAttribute('playsinline', '');
            if (camera.demo_poster) video.poster = camera.demo_poster;
            card.querySelector('img').replaceWith(video);
            card.querySelector('.camera-status').textContent = 'Live';
        }
    }
    if (!card.cameraShaped) {
        setCameraCardShape(card, camera.id, ...cameraRatio(camera.id));
        card.cameraShaped = true;
    }
    card.querySelector('h3').textContent = camera.name;
    card.title = `${camera.name}: full screen`;
    const footageButton = card.querySelector('.camera-rec-btn');
    footageButton.hidden = !camera.footage;
    footageButton.setAttribute('aria-label', `${camera.name} footage`);
    return card;
}

function setCameraCardShape(card, id, width, height) {
    card.style.aspectRatio = `${width} / ${height}`;
    card.classList.toggle('wide', width / height > 2.5);  // panoramas fill the room's row
}

// Called by handleDevicesUpdate after it redraws the room grids
function renderCameraRoomCards() {
    cameraList.forEach(camera => (camera.rooms || []).forEach(roomId => {
        document.getElementById(`room-${roomId}-devices`)?.appendChild(cameraRoomCard(camera, roomId));
    }));
    refreshCameraRoomCards();
}

// Cards for cameras with RTSP play the small live stream while on screen; the rest (and these until the video
// plays, or for a minute after it fails) show a snapshot every few seconds. Nothing loads for cards in other
// rooms, hidden tabs, or behind the Cameras page or a full-screen camera.
const CAMERA_LIVE_RETRY_MS = 15000;

function stopCameraRoomVideo(card) {
    const video = card.querySelector('video');
    if (!video) return;
    detachLiveVideo(video);
    video.pause();
    video.removeAttribute('src');  // closes the stream, so the server stops reading the camera
    video.load();
    video.remove();
}

function startCameraRoomVideo(card, id) {
    const video = document.createElement('video');
    video.muted = true;
    video.autoplay = true;
    video.playsInline = true;
    video.setAttribute('playsinline', '');
    const status = card.querySelector('.camera-status');
    const failed = () => {
        if (!video.isConnected) return;
        stopCameraRoomVideo(card);
        card.cameraLiveRetry = Date.now() + CAMERA_LIVE_RETRY_MS;
        card.cameraNext = 0;  // a snapshot straight away
    };
    video.addEventListener('playing', () => {
        card.classList.add('live');
        status.textContent = quality === 'main' ? 'Live' : 'Live · lower quality';
        status.classList.remove('camera-status-error');
    });
    video.addEventListener('error', failed);
    video.addEventListener('ended', failed);
    setTimeout(() => { if (video.isConnected && video.readyState < 2) failed(); }, CAMERA_LIVE_TIMEOUT_MS);
    // room cards: the full-quality stream wherever this browser can play it (H.264 anywhere, H.265 where supported)
    const quality = cameraList.find(c => c.id === id)?.main_h264 || cameraCanPlayH265() ? 'main' : 'sub';
    attachLiveVideo(video, cameraSource(id), quality);  // low-latency WebSocket stream (js/live-video.js)
    card.querySelector('img').after(video);
    video.play().catch(() => { /* muted autoplay is allowed; real failures are handled above */ });
}

function refreshCameraRoomCards() {
    const allowed = !document.hidden && !document.getElementById('camera-viewer')
        && document.getElementById('cameras-popup')?.style.display !== 'block';
    cameraRoomCards.forEach((card, key) => {
        if (card.dataset.demo) return;  // the demo's cameras just loop their clip (cameraRoomCard)
        const id = key.split('|')[0];
        const privacy = cameraPrivacy(id);
        card.classList.toggle('camera-private', Boolean(privacy));
        let cover = card.querySelector('.camera-privacy-cover');
        if (privacy) {
            stopCameraRoomVideo(card);
            card.classList.remove('live');
            const img = card.querySelector('img');
            img.hidden = true;
            img.removeAttribute('src');
            card.cameraTaken = null;
            card.cameraNext = 0;
            const text = cameraPrivacyText(privacy);
            if (!cover) {
                card.insertAdjacentHTML('afterbegin', cameraPrivacyHtml(privacy));
            } else if (cover.textContent.trim() !== text) {
                cover.querySelector('span').textContent = text;
            }
            card.querySelector('.camera-status').textContent = '';
            return;
        }
        cover?.remove();
        const onScreen = allowed && card.isConnected && card.offsetParent !== null;
        const live = cameraList.find(c => c.id === id)?.live && Date.now() >= (card.cameraLiveRetry || 0);
        if (!onScreen || !live) {
            if (card.querySelector('video')) {
                stopCameraRoomVideo(card);
                card.classList.remove('live');
            }
        } else if (!card.querySelector('video')) {
            startCameraRoomVideo(card, id);
        }
        // A snapshot when due, unless the live video is playing
        if (!onScreen || card.classList.contains('live') && card.querySelector('video')
            || card.cameraLoading || Date.now() < (card.cameraNext || 0) || cameraNoNewFrame(id, card.cameraFetchedAt)) return;
        card.cameraFetchedAt = Date.now();
        card.classList.remove('live');
        const loader = new Image();
        // The time of the latest picture, kept when the camera stops answering so its age shows
        const done = ok => {
            card.cameraLoading = false;
            // A saved camera announcing its snapshots is fetched again as soon as the next one is announced
            card.cameraNext = Date.now() + (ok ? (cameraHasSaved(id) ? (cameraFramesLive(id) ? 0 : CAMERA_SAVED_MS) : CAMERA_CARD_MS) : 15000);
            if (ok) card.cameraTaken = new Date();
            if (card.classList.contains('live')) return;  // the video started meanwhile
            const taken = card.cameraTaken
                ? card.cameraTaken.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' })
                : '';
            const status = card.querySelector('.camera-status');
            status.textContent = ok ? taken : (taken ? `Not answering · ${taken}` : 'Not answering');
            status.classList.toggle('camera-status-error', !ok);
        };
        card.cameraLoading = true;
        loader.onload = () => {
            const img = card.querySelector('img');
            img.src = loader.src;
            img.hidden = false;
            setCameraCardShape(card, id, loader.naturalWidth, loader.naturalHeight);
            rememberCameraRatio(id, loader.naturalWidth, loader.naturalHeight);
            done(true);
        };
        loader.onerror = () => {
            if (!loader.direct && cameraHasSaved(id)) {  // no recent saved snapshot: ask the camera
                loader.direct = true;
                loader.src = cameraPictureUrl(id, 'card', true);
                return;
            }
            done(false);
        };
        loader.src = cameraPictureUrl(id, 'card');
    });
}

// Stop at once when a full-screen camera or the Cameras page opens, rather than within the second
const cameraRoomStopAll = () => cameraRoomCards.forEach(card => {
    stopCameraRoomVideo(card);
    card.classList.remove('live');
});

setInterval(refreshCameraRoomCards, CAMERA_SAVED_MS);  // each card keeps its own pace (cameraNext)

// A hidden tab (phone asleep, another app or tab) drops every camera stream straight away: a phone can keep a
// connection open without reading it, which ties up the camera until the server gives up minutes later
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) return;
    cameraRoomStopAll();
    document.querySelectorAll('#cameras-grid .camera-card, #camera-viewer .camera-card').forEach(stopCamera);
    document.getElementById('camera-viewer')?.setAttribute('data-paused', '1');
});
document.addEventListener('visibilitychange', () => {
    if (document.hidden) return;
    // Back again: the Cameras page and an open full-screen camera pick up where they were (room cards do on
    // their own, within a second)
    const viewer = document.getElementById('camera-viewer');
    if (viewer?.dataset.paused) {
        delete viewer.dataset.paused;
        startCamera(viewer.querySelector('.camera-card'));
    } else if (document.getElementById('cameras-popup')?.style.display === 'block' && !document.getElementById('camera-recordings')) {
        document.querySelectorAll('#cameras-grid .camera-card').forEach(card => {
            if (cameraList.find(c => c.id === card.dataset.id)?.configured) startCamera(card);
        });
    }
});

// Recordings: the clips and snapshots each camera uploads over FTP to this server (the Seagate drive,
// /srv/cameras), listed and played by camera-recordings.php. Opened from a camera card's Recordings button;
// the live cards pause while it's open, as for full screen.
const CAMERA_RECORDINGS_PAGE = 120;
let cameraRecordings = { id: null, files: [], filter: 'all', shown: CAMERA_RECORDINGS_PAGE, playing: null };

function cameraRecordingUrl(path, download = false) {
    return `camera-recordings.php?id=${encodeURIComponent(cameraRecordings.id)}&file=${encodeURIComponent(path)}`
        + (download ? '&download=1' : '');
}

function cameraFormatBytes(bytes) {
    if (!(bytes > 0)) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
    return `${(bytes / 1024 ** i).toFixed(i >= 2 ? 1 : 0)} ${units[i]}`;
}

function showCameraRecordings(id) {
    const camera = cameraList.find(c => c.id === id);
    if (!camera) return;
    closeCameraRecordings();
    document.querySelectorAll('#cameras-grid .camera-card').forEach(stopCamera);  // resume on close

    const panel = document.createElement('div');
    panel.id = 'camera-recordings';
    panel.className = 'camera-recordings';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', `${camera.name} recordings`);
    panel.innerHTML = `
        <div class="camera-rec-header">
            <h3><i class="fas fa-folder-open"></i> ${escapeHtml(camera.name)} recordings</h3>
            <div class="camera-rec-filters" role="group" aria-label="Show">
                <button type="button" data-filter="all" class="active">All</button>
                <button type="button" data-filter="video">Videos</button>
                <button type="button" data-filter="image">Snapshots</button>
            </div>
            <button type="button" class="camera-rec-icon-btn" title="Refresh" aria-label="Refresh" data-onclick="loadCameraRecordings()"><i class="fas fa-sync-alt"></i></button>
            <button type="button" class="camera-rec-icon-btn" title="Close" aria-label="Close" data-onclick="closeCameraRecordings()"><i class="fas fa-times"></i></button>
        </div>
        <div class="camera-rec-disk" hidden></div>
        <div class="camera-rec-body">
            <div class="camera-rec-player"><div class="camera-message">Pick a recording from the list</div></div>
            <div class="camera-rec-list"></div>
        </div>
        <div class="camera-rec-footer"></div>`;
    document.body.appendChild(panel);

    panel.querySelectorAll('.camera-rec-filters button').forEach(button => button.addEventListener('click', () => {
        panel.querySelectorAll('.camera-rec-filters button').forEach(b => b.classList.toggle('active', b === button));
        cameraRecordings.filter = button.dataset.filter;
        cameraRecordings.shown = CAMERA_RECORDINGS_PAGE;
        renderCameraRecordings();
    }));
    // One listener for the whole list: rows and "Show more"
    panel.querySelector('.camera-rec-list').addEventListener('click', event => {
        const row = event.target.closest('.camera-rec-item');
        if (row) return playCameraRecording(row.dataset.path);
        if (event.target.closest('.camera-rec-more')) {
            cameraRecordings.shown += CAMERA_RECORDINGS_PAGE;
            renderCameraRecordings();
        }
    });

    cameraRecordings = { id, files: [], filter: 'all', shown: CAMERA_RECORDINGS_PAGE, playing: null };
    loadCameraRecordings();
}

async function loadCameraRecordings() {
    const panel = document.getElementById('camera-recordings');
    if (!panel) return;
    const id = cameraRecordings.id;
    const list = panel.querySelector('.camera-rec-list');
    list.innerHTML = '<div class="camera-rec-note"><i class="fas fa-spinner fa-spin"></i> Loading…</div>';
    try {
        const response = await fetch(`camera-recordings.php?id=${encodeURIComponent(id)}`, { credentials: 'same-origin', cache: 'no-store' });
        const data = await response.json();
        if (!data.success) throw new Error(data.error || 'Could not load recordings');
        if (cameraRecordings.id !== id || !document.getElementById('camera-recordings')) return;  // closed meanwhile
        cameraRecordings.files = data.files || [];
        cameraRecordings.note = data.note || '';
        panel.querySelector('.camera-rec-footer').textContent =
            `${data.total} file${data.total === 1 ? '' : 's'} · ${cameraFormatBytes(data.bytes)} · kept 30 days`;
        renderCameraRecordingsDisk(panel.querySelector('.camera-rec-disk'), data.disk, data.bytes);
        renderCameraRecordings();
    } catch (error) {
        list.innerHTML = `<div class="camera-rec-note">${escapeHtml(error.message)}</div>`;
    }
}

// Space on the recordings drive: a bar with this camera's footage, everything else on the drive, and what's free
function renderCameraRecordingsDisk(box, disk, cameraBytes) {
    if (!disk || !(disk.total > 0)) {
        box.hidden = true;
        return;
    }
    const pct = n => Math.min(100, Math.max(0, 100 * n / disk.total));
    const used = pct(disk.used);
    const mine = Math.min(pct(cameraBytes), used);
    const free = disk.total - disk.used;
    const level = used >= 90 ? 'full' : used >= 75 ? 'high' : '';
    box.hidden = false;
    box.innerHTML = `
        <div class="camera-rec-disk-text">
            <span><i class="fas fa-hdd"></i> Recordings drive: <strong>${cameraFormatBytes(free)} free</strong> of ${cameraFormatBytes(disk.total)}</span>
            <span>${Math.round(used)}% used · this camera ${cameraFormatBytes(cameraBytes)}</span>
        </div>
        <div class="camera-rec-disk-bar ${level}" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${Math.round(used)}"
             aria-label="Recordings drive ${Math.round(used)}% used">
            <span class="camera-rec-disk-mine" style="width: ${mine}%"></span><span class="camera-rec-disk-other" style="width: ${used - mine}%"></span>
        </div>`;
}

function renderCameraRecordings() {
    const panel = document.getElementById('camera-recordings');
    if (!panel) return;
    const list = panel.querySelector('.camera-rec-list');
    const { filter, shown, playing } = cameraRecordings;
    const files = cameraRecordings.files.filter(f => filter === 'all' || f.type === filter);
    if (!files.length) {
        const what = filter === 'video' ? 'videos' : filter === 'image' ? 'snapshots' : 'recordings';
        list.innerHTML = `<div class="camera-rec-note">${escapeHtml(cameraRecordings.note || `No ${what} yet`)}</div>`;
        return;
    }

    const icons = { video: 'fa-film', image: 'fa-image', other: 'fa-file' };
    let html = '';
    let day = null;
    files.slice(0, shown).forEach(file => {
        const when = new Date(file.time * 1000);
        const label = when.toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' });
        if (label !== day) {
            day = label;
            html += `<div class="camera-rec-day">${escapeHtml(label)}</div>`;
        }
        html += `
            <button type="button" class="camera-rec-item${file.path === playing ? ' active' : ''}" data-path="${escapeHtml(file.path)}" title="${escapeHtml(file.name)}">
                <i class="fas ${icons[file.type] || icons.other}"></i>
                <span class="camera-rec-time">${when.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' })}</span>
                <span class="camera-rec-size">${file.uploading ? 'uploading…' : cameraFormatBytes(file.size)}</span>
            </button>`;
    });
    if (files.length > shown) {
        html += `<button type="button" class="camera-rec-more">Show more (${files.length - shown} older)</button>`;
    }
    list.innerHTML = html;
}

function playCameraRecording(path) {
    const panel = document.getElementById('camera-recordings');
    const file = cameraRecordings.files.find(f => f.path === path);
    if (!panel || !file) return;
    cameraRecordings.playing = path;
    panel.querySelectorAll('.camera-rec-item').forEach(row => row.classList.toggle('active', row.dataset.path === path));

    const player = panel.querySelector('.camera-rec-player');
    stopCameraRecordingPlayer(player);
    const when = new Date(file.time * 1000).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', second: '2-digit' });
    const caption = `
        <div class="camera-rec-caption">
            <span>${escapeHtml(when)} · ${cameraFormatBytes(file.size)}</span>
            <a href="${cameraRecordingUrl(path, true)}" class="camera-rec-download"><i class="fas fa-download"></i> Download</a>
        </div>`;

    if (file.type === 'video') {
        player.innerHTML = `<div class="camera-rec-media"><video controls autoplay playsinline preload="metadata"></video></div>${caption}`;
        const video = player.querySelector('video');
        // Reolink uploads its main stream, which on the Driveway camera is H.265: not every browser plays it.
        // Some refuse it (error); others play just the sound, with no picture (a video width of 0).
        const cantPlay = () => {
            if (!video.isConnected) return;
            stopCameraRecordingPlayer(player);
            player.querySelector('.camera-rec-media').innerHTML = `
                <div class="camera-message">This browser can't play this video (the camera records H.265).
                Use Download to watch it, or open HomeIO in Safari or Edge.</div>`;
        };
        video.addEventListener('error', cantPlay);
        video.addEventListener('loadedmetadata', () => { if (video.videoWidth === 0) cantPlay(); });
        video.src = cameraRecordingUrl(path);
    } else if (file.type === 'image') {
        player.innerHTML = `<div class="camera-rec-media"><img alt="${escapeHtml(file.name)}" src="${cameraRecordingUrl(path)}"></div>${caption}`;
    } else {
        player.innerHTML = `<div class="camera-rec-media"><div class="camera-message">${escapeHtml(file.name)}: no preview for this kind of file</div></div>${caption}`;
    }
    // On phones the player sits above the list: bring it into view
    if (window.matchMedia('(max-width: 800px)').matches) player.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function stopCameraRecordingPlayer(player) {
    player?.querySelectorAll('video').forEach(video => {
        video.pause();
        video.removeAttribute('src');  // stop downloading the clip
        video.load();
    });
}

function closeCameraRecordings() {
    const panel = document.getElementById('camera-recordings');
    if (!panel) return;
    stopCameraRecordingPlayer(panel.querySelector('.camera-rec-player'));
    panel.remove();
    cameraRecordings.id = null;
    if (document.getElementById('cameras-popup')?.style.display === 'block' && !document.getElementById('camera-viewer')) {
        document.querySelectorAll('#cameras-grid .camera-card').forEach(card => {
            if (cameraList.find(c => c.id === card.dataset.id)?.configured) startCamera(card);
        });
    }
}

document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !document.getElementById('camera-viewer')) closeCameraRecordings();
});

// Camera Settings, from the gear on the Cameras page: the order cameras are listed in (saved with each move, as the
// rooms' device order is). Sections for more camera settings go in this popup as they come.
let cameraOrder = [];

// Camera Settings tabs: Privacy and Order for everyone; Alerts, Dashboards and Activity (who watched which live
// camera, shared/camera_view_log.php) for admins; the Recordings drive. The last tab used is remembered.
const CAMERA_SETTINGS_TABS = [
    { key: 'general', icon: 'fa-sliders', label: 'General' },
    { key: 'alerts', icon: 'fa-bell', label: 'Alerts', admin: true },
    { key: 'dashboards', icon: 'fa-tv', label: 'Dashboards', admin: true },
    { key: 'recordings', icon: 'fa-hard-drive', label: 'Recordings' },
    { key: 'activity', icon: 'fa-clock-rotate-left', label: 'Activity', admin: true }
];

function showCameraSettings(tab) {
    document.getElementById('camera-settings-popup')?.remove();
    cameraOrder = cameraList.filter(camera => !camera.view).map(camera => ({ id: camera.id, name: camera.name }));
    const isAdmin = !!window.homeioUser?.is_admin;
    const tabs = CAMERA_SETTINGS_TABS.filter(t => !t.admin || isAdmin);
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'camera-settings-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-cog"></i> Camera Settings</h3>
                <button data-onclick="closeCameraSettings()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="config-tabs" id="camera-settings-tabs" role="tablist" aria-label="Camera Settings">
                    ${tabs.map(t => `<button type="button" role="tab" data-tab="${t.key}" data-onclick="setCameraSettingsTab('${t.key}')"><i class="fas ${t.icon}"></i> ${t.label}</button>`).join('')}
                </div>
                <div class="camera-settings-panel" data-panel="general" hidden>
                    <div class="camera-settings-section">
                        <h4>Privacy</h4>
                        <p class="camera-settings-note">Hides a camera's live picture from everyone, on every device, for a while.
                            Footage is still recorded as usual.</p>
                        <div id="camera-privacy-list"></div>
                    </div>
                    <div class="camera-settings-section">
                        <h4>Order</h4>
                        <p class="camera-settings-note">The order cameras are listed in. Each move is saved straight away.</p>
                        <div class="room-order-list" id="camera-order-list"></div>
                    </div>
                </div>
                ${isAdmin ? `
                <div class="camera-settings-panel" data-panel="alerts" hidden>
                    <div class="camera-settings-section">
                        <div class="camera-alerts-box" data-where="cameras"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                    </div>
                </div>
                <div class="camera-settings-panel" data-panel="dashboards" hidden>
                    <div class="camera-settings-section">
                        <h4>Dashboards</h4>
                        <p class="camera-settings-note">Show a camera's live view on another screen (a wall tablet, a TV browser) without a
                            HomeIO login. Make a one-time code, then open the link on that screen, or go to camera-view.php there and type
                            the code. That screen can then watch only the cameras chosen, until you remove it here.</p>
                        <div id="camera-viewer-list"></div>
                        <div class="camera-viewer-new" id="camera-viewer-new"></div>
                    </div>
                </div>` : ''}
                <div class="camera-settings-panel" data-panel="recordings" hidden>
                    <div class="camera-settings-section">
                        <h4>Recordings drive</h4>
                        <div id="camera-footage"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                    </div>
                </div>
                ${isAdmin ? `
                <div class="camera-settings-panel" data-panel="activity" hidden>
                    <div class="camera-settings-section">
                        <div class="camera-activity-head">
                            <h4>Who watched live</h4>
                            <div class="at-range camera-activity-range" role="group" aria-label="Time range">
                                ${[1, 7, 30, 90].map(d => `<button type="button" data-days="${d}" data-onclick="setCameraActivityDays(${d})">${d === 1 ? '24 h' : d + ' days'}</button>`).join('')}
                            </div>
                            <button type="button" class="at-toggle camera-activity-auto" data-onclick="toggleCameraActivityAutomated()"
                                title="Views by the screenshot login and other automated checks"><i class="fas fa-robot"></i> <span>Automated</span></button>
                        </div>
                        ${periodNavHtml('cameras')}
                        <p class="camera-settings-note">Every live view, in the app or on a paired dashboard: room cards and the Cameras page
                            play live too, so opening HomeIO counts. Updates as it happens. Footage (recordings) isn't listed.</p>
                        <div id="camera-activity"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                    </div>
                </div>` : ''}
            </div>
        </div>`;
    document.body.appendChild(popup);
    drawCameraPrivacy();
    drawCameraOrder();
    let saved = null;
    try { saved = localStorage.getItem('cameraSettingsTab'); } catch (e) { /* storage blocked */ }
    const keys = tabs.map(t => t.key);
    setCameraSettingsTab(keys.includes(tab) ? tab : (keys.includes(saved) ? saved : 'general'));
}

// Each tab loads when first shown
function setCameraSettingsTab(tab) {
    const popup = document.getElementById('camera-settings-popup');
    if (!popup) return;
    try { localStorage.setItem('cameraSettingsTab', tab); } catch (e) { /* not remembered */ }
    popup.querySelectorAll('#camera-settings-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    popup.querySelectorAll('.camera-settings-panel').forEach(panel => { panel.hidden = panel.dataset.panel !== tab; });
    const panel = popup.querySelector(`.camera-settings-panel[data-panel="${tab}"]`);
    if (!panel || panel.dataset.loaded) return;
    panel.dataset.loaded = '1';
    if (tab === 'alerts') loadCameraAlerts();  // the same settings as Notifications > Settings (js/notifications.js)
    if (tab === 'dashboards') loadCameraViewers();
    if (tab === 'recordings') loadCameraFootage();
    if (tab === 'activity') {
        resetPeriod('cameras');
        loadCameraActivity();
    }
}

// Camera Settings > Activity: live views (api camera-views), redrawn when one starts or ends (homeio/live/camera-views)
// and every 15 s so "watching now" durations keep counting
let cameraActivityDays = 7;
let cameraActivityTimer = null;
// Automated views (the screenshot login's checks) are hidden unless the Automated button is on; remembered
let cameraActivityAutomated = false;
try { cameraActivityAutomated = localStorage.getItem('cameraActivityAutomated') === '1'; } catch (e) { /* storage blocked */ }

function toggleCameraActivityAutomated() {
    cameraActivityAutomated = !cameraActivityAutomated;
    try { localStorage.setItem('cameraActivityAutomated', cameraActivityAutomated ? '1' : '0'); } catch (e) { /* not remembered */ }
    loadCameraActivity();
}

function setCameraActivityDays(days) {
    cameraActivityDays = days;
    loadCameraActivity();
}

function cameraActivityOpen() {
    const panel = document.querySelector('#camera-settings-popup .camera-settings-panel[data-panel="activity"]');
    return !!panel && !panel.hidden;
}

function cameraActivityDuration(seconds) {
    seconds = Math.max(0, Math.round(seconds));
    if (seconds < 60) return `${seconds} s`;
    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) return `${minutes} min`;
    const hours = Math.floor(minutes / 60);
    return `${hours} h ${minutes % 60} min`;
}

function cameraActivityDevice(agent) {
    if (!agent) return '';
    const os = /Android/.test(agent) ? 'Android' : /iPhone|iPad/.test(agent) ? 'iPhone/iPad' : /Windows/.test(agent) ? 'Windows'
        : /Mac OS X/.test(agent) ? 'Mac' : /Linux/.test(agent) ? 'Linux' : '';
    const browser = /Edg\//.test(agent) ? 'Edge' : /SamsungBrowser/.test(agent) ? 'Samsung Internet' : /Chrome\//.test(agent) ? 'Chrome'
        : /Firefox\//.test(agent) ? 'Firefox' : /Safari\//.test(agent) ? 'Safari' : '';
    return [browser, os].filter(Boolean).join(' on ');
}

async function loadCameraActivity() {
    clearTimeout(cameraActivityTimer);
    const box = document.getElementById('camera-activity');
    if (!box) return;
    document.querySelectorAll('.camera-activity-range button').forEach(b => b.classList.toggle('active', Number(b.dataset.days) === cameraActivityDays));
    showPeriodNav('cameras', cameraActivityDays * 24, loadCameraActivity);
    const asked = () => `camera-views?days=${cameraActivityDays}${periodQuery('cameras', cameraActivityDays * 24)}`;
    const path = asked();
    try {
        const response = await apiFetch(path);
        if (path !== asked()) return;  // another period since
        if (!response.success) throw new Error(response.error || 'Failed to load');
        const offset = Date.now() / 1000 - response.now;  // the server's clock against this one
        const now = Date.now() / 1000 - offset;
        const name = id => cameraList.find(c => c.id === id)?.name || id;
        const hidden = response.views.filter(v => v.automated).length;
        const views = cameraActivityAutomated ? response.views : response.views.filter(v => !v.automated);
        const toggle = document.querySelector('.camera-activity-auto');
        if (toggle) {
            toggle.classList.toggle('active', cameraActivityAutomated);
            toggle.setAttribute('aria-pressed', cameraActivityAutomated);
            toggle.querySelector('span').textContent = cameraActivityAutomated ? 'Automated shown'
                : `Automated hidden${hidden ? ` (${hidden})` : ''}`;
        }
        const watching = views.filter(v => v.ended === null);
        const day = ts => new Date(ts * 1000).toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
        const time = ts => new Date(ts * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
        let lastDay = '';
        const rows = views.map(v => {
            const live = v.ended === null;
            const heading = !live && day(v.started) !== lastDay ? `<div class="camera-activity-day">${escapeHtml(lastDay = day(v.started))}</div>` : '';
            return `${heading}
                <div class="camera-activity-row ${live ? 'live' : ''}">
                    <span class="camera-activity-who"><i class="fas ${v.automated ? 'fa-robot' : v.viewer.startsWith('Dashboard:') ? 'fa-tv' : 'fa-user'}"></i> ${escapeHtml(v.viewer)}</span>
                    <span class="camera-activity-camera"><i class="fas fa-video"></i> ${escapeHtml(name(v.camera))}${v.quality === 'main' ? ' <small>full quality</small>' : ''}</span>
                    <span class="camera-activity-when">${live ? '<span class="camera-activity-dot"></span> Watching now' : `${time(v.started)} – ${time(v.ended)}`}
                        <small>${cameraActivityDuration((live ? now : v.ended) - v.started)}</small></span>
                    <span class="camera-activity-device">${escapeHtml(cameraActivityDevice(v.user_agent))}${v.ip ? ` <small>${escapeHtml(v.ip)}</small>` : ''}</span>
                </div>`;
        }).join('');
        box.innerHTML = `
            <div class="camera-activity-summary" ${periodSpan('cameras', cameraActivityDays * 24).current ? '' : 'hidden'}>${watching.length
                ? `<strong>${watching.length}</strong> live view${watching.length === 1 ? '' : 's'} open now`
                : 'Nobody is watching right now'}</div>
            ${views.length ? `<div class="camera-activity-list">${rows}</div>` : '<p class="camera-settings-note">No live views in this time.</p>'}`;
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
    if (document.getElementById('camera-activity')) cameraActivityTimer = setTimeout(() => { if (cameraActivityOpen()) loadCameraActivity(); }, 15000);
}

if (typeof liveHandlers !== 'undefined') {
    let cameraActivityPending = null;
    liveHandlers['camera-views'] = () => {
        if (!cameraActivityOpen()) return;
        clearTimeout(cameraActivityPending);  // several at once (a page opening every camera): one redraw
        cameraActivityPending = setTimeout(loadCameraActivity, 300);
    };
}

// How full the recordings drive is, then what's on it (footageHtml)
async function loadCameraFootage() {
    const box = document.getElementById('camera-footage');
    try {
        const response = await apiFetch('footage-report');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        if (!document.getElementById('camera-footage')) return;
        const report = response.report;
        if (!report) {
            box.innerHTML = '<p class="camera-settings-note">Not measured yet (it is measured every hour).</p>';
            return;
        }
        const used = report.disk_total - report.disk_free;
        const percent = report.disk_total ? used / report.disk_total * 100 : 0;
        const level = percent >= 90 ? 'high' : percent >= 70 ? 'warn' : 'ok';
        box.innerHTML = `
            <div class="server-meter">
                <div class="server-meter-label"><span>In use</span><strong>${Math.round(percent)}%</strong></div>
                <div class="server-meter-bar ${level}"><span style="width: ${Math.min(100, percent)}%"></span></div>
                <small>${formatBytes(used)} of ${formatBytes(report.disk_total)} · ${formatBytes(report.disk_free)} free · measured
                    ${new Date(report.generated * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</small>
            </div>
            ${footageHtml(report)}`;
    } catch (error) {
        if (box) box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// Camera Settings > Recordings drive: what it holds and how long each kind is kept (the footage-report API, from the
// hourly homeio-footage-report): size, how far back it goes, and for footage no longer being saved, when the last goes
function footageHtml(report) {
    if (!report?.kinds?.length) return '';
    const localDay = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    const parse = day => new Date(`${day}T12:00`);
    const show = day => parse(day).toLocaleDateString([], { month: 'short', day: 'numeric' });
    const addDays = (day, n) => { const d = parse(day); d.setDate(d.getDate() + n); return localDay(d); };
    const today = localDay(new Date());
    const rows = report.kinds.filter(k => k.bytes > 0 || k.oldest).map(k => {
        let when;
        // No limit (keep_days null): kept until the drive fills, then the oldest goes first
        const kept = k.keep_days ? `kept ${k.keep_days} days` : 'kept until the drive fills';
        if (k.newest && k.newest < addDays(today, -2)) {
            // Nothing new for days
            when = `${show(k.oldest)}–${show(k.newest)} only, no longer saved${k.keep_days ? ` · gone by ${show(addDays(k.newest, k.keep_days + 1))}` : ` · ${kept}`}`;
        } else {
            when = `${kept}${k.oldest ? ` · goes back to ${show(k.oldest)}` : ''}${k.note ? ` · ${escapeHtml(k.note)}` : ''}`;
        }
        return `<li><span>${escapeHtml(k.name)}</span><strong>${formatBytes(k.bytes)}</strong><small>${when}</small></li>`;
    }).join('');
    const c = report.cleanup || {};
    return `<div class="footage-list"><ul>${rows}</ul>
        <small>Nothing is deleted for age. Once the drive is ${c.max_pct ?? 90}% full, the oldest footage of every kind is deleted first,
            down to ${c.target_pct ?? 85}% (checked hourly).</small></div>`;
}


// Camera Settings > Dashboards: paired screens (camera-view.php, shared/camera_viewers.php) and making a code
let cameraViewers = [];
function cameraViewerDone() {
    cameraViewerMade = null;
    drawCameraViewers();
}
let cameraViewerMade = null;  // {id, code, expires, name, cameras} just made, shown until it's used or Done
let cameraViewerTimer = null;
const CAMERA_VIEWER_CHECK_MS = 5000;  // while Camera Settings is open: a code being used, screens watching

async function loadCameraViewers() {
    if (!document.getElementById('camera-viewer-list')) return;
    clearInterval(cameraViewerTimer);
    cameraViewerTimer = setInterval(() => {
        if (!document.getElementById('camera-viewer-list')) return clearInterval(cameraViewerTimer);
        if (!document.hidden) refreshCameraViewers();
    }, CAMERA_VIEWER_CHECK_MS);
    await refreshCameraViewers(true);
}

async function refreshCameraViewers(showErrors = false) {
    try {
        const response = await apiFetch('camera-viewers');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        const before = JSON.stringify(cameraViewers);
        cameraViewers = response.viewers;
        // The code just made was used: say so in place of the code
        const made = cameraViewerMade && cameraViewers.find(v => v.id === cameraViewerMade.id);
        if (made?.paired && !cameraViewerMade.paired) cameraViewerMade.paired = made.paired;
        if (!cameraViewerMade?.paired && before === JSON.stringify(cameraViewers)) return;
        drawCameraViewers();
    } catch (error) {
        const list = document.getElementById('camera-viewer-list');
        if (list && showErrors) list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function cameraViewerLink(params) {
    return `${location.origin}${location.pathname.replace(/[^/]*$/, '')}camera-view.php${params ? `?${new URLSearchParams(params)}` : ''}`;
}

function drawCameraViewers() {
    const list = document.getElementById('camera-viewer-list');
    const box = document.getElementById('camera-viewer-new');
    if (!list || !box) return;
    const cams = cameraList.filter(c => !c.view);
    const camName = id => cams.find(c => c.id === id)?.name || id;
    const time = t => new Date(t * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    list.innerHTML = cameraViewers.map(v => `
        <div class="camera-viewer-item">
            <div>
                <strong><i class="fas fa-tv"></i> ${escapeHtml(v.name)}</strong>
                <small>${v.cameras.map(id => escapeHtml(camName(id))).join(', ')}</small>
                <small>${v.paired ? `Paired ${time(v.paired)}${v.last_used ? ` · last watched ${time(v.last_used)}` : ''}${v.last_ip ? ` · ${escapeHtml(v.last_ip)}` : ''}`
                    : `Code waiting to be used · expires ${new Date(v.code_expires * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`}</small>
            </div>
            <button type="button" class="camera-privacy-btn" data-onclick="revokeCameraViewer(${v.id})">
                <i class="fas fa-trash"></i> ${v.paired ? 'Remove' : 'Cancel'}</button>
        </div>`).join('') || '<p class="camera-settings-note">No screens paired yet.</p>';

    const made = cameraViewerMade;
    box.innerHTML = made?.paired ? `
        <div class="camera-viewer-code">
            <div class="camera-viewer-paired"><i class="fas fa-circle-check"></i> ${escapeHtml(made.name)} is paired</div>
            <small>The code is used up. That screen now shows ${made.cameras.length === 1 ? 'the camera' : 'the cameras'} on its own.</small>
            <button type="button" class="camera-privacy-btn" data-onclick="cameraViewerDone()">Done</button>
        </div>` : made ? `
        <div class="camera-viewer-code">
            <div class="camera-viewer-code-value">${escapeHtml(made.code.replace(/(.{4})/, '$1 '))}</div>
            <small>Works once, until ${new Date(made.expires * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}.
                Open this link on the screen (or go to camera-view.php there and type the code):</small>
            <div class="camera-viewer-link">
                <input type="text" readonly value="${escapeHtml(cameraViewerLink({ code: made.code, ...(made.cameras.length === 1 ? { camera: made.cameras[0] } : {}) }))}" data-onclick="this.select()">
                <button type="button" class="camera-privacy-btn" data-onclick="copyCameraViewerLink(this)"><i class="fas fa-copy"></i> Copy</button>
            </div>
            <small>Later, on that screen: <code>camera-view.php?camera=driveway</code> shows one camera, <code>&amp;quality=sub</code>
                uses the small stream, <code>&amp;label=0</code> hides the name.</small>
            <button type="button" class="camera-privacy-btn" data-onclick="cameraViewerDone()">Done</button>
        </div>` : `
        <div class="camera-viewer-form">
            <input type="text" id="camera-viewer-name" maxlength="64" placeholder="Screen name, e.g. Kitchen tablet">
            <div class="camera-viewer-cams">${cams.map(c => `
                <label><input type="checkbox" value="${escapeHtml(c.id)}" checked> ${escapeHtml(c.name)}</label>`).join('')}</div>
            <button type="button" class="camera-privacy-btn show" data-onclick="makeCameraViewerCode()"><i class="fas fa-key"></i> Make a code</button>
        </div>`;
}

async function makeCameraViewerCode() {
    const name = document.getElementById('camera-viewer-name').value.trim();
    const cameras = [...document.querySelectorAll('.camera-viewer-cams input:checked')].map(cb => cb.value);
    try {
        const response = await apiFetch('camera-viewers', { method: 'POST', body: JSON.stringify({ name, cameras }) });
        if (!response.success) throw new Error(response.error || 'Failed');
        cameraViewerMade = { id: response.id, code: response.code, expires: response.expires, name, cameras };
        cameraViewers = response.viewers;
        drawCameraViewers();
    } catch (error) {
        showError('Dashboard code: ' + error.message);
    }
}

async function revokeCameraViewer(id) {
    const name = cameraViewers.find(v => v.id === id)?.name || 'this screen';
    if (!confirm(`Remove ${name}? That screen stops showing cameras straight away.`)) return;
    try {
        const response = await apiFetch('camera-viewers', { method: 'POST', body: JSON.stringify({ revoke: id }) });
        if (!response.success) throw new Error(response.error || 'Failed');
        cameraViewers = response.viewers;
        drawCameraViewers();
    } catch (error) {
        showError('Dashboard: ' + error.message);
    }
}

function copyCameraViewerLink(button) {
    const input = button.previousElementSibling;
    navigator.clipboard?.writeText(input.value).then(() => {
        button.innerHTML = '<i class="fas fa-check"></i> Copied';
        setTimeout(() => { button.innerHTML = '<i class="fas fa-copy"></i> Copy'; }, 1500);
    }).catch(() => { input.select(); document.execCommand?.('copy'); });
}

const CAMERA_PRIVACY_CHOICES = [[15, '15 min'], [60, '1 hour'], [240, '4 hours'], [0, 'Until off']];

function drawCameraPrivacy() {
    const list = document.getElementById('camera-privacy-list');
    if (!list) return;
    list.innerHTML = cameraList.filter(camera => !camera.view).map(camera => {
        const privacy = cameraPrivacy(camera.id);
        const id = escapeHtml(camera.id);
        return `
        <div class="camera-privacy-item${privacy ? ' on' : ''}">
            <div class="camera-privacy-name">
                <i class="fas ${privacy ? 'fa-eye-slash' : 'fa-eye'}"></i>
                <span>${escapeHtml(camera.name)}</span>
                <small>${privacy ? escapeHtml(cameraPrivacyText(privacy)) : 'Showing'}</small>
            </div>
            <div class="camera-privacy-buttons">
                ${privacy
                    ? `<button type="button" class="camera-privacy-btn show" data-onclick="setCameraPrivacy('${id}', null)"><i class="fas fa-eye"></i> Show again</button>`
                    : CAMERA_PRIVACY_CHOICES.map(([minutes, label]) =>
                        `<button type="button" class="camera-privacy-btn" data-onclick="setCameraPrivacy('${id}', ${minutes})">${label}</button>`).join('')}
            </div>
        </div>`;
    }).join('');
}

// minutes: hide for that long (0: until turned off); null: show again
async function setCameraPrivacy(id, minutes) {
    const list = document.getElementById('camera-privacy-list');
    list?.querySelectorAll('button').forEach(button => { button.disabled = true; });
    try {
        const response = await apiFetch('camera-privacy', {
            method: 'POST',
            body: JSON.stringify(minutes === null ? { camera: id, off: true } : { camera: id, minutes })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        // Shown here straight away; every page (this one too) gets it from the live update as well
        const was = new Map(cameraList.map(c => [c.id, Boolean(cameraPrivacy(c.id))]));
        cameraList.forEach(camera => { camera.privacy = response.privacy[camera.source || camera.id] || null; });
        cameraPrivacyChanged(was);
        refreshCameraRoomCards();
    } catch (error) {
        showError('Camera privacy: ' + error.message);
    }
    drawCameraPrivacy();
}

function drawCameraOrder() {
    const list = document.getElementById('camera-order-list');
    if (!list) return;
    list.innerHTML = cameraOrder.map((camera, i) => `
        <div class="room-order-item">
            <i class="fas fa-video room-order-icon"></i>
            <span class="room-order-name">${escapeHtml(camera.name)}</span>
            <button class="order-btn" data-onclick="moveCamera(${i}, -1)" ${i === 0 ? 'disabled' : ''} title="Move up">
                <i class="fas fa-arrow-up"></i>
            </button>
            <button class="order-btn" data-onclick="moveCamera(${i}, 1)" ${i === cameraOrder.length - 1 ? 'disabled' : ''} title="Move down">
                <i class="fas fa-arrow-down"></i>
            </button>
        </div>`).join('');
}

async function moveCamera(index, step) {
    const target = index + step;
    if (target < 0 || target >= cameraOrder.length) return;
    const previous = cameraOrder.slice();
    [cameraOrder[index], cameraOrder[target]] = [cameraOrder[target], cameraOrder[index]];
    drawCameraOrder();
    try {
        const response = await apiFetch('camera-order', {
            method: 'POST',
            body: JSON.stringify({ order: cameraOrder.map(camera => camera.id) })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save the order');
    } catch (error) {
        cameraOrder = previous;  // put it back as it was saved
        drawCameraOrder();
        showError('Camera order: ' + error.message);
    }
}

// Closing Camera Settings redraws the Cameras page in the new order
function closeCameraSettings() {
    document.getElementById('camera-settings-popup')?.remove();
    if (document.getElementById('cameras-popup').style.display === 'block') showCameras();
}

// Snapshots, for cameras that can't upload footage: the server saves one every few seconds (camera-snapshots.php).
// Pick a day and an hour, then scrub through it with the slider or play it as a time-lapse (on into the next hour).
let snapView = null;

// The snapshot viewer's buttons (data-onclick: js/actions.js can only reach functions, not snapView itself)
function stepSnapshot(delta) {
    pauseSnapshots();
    showSnapshot(snapView.index + delta);
}

function setSnapshotSpeed(value) {
    snapView.speed = +value;
}
const SNAP_SPEEDS = [5, 10, 20, 30, 60];  // frames a second when playing (an hour at 1 a second: 1 min at 60)

function snapUrl(extra) {
    return `camera-snapshots.php?${new URLSearchParams({ id: snapView.id, ...extra })}`;
}

async function showCameraSnapshots(id) {
    closeCameraSnapshots();
    const camera = cameraList.find(c => c.id === id);
    snapView = { id, days: [], day: null, hour: null, frames: [], index: 0, playing: false, timer: null, speed: 20 };
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'camera-snap-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-images"></i> ${escapeHtml(camera?.name || id)} snapshots</h3>
                <button data-onclick="closeCameraSnapshots()" class="close-popup-btn"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content camera-snap">
                <select id="camera-snap-day" aria-label="Day" data-onchange="selectSnapDay(this.value)"></select>
                <div class="camera-snap-hours" id="camera-snap-hours"></div>
                <div class="camera-snap-view">
                    <img id="camera-snap-img" alt="">
                    <div class="camera-snap-time" id="camera-snap-time">Loading…</div>
                </div>
                <input type="range" id="camera-snap-slider" min="0" max="0" value="0" aria-label="Time"
                       data-oninput="pauseSnapshots(); showSnapshot(+this.value)">
                <div class="camera-snap-controls">
                    <button type="button" data-onclick="stepSnapshot(-1)" title="Back"><i class="fas fa-backward-step"></i></button>
                    <button type="button" id="camera-snap-play" data-onclick="toggleSnapshots()" title="Play"><i class="fas fa-play"></i></button>
                    <button type="button" data-onclick="stepSnapshot(1)" title="Forward"><i class="fas fa-forward-step"></i></button>
                    <select id="camera-snap-speed" aria-label="Speed" data-onchange="setSnapshotSpeed(this.value)">
                        ${SNAP_SPEEDS.map(s => `<option value="${s}" ${s === 20 ? 'selected' : ''}>${s}×/s</option>`).join('')}
                    </select>
                    <button type="button" data-onclick="snapToLatest()" title="Latest"><i class="fas fa-clock-rotate-left fa-flip-horizontal"></i> Latest</button>
                    <a id="camera-snap-download" class="camera-snap-download" title="Save this snapshot"><i class="fas fa-download"></i></a>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.addEventListener('keydown', event => {
        if (event.target.tagName === 'SELECT') return;
        if (event.key === 'ArrowLeft') { pauseSnapshots(); showSnapshot(snapView.index - 1); event.preventDefault(); }
        if (event.key === 'ArrowRight') { pauseSnapshots(); showSnapshot(snapView.index + 1); event.preventDefault(); }
        if (event.key === ' ') { toggleSnapshots(); event.preventDefault(); }
    });
    await snapToLatest();
}

function closeCameraSnapshots() {
    if (snapView) clearTimeout(snapView.timer);
    document.getElementById('camera-snap-popup')?.remove();
    snapView = null;
}

// The newest snapshot (re-reading the days, so ones saved since opening are included)
async function snapToLatest() {
    pauseSnapshots();
    try {
        const data = await (await fetch(snapUrl({}), { cache: 'no-store' })).json();
        if (!data.success) throw new Error(data.error || 'Could not load the snapshots');
        snapView.days = data.days;
        const select = document.getElementById('camera-snap-day');
        select.innerHTML = data.days.map(d => `<option value="${d.day}">${escapeHtml(snapDayLabel(d.day))}</option>`).join('');
        if (!data.days.length) {
            document.getElementById('camera-snap-time').textContent = 'No snapshots yet: the first arrive within a few seconds';
            return;
        }
        const latest = data.days[0];
        const hours = Object.keys(latest.hours).sort();
        await selectSnapDay(latest.day, hours[hours.length - 1], 'last');
    } catch (error) {
        document.getElementById('camera-snap-time').textContent = error.message;
    }
}

function snapDayLabel(day) {
    const date = new Date(`${day}T12:00:00`);
    const today = new Date().toDateString() === date.toDateString();
    return today ? 'Today' : date.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
}

function snapHourLabel(hour) {
    const h = +hour;
    return `${h % 12 || 12}${h < 12 ? 'a' : 'p'}`;
}

// A day: its hour buttons, then the given hour (or its first)
async function selectSnapDay(day, hour = null, at = 'first') {
    pauseSnapshots();
    const info = snapView.days.find(d => d.day === day);
    if (!info) return;
    snapView.day = day;
    document.getElementById('camera-snap-day').value = day;
    const hours = Object.keys(info.hours).sort();
    document.getElementById('camera-snap-hours').innerHTML = Array.from({ length: 24 }, (_, h) => {
        const hh = String(h).padStart(2, '0');
        const count = info.hours[hh];
        return `<button type="button" data-hour="${hh}" ${count ? '' : 'disabled'} title="${count ? `${count} snapshots` : 'None'}"
                    data-onclick="selectSnapHour('${hh}')">${snapHourLabel(hh)}</button>`;
    }).join('');
    await selectSnapHour(hour && info.hours[hour] ? hour : hours[0], at);
}

// An hour: its snapshot times, showing the first (or last)
async function selectSnapHour(hour, at = 'first') {
    pauseSnapshots();
    snapView.hour = hour;
    document.querySelectorAll('#camera-snap-hours button').forEach(b => b.classList.toggle('active', b.dataset.hour === hour));
    const data = await (await fetch(snapUrl({ day: snapView.day, hour }), { cache: 'no-store' })).json();
    snapView.frames = data.frames || [];
    const slider = document.getElementById('camera-snap-slider');
    slider.max = Math.max(0, snapView.frames.length - 1);
    showSnapshot(at === 'last' ? snapView.frames.length - 1 : 0);
}

function showSnapshot(index) {
    if (!snapView || !snapView.frames.length) return;
    snapView.index = Math.max(0, Math.min(snapView.frames.length - 1, index));
    const frame = snapView.frames[snapView.index];
    document.getElementById('camera-snap-img').src = snapUrl({ day: snapView.day, hour: snapView.hour, frame });
    document.getElementById('camera-snap-slider').value = snapView.index;
    const when = new Date(`${snapView.day}T${frame.slice(0, 2)}:${frame.slice(2, 4)}:${frame.slice(4, 6)}`);
    document.getElementById('camera-snap-time').textContent =
        `${snapDayLabel(snapView.day)}, ${when.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' })}`;
    document.getElementById('camera-snap-download').href = snapUrl({ day: snapView.day, hour: snapView.hour, frame, download: 1 });
}

// Play: each frame once the last has loaded (no flicker), at the chosen speed; at the end of the hour, on into the
// day's next hour that has snapshots
function toggleSnapshots() {
    if (snapView.playing) return pauseSnapshots();
    snapView.playing = true;
    document.getElementById('camera-snap-play').innerHTML = '<i class="fas fa-pause"></i>';
    if (snapView.index >= snapView.frames.length - 1) showSnapshot(0);
    stepSnapshots();
}

function stepSnapshots() {
    if (!snapView?.playing) return;
    const img = document.getElementById('camera-snap-img');
    const next = async () => {
        if (!snapView?.playing) return;
        if (snapView.index < snapView.frames.length - 1) {
            showSnapshot(snapView.index + 1);
        } else {
            const hours = Object.keys(snapView.days.find(d => d.day === snapView.day)?.hours || {}).sort();
            const later = hours.find(h => h > snapView.hour);
            if (!later) return pauseSnapshots();
            await selectSnapHour(later);
            snapView.playing = true;
            document.getElementById('camera-snap-play').innerHTML = '<i class="fas fa-pause"></i>';
        }
        stepSnapshots();
    };
    const wait = () => { snapView.timer = setTimeout(next, 1000 / snapView.speed); };
    if (img.complete) wait(); else img.addEventListener('load', wait, { once: true }), img.addEventListener('error', wait, { once: true });
}

function pauseSnapshots() {
    if (!snapView) return;
    snapView.playing = false;
    clearTimeout(snapView.timer);
    const button = document.getElementById('camera-snap-play');
    if (button) button.innerHTML = '<i class="fas fa-play"></i>';
}

// The public demo's full-screen camera (shared/demo.php): its clip, bigger, with where the footage came from
function openDemoCameraViewer(camera) {
    document.getElementById('demo-camera-viewer')?.remove();
    const viewer = document.createElement('div');
    viewer.id = 'demo-camera-viewer';
    viewer.className = 'popup-overlay';
    viewer.style.display = 'block';
    viewer.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-video"></i> ${escapeHtml(camera.name)}</h3>
                <button type="button" class="close-popup-btn" aria-label="Close" data-onclick="this.closest('.popup-overlay').remove()"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <video src="${escapeHtml(camera.demo_video)}" poster="${escapeHtml(camera.demo_poster || '')}" autoplay muted loop playsinline
                       style="width: 100%; border-radius: 8px; background: #000"></video>
                <p class="camera-settings-note">Demo footage${camera.demo_credit ? `: ${escapeHtml(camera.demo_credit)}` : ''}. In a real home this is the camera's
                    live picture, with recordings and detections (Frigate).</p>
            </div>
        </div>`;
    viewer.addEventListener('click', event => { if (event.target === viewer) viewer.remove(); });
    document.body.appendChild(viewer);
}

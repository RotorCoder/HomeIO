// js/frigate.js - Footage: a camera's recordings from Frigate (Docker, /opt/frigate), through frigate.php.
//   Events     - what Frigate recognized (a person, car, dog, cat): a thumbnail each, tap to play its clip
//   Recordings - every stretch with motion, by day and hour, tap to play it
// Frigate records full-quality video with sound whenever there's motion (14 days; events 30 days).

const footage = { camera: null, tab: 'events', events: [], days: [], day: null, hour: null, loadingMore: false };

// Called from the footage panel's buttons (data-onclick: js/actions.js can only reach functions, not this object)
function selectFootageDay(day) {
    footage.day = day;
    footage.hour = null;
    renderFootageDays();
}

function footagePage(which) {
    if (footage[which]) footage[which]();
}

function frigateUrl(params) {
    return `frigate.php?${new URLSearchParams(params)}`;
}

async function frigateFetch(params) {
    const response = await fetch(frigateUrl(params), { credentials: 'same-origin' });
    const data = await response.json().catch(() => ({ success: false, error: 'Unexpected answer' }));
    if (!data.success) throw new Error(data.error || 'Failed to load footage');
    return data;
}

const FOOTAGE_LABELS = { person: 'Person', car: 'Car', dog: 'Dog', cat: 'Cat' };
const FOOTAGE_ICONS = { person: 'fa-person', car: 'fa-car-side', dog: 'fa-dog', cat: 'fa-cat' };

function footageTime(unix, withDay = true) {
    const d = new Date(unix * 1000);
    const today = new Date().toDateString() === d.toDateString();
    return (withDay && !today ? d.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' }) + ' ' : '')
        + d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
}

function footageLength(seconds) {
    seconds = Math.max(0, Math.round(seconds));
    return seconds < 60 ? `${seconds} s` : `${Math.floor(seconds / 60)} min${seconds % 60 ? ` ${seconds % 60} s` : ''}`;
}

function showCameraFootage(id) {
    const camera = cameraList.find(c => c.id === id);
    footage.camera = camera?.source || id;
    footage.events = [];
    document.getElementById('footage-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'footage-popup';
    popup.innerHTML = `
        <div class="popup-container footage-container">
            <div class="popup-header">
                <h3><i class="fas fa-film"></i> ${escapeHtml(camera?.name || id)} footage</h3>
                <button data-onclick="closeCameraFootage()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="config-tabs footage-tabs" role="tablist">
                    <button type="button" role="tab" data-tab="events" data-onclick="setFootageTab('events')"><i class="fas fa-person-walking"></i> Events</button>
                    <button type="button" role="tab" data-tab="recordings" data-onclick="setFootageTab('recordings')"><i class="fas fa-clock-rotate-left"></i> Recordings</button>
                </div>
                <div id="footage-body"></div>
                <small class="schedule-hint footage-hint">Frigate records full-quality video with sound whenever there's motion: kept 14 days,
                    or 30 days when a person, car or animal was seen.
                    ${camera?.frigate_ui && window.homeioUser?.is_admin && !window.homeioUser?.view_only ? `<a href="${escapeHtml(camera.frigate_ui)}" target="_blank" rel="noopener noreferrer">Open Frigate</a>
                    (its full recordings page: home network, admins only)` : ''}</small>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) closeCameraFootage();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    setFootageTab('events');
}

function closeCameraFootage() {
    closeFootagePlayer();
    document.getElementById('footage-popup')?.remove();
}

function setFootageTab(tab) {
    footage.tab = tab;
    document.querySelectorAll('#footage-popup .footage-tabs button').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
    const body = document.getElementById('footage-body');
    body.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    if (tab === 'events') loadFootageEvents(); else loadFootageDays();
}

// ---- Events
async function loadFootageEvents(more = false) {
    const body = document.getElementById('footage-body');
    try {
        const before = more && footage.events.length ? footage.events[footage.events.length - 1].start : null;
        const data = await frigateFetch({ action: 'events', camera: footage.camera, ...(before ? { before } : {}) });
        footage.events = more ? footage.events.concat(data.events) : data.events;
        if (!body || footage.tab !== 'events') return;
        if (!footage.events.length) {
            body.innerHTML = '<p class="tstat-note">Nothing recognized yet. Events appear here when Frigate sees a person, car or animal.</p>';
            return;
        }
        let html = '';
        let day = '';
        footage.events.forEach((e, i) => {
            const d = new Date(e.start * 1000);
            const label = d.toDateString() === new Date().toDateString() ? 'Today' : d.toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' });
            if (label !== day) {
                if (day) html += '</div>';
                html += `<h4 class="footage-day">${escapeHtml(label)}</h4><div class="footage-grid">`;
                day = label;
            }
            html += `
                <button type="button" class="footage-event" data-onclick="playFootageEvent(${i})">
                    <img loading="lazy" src="${frigateUrl({ action: 'thumb', id: e.id })}" alt="">
                    <span class="footage-event-info">
                        <span><i class="fas ${FOOTAGE_ICONS[e.label] || 'fa-eye'}"></i> ${escapeHtml(FOOTAGE_LABELS[e.label] || e.label)}${e.sub_label ? ` · ${escapeHtml(e.sub_label)}` : ''}</span>
                        <small>${d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}${e.end ? ` · ${footageLength(e.end - e.start)}` : ' · now'}</small>
                    </span>
                </button>`;
        });
        html += '</div>';
        if (footage.events.length % 60 === 0) {
            html += `<button type="button" class="config-icon-reset footage-more" data-onclick="this.disabled = true; loadFootageEvents(true)">
                <i class="fas fa-angles-down"></i> Older events</button>`;
        }
        body.innerHTML = html;
    } catch (error) {
        if (body) body.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function playFootageEvent(index) {
    const e = footage.events[index];
    if (!e) return;
    openFootagePlayer({
        title: `${FOOTAGE_LABELS[e.label] || e.label} · ${footageTime(e.start)}`,
        src: frigateUrl({ action: 'clip', id: e.id }),
        poster: frigateUrl({ action: 'snapshot', id: e.id }),
        downloads: [
            ['Video', frigateUrl({ action: 'clip', id: e.id, download: 1 })],
            ['Picture', frigateUrl({ action: 'snapshot', id: e.id, download: 1 })]
        ],
        prev: index + 1 < footage.events.length ? () => playFootageEvent(index + 1) : null,
        next: index > 0 ? () => playFootageEvent(index - 1) : null
    });
}

// ---- Recordings by day and hour
async function loadFootageDays() {
    const body = document.getElementById('footage-body');
    try {
        const data = await frigateFetch({ action: 'days', camera: footage.camera });
        footage.days = (data.days || []).sort((a, b) => b.day.localeCompare(a.day));
        if (!body || footage.tab !== 'recordings') return;
        if (!footage.days.length) {
            body.innerHTML = '<p class="tstat-note">No recordings yet.</p>';
            return;
        }
        if (!footage.days.some(d => d.day === footage.day)) footage.day = footage.days[0].day;
        renderFootageDays();
    } catch (error) {
        if (body) body.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function renderFootageDays() {
    const body = document.getElementById('footage-body');
    const day = footage.days.find(d => d.day === footage.day);
    const dayLabel = d => new Date(`${d}T12:00:00`).toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
    const hourLabel = h => new Date(2000, 0, 1, Number(h)).toLocaleTimeString([], { hour: 'numeric' });
    const hours = [...(day?.hours || [])].sort((a, b) => b.hour.localeCompare(a.hour));
    body.innerHTML = `
        <div class="at-range footage-days" role="group" aria-label="Day">
            ${footage.days.map(d => `<button type="button" class="${d.day === footage.day ? 'active' : ''}"
                data-onclick="selectFootageDay('${d.day}')">${escapeHtml(dayLabel(d.day))}</button>`).join('')}
        </div>
        <div class="footage-hours">
            ${hours.map(h => `
                <button type="button" class="footage-hour ${footage.hour === h.hour ? 'active' : ''}" data-onclick="loadFootageHour('${h.hour}')">
                    <strong>${escapeHtml(hourLabel(h.hour))}</strong>
                    <small>${footageLength(h.duration || 0)} recorded${h.events ? ` · ${h.events} event${h.events === 1 ? '' : 's'}` : ''}</small>
                </button>`).join('')}
        </div>
        <div id="footage-stretches"></div>`;
    if (footage.hour) loadFootageHour(footage.hour);
}

async function loadFootageHour(hour) {
    footage.hour = hour;
    document.querySelectorAll('#footage-body .footage-hour').forEach(b => b.classList.toggle('active', b.getAttribute('data-onclick').includes(`'${hour}'`)));
    const box = document.getElementById('footage-stretches');
    box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    const start = new Date(`${footage.day}T${hour}:00:00`).getTime() / 1000;
    try {
        const data = await frigateFetch({ action: 'segments', camera: footage.camera, after: start, before: start + 3600 });
        footage.stretches = data.stretches;
        box.innerHTML = data.stretches.length ? `
            <div class="footage-stretches">${data.stretches.map((s, i) => `
                <button type="button" class="footage-stretch" data-onclick="playFootageStretch(${i})">
                    <i class="fas fa-play"></i>
                    <span>${escapeHtml(footageTime(s.start, false))}</span>
                    <small>${footageLength(s.end - s.start)}${s.objects ? ' · something seen' : ''}</small>
                </button>`).join('')}</div>`
            : '<p class="tstat-note">Nothing recorded in that hour.</p>';
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function playFootageStretch(index) {
    const s = footage.stretches?.[index];
    if (!s) return;
    const end = Math.min(s.end, s.start + 1800);  // a long stretch plays its first 30 minutes
    openFootagePlayer({
        title: `${footageTime(s.start)} · ${footageLength(end - s.start)}`,
        src: frigateUrl({ action: 'range', camera: footage.camera, start: s.start, end }),
        downloads: [['Video', frigateUrl({ action: 'range', camera: footage.camera, start: s.start, end, download: 1 })]],
        prev: index > 0 ? () => playFootageStretch(index - 1) : null,
        next: index + 1 < footage.stretches.length ? () => playFootageStretch(index + 1) : null
    });
}

// ---- Player, over the viewer
function openFootagePlayer({ title, src, poster = '', downloads = [], prev = null, next = null }) {
    closeFootagePlayer();
    footage.prev = prev;
    footage.next = next;
    const player = document.createElement('div');
    player.className = 'footage-player';
    player.id = 'footage-player';
    player.innerHTML = `
        <div class="footage-player-head">
            <span>${escapeHtml(title)}</span>
            <button type="button" class="close-popup-btn" data-onclick="closeFootagePlayer()" aria-label="Close"><i class="fas fa-times"></i></button>
        </div>
        <video controls autoplay playsinline preload="auto" ${poster ? `poster="${poster}"` : ''} src="${src}"></video>
        <div class="footage-player-actions">
            <button type="button" class="config-icon-reset" ${prev ? '' : 'disabled'} data-onclick="footagePage('prev')"><i class="fas fa-backward-step"></i> Older</button>
            ${downloads.map(([label, url]) => `<a class="config-icon-reset" href="${url}"><i class="fas fa-download"></i> ${escapeHtml(label)}</a>`).join('')}
            <button type="button" class="config-icon-reset" ${next ? '' : 'disabled'} data-onclick="footagePage('next')">Newer <i class="fas fa-forward-step"></i></button>
        </div>
        <small class="footage-player-note"></small>`;
    document.getElementById('footage-popup')?.appendChild(player);
    const video = player.querySelector('video');
    video.addEventListener('error', () => {
        player.querySelector('.footage-player-note').textContent =
            "This browser couldn't play the video (the Driveway records in H.265). Use Video to download it, or open it in Frigate.";
    });
}

function closeFootagePlayer() {
    const player = document.getElementById('footage-player');
    if (!player) return;
    const video = player.querySelector('video');
    video.pause();
    video.removeAttribute('src');
    video.load();  // drops the connection
    player.remove();
}

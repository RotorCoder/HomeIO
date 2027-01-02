// js/notifications.js - Configuration > Notifications (administrators), two tabs: Recent, the alerts sent lately (below),
// and Settings, who gets HomeIO's phone alerts and when. Each recipient is an ntfy topic that someone's ntfy app subscribes to, with the kinds of alert it gets (shared/notify.php
// NOTIFY_CATEGORIES). Changes save as they're made.

let notifyState = { recipients: [], categories: {}, defaultServer: 'https://ntfy.sh' };
let notifySaveTimer = null;

function showNotificationSettings() {
    showNotifications('settings');
}

async function startNotificationSettings() {
    document.getElementById('notify-settings-panel').innerHTML = `
                <p class="schedule-hint notify-intro">Alerts go to phones through the free <strong>ntfy</strong> app. Each person subscribes to their
                    own topic in the app (tap +, enter the topic); tick the alerts each one gets. Keep topics private: anyone who
                    knows one can read its alerts.</p>
                <div id="notify-list"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                <button type="button" class="config-icon-reset notify-add" data-onclick="addNotifyRecipient()">
                    <i class="fas fa-plus"></i> Add a person
                </button>
                <div class="notify-camera-alerts camera-alerts-box" id="notify-camera-alerts"></div>`;
    try {
        const response = await apiFetch('notify-recipients');
        if (!response.success) throw new Error(response.error || 'Failed to load notifications');
        notifyState = { recipients: response.recipients, categories: response.categories, defaultServer: response.default_server };
        loadCameraAlerts();
        renderNotifyRecipients();
    } catch (error) {
        document.getElementById('notify-list').innerHTML =
            `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function renderNotifyRecipients() {
    const list = document.getElementById('notify-list');
    if (!list) return;
    if (!notifyState.recipients.length) {
        list.innerHTML = '<p class="tstat-note">Nobody gets alerts yet. Add a person.</p>';
        return;
    }
    list.innerHTML = notifyState.recipients.map((r, i) => `
        <div class="notify-card${r.enabled ? '' : ' notify-off'}" data-index="${i}">
            <div class="notify-card-head">
                <input type="text" class="room-input notify-name" value="${escapeHtml(r.name)}" maxlength="40" placeholder="Name"
                       aria-label="Name" data-onchange="updateNotifyRecipient(${i}, 'name', this.value)">
                <label class="schedule-switch" title="Alerts on or off for this person">
                    <input type="checkbox" ${r.enabled ? 'checked' : ''} data-onchange="updateNotifyRecipient(${i}, 'enabled', this.checked)">
                    <span class="schedule-switch-track" aria-hidden="true"></span>
                </label>
            </div>
            <label class="notify-field">
                <span>Topic</span>
                <span class="notify-topic-row">
                    <input type="text" class="room-input notify-topic" value="${escapeHtml(r.topic)}" maxlength="64" spellcheck="false"
                           autocapitalize="off" data-onchange="updateNotifyRecipient(${i}, 'topic', this.value)">
                    <button type="button" class="config-icon-reset" title="Copy" data-onclick="copyNotifyTopic(${i}, this)"><i class="fas fa-copy"></i></button>
                    <button type="button" class="config-icon-reset" title="Make a new random topic" data-onclick="newNotifyTopic(${i})"><i class="fas fa-shuffle"></i></button>
                </span>
            </label>
            <label class="notify-field">
                <span>Server</span>
                <input type="text" class="room-input notify-server" value="${r.server && r.server !== notifyState.defaultServer ? escapeHtml(r.server) : ''}"
                       placeholder="${escapeHtml(notifyState.defaultServer.replace(/^https?:\/\//, ''))} (the usual)" spellcheck="false" autocapitalize="off"
                       data-onchange="updateNotifyRecipient(${i}, 'server', this.value)">
            </label>
            <div class="notify-categories">
                <span>Gets</span>
                ${Object.entries(notifyState.categories).map(([key, label]) => `
                    <label class="config-checkbox"><input type="checkbox" ${r.categories.includes(key) ? 'checked' : ''}
                        data-onchange="toggleNotifyCategory(${i}, '${key}', this.checked)"> ${escapeHtml(label)}</label>`).join('')}
            </div>
            <div class="notify-blackout">
                <span>Blackout</span>
                <span class="notify-blackout-times">
                    <input type="time" class="room-input notify-quiet-start" value="${escapeHtml(r.quiet_start || '')}" aria-label="Blackout from" data-onchange="setNotifyBlackout(${i}, this)">
                    to
                    <input type="time" class="room-input notify-quiet-end" value="${escapeHtml(r.quiet_end || '')}" aria-label="Blackout until" data-onchange="setNotifyBlackout(${i}, this)">
                    <button type="button" class="config-icon-reset notify-quiet-clear" data-onclick="clearNotifyBlackout(${i}, this)" ${r.quiet_start ? '' : 'hidden'}>Clear</button>
                </span>
                <label class="config-checkbox"><input type="checkbox" class="notify-quiet-urgent" ${r.quiet_urgent === false ? '' : 'checked'} data-onchange="setNotifyBlackout(${i}, this)">
                    Urgent alerts still come through (sump pump off or stuck on, power out, UPS battery nearly empty, a machine running too long)</label>
                <small class="schedule-hint">No alerts are sent between these times, every day. What was kept back is in the Recent tab.</small>
            </div>
            <div class="notify-actions">
                <button type="button" class="config-icon-reset" data-onclick="testNotifyRecipient(${i}, this)"><i class="fas fa-paper-plane"></i> Send a test</button>
                <button type="button" class="config-icon-reset notify-delete" data-onclick="deleteNotifyRecipient(${i})"><i class="fas fa-trash"></i> Remove</button>
                <span class="room-saved notify-test-status" aria-live="polite"></span>
            </div>
        </div>`).join('');
}

// A hard-to-guess topic name: ntfy.sh topics have no password, so the name is what keeps them private
function randomNotifyTopic() {
    const letters = 'abcdefghijkmnopqrstuvwxyz23456789';
    const bytes = crypto.getRandomValues(new Uint8Array(20));
    return 'homeio-' + Array.from(bytes, b => letters[b % letters.length]).join('');
}

function addNotifyRecipient() {
    notifyState.recipients.push({ id: '', name: 'New person', server: '', topic: randomNotifyTopic(), categories: [], enabled: true });
    renderNotifyRecipients();
    saveNotifyRecipients(true);
    const cards = document.querySelectorAll('#notify-list .notify-card');
    const name = cards[cards.length - 1]?.querySelector('.notify-name');
    if (name) { name.focus(); name.select(); }
}

function updateNotifyRecipient(index, field, value) {
    notifyState.recipients[index][field] = typeof value === 'string' ? value.trim() : value;
    if (field === 'enabled') document.querySelector(`.notify-card[data-index="${index}"]`)?.classList.toggle('notify-off', !value);
    saveNotifyRecipients();
}

function toggleNotifyCategory(index, key, on) {
    const categories = new Set(notifyState.recipients[index].categories);
    if (on) categories.add(key); else categories.delete(key);
    notifyState.recipients[index].categories = Object.keys(notifyState.categories).filter(k => categories.has(k));
    saveNotifyRecipients();
}

// Blackout hours: saved once both ends are set
function setNotifyBlackout(index, input) {
    const card = input.closest('.notify-card');
    const start = card.querySelector('.notify-quiet-start').value;
    const end = card.querySelector('.notify-quiet-end').value;
    card.querySelector('.notify-quiet-clear').hidden = !start && !end;
    if (Boolean(start) !== Boolean(end)) return;
    Object.assign(notifyState.recipients[index], { quiet_start: start, quiet_end: end, quiet_urgent: card.querySelector('.notify-quiet-urgent').checked });
    saveNotifyRecipients();
}

function clearNotifyBlackout(index, button) {
    const card = button.closest('.notify-card');
    card.querySelectorAll('.notify-quiet-start, .notify-quiet-end').forEach(input => { input.value = ''; });
    setNotifyBlackout(index, button);
}

function newNotifyTopic(index) {
    if (!confirm('Make a new topic? Their ntfy app will need to subscribe to the new one.')) return;
    notifyState.recipients[index].topic = randomNotifyTopic();
    renderNotifyRecipients();
    saveNotifyRecipients(true);
}

async function copyNotifyTopic(index, button) {
    try {
        await navigator.clipboard.writeText(notifyState.recipients[index].topic);
        const status = button.closest('.notify-card').querySelector('.notify-test-status');
        status.textContent = 'Copied';
        setTimeout(() => { status.textContent = ''; }, 1500);
    } catch (e) {
        button.closest('.notify-topic-row').querySelector('input').select();
    }
}

function deleteNotifyRecipient(index) {
    const r = notifyState.recipients[index];
    if (!confirm(`Stop sending alerts to ${r.name}?`)) return;
    notifyState.recipients.splice(index, 1);
    renderNotifyRecipients();
    saveNotifyRecipients(true);
}

// Saves a moment after the last change (or now); the server checks each recipient and gives back ids for new ones
function saveNotifyRecipients(now = false) {
    clearTimeout(notifySaveTimer);
    return new Promise(resolve => {
        notifySaveTimer = setTimeout(async () => {
            try {
                const response = await apiFetch('notify-recipients', { method: 'POST', body: JSON.stringify({ recipients: notifyState.recipients }) });
                if (!response.success) throw new Error(response.error || 'Not saved');
                const before = JSON.stringify(notifyState.recipients.map(r => r.id));
                notifyState.recipients = response.recipients;
                if (before !== JSON.stringify(response.recipients.map(r => r.id))) renderNotifyRecipients();
                const saved = document.getElementById('notify-saved');
                if (saved) {
                    saved.textContent = 'Saved';
                    setTimeout(() => { saved.textContent = ''; }, 1500);
                }
                resolve(true);
            } catch (error) {
                showError('Notifications not saved: ' + error.message);
                resolve(false);
            }
        }, now ? 0 : 400);
    });
}

async function testNotifyRecipient(index, button) {
    const status = button.closest('.notify-card').querySelector('.notify-test-status');
    button.disabled = true;
    try {
        if (!(await saveNotifyRecipients(true))) return;  // the test goes to what's saved
        const id = notifyState.recipients[index]?.id;
        const response = await apiFetch('test-notification', { method: 'POST', body: JSON.stringify({ id }) });
        if (!response.success) throw new Error(response.error || 'Not sent');
        status.textContent = 'Sent';
        setTimeout(() => { status.textContent = ''; }, 2500);
    } catch (error) {
        showError('Test alert failed: ' + error.message);
    } finally {
        button.disabled = false;
    }
}

// ---- Camera alerts (Frigate, scripts/frigate_monitor.php): which objects on which camera alert anyone with Cameras
// ticked, and how long a camera stays quiet after an alert. Shown in two places, the same settings: Notifications >
// Settings and Camera Settings (each a .camera-alerts-box; data-where="cameras" for Camera Settings).
let cameraAlertState = null;

async function loadCameraAlerts() {
    const boxes = document.querySelectorAll('.camera-alerts-box');
    if (!boxes.length) return;
    try {
        const response = await apiFetch('camera-alerts');
        if (!response.success) throw new Error(response.error || 'Failed to load camera alerts');
        cameraAlertState = response;
        renderCameraAlerts();
    } catch (error) {
        boxes.forEach(box => { box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`; });
    }
}

// Every box showing them (except: the one just changed, left as the person set it)
function renderCameraAlerts(except = null) {
    if (!cameraAlertState) return;
    document.querySelectorAll('.camera-alerts-box').forEach(box => { if (box !== except) renderCameraAlertsBox(box); });
}

function renderCameraAlertsBox(box) {
    const { settings, cameras, frigate_running: running } = cameraAlertState;
    const names = { person: 'Person', car: 'Car', dog: 'Dog', cat: 'Cat' };
    const who = box.dataset.where === 'cameras'
        ? 'everyone with <strong>Cameras</strong> ticked in Notifications &gt; Settings'
        : 'everyone with <strong>Cameras</strong> ticked above';
    box.innerHTML = `
        <h4><i class="fas fa-video"></i> Camera alerts <span class="room-saved camera-alerts-saved" aria-live="polite"></span></h4>
        <p class="schedule-hint">Sent with a picture to ${who}, when Frigate recognizes:</p>
        ${running ? '' : '<p class="tstat-note">Frigate isn\'t answering right now, so the cameras can\'t be listed.</p>'}
        ${cameras.map(camera => `
            <div class="notify-camera">
                <span class="notify-camera-name">${escapeHtml(camera.name)}</span>
                <span class="laundry-remind-choices">
                    ${camera.labels.map(label => `
                        <label class="laundry-remind-choice"><input type="checkbox" data-camera="${escapeHtml(camera.id)}" value="${escapeHtml(label)}"
                            ${(settings.cameras[camera.id] || []).includes(label) ? 'checked' : ''} data-onchange="saveCameraAlerts(this)">
                            ${escapeHtml(names[label] || label)}</label>`).join('')}
                </span>
                ${cameraSnoozeHtml(camera.id)}
            </div>`).join('')}
        <div class="laundry-alert-row"><span>Then quiet for that camera</span>
            <select class="camera-alert-cooldown" data-onchange="saveCameraAlerts(this)">
                ${[0, 1, 2, 5, 10, 15, 30, 60].map(m => `<option value="${m}" ${settings.cooldown_minutes === m ? 'selected' : ''}>${m ? `${m} min` : 'Not at all'}</option>`).join('')}
            </select>
        </div>`;
}

// A camera's snooze: how long to quiet its alerts, or until when it is quiet, with Resume
function cameraSnoozeHtml(id) {
    const until = Number((cameraAlertState.snoozed || {})[id] || 0) * 1000;
    if (until > Date.now()) {
        const at = new Date(until);
        const when = at.toDateString() === new Date().toDateString() ? at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
            : at.toLocaleString([], { weekday: 'short', hour: 'numeric', minute: '2-digit' });
        return `<span class="camera-snooze on"><i class="fas fa-bell-slash"></i> Snoozed until ${escapeHtml(when)}
            <button type="button" class="config-icon-reset" data-onclick="snoozeCamera('${id}', 0)">Resume</button></span>`;
    }
    return `<select class="camera-snooze" aria-label="Snooze" data-onchange="if (this.value) snoozeCamera('${id}', this.value)">
        <option value="">Snooze…</option><option value="1">1 hour</option><option value="4">4 hours</option>
        <option value="8">8 hours</option><option value="morning">Until 7 AM</option></select>`;
}

async function snoozeCamera(id, value) {
    let until = 0;
    if (value === 'morning') {
        const at = new Date();
        at.setHours(7, 0, 0, 0);
        if (at.getTime() <= Date.now()) at.setDate(at.getDate() + 1);
        until = Math.floor(at.getTime() / 1000);
    } else if (value) {
        until = Math.floor(Date.now() / 1000) + Number(value) * 3600;
    }
    try {
        const response = await apiFetch('camera-alerts', { method: 'POST', body: JSON.stringify({ snooze: { camera: id, until } }) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        cameraAlertState.snoozed = response.snoozed;
        renderCameraAlerts();
    } catch (error) {
        showError('Snooze not saved: ' + error.message);
        renderCameraAlerts();
    }
}

async function saveCameraAlerts(control) {
    const box = control.closest('.camera-alerts-box');
    const cameras = {};
    cameraAlertState.cameras.forEach(camera => { cameras[camera.id] = []; });
    box.querySelectorAll('input[data-camera]:checked').forEach(cb => cameras[cb.dataset.camera].push(cb.value));
    try {
        const response = await apiFetch('camera-alerts', { method: 'POST',
            body: JSON.stringify({ cameras, cooldown_minutes: Number(box.querySelector('.camera-alert-cooldown').value) }) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        cameraAlertState.settings = response.settings;
        renderCameraAlerts(box);  // the other place shows the change too
        const saved = box.querySelector('.camera-alerts-saved');
        saved.textContent = 'Saved';
        setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        showError('Camera alerts not saved: ' + error.message);
    }
}


// ---- The Notifications page, and its Recent tab: the alerts sent lately, with who each went to, who had a blackout
// and who it failed for (shared/notify.php notificationLog, kept 90 days).
const NOTIFY_ICONS = { washer: 'fa-shirt', dryer: 'fa-wind', pump: 'fa-droplet', climate: 'fa-fire-flame-curved', cameras: 'fa-video',
                       system: 'fa-server', power: 'fa-bolt', security: 'fa-shield-halved' };
let notifyLog = { days: 7, category: '' };

function showNotifications(tab = 'recent') {
    document.getElementById('notifications-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'notifications-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-bell"></i> Notifications <span class="room-saved" id="notify-saved" aria-live="polite"></span></h3>
                <button data-onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="config-tabs" id="notify-tabs" role="tablist" aria-label="Notifications">
                    <button type="button" role="tab" data-tab="recent" data-onclick="setNotifyTab('recent')"><i class="fas fa-clock-rotate-left"></i> Recent</button>
                    <button type="button" role="tab" data-tab="settings" data-onclick="setNotifyTab('settings')"><i class="fas fa-gear"></i> Settings</button>
                </div>
                <div id="notify-recent-panel" class="activity-wrap" hidden>
                    <div class="time-row">
                        <div class="history-controls">
                            <div class="at-range" id="notify-log-range" role="group" aria-label="Time range">
                                ${[[1, '24 hours'], [7, '7 days'], [30, '30 days'], [90, '90 days']].map(([days, label]) =>
                                    `<button type="button" data-days="${days}" data-onclick="setNotifyLog('days', ${days})">${label}</button>`).join('')}
                            </div>
                            <select id="notify-log-category" class="room-input" aria-label="Kind" data-onchange="setNotifyLog('category', this.value)"><option value="">All kinds</option></select>
                        </div>
                        ${periodNavHtml('notify')}
                    </div>
                    <div id="notify-log-list"></div>
                </div>
                <div id="notify-settings-panel" class="notify-panel" hidden></div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    notifyLog = { days: 7, category: '' };
    resetPeriod('notify');
    setNotifyTab(tab);
}

// Each tab loads when first shown; Recent again each time, for alerts sent since
function setNotifyTab(tab) {
    document.querySelectorAll('#notify-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    ['recent', 'settings'].forEach(key => { document.getElementById(`notify-${key}-panel`).hidden = key !== tab; });
    const settings = document.getElementById('notify-settings-panel');
    if (tab === 'recent') loadNotificationLog();
    else if (!settings.dataset.loaded) {
        settings.dataset.loaded = '1';
        startNotificationSettings();
    }
}

function setNotifyLog(key, value) {
    notifyLog[key] = value;
    loadNotificationLog();
}

async function loadNotificationLog() {
    const list = document.getElementById('notify-log-list');
    if (!list) return;
    document.querySelectorAll('#notify-log-range button').forEach(b => b.classList.toggle('active', Number(b.dataset.days) === notifyLog.days));
    showPeriodNav('notify', notifyLog.days * 24, loadNotificationLog);
    const wanted = () => JSON.stringify(notifyLog) + periodQuery('notify', notifyLog.days * 24);
    const asked = wanted();
    try {
        const response = await apiFetch(`notification-log?days=${notifyLog.days}${periodQuery('notify', notifyLog.days * 24)}${notifyLog.category ? `&category=${encodeURIComponent(notifyLog.category)}` : ''}`);
        if (asked !== wanted()) return;  // another choice since
        if (!response.success) throw new Error(response.error || 'Failed to load notifications');
        const select = document.getElementById('notify-log-category');
        if (select.options.length === 1) {
            select.insertAdjacentHTML('beforeend', Object.entries(response.categories).map(([key, label]) =>
                `<option value="${escapeHtml(key)}">${escapeHtml(label.split(' (')[0])}</option>`).join(''));
        }
        list.innerHTML = notificationLogHtml(response);
    } catch (error) {
        list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function notificationLogHtml({ entries, limit }) {
    if (!entries.length) return '<div class="login-all-clear">No notifications in this period.</div>';
    const names = (entry, result) => entry.recipients.filter(r => r.result === result).map(r => escapeHtml(r.name)).join(', ');
    let html = '';
    let day = '';
    entries.forEach(entry => {
        const at = parseLocalTimestamp(entry.at);
        const label = activityDayLabel(at);  // js/activity.js
        if (label !== day) html += `${day ? '</div>' : ''}<h4 class="activity-day">${escapeHtml(day = label)}</h4><div class="activity-group">`;
        const sent = names(entry, 'sent'), blackout = names(entry, 'blackout'), failed = names(entry, 'failed');
        const status = [sent && `<span class="notify-sent"><i class="fas fa-check"></i> ${sent}</span>`,
            blackout && `<span class="notify-held"><i class="fas fa-moon"></i> Blackout: ${blackout}</span>`,
            failed && `<span class="notify-failed"><i class="fas fa-triangle-exclamation"></i> Failed: ${failed}</span>`].filter(Boolean).join('')
            || '<span class="notify-held">Nobody gets these</span>';
        html += `
            <div class="activity-row notify-log-row${entry.priority >= 5 ? ' urgent' : ''}">
                <span class="activity-time">${at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</span>
                <i class="fas ${NOTIFY_ICONS[entry.category] || 'fa-bell'} activity-source-icon"></i>
                <span class="notify-log-text">
                    <strong>${escapeHtml(entry.title)}</strong>
                    <span>${escapeHtml(entry.message)}${entry.picture ? ' <i class="fas fa-image" title="Sent with a picture"></i>' : ''}</span>
                    <small>${status}</small>
                </span>
            </div>`;
    });
    return `${html}</div>${entries.length >= limit ? `<p class="tstat-note">Showing the latest ${limit}.</p>` : ''}`;
}

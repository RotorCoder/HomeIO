// js/notifications.js - Configuration > Notifications (administrators): who gets HomeIO's phone alerts. Each recipient
// is an ntfy topic that someone's ntfy app subscribes to, with the kinds of alert it gets (shared/notify.php
// NOTIFY_CATEGORIES). Changes save as they're made.

let notifyState = { recipients: [], categories: {}, defaultServer: 'https://ntfy.sh' };
let notifySaveTimer = null;

async function showNotificationSettings() {
    document.getElementById('notify-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'notify-popup';
    popup.innerHTML = `
        <div class="popup-container notify-container">
            <div class="popup-header">
                <h3><i class="fas fa-bell"></i> Notifications <span class="room-saved" id="notify-saved" aria-live="polite"></span></h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <p class="schedule-hint notify-intro">Alerts go to phones through the free <strong>ntfy</strong> app. Each person subscribes to their
                    own topic in the app (tap +, enter the topic); tick the alerts each one gets. Keep topics private: anyone who
                    knows one can read its alerts.</p>
                <div id="notify-list"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                <button type="button" class="config-icon-reset notify-add" onclick="addNotifyRecipient()">
                    <i class="fas fa-plus"></i> Add a person
                </button>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) popup.remove();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    try {
        const response = await apiFetch('notify-recipients');
        if (!response.success) throw new Error(response.error || 'Failed to load notifications');
        notifyState = { recipients: response.recipients, categories: response.categories, defaultServer: response.default_server };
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
                       aria-label="Name" onchange="updateNotifyRecipient(${i}, 'name', this.value)">
                <label class="schedule-switch" title="Alerts on or off for this person">
                    <input type="checkbox" ${r.enabled ? 'checked' : ''} onchange="updateNotifyRecipient(${i}, 'enabled', this.checked)">
                    <span class="schedule-switch-track" aria-hidden="true"></span>
                </label>
            </div>
            <label class="notify-field">
                <span>Topic</span>
                <span class="notify-topic-row">
                    <input type="text" class="room-input notify-topic" value="${escapeHtml(r.topic)}" maxlength="64" spellcheck="false"
                           autocapitalize="off" onchange="updateNotifyRecipient(${i}, 'topic', this.value)">
                    <button type="button" class="config-icon-reset" title="Copy" onclick="copyNotifyTopic(${i}, this)"><i class="fas fa-copy"></i></button>
                    <button type="button" class="config-icon-reset" title="Make a new random topic" onclick="newNotifyTopic(${i})"><i class="fas fa-shuffle"></i></button>
                </span>
            </label>
            <label class="notify-field">
                <span>Server</span>
                <input type="text" class="room-input notify-server" value="${r.server && r.server !== notifyState.defaultServer ? escapeHtml(r.server) : ''}"
                       placeholder="${escapeHtml(notifyState.defaultServer.replace(/^https?:\/\//, ''))} (the usual)" spellcheck="false" autocapitalize="off"
                       onchange="updateNotifyRecipient(${i}, 'server', this.value)">
            </label>
            <div class="notify-categories">
                <span>Gets</span>
                ${Object.entries(notifyState.categories).map(([key, label]) => `
                    <label class="config-checkbox"><input type="checkbox" ${r.categories.includes(key) ? 'checked' : ''}
                        onchange="toggleNotifyCategory(${i}, '${key}', this.checked)"> ${escapeHtml(label)}</label>`).join('')}
            </div>
            <div class="notify-actions">
                <button type="button" class="config-icon-reset" onclick="testNotifyRecipient(${i}, this)"><i class="fas fa-paper-plane"></i> Send a test</button>
                <button type="button" class="config-icon-reset notify-delete" onclick="deleteNotifyRecipient(${i})"><i class="fas fa-trash"></i> Remove</button>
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

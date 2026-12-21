// js/laundry.js - The Washer & Dryer card: one card with a row per machine, each watched through a plug that
// measures power (shared/power.php works out running / done). The gear picks the plugs and the rooms.

let laundryCardData = { washer: null, dryer: null, rooms: [] };
let laundryDevices = [];   // the latest device list, for the rows and the editor

const LAUNDRY_ROLES = [
    { role: 'washer', label: 'Washer', icon: 'fa-washer-top' },  // drawn icons (js/custom-icons.js), animated by state
    { role: 'dryer', label: 'Dryer', icon: 'fa-dryer-front' }
];

function setLaundry(data) {
    if (data) laundryCardData = data;
}

function laundryPlug(role) {
    const id = laundryCardData[role];
    return id ? laundryDevices.find(device => device.device === id) || null : null;
}

// One half of the card: the machine's icon, name, state and a short detail. Tapping it opens the Washer & Dryer
// settings on that machine's tab (its power history and loads); for a switched-off plug it switches it back on, and
// with no plug chosen it opens Setup.
function laundryHalfHtml({ role, label, icon }) {
    const plug = laundryPlug(role);
    let status = { state: 'unset', text: 'Not set up', detail: 'Choose its plug' };
    let data = '';
    let action = "showLaundryEditor('setup')";
    if (plug) {
        const online = Boolean(plug.online);
        const plugOn = (plug.preferredPowerState || plug.powerState) === 'on';
        const appliance = plug.appliance || { type: role, state: 'idle', since: null, last_cycle: null };
        status = applianceCardStatus(appliance, online, plugOn);
        data = `data-appliance="${escapeHtml(JSON.stringify(appliance))}" data-online="${online ? 1 : 0}" data-plug-on="${plugOn ? 1 : 0}"`;
        // A switched-off plug can't tell when the machine runs, so a tap switches it back on (never off)
        action = online && !plugOn ? `sendCommand('device', '${plug.device}', 'turn', 'on')` : `showLaundryEditor('${role}')`;
    }
    return `
        <div class="laundry-half appliance-${status.state}" role="button" tabindex="0" data-role="${role}" ${data}
             data-onclick="${action}" data-onkeydown="laundryHalfKey(event, this)" title="${label}">
            ${plug ? energyBadge(plug) : ''}
            <span class="appliance-icon">${customIconHtml(icon, false)}</span>
            <span class="laundry-text">
                <strong>${label}</strong>
                <span class="laundry-state">${escapeHtml(status.text)}</span>
                <small class="laundry-detail">${escapeHtml(status.detail)}</small>
                <small class="laundry-detail laundry-left"${status.left ? '' : ' hidden'}>${escapeHtml(status.left || '')}</small>
            </span>
        </div>`;
}

function laundryHalfKey(event, half) {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        half.click();
    }
}

// Same size as a device card, washer on the left and dryer on the right. The hidden name and icon are what the
// room's card list shows; the gear (or a long press on a phone) opens the settings.
function laundryCardHtml() {
    return `
        <div id="laundry-card" class="device-card laundry-card">
            <div class="laundry-hidden" aria-hidden="true">
                <div class="device-icon"><i class="fa-solid fa-jug-detergent"></i></div>
                <div class="device-details"><h3>Washer &amp; Dryer</h3></div>
            </div>
            <div class="laundry-halves">${LAUNDRY_ROLES.map(laundryHalfHtml).join('')}</div>
            <button data-onclick="showLaundryEditor()" class="config-btn laundry-config" aria-label="Washer and dryer settings">
                <i class="fas fa-cog"></i>
            </button>
        </div>`;
}

// Called by handleDevicesUpdate after it redraws the room grids
function renderLaundryCards(devices) {
    laundryDevices = devices || laundryDevices;
    (laundryCardData.rooms || []).forEach(roomId => {
        document.getElementById(`room-${roomId}-devices`)?.insertAdjacentHTML('beforeend', laundryCardHtml());
    });
}

// Plugs that can watch a machine: those that measure power
function laundryPlugChoices() {
    const name = device => (device.preferredName || device.device_name || '').trim();
    return laundryDevices
        .filter(device => device.measures_power)
        .sort((a, b) => name(a).localeCompare(name(b), undefined, { numeric: true, sensitivity: 'base' }))
        .map(device => ({ id: device.device, name: name(device), online: Boolean(device.online), type: device.appliance?.type || null }));
}

// Settings, in tabs like a device's: Washer / Dryer (each plug's power history) / Alerts / Setup (which plugs, which
// rooms). Changes save as they're made. It opens on the tab asked for (a half of the card opens its machine), else
// the Washer (or Setup while no plugs are chosen).
function showLaundryEditor(tab = null) {
    document.getElementById('laundry-popup')?.remove();
    const plugs = laundryPlugChoices();
    const select = role => `
        <select id="laundry-${role}" class="laundry-select" data-setup="${role}">
            <option value="">No plug</option>
            ${plugs.map(plug => `<option value="${escapeHtml(plug.id)}" ${laundryCardData[role] === plug.id ? 'selected' : ''}>
                ${escapeHtml(plug.name)}${plug.online ? '' : ' (offline)'}${plug.type && laundryCardData[role] !== plug.id ? ` · now a ${escapeHtml(plug.type)}` : ''}
            </option>`).join('')}
        </select>`;
    // The plug's own "Show power draw on card" setting: its watts on this card and on the plug's own card
    const showPower = role => {
        const plug = laundryPlug(role);
        return `
        <label class="config-checkbox laundry-show-power-label">
            <input type="checkbox" class="laundry-show-power" data-role="${role}" ${plug && Number(plug.show_power) === 1 ? 'checked' : ''} ${plug ? '' : 'disabled'}>
            Show its power reading on cards
        </label>`;
    };
    const roomChoices = (rooms || []).filter(room => room.id !== 1).map(room => `
        <label class="config-checkbox">
            <input type="checkbox" value="${room.id}" ${(laundryCardData.rooms || []).map(Number).includes(Number(room.id)) ? 'checked' : ''}>
            ${escapeHtml(room.room_name)}
        </label>`).join('');

    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'laundry-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-jug-detergent"></i> Washer &amp; Dryer</h3>
                <button data-onclick="hideLaundryEditor()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="config-tabs" role="tablist" aria-label="Washer and dryer">
                    <button type="button" role="tab" data-tab="washer" data-onclick="setLaundryTab('washer')"><i class="fas fa-shirt"></i> Washer</button>
                    <button type="button" role="tab" data-tab="dryer" data-onclick="setLaundryTab('dryer')"><i class="fas fa-wind"></i> Dryer</button>
                    <button type="button" role="tab" data-tab="alerts" data-onclick="setLaundryTab('alerts')"><i class="fas fa-bell"></i> Alerts</button>
                    <button type="button" role="tab" data-tab="setup" data-onclick="setLaundryTab('setup')"><i class="fas fa-sliders"></i> Setup</button>
                </div>
                ${['washer', 'dryer'].map(role => `
                <div class="config-tab-panel" data-tab="${role}">
                    <div class="laundry-done-note" data-role="${role}" hidden></div>
                    <div class="config-tabs laundry-subtabs" role="tablist" aria-label="${role === 'washer' ? 'Washer' : 'Dryer'} history">
                        <button type="button" role="tab" data-view="activity" data-onclick="setLaundryView('activity')"><i class="fas fa-clock-rotate-left"></i> Activity</button>
                        <button type="button" role="tab" data-view="power" data-onclick="setLaundryView('power')"><i class="fas fa-bolt"></i> Power</button>
                    </div>
                    <div class="laundry-power" data-role="${role}"></div>
                </div>`).join('')}
                <div class="config-tab-panel" data-tab="alerts">
                    <div class="form-group laundry-alerts" id="laundry-alerts">
                        <div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>
                    </div>
                </div>
                <div class="config-tab-panel" data-tab="setup" id="laundry-setup">
                    <div class="form-group">
                        <label for="laundry-washer"><i class="fas fa-shirt"></i> Washer plug <span class="room-saved" id="laundry-setup-saved" aria-live="polite"></span></label>
                        ${select('washer')}
                        ${showPower('washer')}
                    </div>
                    <div class="form-group">
                        <label for="laundry-dryer"><i class="fas fa-wind"></i> Dryer plug</label>
                        ${select('dryer')}
                        ${showPower('dryer')}
                    </div>
                    ${plugs.length ? '' : '<p class="tstat-note">No plugs that measure power yet. Once your Kasa plugs are set up they appear here.</p>'}
                    <small class="schedule-hint">The chosen plugs watch the machines: Running while they draw power, Done once they stop.
                        A chosen plug's own settings (its Power tab's gear) fine-tune when it counts as running.</small>
                    <div class="form-group laundry-rooms">
                        <label>Show the card in</label>
                        <div class="checkbox-list" id="laundry-rooms">${roomChoices}</div>
                    </div>
                </div>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) hideLaundryEditor();
    });
    // Changes save straight away: plugs and rooms on Setup, everything on Alerts
    popup.querySelector('#laundry-setup').addEventListener('change', event =>
        event.target.matches('.laundry-show-power') ? saveLaundryShowPower(event.target) : saveLaundrySetup());
    popup.querySelector('#laundry-alerts').addEventListener('change', autoSaveLaundryAlerts);
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadLaundryAlerts();
    laundryView = 'activity';
    setLaundryTab(tab || (laundryCardData.washer ? 'washer' : laundryCardData.dryer ? 'dryer' : 'setup'));
}

// Washer and Dryer tabs each show Activity (Running / Idle over time, then each event) or Power; Activity first
let laundryView = 'activity';

function setLaundryView(view) {
    laundryView = view;
    const tab = document.querySelector('#laundry-popup .popup-content > .config-tabs button.active')?.dataset.tab;
    if (tab) setLaundryTab(tab);
}

function unmountLaundryViews(popup) {
    if (powerView && popup.contains(powerView.root)) unmountPowerView();
    if (typeof activityBox !== 'undefined' && activityBox && popup.contains(activityBox)) unmountActivityView();
}

function setLaundryTab(tab) {
    const popup = document.getElementById('laundry-popup');
    if (!popup) return;
    if (tab !== 'washer' && tab !== 'dryer') laundryView = 'activity';
    popup.querySelectorAll('.popup-content > .config-tabs button').forEach(button => {
        const on = button.dataset.tab === tab;
        button.classList.toggle('active', on);
        button.setAttribute('aria-selected', String(on));
    });
    popup.querySelectorAll('.config-tab-panel').forEach(panel => { panel.hidden = panel.dataset.tab !== tab; });
    // Only the machine tab showing draws its activity or power history
    unmountLaundryViews(popup);
    popup.querySelectorAll('.laundry-power').forEach(box => { box.innerHTML = ''; });
    if (tab === 'washer' || tab === 'dryer') {
        const panel = popup.querySelector(`.config-tab-panel[data-tab="${tab}"]`);
        const box = panel.querySelector('.laundry-power');
        const plug = laundryPlug(tab);
        panel.querySelector('.laundry-subtabs').hidden = !plug;
        showLaundryDoneNote(panel.querySelector('.laundry-done-note'), tab, plug);
        panel.querySelectorAll('.laundry-subtabs button').forEach(button => {
            const on = button.dataset.view === laundryView;
            button.classList.toggle('active', on);
            button.setAttribute('aria-selected', String(on));
        });
        if (plug && laundryView === 'activity') {
            mountActivityView(box, { type: 'device', id: plug.device, name: tab === 'washer' ? 'Washer' : 'Dryer', loads: true });
        } else if (plug) {
            mountPowerView(box, plug.device, 168);  // a week of loads
        } else {
            box.innerHTML = `<p class="config-tab-empty">No ${tab} plug chosen yet.
                <button type="button" class="config-icon-reset" data-onclick="setLaundryTab('setup')">Choose it in Setup</button></p>`;
        }
    }
}

// While a machine shows Done: a note with a button to clear it, for a load taken out that HomeIO couldn't tell was
// (a wash that won't go in the dryer, say)
function showLaundryDoneNote(note, role, plug) {
    const status = plug && plug.appliance
        ? applianceCardStatus(plug.appliance, Boolean(plug.online), (plug.preferredPowerState || plug.powerState) === 'on') : null;
    note.hidden = status?.state !== 'done';
    if (note.hidden) return;
    const machine = role === 'washer' ? 'washer' : 'dryer';
    note.innerHTML = `
        <span><i class="fas fa-circle-check"></i> Showing <strong>Done</strong> (${escapeHtml(status.detail)}).
            Took the load out already?</span>
        <button type="button" class="laundry-emptied-btn" data-onclick="markLaundryEmptied('${role}', this)">
            <i class="fas fa-box-open"></i> Mark ${machine} as emptied</button>`;
}

async function markLaundryEmptied(role, button) {
    button.disabled = true;
    try {
        const response = await apiFetch('laundry-emptied', { method: 'POST', body: JSON.stringify({ role }) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        const plug = laundryPlug(role);
        if (plug?.appliance) plug.appliance.unloaded = true;  // the card goes back to Idle now, not at the next update
        const note = button.closest('.laundry-done-note');
        note.innerHTML = `<span><i class="fas fa-check"></i> Marked as emptied. Reminders for this load stop.</span>`;
        setTimeout(() => { note.hidden = true; }, 2500);
        if (typeof autoUpdate === 'function') autoUpdate();
    } catch (error) {
        button.disabled = false;
        showError('Failed to mark as emptied: ' + error.message);
    }
}

function hideLaundryEditor() {
    const popup = document.getElementById('laundry-popup');
    if (popup) unmountLaundryViews(popup);
    popup?.remove();
}

async function saveLaundrySetup() {
    const body = {
        washer: document.getElementById('laundry-washer').value,
        dryer: document.getElementById('laundry-dryer').value,
        rooms: [...document.querySelectorAll('#laundry-rooms input:checked')].map(input => Number(input.value))
    };
    if (body.washer && body.washer === body.dryer) {
        showError('The washer and dryer need different plugs');
        return;
    }
    const saved = await saveLaundryCard(body);
    // the power reading switches follow the plugs now chosen
    document.querySelectorAll('#laundry-setup .laundry-show-power').forEach(box => {
        const plug = laundryPlug(box.dataset.role);
        box.disabled = !plug;
        box.checked = !!plug && Number(plug.show_power) === 1;
    });
    if (saved.success) {
        const note = document.getElementById('laundry-setup-saved');
        if (note) {
            note.textContent = 'Saved';
            setTimeout(() => { note.textContent = ''; }, 1500);
        }
    }
}

// Show or hide a machine's watts: the plug's show_power, so its own card follows too
async function saveLaundryShowPower(box) {
    const plug = laundryPlug(box.dataset.role);
    if (!plug) return;
    try {
        const response = await apiFetch('update-device-config', {
            method: 'POST',
            body: JSON.stringify({ device: plug.device, show_power: box.checked ? 1 : 0 })
        });
        if (!response.success) throw new Error(response.error || 'Not saved');
        plug.show_power = box.checked ? 1 : 0;
        const note = document.getElementById('laundry-setup-saved');
        if (note) {
            note.textContent = 'Saved';
            setTimeout(() => { note.textContent = ''; }, 1500);
        }
        if (typeof autoUpdate === 'function') autoUpdate();  // redraw the cards now
    } catch (error) {
        box.checked = !box.checked;
        showError('Failed to save: ' + error.message);
    }
}

async function autoSaveLaundryAlerts() {
    try {
        await saveLaundryAlerts();
        const note = document.getElementById('laundry-alerts-saved');
        if (note) {
            note.textContent = 'Saved';
            setTimeout(() => { note.textContent = ''; }, 1500);
        }
    } catch (error) {
        showError(error.message);
    }
}

// Phone alerts (ntfy, shared/notify.php): what to send, quiet hours, and where to subscribe
async function loadLaundryAlerts() {
    const container = document.getElementById('laundry-alerts');
    try {
        const response = await apiFetch('laundry-alerts');
        if (!response.success) throw new Error(response.error || 'Failed to load alerts');
        if (!document.getElementById('laundry-alerts')) return;
        container.innerHTML = laundryAlertsHtml(response.settings, response.recipients || [], response.lights || []);
        container.dataset.loaded = '1';
    } catch (error) {
        container.innerHTML = `<label><i class="fas fa-bell"></i> Phone alerts</label>
            <div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function laundryAlertsHtml(settings, recipients, lights = []) {
    const minutes = (id, value, choices) => `
        <select id="${id}">
            ${choices.map(m => `<option value="${m}" ${Number(value) === m ? 'selected' : ''}>${m ? formatApplianceMinutes(m) : 'Off'}</option>`).join('')}
            ${choices.includes(Number(value)) ? '' : `<option value="${Number(value)}" selected>${formatApplianceMinutes(Number(value))}</option>`}
        </select>`;
    const hour = h => new Date(2000, 0, 1, h).toLocaleTimeString([], { hour: 'numeric' });
    const hours = (id, value) => `
        <select id="${id}">
            <option value="">—</option>
            ${Array.from({ length: 24 }, (_, h) => `${String(h).padStart(2, '0')}:00`)
                .map(time => `<option value="${time}" ${value === time ? 'selected' : ''}>${hour(Number(time.slice(0, 2)))}</option>`).join('')}
        </select>`;
    const check = (id, on, label) => `
        <label class="config-checkbox"><input type="checkbox" id="${id}" ${on ? 'checked' : ''}> ${label}</label>`;
    return `
        <label><i class="fas fa-bell"></i> Phone alerts <span class="room-saved" id="laundry-alerts-saved" aria-live="polite"></span></label>
        ${check('alert-done', settings.done, 'When a load finishes')}
        ${check('alert-started', settings.started, 'When a load starts')}
        ${check('alert-plug', settings.plug_problem, 'If a plug is switched off (1 min) or offline (5 min)')}
        <div class="laundry-remind">
            <span>Clothes left in the washer or dryer: remind me after</span>
            <div class="laundry-remind-choices" id="alert-remind">
                ${[5, 10, 15, 20, 30, 45, 60, 90, 120, 180].map(m => `
                    <label class="laundry-remind-choice"><input type="checkbox" value="${m}" ${(settings.remind_minutes || []).includes(m) ? 'checked' : ''}>
                        ${formatApplianceMinutes(m)}</label>`).join('')}
            </div>
        </div>
        <div class="laundry-alert-row"><span>Washer running longer than</span>
            ${minutes('alert-long-washer', settings.long_washer_minutes, [0, 90, 120, 150, 180])}</div>
        <div class="laundry-alert-row"><span>Dryer running longer than</span>
            ${minutes('alert-long-dryer', settings.long_dryer_minutes, [0, 60, 75, 90, 120, 150])}</div>
        <div class="laundry-alert-row"><span>Door left open</span>
            ${minutes('alert-door', settings.door_minutes, [0, 5, 10, 15, 30, 60])}</div>
        <div class="laundry-alert-row"><span>Quiet hours</span>
            <span class="laundry-quiet">${hours('alert-quiet-start', settings.quiet_start)} to ${hours('alert-quiet-end', settings.quiet_end)}</span></div>
        <small class="schedule-hint">Nothing is sent in quiet hours except a machine running too long.</small>
        <div class="laundry-remind">
            <span>Turn these lights red while a load waits</span>
            <div class="checkbox-list" id="alert-lights">
                ${lights.map(light => `
                    <label class="config-checkbox"><input type="checkbox" value="${escapeHtml(light.id)}" ${(settings.lights || []).includes(light.id) ? 'checked' : ''}>
                        ${escapeHtml(light.name)}</label>`).join('') || '<small class="schedule-hint">No lights that can show a color.</small>'}
            </div>
        </div>
        <small class="schedule-hint">Red while the washer or dryer says Done; back to their own color (and off, if they were) once emptied.</small>
        <div class="laundry-ntfy">
            <small class="schedule-hint">${recipients.length
                ? 'Sent to ' + recipients.map(r => `<strong>${escapeHtml(r.name)}</strong>${r.washer && r.dryer ? '' : r.washer ? ' (washer only)' : ' (dryer only)'}`).join(', ') + '.'
                : 'Nobody gets washer or dryer alerts yet.'}
                Who gets which alerts is set in Configuration &gt; Notifications.</small>
            ${window.homeioUser?.is_admin ? `<button type="button" class="config-icon-reset" data-onclick="showNotificationSettings()"><i class="fas fa-bell"></i> Notifications</button>` : ''}
            ${recipients.length ? `<button type="button" class="config-icon-reset" data-onclick="sendTestNotification(this)"><i class="fas fa-paper-plane"></i> Send a test</button>` : ''}
            <span class="room-saved" id="laundry-test-status" aria-live="polite"></span>
        </div>`;
}

async function sendTestNotification(button) {
    const status = document.getElementById('laundry-test-status');
    button.disabled = true;
    try {
        const response = await apiFetch('test-notification', { method: 'POST', body: '{}' });
        if (!response.success) throw new Error(response.error || 'Not sent');
        status.textContent = 'Sent';
    } catch (error) {
        showError('Test alert failed: ' + error.message);
    } finally {
        button.disabled = false;
    }
}

async function saveLaundryAlerts() {
    if (!document.getElementById('laundry-alerts')?.dataset.loaded) return { success: true };
    const value = id => document.getElementById(id).value;
    const body = {
        done: document.getElementById('alert-done').checked,
        started: document.getElementById('alert-started').checked,
        plug_problem: document.getElementById('alert-plug').checked,
        remind_minutes: [...document.querySelectorAll('#alert-remind input:checked')].map(box => Number(box.value)),
        long_washer_minutes: Number(value('alert-long-washer')),
        long_dryer_minutes: Number(value('alert-long-dryer')),
        door_minutes: Number(value('alert-door')),
        quiet_start: value('alert-quiet-start'),
        quiet_end: value('alert-quiet-end'),
        lights: [...document.querySelectorAll('#alert-lights input:checked')].map(box => box.value)
    };
    if (Boolean(body.quiet_start) !== Boolean(body.quiet_end)) {
        // Half-picked quiet hours: save the rest now, the quiet hours once both ends are set
        delete body.quiet_start;
        delete body.quiet_end;
    }
    const response = await apiFetch('laundry-alerts', { method: 'POST', body: JSON.stringify(body) });
    if (!response.success) throw new Error(response.error || 'Failed to save the alerts');
    return response;
}

// Used by the editor and the room picker; returns the API response
async function saveLaundryCard(body) {
    try {
        const response = await apiFetch('laundry-card', { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Failed to save the Washer & Dryer card');
        laundryCardData = response.laundry;
        await loadInitialData();
        return response;
    } catch (error) {
        showError(error.message);
        return { success: false, error: error.message };
    }
}

// js/sensor-alerts.js - A sensor's Alerts tab (its history popup, and the thermostat's settings): phone alerts when a
// reading stays below or above a limit for so long, repeated while it does if wanted (shared/sensor_alerts.php). Saves on change. Temperatures are typed
// and shown in the person's unit (js/units.js) and kept in °F.

const SENSOR_ALERT_TIMES = [[0, 'Right away'], [5, '5 minutes'], [10, '10 minutes'], [15, '15 minutes'], [30, '30 minutes'], [45, '45 minutes'],
    [60, '1 hour'], [120, '2 hours'], [180, '3 hours'], [360, '6 hours'], [720, '12 hours'], [1440, '1 day']];
const SENSOR_ALERT_ICONS = { temperature: 'fa-temperature-half', humidity: 'fa-droplet', light: 'fa-sun', battery: 'fa-battery-half',
    signal: 'fa-signal', link: 'fa-wifi' };
const SENSOR_ALERT_REFRESH_MS = 10000;
let sensorAlertSaving = Promise.resolve();  // one save at a time, in the order they were made

// Someone who sees only some rooms can't set these, so gets no tab
function canSeeSensorAlerts() {
    return !window.homeioUser?.rooms;
}

function sensorAlertUnit(r) {
    return r.reading === 'temperature' ? tempUnitLabel() : r.unit;
}

// A limit or reading as shown: in the person's unit, to a tenth at most ('' for none)
function sensorAlertShown(r, value) {
    if (value === null || value === undefined) return '';
    return String(Math.round((r.reading === 'temperature' ? tempValue(value) : Number(value)) * 10) / 10);
}

// What was typed, as it's kept: °F
function sensorAlertTyped(reading, text) {
    if (text.trim() === '') return null;
    return reading === 'temperature' && tempUnitC() ? Number(text) * 9 / 5 + 32 : Number(text);
}

function sensorAlertStatusHtml(r, stale) {
    if (stale) return 'Not updating: no alerts until it is.';
    if (r.past) {
        const since = new Date(r.past.since * 1000);
        const when = since.toLocaleString([], { ...(since.toDateString() === new Date().toDateString() ? {} : { month: 'short', day: 'numeric' }), hour: 'numeric', minute: '2-digit' });
        return `<span class="sensor-alert-past"><i class="fas fa-triangle-exclamation"></i> Too ${r.past.side} since ${escapeHtml(when)}${r.past.sent ? ', alert sent' : ''}</span>`;
    }
    return r.low === null && r.high === null ? 'Off' : 'On';
}

function sensorAlertCardHtml(r, stale) {
    const off = window.homeioUser?.view_only ? 'disabled' : '';
    const unit = escapeHtml(sensorAlertUnit(r).trim());
    const field = (side, label) => `
                <label>${label}
                    <span class="sensor-alert-limit"><input type="number" class="room-input" data-side="${side}" step="any" ${off}
                        value="${sensorAlertShown(r, r[side])}" data-saved="${sensorAlertShown(r, r[side])}" placeholder="Off">${unit}</span>
                </label>`;
    const choices = (field, label, none, prefix) => `
                <label>${label}
                    <select class="room-input" data-field="${field}" ${off}>${(SENSOR_ALERT_TIMES.some(([m]) => m === r[field]) ? SENSOR_ALERT_TIMES
                        : [...SENSOR_ALERT_TIMES, [r[field], `${r[field]} minutes`]].sort((a, b) => a[0] - b[0])).map(([m, text]) =>
                            `<option value="${m}" ${m === r[field] ? 'selected' : ''}>${m === 0 ? none : prefix + text}</option>`).join('')}</select>
                </label>`;
    return `
        <div class="sensor-alert" data-reading="${r.reading}">
            <div class="sensor-alert-head">
                <span><i class="fas ${SENSOR_ALERT_ICONS[r.reading]}"></i> ${escapeHtml(r.label)} <span class="room-saved" aria-live="polite"></span></span>
                <span class="sensor-alert-now">${sensorAlertShown(r, r.value)}${escapeHtml(sensorAlertUnit(r))}</span>
            </div>
            <div class="sensor-alert-fields">
                ${field('low', 'Below')}
                ${r.low_only ? '' : field('high', 'Above')}
                ${choices('minutes', 'For', 'Right away', '')}
                ${choices('repeat', 'Send again', 'Only once', 'Every ')}
            </div>
            <small class="sensor-alert-status">${sensorAlertStatusHtml(r, stale)}</small>
        </div>`;
}

// Put a sensor's alerts in a box; a box already showing that sensor is only brought up to date
function mountSensorAlerts(box, sensor) {
    if (!box) return;
    if (box.dataset.sensor !== sensor) {
        box.dataset.sensor = sensor;
        box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    }
    if (!box.dataset.wired) {
        box.dataset.wired = '1';
        box.addEventListener('change', e => saveSensorAlert(box, e.target));
        const timer = setInterval(() => {
            if (!box.isConnected) clearInterval(timer);
            else if (!document.hidden && box.getClientRects().length) loadSensorAlerts(box);
        }, SENSOR_ALERT_REFRESH_MS);
    }
    loadSensorAlerts(box);
}

async function loadSensorAlerts(box) {
    const sensor = box.dataset.sensor;
    try {
        const response = await apiFetch(`sensor-alerts?sensor=${encodeURIComponent(sensor)}`);
        if (box.dataset.sensor !== sensor) return;  // another sensor was opened meanwhile
        if (!response.success) throw new Error(response.error || 'Failed to load alerts');
        showSensorAlerts(box, response);
    } catch (error) {
        console.error('Sensor alerts error:', error);
        if (box.dataset.sensor === sensor && !box.querySelector('.sensor-alert')) {
            box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
        }
    }
}

// The first time, all of it; after that only the readings now and their status, so nothing being typed is touched
function showSensorAlerts(box, data) {
    const shown = [...box.querySelectorAll('.sensor-alert')].map(card => card.dataset.reading).join();
    if (!shown || shown !== data.readings.map(r => r.reading).join()) {
        box.innerHTML = data.readings.length ? `
            <small class="schedule-hint">Sends a phone alert when a reading stays past a limit this long, and again once it's back to normal. Leave a limit empty to turn it off.</small>
            ${data.readings.map(r => sensorAlertCardHtml(r, data.stale)).join('')}
            <small class="schedule-hint">${data.configured ? 'Sent to everyone with Sensors ticked in Notifications.'
                : 'Nobody gets these yet: tick Sensors for someone in Configuration &gt; Notifications.'}</small>`
            : '<div class="login-all-clear">No readings to set alerts for.</div>';
        return;
    }
    data.readings.forEach(r => {
        const card = box.querySelector(`.sensor-alert[data-reading="${r.reading}"]`);
        card.querySelector('.sensor-alert-now').textContent = sensorAlertShown(r, r.value) + sensorAlertUnit(r);
        card.querySelector('.sensor-alert-status').innerHTML = sensorAlertStatusHtml(r, data.stale);
    });
}

function saveSensorAlert(box, changed) {
    const card = changed.closest('.sensor-alert');
    if (!card) return;
    const reading = card.dataset.reading;
    const sensor = box.dataset.sensor;
    const inputs = [...card.querySelectorAll('input[data-side]')];
    if (inputs.some(input => input.validity.badInput)) return showError('Enter a number');
    const body = { sensor, reading, low: null, high: null, minutes: Number(card.querySelector('[data-field="minutes"]').value),
                   repeat: Number(card.querySelector('[data-field="repeat"]').value) };
    inputs.forEach(input => { body[input.dataset.side] = sensorAlertTyped(reading, input.value); });
    const typed = inputs.map(input => input.value);
    sensorAlertSaving = sensorAlertSaving.then(async () => {
        try {
            const response = await apiFetch('sensor-alerts', { method: 'POST', body: JSON.stringify(body) });
            if (!response.success) throw new Error(response.error || 'Not saved');
            inputs.forEach((input, i) => { input.dataset.saved = typed[i]; });
            if (box.dataset.sensor !== sensor) return;
            showSensorAlerts(box, response);
            const saved = card.querySelector('.room-saved');
            saved.textContent = 'Saved';
            clearTimeout(saved.hideTimer);
            saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        } catch (error) {
            if (changed.matches('input')) changed.value = changed.dataset.saved;  // as it still is
            showError('Alert not saved: ' + error.message);
        }
    });
}

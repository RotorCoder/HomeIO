// js/thermostat.js - Sensi thermostat cards: shown like a device in rooms and All Devices,
// with a temperature picker, a fan toggle, a mode picker and a settings popup for its rooms

window.thermostats = [];
const THERMOSTAT_MODES = [['heat', 'Heat'], ['cool', 'Cool'], ['off', 'Off']];
const THERMOSTAT_RANGES = { heat: [62, 72], cool: [68, 78] };  // temperatures offered per mode (the API enforces the same)

function thermostatById(id) {
    return window.thermostats.find(t => t.id === id);
}

function setThermostats(list) {
    if (!Array.isArray(list)) return;
    // Its Activity tab is open: heating, the fan or a hold starting or ending shows there too (js/activity.js)
    const doing = () => {
        const t = typeof activityBox !== 'undefined' && activityBox && activityTarget?.type === 'thermostat' ? thermostatById(activityTarget.id) : null;
        return t ? [t.running, t.fan, t.hold, t.online].join() : null;
    };
    const before = doing();
    window.thermostats = list;
    if (before !== null && doing() !== before) setTimeout(() => { if (doing() !== null) loadActivityState(activityDays); }, 1000);
}

// The setpoint for the current mode, or null when there's no single one (off/auto)
function thermostatSetpoint(t) {
    if (t.mode === 'heat' || t.mode === 'aux') return t.heat_set;
    if (t.mode === 'cool') return t.cool_set;
    return null;
}

// The blower is moving air: fan set to On, or the system heating, cooling or running the fan
function thermostatFanSpinning(t) {
    return t.online && (t.fan === 'on' || ['heat', 'cool', 'fan'].includes(t.running));
}

// Minutes left on the fan timer, e.g. "29m"
function thermostatFanTimeLeft(until) {
    return `${Math.max(1, Math.ceil((until * 1000 - Date.now()) / 60000))}m`;
}

// Count the fan timers down between refreshes
setInterval(() => {
    document.querySelectorAll('.thermostat-fan-timer[data-fan-until]').forEach(timer => {
        timer.textContent = thermostatFanTimeLeft(Number(timer.dataset.fanUntil));
    });
}, 1000);

function thermostatModeLabel(t) {
    return { heat: 'Heat', cool: 'Cool', off: 'Off', auto: 'Auto', aux: 'Aux heat' }[t.mode] || '—';
}

// "Hold Until 6:00 AM" (when the hold ends) or "Hold" for a permanent one, while the schedule is overridden
function thermostatHoldNote(t) {
    if (t.hold === 'permanent') return 'Hold';
    if (t.hold !== 'temporary' || !t.hold_end) return '';
    const end = new Date(t.hold_end * 1000);
    return `Hold Until ${end.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
}

function thermostatStatus(t) {
    if (!t.connected) return 'Not connected to Sensi';
    if (!t.online) return 'Thermostat offline';
    if (t.running === 'heat') return 'Heating';
    if (t.running === 'cool') return 'Cooling';
    if (t.running === 'fan') return 'Fan running';
    return t.mode === 'off' ? 'Off' : 'Idle';
}

// Its temperature large with the humidity smaller beside it, on the right of the card like a thermostat-mode plug's
// reading (js/devices.js climateReadingHtml), the temperature in its comfort zone's color and the humidity by how near ideal it is; tapping it opens the history
function thermostatReadingHtml(t) {
    if (t.temp === null || t.temp === undefined) return '';
    const humidity = t.humidity === null || t.humidity === undefined ? ''
        : `<small class="card-climate-other"${humidityColorStyle(t.humidity)}>${Math.round(t.humidity)}%</small>`;
    return `<button type="button" class="card-climate-reading" data-mac="thermostat:${escapeHtml(t.id)}" data-name="${escapeHtml(t.name)}"
                title="${escapeHtml(t.name)} history" data-onclick="showRoomReadingHistory(this.dataset.mac, this.dataset.name)"><span${comfortColorStyle(t.temp)}>${tempText(t.temp)}</span>${humidity}</button>`;
}

// The card's icon: a flickering flame while heating, tiny falling snowflakes while cooling (animated in styles.css,
// still for people who ask for reduced motion), otherwise a thermometer in the given color
function thermostatIconHtml(t, usable, color) {
    if ((usable && t.running === 'heat') || (typeof ICON_DEMO !== 'undefined' && ICON_DEMO)) {  // ICON_DEMO: js/devices.js
        return '<i class="fas fa-2x fa-fire-flame-curved thermostat-icon thermostat-flame" title="Heating"></i>';
    }
    if (usable && t.running === 'cool') {
        return `<span class="thermostat-icon thermostat-snow" title="Cooling">${
            '<i class="fas fa-snowflake"></i>'.repeat(6)}</span>`;
    }
    return `<i class="fas fa-2x fa-temperature-half thermostat-icon" style="color: ${color}"></i>`;
}

function thermostatCardHtml(t) {
    const id = escapeHtml(t.id);
    const setpoint = thermostatSetpoint(t);
    const setpointLabel = setpoint !== null ? tempText(setpoint)
        : (t.mode === 'auto' ? `${Math.round(tempValue(t.heat_set))}–${tempText(t.cool_set)}` : '—');  // js/units.js
    const usable = t.online;
    // Icon red while heating, blue while cooling; white (the dark theme's text color, dark text on the light theme) when
    // set to heat or cool but the temperature doesn't call for it; grey like a device that's off when the system is off
    const iconColor = !usable ? 'var(--icon-offline)'
        : t.running === 'heat' ? '#dc2626' : t.running === 'cool' ? '#2563eb'
        : t.mode === 'off' ? 'var(--icon-off)' : 'var(--d-text, #374151)';
    return `
        <div class="device-card thermostat-card ${usable ? 'device-online' : 'device-offline'}" id="thermostat-${id}"
             data-running="${escapeHtml(t.running || 'idle')}">
            <div class="device-info">
                <div class="device-icon">${thermostatIconHtml(t, usable, iconColor)}</div>
                <div class="device-details">
                    <h3>${escapeHtml(t.name)}</h3>
                    <p class="device-status">${escapeHtml(thermostatStatus(t))}${thermostatReadingHtml(t)}</p>
                </div>
                <button data-onclick="showThermostatSettings('${id}')" class="config-btn" title="Settings">
                    <i class="fas fa-xl fa-cog"></i>
                </button>
            </div>
            <div class="device-controls device-controls-power">
                <button class="btn thermostat-setpoint" data-onclick="showThermostatTempPicker('${id}')"
                        ${setpoint !== null ? '' : 'disabled'} title="Set temperature">
                    <span>${setpointLabel}</span>
                    ${usable && thermostatHoldNote(t) ? `<small class="thermostat-hold">${escapeHtml(thermostatHoldNote(t))}</small>` : ''}
                </button>
                <button class="btn ${t.fan === 'on' ? 'active' : ''}" data-level="fan" data-onclick="toggleThermostatFan('${id}')"
                        title="Fan on or auto"><i class="fas fa-fan ${thermostatFanSpinning(t) ? 'fa-spin' : ''}"></i> ${t.fan === 'on' ? 'On' : 'Auto'}${t.fan === 'on' && t.fan_until ? ` <small class="thermostat-fan-timer" data-fan-until="${t.fan_until}">${thermostatFanTimeLeft(t.fan_until)}</small>` : ''}</button>
                <button class="btn" data-onclick="showThermostatModePicker('${id}')"
                        title="Mode">${escapeHtml(thermostatModeLabel(t))}</button>
            </div>
        </div>`;
}

// Called by handleDevicesUpdate after it redraws the room grids
function renderThermostatCards() {
    window.thermostats.forEach(t => {
        (t.rooms || []).forEach(roomId => {
            const grid = document.getElementById(`room-${roomId}-devices`);
            if (grid) grid.insertAdjacentHTML('beforeend', thermostatCardHtml(t));
        });
    });
}

function redrawThermostat(id) {
    const t = thermostatById(id);
    if (!t) return;
    document.querySelectorAll(`[id="thermostat-${CSS.escape(id)}"]`).forEach(card => {
        card.outerHTML = thermostatCardHtml(t);
    });
}

async function sendThermostatCommand(id, action, value) {
    const t = thermostatById(id);
    try {
        const response = await apiFetch('thermostat-command', {
            method: 'POST',
            body: JSON.stringify({ id, action, value })
        });
        if (!response.success) throw new Error(response.error || 'Command failed');
        if (t && !t.online) showPageNote(`${t.name} is offline. Your change is saved for when it's back.`);
        if (t) {
            if (action === 'mode') t.mode = value;
            if (action === 'fan') {
                t.fan = value;
                t.fan_until = value === 'on' ? Math.floor(Date.now() / 1000) + 30 * 60 : null;
            }
            if (action === 'setpoint') t[t.mode === 'cool' ? 'cool_set' : 'heat_set'] = value;
        }
    } catch (error) {
        showError('Thermostat: ' + error.message);
    }
    redrawThermostat(id);
}

async function resumeThermostatSchedule(id) {
    const t = thermostatById(id);
    try {
        const response = await apiFetch('thermostat-command', {
            method: 'POST',
            body: JSON.stringify({ id, action: 'resume', value: 'schedule' })
        });
        if (!response.success) throw new Error(response.error || 'Command failed');
        if (t) {
            t.hold = null;
            t.hold_end = null;
        }
    } catch (error) {
        showError('Thermostat: ' + error.message);
    }
    redrawThermostat(id);
}

function toggleThermostatFan(id) {
    const t = thermostatById(id);
    if (t) sendThermostatCommand(id, 'fan', t.fan === 'on' ? 'auto' : 'on');
}

// A small centered chooser; picking an option runs onPick and closes it. action ({ label, icon, run })
// adds a button above Cancel.
function showThermostatPicker(title, options, current, onPick, extraClass = '', action = null) {
    closeThermostatPicker();
    const picker = document.createElement('div');
    picker.id = 'thermostat-picker';
    picker.className = 'tstat-picker-backdrop';
    picker.innerHTML = `
        <div class="tstat-picker ${extraClass}" role="dialog" aria-label="${escapeHtml(title)}">
            <div class="tstat-picker-title">${escapeHtml(title)}</div>
            <div class="tstat-picker-options">
                ${options.map(([value, label]) => `
                    <button type="button" class="tstat-option ${String(value) === String(current) ? 'active' : ''}"
                            data-value="${escapeHtml(String(value))}">${escapeHtml(label)}</button>`).join('')}
            </div>
            ${action ? `<button type="button" class="tstat-picker-action"><i class="fas ${action.icon}"></i> ${escapeHtml(action.label)}</button>` : ''}
            <button type="button" class="tstat-picker-cancel">Cancel</button>
        </div>`;
    picker.addEventListener('click', event => {
        const option = event.target.closest('.tstat-option');
        if (option) {
            closeThermostatPicker();
            onPick(option.dataset.value);
        } else if (action && event.target.closest('.tstat-picker-action')) {
            closeThermostatPicker();
            action.run();
        } else if (event.target === picker || event.target.closest('.tstat-picker-cancel')) {
            closeThermostatPicker();
        }
    });
    document.body.appendChild(picker);
    picker.querySelector('.tstat-option.active')?.scrollIntoView({ block: 'center' });
}

function closeThermostatPicker() {
    document.getElementById('thermostat-picker')?.remove();
}

function showThermostatTempPicker(id) {
    const t = thermostatById(id);
    const current = t && thermostatSetpoint(t);
    if (current === null || current === undefined) return;
    const [low, high] = THERMOSTAT_RANGES[t.mode === 'cool' ? 'cool' : 'heat'];
    const options = [];
    for (let temp = low; temp <= high; temp++) {
        options.push([temp, tempUnitC() ? tempText(temp, 1) : `${temp}°`]);  // set in °F; shown in the person's unit
    }
    const verb = t.mode === 'cool' ? 'Cool to' : 'Heat to';
    // While a hold overrides the schedule, offer to end it (sent as Off, then the mode again)
    const resume = t.hold ? { label: 'Resume schedule', icon: 'fa-calendar-check', run: () => resumeThermostatSchedule(id) } : null;
    showThermostatPicker(verb, options, current, value => sendThermostatCommand(id, 'setpoint', Number(value)), 'tstat-picker-temps', resume);
}

function showThermostatModePicker(id) {
    const t = thermostatById(id);
    if (!t) return;
    showThermostatPicker('Mode', THERMOSTAT_MODES, t.mode, value => sendThermostatCommand(id, 'mode', value));
}

// Settings (from the ⚙ button, or tap and hold on phones): which rooms show the thermostat.
// Ticking a room saves straight away.
// Settings, in tabs like a device's: Activity / History / Efficiency / General (its rooms too); it opens on Activity
function showThermostatSettings(id) {
    const t = thermostatById(id);
    if (!t) return;
    document.getElementById('thermostat-settings')?.remove();
    const roomList = roomChoices(typeof rooms !== 'undefined' ? rooms : []);
    const tid = escapeHtml(t.id);
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'thermostat-settings';
    popup.dataset.id = t.id;
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-cog"></i> ${escapeHtml(t.name)}</h3>
                <button data-onclick="hideThermostatSettings()" class="close-popup-btn"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="config-tabs" role="tablist" aria-label="Settings">
                    <button type="button" role="tab" data-tab="activity" data-onclick="setThermostatTab('activity')"><i class="fas fa-clock-rotate-left"></i> Activity</button>
                    <button type="button" role="tab" data-tab="history" data-onclick="setThermostatTab('history')"><i class="fas fa-chart-line"></i> History</button>
                    <button type="button" role="tab" data-tab="efficiency" data-onclick="setThermostatTab('efficiency')"><i class="fas fa-gauge-high"></i> Efficiency</button>
                    ${canSeeSensorAlerts() ? `<button type="button" role="tab" data-tab="alerts" data-onclick="setThermostatTab('alerts')"><i class="fas fa-bell"></i> Alerts</button>` : ''}
                    <button type="button" role="tab" data-tab="general" data-onclick="setThermostatTab('general')"><i class="fas fa-sliders"></i> General</button>
                </div>
                <div id="thermostat-config-form">
                    <div class="config-tab-panel" data-tab="general" data-onchange="saveThermostatSettings('${tid}')">
                        <div class="form-group">
                            ${choiceButtonHtml({ label: 'Controls in', title: 'Rooms that show its controls', items: roomList, selected: t.rooms, list: 'rooms' })}
                            ${choiceButtonHtml({ label: 'Reading in', icon: 'fa-temperature-half', title: 'Rooms that show its reading', items: roomList, selected: t.sensor_rooms, list: 'reading' })}
                        </div>
                        <div class="form-group">
                            <label for="tstat-fan-timer">Fan On runs for <span class="room-saved" id="tstat-fan-saved" aria-live="polite"></span></label>
                            <select id="tstat-fan-timer" data-fan-timer>
                                ${[[15, '15 minutes'], [30, '30 minutes'], [45, '45 minutes'], [60, '1 hour'], [90, '1.5 hours'], [120, '2 hours'],
                                   [180, '3 hours'], [240, '4 hours'], [0, 'Until I switch it back to Auto']].map(([minutes, label]) =>
                                    `<option value="${minutes}" ${Number(t.fan_timer_minutes ?? 30) === minutes ? 'selected' : ''}>${label}</option>`).join('')}
                            </select>
                            <small class="schedule-hint">Then the fan goes back to Auto, whether it was switched on here, in the Sensi app or at the thermostat.</small>
                        </div>
                        <div class="form-group">
                            <label>Brand</label>
                            <div class="tstat-brand">Sensi${t.model ? ' · ' + escapeHtml(t.model) : ''}</div>
                        </div>
                        <p class="tstat-note">${t.connected ? `Last update from Sensi ${escapeHtml(formatLastSeen(parseLocalTimestamp(t.updated)))}` : 'The sensi-monitor service is not connected.'}</p>
                    </div>
                    <div class="config-tab-panel" data-tab="activity"><div class="tstat-activity-view"></div></div>
                    <div class="config-tab-panel" data-tab="efficiency"><div class="tstat-efficiency-view"></div></div>
                    <div class="config-tab-panel" data-tab="alerts"><div class="sensor-alerts tstat-alerts-view"></div></div>
                    <div class="config-tab-panel" data-tab="history"><div class="tstat-history-view"></div></div>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    setThermostatTab('activity');
}

function hideThermostatSettings() {
    const popup = document.getElementById('thermostat-settings');
    if (popup && typeof activityBox !== 'undefined' && activityBox && popup.contains(activityBox)) unmountActivityView();
    if (thermostatView && popup?.contains(thermostatView.root)) unmountThermostatHistory();
    unmountEfficiency();
    popup?.remove();
}

function setThermostatTab(tab) {
    const popup = document.getElementById('thermostat-settings');
    if (!popup) return;
    const t = thermostatById(popup.dataset.id);
    popup.querySelectorAll('.config-tabs button').forEach(button => {
        const on = button.dataset.tab === tab;
        button.classList.toggle('active', on);
        button.setAttribute('aria-selected', String(on));
    });
    popup.querySelectorAll('.config-tab-panel').forEach(panel => { panel.hidden = panel.dataset.tab !== tab; });
    // Only the tab showing draws (and checks for updates)
    const activityBoxHere = popup.querySelector('.tstat-activity-view');
    if (tab === 'activity') {
        mountActivityView(activityBoxHere, { type: 'thermostat', id: popup.dataset.id, name: t?.name || 'Thermostat' });
    } else if (activityBox === activityBoxHere) {
        unmountActivityView();
    }
    if (tab === 'efficiency') mountEfficiency(popup.querySelector('.tstat-efficiency-view'), popup.dataset.id);  // js/efficiency.js
    else unmountEfficiency();
    if (tab === 'alerts') mountSensorAlerts(popup.querySelector('.tstat-alerts-view'), `thermostat:${popup.dataset.id}`);  // js/sensor-alerts.js
    const historyBox = popup.querySelector('.tstat-history-view');
    if (tab === 'history') {
        mountThermostatHistory(historyBox, popup.dataset.id);
    } else if (thermostatView?.root === historyBox) {
        unmountThermostatHistory();
    }
}

async function saveThermostatSettings(id) {
    const popup = document.getElementById('thermostat-settings');
    const ticked = list => Array.from(popup.querySelectorAll(`.choice-list input[data-list="${list}"]:checked`)).map(cb => Number(cb.value));
    const rooms = ticked('rooms');
    const sensorRooms = ticked('reading');
    const fanTimer = Number(popup.querySelector('[data-fan-timer]')?.value ?? 30);
    try {
        const response = await apiFetch('thermostat-settings', {
            method: 'POST', body: JSON.stringify({ id, rooms, sensor_rooms: sensorRooms, fan_timer_minutes: fanTimer })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const t = thermostatById(id);
        if (t) {
            t.rooms = rooms;
            t.sensor_rooms = sensorRooms;
            t.fan_timer_minutes = fanTimer;
        }
        choiceSaved();
        // "Saved" beside whichever setting is showing
        const saved = popup.querySelector('.config-tab-panel:not([hidden]) .room-saved') || popup.querySelector('.room-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        checkForUpdates();  // the change shows through the normal refresh
    } catch (error) {
        showError('Thermostat: ' + error.message);
    }
}

// History chart: current and set temperature as lines, with shaded bands while heat or cool ran and a
// strip along the bottom while the fan ran. Built from sensi_history (one reading about every 30 s).
const THERMOSTAT_CHART_COLORS = {
    temp: '#f5b942',
    set: '#cfcfcf',
    heat: 'rgba(239, 68, 68, 0.22)',
    cool: 'rgba(59, 130, 246, 0.22)',
    fan: 'rgba(156, 163, 175, 0.7)'
};
let thermostatChart = null;
let thermostatChartData = { points: [], bucket: 60 };

const thermostatBandsPlugin = {
    id: 'thermostatBands',
    beforeDatasetsDraw(chart) {
        const { ctx, chartArea, scales: { x } } = chart;
        const { points, bucket } = thermostatChartData;
        const strip = 6;
        ctx.save();
        points.forEach(point => {
            const left = Math.max(x.getPixelForValue(point.t * 1000), chartArea.left);
            const right = Math.min(x.getPixelForValue((point.t + bucket) * 1000), chartArea.right);
            if (right <= left) return;
            if (point.heat || point.cool) {
                ctx.fillStyle = point.heat ? THERMOSTAT_CHART_COLORS.heat : THERMOSTAT_CHART_COLORS.cool;
                ctx.fillRect(left, chartArea.top, right - left, chartArea.bottom - chartArea.top - strip);
            }
            if (point.fan) {
                ctx.fillStyle = THERMOSTAT_CHART_COLORS.fan;
                ctx.fillRect(left, chartArea.bottom - strip, right - left, strip);
            }
        });
        ctx.restore();
    }
};

function formatRunTime(seconds) {
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes}m`;
    return `${Math.floor(minutes / 60)}h ${minutes % 60}m`;
}

let thermostatView = null;   // { root, id, hours }: the thermostat history showing now

// How long it ran and the average temperature, above the graph (blank until they're in, holding their place)
function thermostatSummaryHtml(s) {
    return `
        <div class="login-tile"><div class="login-tile-value">${formatRunTime(s.heat_seconds)}</div><div>Heat ran</div></div>
        <div class="login-tile"><div class="login-tile-value">${formatRunTime(s.cool_seconds)}</div><div>Cool ran</div></div>
        <div class="login-tile"><div class="login-tile-value">${formatRunTime(s.fan_seconds)}</div><div>Fan ran</div></div>
        <div class="login-tile"><div class="login-tile-value">${s.avg_temp !== null ? tempText(s.avg_temp) : '—'}</div><div>Avg temp</div></div>`;
}

function thermostatHistoryHtml(id) {
    return `
        <div class="tstat-history tsv-compact">
            <div class="time-row">
                <div class="history-controls">
                    <div class="at-range" role="group" aria-label="Time range">
                        ${[[1, '60 min'], [24, '24 hours'], [168, '7 days'], [720, '30 days'], [2160, '90 days'], [8760, '1 year']].map(([hours, label]) => `
                            <button type="button" class="login-range-btn" data-hours="${hours}" data-onclick="loadThermostatHistory('${escapeHtml(id)}', ${hours})">${label}</button>
                        `).join('')}
                    </div>
                </div>
                ${periodNavHtml('thermostat')}
            </div>
            <div class="login-summary tsv-summary stats-loading">${thermostatSummaryHtml({ heat_seconds: 0, cool_seconds: 0, fan_seconds: 0, avg_temp: null })}</div>
            <div class="tstat-history-chart"><canvas class="tsv-canvas"></canvas></div>
            <div class="tstat-history-legend">
                <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.temp}"></i> Temperature</span>
                <span><i class="tstat-swatch tstat-swatch-dashed"></i> Set temperature</span>
                <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.heat}"></i> Heating</span>
                <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.cool}"></i> Cooling</span>
                <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.fan}"></i> Fan running</span>
            </div>
            <p class="tstat-note tsv-note"></p>
        </div>`;
}

function mountThermostatHistory(container, id, hours = 24) {
    unmountThermostatHistory();
    resetPeriod('thermostat');
    container.innerHTML = thermostatHistoryHtml(id);
    thermostatView = { root: container, id, hours };
    loadThermostatHistory(id, hours);
}

function unmountThermostatHistory() {
    if (thermostatChart) thermostatChart.destroy();
    thermostatChart = null;
    if (thermostatView) thermostatView.root.innerHTML = '';
    thermostatView = null;
}

// The popup (from the Sensors menu's thermostat card)
function showThermostatHistory(id) {
    const t = thermostatById(id);
    document.getElementById('thermostat-history-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'thermostat-history-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-chart-line"></i> ${escapeHtml(t ? t.name : 'Thermostat')} History</h3>
                <button data-onclick="unmountThermostatHistory(); this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content"></div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    mountThermostatHistory(popup.querySelector('.popup-content'), id);
}

async function loadThermostatHistory(id, hours) {
    const view = thermostatView;
    if (!view) return;
    view.hours = hours;
    view.root.querySelectorAll('.login-range-btn').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.hours) === hours));
    showPeriodNav('thermostat', hours, h => loadThermostatHistory(id, h));
    const asked = periodQuery('thermostat', hours);
    const summary = view.root.querySelector('.tsv-summary');
    const note = view.root.querySelector('.tsv-note');
    try {
        const response = await apiFetch(`thermostat-history?id=${encodeURIComponent(id)}&hours=${hours}${asked}`);
        if (!response.success) throw new Error(response.error || 'Failed to load history');
        if (thermostatView !== view || view.hours !== hours || asked !== periodQuery('thermostat', hours)) return;  // closed or changed meanwhile
        const s = response.summary;
        summary.classList.remove('stats-loading');
        summary.innerHTML = thermostatSummaryHtml(s);
        const span = periodSpan('thermostat', hours);
        // (a chosen period: only when the recording began during it)
        note.textContent = s.since && span.chosen && parseLocalTimestamp(s.since) - span.start < 3600000 ? '' : s.since
            ? `Recorded since ${parseLocalTimestamp(s.since).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}.`
            : span.chosen ? 'No readings in this period.' : 'No readings yet.';
        view.root.querySelector('.tstat-history-legend').style.display = hours === 8760 ? 'none' : '';  // (its bars have their own)
        if (hours === 8760) {
            thermostatChart?.destroy();
            thermostatChart = thermostatYearChart(view.root.querySelector('.tsv-canvas'), response.months);  // js/year-history.js
            return;
        }
        thermostatChartData = { points: response.points, bucket: response.bucket };
        drawThermostatChart(hours);
    } catch (error) {
        console.error('Thermostat history error:', error);
        note.textContent = error.message;
    }
}

function drawThermostatChart(hours) {
    const canvas = thermostatView?.root.querySelector('.tsv-canvas');
    if (!canvas) return;
    if (thermostatChart) thermostatChart.destroy();
    const points = thermostatChartData.points;
    const ink = '#9e9e9e';
    const span = periodSpan('thermostat', hours);
    const series = field => points.map(p => ({ x: p.t * 1000, y: p[field] }));

    thermostatChart = new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            datasets: [
                {
                    label: 'Temperature',
                    data: series('temp'),
                    borderColor: THERMOSTAT_CHART_COLORS.temp,
                    backgroundColor: THERMOSTAT_CHART_COLORS.temp,
                    borderWidth: 2,
                    tension: 0.3,
                    pointRadius: 0,
                    pointHoverRadius: 3
                },
                {
                    label: 'Set temperature',
                    data: series('set_temp'),
                    borderColor: THERMOSTAT_CHART_COLORS.set,
                    backgroundColor: THERMOSTAT_CHART_COLORS.set,
                    borderWidth: 1.5,
                    borderDash: [5, 4],
                    stepped: true,
                    pointRadius: 0,
                    pointHoverRadius: 3,
                    spanGaps: true
                }
            ]
        },
        plugins: [thermostatBandsPlugin],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    min: span.start,
                    max: span.end,
                    time: { tooltipFormat: hours > 24 ? 'EEE MMM d h:mm a' : 'h:mm a' },
                    grid: { display: false },
                    ticks: {
                        color: ink,
                        maxRotation: 0,
                        autoSkipPadding: 16,
                        font: { size: 11 },
                        // Time scales pass the formatted label first; the timestamp is in ticks[index]
                        callback: (label, index, ticks) => {
                            const date = new Date(ticks[index].value);
                            return hours > 24
                                ? date.toLocaleDateString([], { month: 'numeric', day: 'numeric' })
                                : date.toLocaleTimeString([], hours > 1 ? { hour: 'numeric' } : { hour: 'numeric', minute: '2-digit' });
                        }
                    }
                },
                y: {
                    grace: 1,
                    grid: { color: 'rgba(158, 158, 158, 0.15)' },
                    ticks: { color: ink, font: { size: 11 }, precision: 0, callback: value => tempText(value, tempUnitC() ? 1 : 0) }
                }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: context => context.parsed.y === null ? null
                            : ` ${context.dataset.label}  ${tempText(context.parsed.y, 1)}`,
                        afterBody: items => {
                            const point = points[items[0].dataIndex];
                            if (!point) return [];
                            const running = [point.heat && 'Heating', point.cool && 'Cooling', point.fan && 'Fan'].filter(Boolean);
                            return [running.length ? `Running: ${running.join(', ')}` : 'Idle',
                                point.humidity !== null ? `Humidity: ${point.humidity}%` : ''].filter(Boolean);
                        }
                    }
                }
            }
        }
    });
}

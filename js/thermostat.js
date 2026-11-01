// js/thermostat.js - Sensi thermostat cards: shown like a device in rooms and All Devices,
// with a temperature picker, a fan toggle, a mode picker and a settings popup for its rooms

window.thermostats = [];
const THERMOSTAT_MODES = [['heat', 'Heat'], ['cool', 'Cool'], ['off', 'Off']];
const THERMOSTAT_RANGES = { heat: [62, 72], cool: [68, 78] };  // temperatures offered per mode (the API enforces the same)

function thermostatById(id) {
    return window.thermostats.find(t => t.id === id);
}

function setThermostats(list) {
    if (Array.isArray(list)) window.thermostats = list;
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
}, 15000);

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

function thermostatCardHtml(t) {
    const id = escapeHtml(t.id);
    const setpoint = thermostatSetpoint(t);
    const setpointLabel = setpoint !== null ? `${setpoint}°` : (t.mode === 'auto' ? `${t.heat_set}–${t.cool_set}°` : '—');
    const usable = t.online;
    return `
        <div class="device-card thermostat-card ${usable ? 'device-online' : 'device-offline'}" id="thermostat-${id}"
             data-running="${escapeHtml(t.running || 'idle')}">
            <div class="device-info">
                <div class="device-icon"><i class="fas fa-2x fa-temperature-half thermostat-icon"></i></div>
                <div class="device-details">
                    <h3>${escapeHtml(t.name)}</h3>
                    <p class="device-status">${Math.round(t.temp)}° · ${t.humidity}% · ${escapeHtml(thermostatStatus(t))}</p>
                </div>
                <button onclick="showThermostatSettings('${id}')" class="config-btn" title="Settings">
                    <i class="fas fa-xl fa-cog"></i>
                </button>
            </div>
            <div class="device-controls device-controls-power">
                <button class="btn thermostat-setpoint" onclick="showThermostatTempPicker('${id}')"
                        ${usable && setpoint !== null ? '' : 'disabled'} title="Set temperature">
                    <span>${setpointLabel}</span>
                    ${usable && thermostatHoldNote(t) ? `<small class="thermostat-hold">${escapeHtml(thermostatHoldNote(t))}</small>` : ''}
                </button>
                <button class="btn ${t.fan === 'on' ? 'active' : ''}" data-level="fan" onclick="toggleThermostatFan('${id}')"
                        ${usable ? '' : 'disabled'} title="Fan on or auto"><i class="fas fa-fan ${thermostatFanSpinning(t) ? 'fa-spin' : ''}"></i> ${t.fan === 'on' ? 'On' : 'Auto'}${t.fan === 'on' && t.fan_until ? ` <small class="thermostat-fan-timer" data-fan-until="${t.fan_until}">${thermostatFanTimeLeft(t.fan_until)}</small>` : ''}</button>
                <button class="btn" onclick="showThermostatModePicker('${id}')" ${usable ? '' : 'disabled'}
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
        options.push([temp, `${temp}°`]);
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
function showThermostatSettings(id) {
    const t = thermostatById(id);
    if (!t) return;
    const roomList = typeof rooms !== 'undefined' ? rooms : [];
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'thermostat-settings';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-cog"></i> ${escapeHtml(t.name)}</h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div id="thermostat-config-form" onchange="saveThermostatSettings('${escapeHtml(t.id)}')">
                    <div class="form-group">
                        <label>Brand</label>
                        <div class="tstat-brand">Sensi${t.model ? ' · ' + escapeHtml(t.model) : ''}</div>
                    </div>
                    <div class="form-group">
                        <label>Rooms <span class="room-saved" aria-live="polite"></span></label>
                        <div class="checkbox-list full-list">
                            ${roomList.filter(r => Number(r.id) !== 1).map(r => `
                            <div class="checkbox-item">
                                <input type="checkbox" id="tstat-room-${r.id}" value="${r.id}"
                                       ${(t.rooms || []).map(Number).includes(Number(r.id)) ? 'checked' : ''}>
                                <label for="tstat-room-${r.id}">${escapeHtml(r.room_name)}</label>
                            </div>`).join('')}
                        </div>
                    </div>
                    <button type="button" class="history-btn" onclick="showThermostatHistory('${escapeHtml(t.id)}')">
                        <i class="fas fa-chart-line"></i> History
                    </button>
                    <p class="tstat-note">${t.connected ? `Last update from Sensi ${escapeHtml(formatLastSeen(parseLocalTimestamp(t.updated)))}` : 'The sensi-monitor service is not connected.'}</p>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
}

async function saveThermostatSettings(id) {
    const popup = document.getElementById('thermostat-settings');
    const rooms = Array.from(popup.querySelectorAll('.checkbox-list input:checked')).map(cb => Number(cb.value));
    try {
        const response = await apiFetch('thermostat-settings', { method: 'POST', body: JSON.stringify({ id, rooms }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const t = thermostatById(id);
        if (t) t.rooms = rooms;
        const saved = popup.querySelector('.room-saved');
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
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="tstat-history">
                    <div class="history-controls">
                        <div class="at-range" role="group" aria-label="Time range">
                            ${[[24, '24 hours'], [168, '7 days'], [720, '30 days']].map(([hours, label]) => `
                                <button type="button" class="login-range-btn" data-hours="${hours}" onclick="loadThermostatHistory('${escapeHtml(id)}', ${hours})">${label}</button>
                            `).join('')}
                        </div>
                    </div>
                    <div class="login-summary" id="tstat-history-summary"></div>
                    <div class="tstat-history-chart"><canvas id="tstat-history-canvas"></canvas></div>
                    <div class="tstat-history-legend">
                        <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.temp}"></i> Temperature</span>
                        <span><i class="tstat-swatch tstat-swatch-dashed"></i> Set temperature</span>
                        <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.heat}"></i> Heating</span>
                        <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.cool}"></i> Cooling</span>
                        <span><i class="tstat-swatch" style="background:${THERMOSTAT_CHART_COLORS.fan}"></i> Fan running</span>
                    </div>
                    <p class="tstat-note" id="tstat-history-note"></p>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadThermostatHistory(id, 24);
}

async function loadThermostatHistory(id, hours) {
    document.querySelectorAll('#thermostat-history-popup .login-range-btn').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.hours) === hours));
    const summary = document.getElementById('tstat-history-summary');
    const note = document.getElementById('tstat-history-note');
    try {
        const response = await apiFetch(`thermostat-history?id=${encodeURIComponent(id)}&hours=${hours}`);
        if (!response.success) throw new Error(response.error || 'Failed to load history');
        thermostatChartData = { points: response.points, bucket: response.bucket };
        const s = response.summary;
        summary.innerHTML = `
            <div class="login-tile"><div class="login-tile-value">${formatRunTime(s.heat_seconds)}</div><div>Heat ran</div></div>
            <div class="login-tile"><div class="login-tile-value">${formatRunTime(s.cool_seconds)}</div><div>Cool ran</div></div>
            <div class="login-tile"><div class="login-tile-value">${formatRunTime(s.fan_seconds)}</div><div>Fan ran</div></div>
            <div class="login-tile"><div class="login-tile-value">${s.avg_temp !== null ? Math.round(s.avg_temp) + '°' : '—'}</div><div>Average temp</div></div>`;
        note.textContent = s.since
            ? `Recorded since ${parseLocalTimestamp(s.since).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}.`
            : 'No readings yet.';
        drawThermostatChart(hours);
    } catch (error) {
        console.error('Thermostat history error:', error);
        note.textContent = error.message;
    }
}

function drawThermostatChart(hours) {
    const canvas = document.getElementById('tstat-history-canvas');
    if (!canvas) return;
    if (thermostatChart) thermostatChart.destroy();
    const points = thermostatChartData.points;
    const ink = '#9e9e9e';
    const now = Date.now();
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
                    min: now - hours * 3600000,
                    max: now,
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
                                : date.toLocaleTimeString([], { hour: 'numeric' });
                        }
                    }
                },
                y: {
                    grace: 1,
                    grid: { color: 'rgba(158, 158, 158, 0.15)' },
                    ticks: { color: ink, font: { size: 11 }, callback: value => `${value}°` }
                }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: context => context.parsed.y === null ? null
                            : ` ${context.dataset.label}  ${context.parsed.y}°`,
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

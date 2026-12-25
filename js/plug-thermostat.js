// js/plug-thermostat.js - The card of a plug in thermostat mode (shared/climate.php), laid out like the Sensi
// thermostat's (js/thermostat.js): what it's doing beside its name, its sensor's reading, and three buttons - the
// temperature it keeps, its timer (where the Sensi has its fan) and its mode (Auto, On, Off). Drawn by
// js/devices.js createDeviceCard and kept current by updateDeviceUI.
const PLUG_MODES = [['auto', 'Auto'], ['on', 'On'], ['off', 'Off']];
const PLUG_WORKING = { heat: 'Heating', cool: 'Cooling', humidify: 'Humidifying', dehumidify: 'Drying' };
const PLUG_TIMER_ICONS = { heat: 'fa-fire-flame-curved', cool: 'fa-fan', humidify: 'fa-droplet', dehumidify: 'fa-droplet' };

// Offline (its outlet switched off at the wall), the mode is what it'll go back to when it has power (shared/device_resume.php)
function plugThermostatMode(id, powerState) {
    const { auto, resume } = plugClimates[id];
    return auto ? 'auto' : (deviceStates.get(id)?.online ? powerState : resume || powerState) === 'on' ? 'on' : 'off';
}

// A heater or humidifier works up to the high of its range, a cooler or dehumidifier down to its low: that's the number
// set (the difference that starts it again is in its settings)
function plugSetpoint(climate) {
    return { value: ['heat', 'humidify'].includes(climate.mode) ? climate.high : climate.low };
}

function plugSetText(climate, value) {
    return climate.measure === 'humidity' ? `${Math.round(value)}%` : tempText(value);
}

// "4:07", or "1:12:05" from an hour
function plugClock(seconds) {
    const minutes = Math.floor(seconds / 60), pad = n => String(n).padStart(2, '0');
    return `${minutes >= 60 ? `${Math.floor(minutes / 60)}:${pad(minutes % 60)}` : minutes}:${pad(seconds % 60)}`;
}

// Each second, on the cards of plugs that are resting or working (and once more as that ends)
const plugsCounting = new Set();
setInterval(() => {
    Object.entries(plugClimates).forEach(([id, climate]) => {
        const resting = climate.auto && climate.resting_until && parseLocalTimestamp(climate.resting_until) > Date.now();
        const counting = resting || climate.working_since;
        if (counting || plugsCounting.has(id)) refreshPlugThermostats(id);
        plugsCounting[counting ? 'add' : 'delete'](id);
    });
}, 1000);

function plugThermostatStatus(id, online, powerState) {
    const climate = plugClimates[id];
    if (!online) return offlineText(deviceStates.get(id));
    if (climate.auto && climate.stale) return 'Sensor not updating';
    if (climateIconState(id, powerState) === 'active') {
        // How long this run has been going, and the most it may (the run limit)
        const ran = climate.working_since ? Math.floor((Date.now() - parseLocalTimestamp(climate.working_since)) / 1000) : null;
        return PLUG_WORKING[climate.mode] + (ran === null || ran < 0 ? '' : ` · ${plugClock(ran)}${climate.run_minutes ? ` of ${climate.run_minutes} min` : ''}`);
    }
    const rest = climate.resting_until ? parseLocalTimestamp(climate.resting_until) : null;
    if (climate.auto && rest > Date.now()) return `Resting · ${plugClock(Math.max(0, Math.ceil((rest - Date.now()) / 1000)))} left`;
    if (climate.auto) return 'Idle';
    return powerState === 'on' ? 'On' : 'Off';
}

// The timer button: "Timer", or while one runs what it's running as and the minutes left, like the Sensi's fan
function plugTimerButtonHtml(id) {
    const climate = plugClimates[id];
    const icon = `<i class="fas ${PLUG_TIMER_ICONS[climate?.mode] || 'fa-hourglass-half'}"></i>`;
    const offAt = deviceTimers[`device:${id}`];
    const minutes = offAt ? Math.ceil((parseLocalTimestamp(offAt) - Date.now()) / 60000) : 0;
    if (minutes <= 0) return `${icon} Timer`;
    const left = minutes < 60 ? `${minutes}m` : `${Math.floor(minutes / 60)}h${minutes % 60 ? ` ${minutes % 60}m` : ''}`;
    return `${icon} ${climate?.auto ? 'Auto' : 'On'} <small class="thermostat-fan-timer">${left}</small>`;
}

function plugThermostatControlsHtml(id, online, powerState) {
    const climate = plugClimates[id];
    const set = plugSetpoint(climate);
    const device = escapeHtml(id);
    return `
        <button class="btn thermostat-setpoint" data-onclick="showPlugSetpointPicker('${device}')" title="Set ${climate.measure === 'humidity' ? 'humidity' : 'temperature'}">
            <span>${plugSetText(climate, set.value)}</span>
        </button>
        <button class="btn ${deviceTimers[`device:${id}`] ? 'active' : ''}" data-timer="1" data-level="timer" data-onclick="showPlugTimer('${device}')"
                title="Timer: on for a while, then off">${plugTimerButtonHtml(id)}</button>
        <button class="btn" data-mode="${plugThermostatMode(id, powerState)}" data-onclick="showPlugModePicker('${device}')"
                title="Mode">${PLUG_MODES.find(([key]) => key === plugThermostatMode(id, powerState))[1]}</button>`;
}

// Bring a card up to date without redrawing it (a power reading, a command just sent); only what changed is touched
function refreshPlugThermostat(card, id, online, powerState) {
    const status = card.querySelector('.plug-status');
    const text = plugThermostatStatus(id, online, powerState);
    if (status && status.textContent !== text) status.textContent = text;
    const controls = card.querySelector('.plug-thermostat-controls');
    const key = JSON.stringify([online, plugThermostatMode(id, powerState), plugSetpoint(plugClimates[id]), Boolean(deviceTimers[`device:${id}`])]);
    if (controls && controls.dataset.key !== key) {
        controls.innerHTML = plugThermostatControlsHtml(id, online, powerState);
        controls.dataset.key = key;
    }
}

function refreshPlugThermostats(id) {
    const state = deviceStates.get(id);
    if (!state || !plugClimates[id]) return;
    document.querySelectorAll(`[id="device-${CSS.escape(id)}"]:not([data-group-id])`).forEach(card =>
        refreshPlugThermostat(card, id, !!state.online, state.preferredPowerState));
}

function showPlugModePicker(id) {
    if (!plugClimates[id]) return;
    showThermostatPicker('Mode', PLUG_MODES, plugThermostatMode(id, deviceStates.get(id)?.preferredPowerState), mode =>
        mode === 'auto' ? sendCommand('device', id, 'auto', 'on') : sendCommand('device', id, 'turn', mode));
}

function showPlugTimer(id) {
    const card = document.getElementById(`device-${id}`);
    showTimerPopup('device', id, card?.querySelector('h3')?.textContent || 'Heater');
}

function showPlugSetpointPicker(id) {
    const climate = plugClimates[id];
    if (!climate) return;
    const humidity = climate.measure === 'humidity';
    const current = plugSetpoint(climate).value;
    const [low, high] = humidity ? [20, 80] : climate.mode === 'heat' ? [40, climate.heat_max ?? 85] : [60, 85];
    const values = new Set([current]);
    for (let value = low; value <= high; value += humidity ? 5 : 1) values.add(value);
    const options = [...values].sort((a, b) => a - b).map(value => [value, humidity ? `${value}%` : tempUnitC() ? tempText(value, 1) : `${value}°`]);
    const title = { heat: 'Heat to', cool: 'Cool to', humidify: 'Humidify to', dehumidify: 'Dry to' }[climate.mode];
    showThermostatPicker(title, options, current, value => setPlugSetpoint(id, Number(value)), 'tstat-picker-temps');
}

// The other end of the range moves with it (the server keeps the difference)
async function setPlugSetpoint(id, setpoint) {
    try {
        const response = await apiFetch('plug-climate', { method: 'POST', body: JSON.stringify({ device: id, setpoint }) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        if (plugClimates[id]) Object.assign(plugClimates[id], { low: response.climate.low, high: response.climate.high });
        refreshPlugThermostats(id);
        if (typeof checkForUpdates === 'function') checkForUpdates();
    } catch (error) {
        showError(error.message);
    }
}

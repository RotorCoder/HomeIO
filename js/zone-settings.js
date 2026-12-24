// js/zone-settings.js - Sensors > Config (administrators): where each temperature, humidity, battery and signal zone starts. One set for the
// house (shared/comfort_zones.php), used by the graphs, and to color readings on cards, room headers and the House Map
// (js/comfort-zones.js). Saves as it's changed, once every limit is higher than the one before it.
const ZONE_FIELDS = {
    temp: [['Cold', 'from', '59, 130, 246'], ['Cool', 'from', '6, 182, 212'], ['Comfortable', 'from', '34, 197, 94'],
           ['Warm', 'from', '249, 115, 22'], ['Hot', 'from', '239, 68, 68']],
    humidity: [['Dry', 'from', '249, 115, 22'], ['Slightly dry', 'from', '234, 179, 8'], ['Comfortable', 'from', '34, 197, 94'],
               ['Comfortable', 'up to', '34, 197, 94'], ['Slightly humid', 'up to', '234, 179, 8'], ['Humid', 'up to', '249, 115, 22']],
    battery: [['Fair', 'from', '230, 126, 34'], ['Good', 'from', '39, 174, 96']],
    signal: [['OK', 'from', '245, 158, 11'], ['Strong', 'from', '34, 197, 94']],
    wifi: [['OK', 'from', '245, 158, 11'], ['Strong', 'from', '34, 197, 94']],
    link: [['Fair', 'from', '245, 158, 11'], ['Good', 'from', '34, 197, 94']]
};
const ZONE_LABELS = { temp: '', humidity: 'Humidity: ', battery: 'Battery: ', signal: 'Bluetooth: ', wifi: 'Wi-Fi: ', link: 'Zigbee: ' };

function startZoneSettings() {
    const readOnly = window.homeioUser?.view_only ? 'disabled' : '';
    const swatch = rgb => `<i class="zone-swatch" style="background: rgb(${rgb})"></i>`;
    // (dBm are below zero: without inputmode, a phone's keyboard has the minus sign)
    const rows = (kind, unit, first, last) => `
        <div class="zone-row">${swatch(first[1])}<span>${first[0]}</span><small data-zone-edge="${kind}-first"></small></div>
        ${ZONE_FIELDS[kind].map(([name, word, rgb], i) => `
            <label class="zone-row">${swatch(rgb)}<span>${name}</span><small>${word}</small>
                <input type="number" class="room-input" step="1" ${unit === 'dBm' ? '' : 'inputmode="numeric" '}data-zone="${kind}" value="${comfortLimits[kind][i]}"
                       aria-label="${name} ${word}" data-onchange="saveZoneSettings()" ${readOnly}><small>${unit}</small></label>`).join('')}
        ${last ? `<div class="zone-row">${swatch(last[1])}<span>${last[0]}</span><small data-zone-edge="${kind}-last"></small></div>` : ''}`;
    document.getElementById('sensors-config-panel').innerHTML = `
        <p class="schedule-hint">The zones shade the temperature, humidity, battery and signal graphs, and color readings on cards, room headers and the House Map, for everyone.</p>
        <section class="zone-card"><h4><i class="fas fa-temperature-half"></i> Temperature</h4>${rows('temp', '°F', ['Freezing', '167, 139, 250'])}</section>
        <section class="zone-card"><h4><i class="fas fa-droplet"></i> Humidity</h4>${rows('humidity', '%', ['Very dry', '239, 68, 68'], ['Very humid', '239, 68, 68'])}</section>
        <section class="zone-card"><h4><i class="fas fa-battery-three-quarters"></i> Battery</h4>${rows('battery', '%', ['Low', '231, 76, 60'])}</section>
        <section class="zone-card"><h4><i class="fas fa-signal"></i> Signal</h4>
            <h5>Bluetooth sensors</h5>${rows('signal', 'dBm', ['Weak', '239, 68, 68'])}
            <h5>Wi-Fi (air conditioners)</h5>${rows('wifi', 'dBm', ['Weak', '239, 68, 68'])}
            <h5>Zigbee link quality (0–255)</h5>${rows('link', '', ['Weak', '239, 68, 68'])}
        </section>
        <p class="zone-message" id="zone-message" role="status"></p>
        ${readOnly ? '' : '<button type="button" class="config-icon-reset" data-onclick="resetZoneSettings()"><i class="fas fa-rotate-left"></i> Back to the defaults</button>'}`;
    showZoneEdges();
}

function zoneInputs(kind) {
    return [...document.querySelectorAll(`#sensors-config-panel [data-zone="${kind}"]`)];
}

function showZoneEdges() {
    const edge = (name, text) => { const el = document.querySelector(`[data-zone-edge="${name}"]`); if (el) el.textContent = text; };
    edge('temp-first', `below ${comfortLimits.temp[0]} °F`);
    edge('humidity-first', `below ${comfortLimits.humidity[0]} %`);
    edge('battery-first', `below ${comfortLimits.battery[0]} %`);
    edge('signal-first', `below ${comfortLimits.signal[0]} dBm`);
    edge('wifi-first', `below ${comfortLimits.wifi[0]} dBm`);
    edge('link-first', `below ${comfortLimits.link[0]}`);
    edge('humidity-last', `above ${comfortLimits.humidity[5]} %`);
}

function zoneMessage(text, bad = false) {
    const el = document.getElementById('zone-message');
    if (!el) return;
    el.textContent = text;
    el.classList.toggle('bad', bad);
}

async function saveZoneSettings() {
    const limits = {};
    let problem = '';
    Object.keys(ZONE_FIELDS).forEach(kind => {
        const inputs = zoneInputs(kind);
        limits[kind] = inputs.map(input => (input.value === '' ? null : Number(input.value)));
        inputs.forEach((input, i) => {
            const bad = limits[kind][i] === null || !Number.isInteger(limits[kind][i]) || (i > 0 && limits[kind][i] <= limits[kind][i - 1]);
            input.classList.toggle('zone-bad', bad);
            if (bad && !problem) {
                const label = f => `${ZONE_LABELS[kind]}${f[0]}${f[0] === 'Comfortable' && kind === 'humidity' ? ` ${f[1]}` : ''}`;
                problem = limits[kind][i] === null || !Number.isInteger(limits[kind][i]) ? `${label(ZONE_FIELDS[kind][i])} needs a whole number.`
                    : `Not saved yet: ${label(ZONE_FIELDS[kind][i])} must be higher than ${limits[kind][i - 1]}.`;
            }
        });
    });
    if (problem) return zoneMessage(problem, true);
    try {
        const response = await apiFetch('comfort-zones', { method: 'POST', body: JSON.stringify(limits) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        setComfortZones(response.zones);
        showZoneEdges();
        zoneMessage('Saved');
        setTimeout(() => { if (document.getElementById('zone-message')?.textContent === 'Saved') zoneMessage(''); }, 2000);
        comfortZonesChanged();
    } catch (error) {
        zoneMessage(error.message, true);
    }
}

function resetZoneSettings() {
    Object.keys(ZONE_FIELDS).forEach(kind => zoneInputs(kind).forEach((input, i) => { input.value = COMFORT_LIMIT_DEFAULTS[kind][i]; }));
    saveZoneSettings();
}

// New zones, set here or on another page: what's on screen takes them up (cards and room headers come with the
// dashboard update that brings the zones to every page)
function comfortZonesChanged() {
    historyCharts.forEach(rescaleHistoryGraph);
    [...historyCharts, window.allTempsChart, window.allHumidityChart].forEach(chart => {
        if (chart?.ctx) chart.update('none');
    });
    if (typeof houseMapLiveChange === 'function') houseMapLiveChange();
}

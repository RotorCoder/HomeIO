// js/temperature.js

async function showTempHistory(mac, deviceName) {
    const popup = document.getElementById('history-popup');
    document.getElementById('history-device-title').textContent = deviceName;  // the sensor's one menu: history, battery & signal, settings
    document.getElementById('history-now').innerHTML = '';  // filled in by loadTempHistory
    popup.dataset.mac = mac;
    resetPeriod('sensor');
    setTempHistoryRange(24, false);
    popup.style.display = 'block';
    await loadTempHistory();
}

// Range buttons (60 min / 24 hours / 7, 30 or 90 days): highlight the chosen one and reload unless told not to
function setTempHistoryRange(hours, reload = true) {
    const popup = document.getElementById('history-popup');
    popup.dataset.hours = hours;
    popup.querySelectorAll('#history-range button').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.hours) === hours));
    if (reload) loadTempHistory();
}

// The sensor's reading now at the top right, like a room's header: temperature large in its comfort color, humidity
// beside it. A thermometer from the sensor list; the thermostat ("thermostat:<id>") from the dashboard's thermostats.
function renderHistoryNow(mac, therm) {
    const el = document.getElementById('history-now');
    if (!el) return;
    let reading = therm;
    if (!reading && String(mac).startsWith('thermostat:')) {
        reading = (window.thermostats || []).find(t => String(t.id) === String(mac).slice('thermostat:'.length));
    }
    const temp = reading?.temp;
    const humidity = reading?.humidity;
    if (temp === null || temp === undefined) {
        el.innerHTML = '';
        return;
    }
    el.innerHTML = `<span class="room-reading-temp"${comfortColorStyle(temp, mac)}>${tempText(temp)}</span>`
        + (humidity !== null && humidity !== undefined
            ? `<span class="room-reading-humidity"${humidityColorStyle(humidity)}>${Math.round(humidity)}%</span>` : '');
}

function hideHistoryPopup() {
    document.getElementById('history-popup').style.display = 'none';
    
    // Remove battery display so it doesn't duplicate next time
    const batteryEl = document.getElementById('history-battery');
    if (batteryEl) batteryEl.remove();
}

// The history popup has two tabs (templates/history-popup.php): Temperature & Humidity, and Battery & Signal (the
// battery level, and the Bluetooth signal strength the server received, in dBm), for sensors that report either.
// One chart: each tab shows its own lines and axes; the table shows that tab's columns. The tab is remembered.
let historyTab = 'climate';
try { historyTab = ['device', 'alerts', 'settings'].includes(localStorage.getItem('historyTab')) ? localStorage.getItem('historyTab') : 'climate'; } catch (e) { /* not remembered */ }
let historyTableData = null;
let historySignalVia = '';  // the Zigbee device the sensor is connected through: whose hearing Link quality is
let historyWifiSignal = false;  // the sensor's signal is Wi-Fi (an air conditioner's), rated on that scale

// Each tab's graphs, one per reading under each other, with that reading's own scale and zones (js/comfort-zones.js). A
// sensor gets the ones it reports. For the scale (historyScale), around: at least how far past
// the readings, out to the next 5; or limits: where its zones start, and open: how much of a zone without an end is shown; ends: what the reading can't go beyond. Signal: Bluetooth or Wi-Fi strength in dBm; Link quality: a Zigbee sensor's (0-255).
const HISTORY_GRAPHS = [
    { tab: 'climate', field: 'temperature', title: () => `Temperature <span>${tempUnitLabel()}</span>`, zones: chart => drawComfortZones(chart, 'y', { zones: sensorOwnZones(document.getElementById('history-popup').dataset.mac) }),
      around: () => (tempUnitC() ? 3 : 5), text: v => `${v.toFixed(1)}${tempUnitLabel()}` },
    { tab: 'climate', field: 'humidity', title: () => 'Humidity <span>%</span>', zones: chart => drawHumidityZones(chart),
      around: () => 5, ends: [0, 100], text: v => `${v.toFixed(1)}%` },
    { tab: 'device', field: 'battery', title: () => 'Battery <span>%</span>', zones: chart => drawBatteryZones(chart),
      full: true, ends: [0, 100], text: v => `${Math.round(v)}%`, line: { stepped: true, tension: 0, pointRadius: 0 } },
    { tab: 'device', field: 'rssi', title: () => 'Signal <span>dBm</span>', zones: chart => drawSignalZones(chart),
      limits: () => levelLimits(historyWifiSignal ? WIFI_SIGNAL_LEVELS : SIGNAL_LEVELS), open: 15, text: v => `${Math.round(v)} dBm` },
    { tab: 'device', field: 'lqi', title: () => `Link quality <span>${historySignalVia ? `to ${escapeHtml(historySignalVia)}, ` : ''}0–255</span>`, zones: chart => drawLinkZones(chart),
      limits: () => levelLimits(LINK_LEVELS), open: 255, ends: [0, 255], text: v => `${Math.round(v)} of 255` }
];
let historyView = null;   // what's on show: { readings, hours, noBattery }
let historyCharts = [];   // the tab's charts, each with $graph (its HISTORY_GRAPHS entry)

function setHistoryTab(tab) {
    historyTab = tab;
    try { localStorage.setItem('historyTab', tab); } catch (e) { /* not remembered */ }
    document.querySelectorAll('#history-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    const stats = document.getElementById('history-stats');
    if (stats) stats.hidden = tab !== 'climate';
    // Settings and Alerts: those instead of the chart and table
    const settings = tab === 'settings' || tab === 'alerts';
    const popup = document.getElementById('history-popup');
    popup.querySelectorAll('#history-graphs, #history-range, .period-nav').forEach(el => el.classList.toggle('history-off', settings));
    const panel = document.getElementById('history-settings');
    if (panel) panel.hidden = tab !== 'settings';
    const alerts = document.getElementById('history-alerts');
    if (alerts) alerts.hidden = tab !== 'alerts';
    if (tab === 'alerts') mountSensorAlerts(alerts, popup.dataset.mac);  // js/sensor-alerts.js
    if (settings) return;
    drawHistoryGraphs();
    if (historyTableData) updateHistoryTable(historyTableData);
}

function updateHistoryTable(historyData) {
    historyTableData = historyData;
    const tbody = document.querySelector('#history-table tbody');
    const thead = document.querySelector('#history-table thead tr');
    const has = field => historyData.some(record => record[field] !== null && record[field] !== undefined && !isNaN(record[field]));
    const fmt = (value, unit, digits = 1) => value !== null && value !== undefined && !isNaN(value) ? `${Number(value).toFixed(digits)}${unit}` : '-';
    // Each tab its own columns; a sensor that reads no humidity (an AC's, the Hue motion sensor) gets no Humidity column
    const columns = historyTab === 'device'
        ? [has('battery') && ['Battery', r => fmt(r.battery, '%', 0)],
           has('rssi') && ['Signal', r => r.rssi === null || isNaN(r.rssi) ? '-'
               : `<span class="signal-level ${signalLevel(r.rssi, historyWifiSignal)}">${Math.round(r.rssi)} dBm</span>`],
           has('lqi') && ['Link quality', r => r.lqi === null || isNaN(r.lqi) ? '-'
               : `<span class="signal-level ${lqiLevel(r.lqi)}">${Math.round(r.lqi)}</span>`]]
        : [['Temperature', r => fmt(tempValue(r.temperature), tempUnitLabel())], has('humidity') && ['Humidity', r => fmt(r.humidity, '%')]];
    const shown = columns.filter(Boolean);
    thead.innerHTML = `<th>Time</th>${shown.map(([label]) => `<th>${label}</th>`).join('')}`;
    tbody.innerHTML = [...historyData].reverse().map(record => {
        // 60 minutes: to the second (each reading as it came); longer ranges: the averaged time slot
        const when = record.timestamp.toLocaleString([], historyTableSeconds()
            ? { hour: 'numeric', minute: '2-digit', second: '2-digit' }
            : document.getElementById('history-popup').dataset.hours === '8760' ? { month: 'numeric', day: 'numeric', year: 'numeric' }
            : { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        return `<tr><td>${when}</td>${shown.map(([, cell]) => `<td>${cell(record)}</td>`).join('')}</tr>`;
    }).join('');
}

function calculateHourlyAverages(data, hours = 24) {
    // 60 minutes: every reading as it was recorded, at its own time (to the second) - nothing averaged
    if (String(hours) === '1') {
        const num = v => (v === null || v === undefined || v === '' ? null : parseFloat(v));
        return data.map(record => {
            const rssi = num(record.rssi);
            return { timestamp: parseLocalTimestamp(record.timestamp), temperature: num(record.temperature), humidity: num(record.humidity),
                     battery: num(record.battery), rssi: rssi !== null && rssi < 0 ? rssi : null, lqi: num(record.lqi) };
        }).filter(r => r.timestamp).sort((a, b) => a.timestamp - b.timestamp);
    }
    const timeGroups = {};
    const interval = hours == 8760 ? 1440 : hours == 24 ? 15 : (hours == 2160 ? 720 : hours == 720 ? 240 : 60);
    
    data.sort((a, b) => new Date(a.timestamp) - new Date(b.timestamp));
    
    data.forEach(record => {
        const date = new Date(record.timestamp);
        if (interval === 15) {
            const minutes = date.getMinutes();
            date.setMinutes(Math.floor(minutes / 15) * 15, 0, 0);
        } else if (interval >= 240) {  // 4 or 12 hours or a day, by the clock
            const size = interval / 60;
            date.setHours(Math.floor(date.getHours() / size) * size, 0, 0, 0);
        } else {
            date.setMinutes(0, 0, 0);
        }
        const timeKey = date.getTime();
        
        if (!timeGroups[timeKey]) {
            timeGroups[timeKey] = {
                temps: [],
                humidities: [],
                rssis: [],
                lqis: [],
                batteries: [],
                timestamp: date
            };
        }
        
        timeGroups[timeKey].temps.push(parseFloat(record.temperature));
        timeGroups[timeKey].humidities.push(parseFloat(record.humidity));
        // signal strength: 0 or missing means none was recorded (e.g. a Hue sensor)
        const rssi = parseFloat(record.rssi);
        if (!isNaN(rssi) && rssi < 0) timeGroups[timeKey].rssis.push(rssi);
        const lqi = parseFloat(record.lqi);
        if (!isNaN(lqi)) timeGroups[timeKey].lqis.push(lqi);
        const battery = parseFloat(record.battery);
        if (!isNaN(battery)) timeGroups[timeKey].batteries.push(battery);
    });
    
    const averagedData = Object.entries(timeGroups).map(([timestamp, data]) => ({
        timestamp: new Date(parseInt(timestamp)),
        temperature: data.temps.reduce((a, b) => a + b, 0) / data.temps.length,
        humidity: data.humidities.reduce((a, b) => a + b, 0) / data.humidities.length,
        rssi: data.rssis.length ? data.rssis.reduce((a, b) => a + b, 0) / data.rssis.length : null,
        lqi: data.lqis.length ? data.lqis.reduce((a, b) => a + b, 0) / data.lqis.length : null,
        battery: data.batteries.length ? data.batteries.reduce((a, b) => a + b, 0) / data.batteries.length : null
    }));

    averagedData.sort((a, b) => a.timestamp - b.timestamp);
    
    if (averagedData.length > 1) {
        const filledData = [];
        const startTime = averagedData[0].timestamp;
        const endTime = averagedData[averagedData.length - 1].timestamp;
        
        // (a copy: stepping must not move the first bucket's own timestamp, which made it a duplicate of the last)
        for (let time = new Date(startTime); time <= endTime;) {
            const existingData = averagedData.find(d => d.timestamp.getTime() === time.getTime());
            if (existingData) {
                filledData.push(existingData);
            } else {
                filledData.push({
                    timestamp: new Date(time),
                    temperature: null,
                    humidity: null,
                    rssi: null,
                    lqi: null,
                    battery: null
                });
            }
            
            time = new Date(time);  // never change a Date that's already in the list
            if (interval === 15) {
                time.setMinutes(time.getMinutes() + 15);
            } else if (interval >= 240) {
                time.setHours(time.getHours() + interval / 60);
            } else {
                time.setHours(time.getHours() + 1);
            }
        }
        return filledData;
    }

    return averagedData;
}

// The title bar's battery level and the reading now
function showHistoryHeader(therm) {
    historySignalVia = therm.lqi_via || '';
    const battery = document.getElementById('history-battery');
    if (battery) {
        battery.innerHTML = isAcSensor(therm) ? '<span><i class="fas fa-plug"></i> Air conditioner sensor</span>'
            : `<span style="color: ${getBatteryColor(therm.battery)}">${therm.battery}% <i class="fas ${getBatteryIcon(therm.battery)}"></i></span>`;
    }
    renderHistoryNow(therm.mac, therm);
}

// ---- An open history keeps itself current: asked for again every few seconds (60 minutes) to minutes (longer ranges,
// whose points are averages), and new readings are put into the same graphs, highs and lows and table. The tab and the
// point being looked at stay as they are; the Settings and Alerts tabs aren't touched.
const HISTORY_REFRESH_MS = { 1: 5000, 24: 60000, 168: 300000, 720: 300000, 2160: 300000, 8760: 300000 };
let historyRefresh = { key: '', at: 0, newest: '', busy: false };

function historyNewest(history) {
    return history.reduce((newest, r) => (r.timestamp > newest ? r.timestamp : newest), '');
}

async function refreshTempHistory() {
    const popup = document.getElementById('history-popup');
    if (document.hidden || historyRefresh.busy || !popup?.getClientRects().length || historyTab === 'settings' || historyTab === 'alerts') return;
    const mac = popup.dataset.mac;
    const hours = popup.dataset.hours || '24';
    const key = `${mac} ${hours}${periodQuery('sensor', hours)}`;
    if (!periodSpan('sensor', hours).current) return;  // over: nothing new
    if (historyRefresh.key !== key || Date.now() - historyRefresh.at < (HISTORY_REFRESH_MS[hours] || 60000)) return;  // still loading, or not due
    historyRefresh.busy = true;
    try {
        const data = await apiFetch(`thermometer-history?mac=${encodeURIComponent(mac)}&hours=${hours}${periodQuery('sensor', hours)}`);
        if (historyRefresh.key !== key || `${popup.dataset.mac} ${popup.dataset.hours || '24'}${periodQuery('sensor', popup.dataset.hours || '24')}` !== key || !data.success) return;  // moved on meanwhile
        historyRefresh.at = Date.now();
        if (!historyCharts.length || !data.history.length) return;
        const looking = historyCharts[0].getActiveElements()[0];
        const lookingAt = looking ? Number(historyCharts[0].data.datasets[0].data[looking.index]?.x) : null;
        const newest = historyNewest(data.history);
        if (newest !== historyRefresh.newest || hours !== '1') {
            historyRefresh.newest = newest;
            renderHistoryStats(data.history, hours, data.stats);
            historyView.readings = calculateHourlyAverages(data.history, hours);
            historyCharts.forEach(chart => { chart.data.datasets[0].data = historyPoints(chart.$graph.field); });
            updateHistoryTable(historyView.readings);
        }
        historyCharts.forEach(chart => {
            Object.assign(chart.options.scales.x, historyRange(hours));  // the range still ends now
            rescaleHistoryGraph(chart);
            chart.update('none');
        });
        // The tooltip stays on its reading (they've shifted along), or goes once that reading has left the graph
        if (lookingAt !== null) {
            const index = historyCharts[0].data.datasets[0].data.findIndex(p => Number(p.x) === lookingAt);
            historyCharts.forEach(chart => showHistoryPoint(chart, index < 0 ? null : index));
        }
    } catch (error) {
        console.error('Sensor history refresh error:', error);  // tried again at the next turn
        historyRefresh.at = Date.now();
    } finally {
        historyRefresh.busy = false;
    }
}

setInterval(refreshTempHistory, 1000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) { historyRefresh.at = 0; refreshTempHistory(); } });

async function loadTempHistory() {
    const popup = document.getElementById('history-popup');
    const mac = popup.dataset.mac;
    const hours = popup.dataset.hours || '24';
    showPeriodNav('sensor', hours, () => loadTempHistory());
    const asked = periodQuery('sensor', hours);
    
    try {
        const response = await apiFetch(`thermometer-history?mac=${encodeURIComponent(mac)}&hours=${hours}${asked}`);
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load temperature history');
        }

        // The battery level in the header, just before the reading now
        const thermResponse = await apiFetch('thermometer-list');
        // Another sensor or range was picked meanwhile: that one's on its way, and this answer mustn't replace it
        if (popup.dataset.mac !== mac || (popup.dataset.hours || '24') !== hours || asked !== periodQuery('sensor', hours)) return;
        const therm = thermResponse.success ? thermResponse.thermometers.find(t => t.mac === mac) : null;
        let nowEl = document.getElementById('history-battery');
        if (!nowEl) {
            nowEl = document.createElement('div');
            nowEl.id = 'history-battery';
            nowEl.className = 'history-battery';
            const reading = document.getElementById('history-now');
            reading.parentNode.insertBefore(nowEl, reading);
        }
        const acSensor = isAcSensor(therm);  // an air conditioner's own sensor: Wi-Fi signal, no battery
        historyWifiSignal = acSensor;
        nowEl.innerHTML = '';
        if (therm) showHistoryHeader(therm);
        else renderHistoryNow(mac, null);

        renderHistoryStats(data.history, hours, data.stats);
        const hourlyData = calculateHourlyAverages(data.history, hours);
        const has = field => hourlyData.some(record => record[field] !== null && !isNaN(record[field]));
        // The Battery & Signal tab only for sensors that report either (an AC's: its Wi-Fi signal; not the thermostat)
        const hasDevice = has('battery') || has('rssi') || has('lqi');
        const deviceTab = document.querySelector('#history-tabs [data-tab="device"]');
        if (deviceTab) deviceTab.innerHTML = acSensor || !has('battery') ? '<i class="fas fa-wifi"></i> Signal'
            : '<i class="fas fa-battery-three-quarters"></i> Battery &amp; Signal';
        const climateTab = document.querySelector('#history-tabs [data-tab="climate"]');
        if (climateTab) climateTab.innerHTML = `<i class="fas fa-temperature-half"></i> ${has('humidity') || !hourlyData.length ? 'Temp &amp; Humidity' : 'Temperature'}`;
        // Settings for any sensor (not the thermostat: its settings are on its own card)
        const settingsPanel = document.getElementById('history-settings');
        const settingsTab = document.querySelector('#history-tabs [data-tab="settings"]');
        const hasSettings = Boolean(therm);
        settingsTab.hidden = !hasSettings;
        if (hasSettings) {
            settingsPanel.innerHTML = `<div class="sensor-settings-panel" data-mac="${escapeHtml(therm.mac)}">${sensorSettingsHtml(therm, thermResponse.rooms || [])}</div>`;
            showFridgeZoneEdges();
            if (typeof renderWindowSensorSetting === 'function') renderWindowSensorSetting();
        } else {
            settingsPanel.innerHTML = '';
        }
        document.querySelector('#history-tabs [data-tab="device"]').hidden = !hasDevice;
        const tabs = document.getElementById('history-tabs');
        const hasAlerts = canSeeSensorAlerts() && !therm?.hidden;
        document.querySelector('#history-tabs [data-tab="alerts"]').hidden = !hasAlerts;
        tabs.hidden = !hasDevice && !hasSettings && !hasAlerts;
        if (historyTab === 'device' && !hasDevice || historyTab === 'settings' && !hasSettings || historyTab === 'alerts' && !hasAlerts) historyTab = 'climate';

        if (hourlyData.length === 0) {
            historyView = null;
            historyTableData = null;
            setHistoryTab(historyTab);
            clearHistoryGraphs('No readings in this time range.');
            return;
        }

        historyView = { readings: hourlyData, hours, noBattery: acSensor };
        historyTableData = hourlyData;
        historyRefresh = { key: `${mac} ${hours}${asked}`, at: Date.now(), newest: historyNewest(data.history) };
        setHistoryTab(historyTab);  // draws the tab's graphs, and its table

    } catch (error) {
        console.error('Error loading temperature history:', error);
        showError('Failed to load temperature history: ' + error.message);
    }
}

// ---- The tab's graphs
function historyPoints(field) {  // temperatures in the person's unit (js/units.js); the zones follow (chart.$tempC)
    return historyView.readings.map(r => ({ x: r.timestamp, y: field === 'temperature' ? tempValue(r[field]) : r[field] }));
}

// The whole range, ending now (or the period chosen: js/date-range.js): readings sit where they happened (a sensor that only just started reporting is at the
// right, not stretched across the graph)
function historyRange(hours) {
    const span = periodSpan('sensor', hours);
    return { min: span.start, max: span.end };
}

// A graph's scale. Temperature and humidity: at least 5 below to 5 above the readings, each out to the next 5 (the owner's choice,
// 2026-12-24, after trying whole zones). Battery and signal: the zones the readings are in, plus the one below and above.
function historyScale(graph, points) {
    const values = points.map(p => p.y).filter(v => v !== null && v !== undefined && !isNaN(v)).map(Number);
    const low = Math.min(...values), high = Math.max(...values);
    const [from, to] = graph.ends || [-Infinity, Infinity];
    if (graph.full) return { min: from, max: to };  // the battery: always all of it
    if (graph.around) return scaleAround(low, high, graph.around(), [from, to]);
    const limits = graph.limits(), last = limits.length - 1;
    const lowZone = limits.filter(limit => limit <= low).length, highZone = limits.filter(limit => limit <= high).length;
    // The lowest and highest zones have no end of their own: some of it past its limit, or past the readings in it
    const min = lowZone >= 2 ? limits[lowZone - 2] : (lowZone ? limits[0] : low) - graph.open;
    const max = highZone < last ? limits[highZone + 1] : (highZone === last ? limits[last] : high) + graph.open;
    return { min: Math.max(from, Math.floor(min)), max: Math.min(to, Math.ceil(max)) };
}

// At least `around` past the lowest and highest readings, out to the next 5, within the ends. Sensor Data's too (js/all-temps.js)
function scaleAround(low, high, around, [from, to] = [-Infinity, Infinity]) {
    return { min: Math.max(from, Math.floor((low - around) / 5) * 5), max: Math.min(to, Math.ceil((high + around) / 5) * 5) };
}

// New readings, or new zones (js/zone-settings.js)
function rescaleHistoryGraph(chart) {
    Object.assign(chart.options.scales.y, historyScale(chart.$graph, chart.data.datasets[0].data));
}

function clearHistoryGraphs(message = '') {
    historyCharts.forEach(chart => chart.destroy());
    historyCharts = [];
    document.getElementById('history-graphs').innerHTML = message ? `<div class="login-all-clear">${escapeHtml(message)}</div>` : '';
}

function drawHistoryGraphs() {
    if (!historyView) return;
    clearHistoryGraphs();
    const { readings, hours, noBattery } = historyView;
    const graphs = HISTORY_GRAPHS.filter(g => g.tab === historyTab && !(noBattery && g.field === 'battery')
        && readings.some(r => r[g.field] !== null && r[g.field] !== undefined && !isNaN(r[g.field])));
    // The Table button (js/data-table.js) sits beside the first graph's name
    const table = dataTableButton(document.getElementById('history-device-title').textContent, 'history-table-box');
    document.getElementById('history-graphs').innerHTML = graphs.map((g, i) => `
        <div class="history-graph">
            <div class="history-graph-head"><h4>${g.title()}</h4>${i ? '' : table}</div>
            <div class="history-graph-plot"><canvas></canvas></div>
        </div>`).join('');
    // One ink for every line, readable over all the zones' colors
    const ink = document.documentElement.dataset.theme === 'light' ? '#1f2937' : '#f1f5f9';
    historyCharts = [...document.querySelectorAll('#history-graphs canvas')].map((canvas, i) => {
        const graph = graphs[i];
        const chart = new Chart(canvas.getContext('2d'), {
            type: 'line',
            plugins: [historyZonesPlugin, historyTogetherPlugin],
            data: { datasets: [{ data: historyPoints(graph.field), borderColor: ink, backgroundColor: ink, borderWidth: hours === '1' ? 1.25 : 2, spanGaps: true,
                                 tension: hours === '1' ? 0 : 0.3, pointRadius: hours === '1' ? 1.6 : 0, pointBorderWidth: 0, pointHoverRadius: 5, ...graph.line }] },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', intersect: false },
                scales: {
                    x: { type: 'time', time: { unit: hours === '1' ? 'minute' : hours === '24' ? 'hour' : hours === '8760' ? 'month' : 'day', stepSize: hours === '1' ? 10 : undefined,
                                 ...(hours === '8760' ? { displayFormats: { month: 'MMM' }, tooltipFormat: 'EEE MMM d, yyyy' } : {}) },
                         ...historyRange(hours),
                         // On a phone the times are always slanted: a week's dates just fit side by side, with no space between them
                         ticks: window.innerWidth < 700 ? { minRotation: 45, maxRotation: 45 } : {} },
                    // The same width in each graph, so a time is at the same place in all of them
                    y: { ...historyScale(graph, historyPoints(graph.field)), ticks: { maxTicksLimit: 7, precision: 0, includeBounds: false }, afterFit: scale => { scale.width = chartOnPhone() ? 30 : 40; } }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: { displayColors: false, callbacks: { label: item => (item.parsed.y === null ? '–' : graph.text(item.parsed.y)) } }
                }
            }
        });
        chart.$graph = graph;
        chart.$tempC = tempUnitC();
        chart.update('none');  // now with its zones
        return chart;
    });
}

// Points at a reading in a graph (null: none)
function showHistoryPoint(chart, index) {
    const point = index === null ? null : chart.getDatasetMeta(0).data[index];
    const active = point ? [{ datasetIndex: 0, index }] : [];
    chart.setActiveElements(active);
    chart.tooltip.setActiveElements(active, { x: point?.x ?? 0, y: point?.y ?? 0 });
    chart.update('none');
}

const historyZonesPlugin = { id: 'historyZones', beforeDatasetsDraw: chart => chart.$graph?.zones(chart) };

// Pointing at one graph shows the same moment on the tab's other one
const historyTogetherPlugin = {
    id: 'historyTogether',
    afterEvent(chart, { event }) {
        const index = event.type === 'mouseout' ? null : chart.getActiveElements()[0]?.index ?? null;
        historyCharts.filter(other => other !== chart).forEach(other => {
            if ((other.getActiveElements()[0]?.index ?? null) !== index) showHistoryPoint(other, index);
        });
    }
};

// ---- Signal strength levels (Bluetooth, as the server receives it): strong, OK, weak. Colored in the table and as
// zones behind the graph, so good and bad readings stand out.
// Where they start is set in Sensors > Config: SIGNAL_LEVELS, WIFI_SIGNAL_LEVELS and LINK_LEVELS (js/comfort-zones.js).
function signalLevel(dbm, wifi = false) {
    return (wifi ? WIFI_SIGNAL_LEVELS : SIGNAL_LEVELS).find(level => dbm >= level.min).cls;
}

// A Zigbee link quality's level, for its color
function lqiLevel(lqi) {
    return LINK_LEVELS.find(level => lqi >= level.min).cls;
}

// Where levels (best first) start, lowest first
function levelLimits(levels) {
    return levels.slice(0, -1).map(level => level.min).reverse();
}

// Levels as zones behind a graph
function drawLevelZones(chart, levels) {
    const y = chart.scales.y;
    if (!chart.chartArea || !y) return;
    const zones = [...levels].reverse().map((level, i, list) => ({ name: level.name, rgb: level.rgb, min: i ? level.min : undefined, max: list[i + 1]?.min }));
    drawZones(chart, zones, value => y.getPixelForValue(value));
}

function drawSignalZones(chart) {
    drawLevelZones(chart, historyWifiSignal ? WIFI_SIGNAL_LEVELS : SIGNAL_LEVELS);
}

function drawLinkZones(chart) {
    drawLevelZones(chart, LINK_LEVELS);
}

// An air conditioner's own sensor (shared/lg.php acSensorReading): its signal is the unit's Wi-Fi, it has no battery
function isAcSensor(therm) {
    return Boolean(therm) && /^AC/.test(therm.mac) && / AC$/.test(therm.model || '');
}

// ---- Configuration > Sensors, Sensors tab: cards (to name, place and set up each sensor) or a table of them all:
// readings, battery, signal and when each last reported. Rows sort by any column; a row opens the sensor's history.
let sensorsView = 'cards';
try { sensorsView = localStorage.getItem('sensorsView') === 'table' ? 'table' : 'cards'; } catch (e) { /* storage blocked */ }
let sensorTableData = null;
let sensorTableSort = { key: 'name', dir: 1 };

function setSensorsView(view) {
    sensorsView = view;
    try { localStorage.setItem('sensorsView', view); } catch (e) { /* not remembered */ }
    document.querySelectorAll('.sensors-view-toggle button').forEach(b => b.classList.toggle('active', b.dataset.view === view));
    const cards = document.getElementById('thermometer-list');
    const table = document.getElementById('sensor-table');
    if (!cards || !table) return;
    cards.hidden = view !== 'cards';
    table.hidden = view !== 'table';
    renderSensorTable();
}

function sortSensorTable(key) {
    sensorTableSort = sensorTableSort.key === key ? { key, dir: -sensorTableSort.dir } : { key, dir: 1 };
    renderSensorTable();
}

// ---- Inside the house or outside it (each sensor's settings): the Sensors tab lists them in two sections.
// Not said yet: a sensor called Outside is outside.
function sensorIsOutside(therm) {
    return therm.outside ?? isOutsideSensor(therm.display_name || therm.name);
}

function sensorSectionHtml(outside) {
    return outside ? '<strong><i class="fas fa-tree"></i> Outside</strong>' : '<strong><i class="fas fa-house"></i> Inside</strong>';
}

async function setSensorOutside(mac, outside) {
    try {
        const response = await apiFetch('update-thermometer', { method: 'POST', body: JSON.stringify({ mac, outside }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        document.querySelectorAll(`.sensor-place[data-mac="${CSS.escape(mac)}"] button`).forEach(b => {
            b.classList.toggle('active', (b.dataset.outside === '1') === outside);
            b.setAttribute('aria-pressed', (b.dataset.outside === '1') === outside);
        });
        if (document.getElementById('sensors-list-panel')?.getClientRects().length) await loadThermometerList();  // it moves to the other section
    } catch (error) {
        showError('Failed to change the sensor: ' + error.message);
    }
}

function renderSensorTable() {
    const box = document.getElementById('sensor-table');
    if (!box || box.hidden || !sensorTableData) return;
    const roomName = id => (sensorTableData.rooms.find(r => Number(r.id) === Number(id)) || (window.rooms || []).find(r => Number(r.id) === Number(id)))?.room_name;
    const num = v => v === null || v === undefined || v === '' || isNaN(v) ? null : Number(v);
    const rows = [
        ...sensorTableData.thermometers.map(t => {
            const ac = /^AC/.test(t.mac) && / AC$/.test(t.model || '');
            const rssi = num(t.rssi) < 0 ? num(t.rssi) : null;
            const lqi = rssi === null ? num(t.lqi) : null, via = t.lqi_via;  // a Zigbee sensor: its link quality instead
            return { mac: t.mac, name: t.display_name || t.name, hidden: t.hidden, outside: sensorIsOutside(t), wifi: ac,
                     rooms: (t.rooms || []).map(roomName).filter(Boolean).join(', '),
                     model: ac ? (t.model === 'LG AC' ? 'LG air conditioner' : 'Air conditioner') : t.mac.startsWith('HUE') ? `Hue ${t.model}` : t.model,
                     temp: num(t.temp), humidity: num(t.humidity), battery: ac ? null : num(t.battery), rssi, lqi, via, age: minutesSince(t.updated),
                     address: ac ? (t.address || '').toUpperCase() : t.mac.startsWith('HUE') ? '' : t.mac };  // an AC's: its Wi-Fi MAC
        }),
        ...(window.thermostats || []).map(t => ({ mac: `thermostat:${t.id}`, name: t.name || 'Thermostat', rooms: '', model: /sensi/i.test(t.model || '') ? t.model : `Sensi ${t.model || 'thermostat'}`,
                                                  temp: num(t.temp), humidity: num(t.humidity), battery: null, rssi: null,
                                                  age: minutesSince(t.updated), address: '' }))
    ];
    const keys = { name: r => r.name.toLowerCase(), rooms: r => r.rooms.toLowerCase(), model: r => (r.model || '').toLowerCase(),
                   temp: r => r.temp ?? -999, humidity: r => r.humidity ?? -1, battery: r => r.battery ?? 999, rssi: r => r.rssi ?? -999,
                   age: r => r.age ?? 1e9, address: r => r.address };
    const key = keys[sensorTableSort.key] || keys.name;
    rows.sort((a, b) => (key(a) > key(b) ? 1 : key(a) < key(b) ? -1 : 0) * sensorTableSort.dir);
    const muted = text => `<span class="devices-muted">${text}</span>`;
    // The readings first (on a phone they're in view; the rest scrolls sideways)
    const head = [['name', 'Sensor'], ['temp', 'Temp'], ['humidity', 'Humidity'], ['battery', 'Battery'], ['rssi', 'Signal'],
                  ['age', 'Updated'], ['rooms', 'Room'], ['model', 'Type'], ['address', 'Address']]
        .map(([k, label]) => `<th><button type="button" data-onclick="sortSensorTable('${k}')">${label}${sensorTableSort.key === k
            ? ` <i class="fas fa-caret-${sensorTableSort.dir > 0 ? 'up' : 'down'}"></i>` : ''}</button></th>`).join('');
    box.innerHTML = `
        <table class="devices-table sensor-table">
            <thead><tr>${head}</tr></thead>
            ${[false, true].map(outside => [outside, rows.filter(r => Boolean(r.outside) === outside)]).filter(([, list]) => list.length).map(([outside, list]) => `
            <tbody><tr class="sensor-section"><td colspan="9"><div class="sensor-section-head">${sensorSectionHtml(outside)}</div></td></tr>
            ${list.map(r => {
                const stale = r.age === null || r.age >= SENSOR_STALE_MINUTES;
                return `
                <tr tabindex="0" data-mac="${escapeHtml(r.mac)}" data-name="${escapeHtml(r.name)}" title="History"
                    data-onclick="showRoomReadingHistory(this.dataset.mac, this.dataset.name)"
                    data-onkeydown="if (event.key === 'Enter') showRoomReadingHistory(this.dataset.mac, this.dataset.name)">
                    <td class="devices-name"><span>${escapeHtml(r.name)}</span>${r.hidden ? ' <small class="sensor-hidden-tag">Hidden</small>' : ''}</td>
                    <td><span${r.temp !== null ? comfortColorStyle(r.temp, r.mac) : ''}>${r.temp !== null ? `${Math.round(tempValue(r.temp))}${tempUnitLabel()}` : muted('—')}</span></td>
                    <td>${r.humidity !== null ? `<span${humidityColorStyle(r.humidity)}>${Math.round(r.humidity)}%</span>` : muted('—')}</td>
                    <td>${r.battery !== null ? `<span style="color: ${getBatteryColor(r.battery)}">${r.battery}% <i class="fas ${getBatteryIcon(r.battery)}"></i></span>` : muted('<i class="fas fa-plug"></i>')}</td>
                    <td>${r.rssi !== null ? `<span class="signal-level ${signalLevel(r.rssi, r.wifi)}"${r.wifi ? ' title="Wi-Fi"' : ''}>${r.wifi ? '<i class="fas fa-wifi"></i> ' : ''}${r.rssi} dBm</span>`
                        : r.lqi !== null && r.lqi !== undefined ? `<span class="signal-level ${lqiLevel(r.lqi)}" title="Zigbee link quality${r.via ? ` to ${escapeHtml(r.via)}` : ''}, 0-255">LQI ${r.lqi}</span>` : muted('—')}</td>
                    <td class="${stale ? 'sensor-table-stale' : ''}">${r.age === null ? 'never' : r.age < 1 ? 'just now' : `${formatAge(r.age)} ago`}</td>
                    <td>${escapeHtml(r.rooms) || muted('—')}</td>
                    <td>${escapeHtml(r.model || '') || muted('—')}</td>
                    <td class="devices-ip">${escapeHtml(r.address) || muted('—')}</td>
                </tr>`;
            }).join('')}
            </tbody>`).join('')}
        </table>`;
}

// High and low for the selected period, from the raw readings rather than the averaged chart points
// stats (7, 30 and 90 days, whose history comes averaged): the exact highs and lows, worked out on the server
function renderHistoryStats(history, hours, stats = null) {
    const container = document.getElementById('history-stats');
    const when = record => parseLocalTimestamp(record.timestamp).toLocaleString([], hours === '1'
        ? { hour: 'numeric', minute: '2-digit', second: '2-digit' }
        : hours === '24'
        ? { hour: 'numeric', minute: '2-digit' }
        : { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });

    const stat = (field, label, unit) => {
        let high, low;
        const value = r => parseFloat(r[field]);
        if (stats) {
            if (!stats[field]?.high || !stats[field]?.low) return '';
            [high, low] = ['high', 'low'].map(k => ({ [field]: stats[field][k].value, timestamp: stats[field][k].timestamp }));
        } else {
            const readings = history.filter(r => r[field] !== null && !isNaN(parseFloat(r[field])));
            if (readings.length === 0) return '';
            high = readings.reduce((a, b) => value(b) > value(a) ? b : a);
            low = readings.reduce((a, b) => value(b) < value(a) ? b : a);
        }
        const shownValue = v => (field === 'temperature' ? tempValue(v) : v).toFixed(1);  // js/units.js
        return `
            <div class="history-stat">
                <span class="history-stat-label">${label}</span>
                <span><i class="fas fa-arrow-up"></i> ${shownValue(value(high))}${unit} <small>${when(high)}</small></span>
                <span><i class="fas fa-arrow-down"></i> ${shownValue(value(low))}${unit} <small>${when(low)}</small></span>
            </div>`;
    };

    container.innerHTML = stat('temperature', 'Temperature', tempUnitLabel()) + stat('humidity', 'Humidity', '%');
}

function isOutsideSensor(name) {
    return /outside|outdoor/i.test(name);
}

function historyTableSeconds() {
    return document.getElementById('history-popup')?.dataset.hours === '1';
}

function parseLocalTimestamp(value) {
    return value ? new Date(value.replace(' ', 'T')) : null;
}

function formatLastSeen(date) {
    const minutes = Math.round((Date.now() - date) / 60000);
    if (minutes < 60) return `${minutes} min ago`;
    if (minutes < 48 * 60) return `${Math.round(minutes / 60)} h ago`;
    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}

function escapeHtml(text) {
    return String(text).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function getBatteryIcon(level) {
    if (level >= 75) return 'fa-battery-full';
    if (level >= 50) return 'fa-battery-three-quarters';
    if (level >= 25) return 'fa-battery-half';
    if (level >= 10) return 'fa-battery-quarter';
    return 'fa-battery-empty';
}

function getBatteryColor(level) {
    const [fair, good] = comfortLimits.battery;  // Sensors > Config
    if (level >= good) return '#27ae60';
    if (level >= fair) return '#E67E22';
    return '#e74c3c';
}

const SENSOR_STALE_MINUTES = 30;

// Minutes since a MySQL DATETIME string, or null if it can't be parsed
function minutesSince(value) {
    if (!value) return null;
    const time = new Date(String(value).replace(' ', 'T')).getTime();
    return isNaN(time) ? null : Math.max(0, (Date.now() - time) / 60000);
}

function formatAge(minutes) {
    if (minutes < 60) return Math.floor(minutes) + ' min';
    if (minutes < 1440) return Math.floor(minutes / 60) + ' hr ' + Math.floor(minutes % 60) + ' min';
    const days = Math.floor(minutes / 1440);
    return days + (days === 1 ? ' day' : ' days');
}

// The Sensors tab of Configuration > Sensors (js/all-temps.js showSensors)
function startThermometerManagement() {
    loadThermometerList();
    renderWindowSensorSetting();
    loadWindowAdvice();
}

function hideThermometerPopup() {
    hideAllTempsPopup();
}

document.addEventListener('DOMContentLoaded', () => {
    const sensorsButtons = document.querySelectorAll('button[onclick="showAllTempHistory()"].config-button');
    sensorsButtons.forEach(button => {
        if (button.querySelector('i.fa-gamepad')) return;
        if (button.querySelector('i.fa-temperature-half')) return;
        button.onclick = () => showThermometerManagement();
    });
});

// A sensor card's readings: temperature, humidity, what a Hue motion sensor sees, battery
function sensorReadingsHtml(therm) {
    return `<span class="temperature"${comfortColorStyle(therm.temp, therm.mac)}>${Math.round(tempValue(therm.temp))}${tempUnitLabel()}</span>
        ${therm.humidity !== null ? `<span class="humidity"${humidityColorStyle(therm.humidity)}>${therm.humidity}%</span>` : ''}
        ${therm.hue ? hueSensorReadingsHtml(therm.hue) : ''}
        ${/^AC/.test(therm.mac) && / AC$/.test(therm.model || '') ? '<span class="battery thermostat-wired" title="An air conditioner\'s own sensor: no battery"><i class="fas fa-plug"></i></span>'
            : `<span class="battery" style="color:${getBatteryColor(therm.battery)}">${therm.battery}%<i class="fas ${getBatteryIcon(therm.battery)}" style="margin-left:3px"></i></span>`}`;
}

// The sensor list again (checkSensorHealth, every 10 seconds): new readings go into whatever shows them - the Sensors
// tab's cards and table, and an open history's title bar - leaving open cards and what's being typed alone
function showNewSensorReadings(thermometers) {
    const byMac = new Map(thermometers.map(t => [t.mac, t]));
    if (document.getElementById('sensors-list-panel')?.getClientRects().length && sensorTableData) {
        document.querySelectorAll('#thermometer-list .room-card[data-mac]').forEach(card => {
            const therm = byMac.get(card.dataset.mac);
            const box = card.querySelector('.current-readings');
            if (!therm || !box) return;
            const html = sensorReadingsHtml(therm);
            if (box.dataset.shown !== html) { box.innerHTML = html; box.dataset.shown = html; }
        });
        sensorTableData.thermometers = sensorTableData.thermometers.map(t => byMac.get(t.mac) || t);
        renderSensorTable();
    }
    const popup = document.getElementById('history-popup');
    const therm = popup?.getClientRects().length ? byMac.get(popup.dataset.mac) : null;
    if (therm) showHistoryHeader(therm);
}

async function loadThermometerList() {
    try {
        const response = await apiFetch('thermometer-list');
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load thermometer list');
        }

        const thermometerList = document.getElementById('thermometer-list');
        if (!thermometerList) {
            console.error('Thermometer list element not found');
            return;
        }

        const allThermometers = data.thermometers.sort((a, b) => {
            const nameA = a.display_name || a.name;
            const nameB = b.display_name || b.name;
            return nameA.localeCompare(nameB);
        });

        // Hidden sensors are left out unless "Show hidden" is on
        const hiddenCount = allThermometers.filter(therm => therm.hidden).length;
        const toggle = document.getElementById('sensor-hidden-toggle');
        if (toggle) {
            toggle.hidden = hiddenCount === 0;
            toggle.innerHTML = showHiddenSensors
                ? '<i class="fas fa-eye-slash"></i> <span>Hide hidden</span>'
                : `<i class="fas fa-eye"></i> <span>Show hidden (${hiddenCount})</span>`;
        }
        const sortedThermometers = allThermometers.filter(therm => showHiddenSensors || !therm.hidden);

        const thermometerCards = sortedThermometers.map(therm => {
            const displayName = therm.display_name || therm.name;
            const safeName = displayName.replace(/'/g, "\\'");
            const age = minutesSince(therm.updated);
            const stale = !therm.hidden && (age === null || age >= SENSOR_STALE_MINUTES);

            return { name: displayName, outside: sensorIsOutside(therm), html: `
                <div class="room-card ${stale ? 'sensor-stale' : ''} ${therm.hidden ? 'remote-is-hidden' : ''}" data-mac="${therm.mac}">
                    <div class="room-card-header" data-onclick="toggleThermometerCard('${therm.mac}')">
                        <div class="room-card-header-content">
                            <i class="fas fa-temperature-half"></i>
                            <span class="thermometer-title">${escapeHtml(displayName)}</span>${therm.hidden ? ' <small class="sensor-hidden-tag">Hidden</small>' : ''}
                        </div>
                        <div class="current-readings">
                            ${sensorReadingsHtml(therm)}
                        </div>
                    </div>
                    ${stale ? `
                    <div class="sensor-stale-strip" data-onclick="toggleThermometerCard('${therm.mac}')" title="No update in over ${SENSOR_STALE_MINUTES} minutes">
                        <i class="fas fa-triangle-exclamation"></i> ${age === null ? 'No data received yet' : 'No update for ' + formatAge(age)}${therm.alert_muted ? ' · muted on the menu' : ''}
                    </div>` : ''}
                    <div class="room-card-content">${sensorSettingsHtml(therm, data.rooms)}
                    </div>
                </div>
            ` };
        });
        sensorTableData = { thermometers: sortedThermometers, rooms: data.rooms || [] };
        renderSensorTable();
        // The thermostat reads temperature and humidity too, so it's listed among the sensors (by name)
        const thermostatCards = (window.thermostats || []).map(t => ({ name: t.name || 'Thermostat', html: thermostatSensorCardHtml(t, data.rooms) }));
        const allCards = [...thermometerCards, ...thermostatCards].sort((a, b) => a.name.localeCompare(b.name));
        const thermometerCardsHtml = [false, true].map(outside => {
            const cards = allCards.filter(card => Boolean(card.outside) === outside);
            return cards.length ? `<div class="sensor-section-head">${sensorSectionHtml(outside)}</div>${cards.map(card => card.html).join('')}` : '';
        }).join('');

        const staleNames = allThermometers
            .filter(therm => {
                if (therm.hidden || therm.alert_muted) return false;  // muted: warned on its own card only
                const age = minutesSince(therm.updated);
                return age === null || age >= SENSOR_STALE_MINUTES;
            })
            .map(therm => escapeHtml(therm.display_name || therm.name));
        const staleBanner = staleNames.length ? `
            <div class="sensor-stale-banner">
                <i class="fas fa-triangle-exclamation"></i>
                <span>${staleNames.length === 1 ? '1 sensor has' : staleNames.length + ' sensors have'} not updated in the last ${SENSOR_STALE_MINUTES} minutes: <strong>${staleNames.join(', ')}</strong></span>
            </div>
        ` : '';

        // The banner sits above the card grid (inside it, it would get a full card-height row on desktop)
        thermometerList.parentElement.querySelectorAll('.sensor-stale-banner').forEach(el => el.remove());
        if (staleBanner) thermometerList.insertAdjacentHTML('beforebegin', staleBanner);
        const addButton = thermometerList.querySelector('.add-room-btn');
        if (addButton) {
            const cards = thermometerList.querySelectorAll('.room-card, .sensor-section-head');
            cards.forEach(card => card.remove());
            addButton.insertAdjacentHTML('beforebegin', thermometerCardsHtml);
        } else {
            thermometerList.innerHTML = thermometerCardsHtml;
        }
        if (typeof renderWindowSensorSetting === 'function') renderWindowSensorSetting();
        updateSensorMenuAlert(data.thermometers);

        const style = document.createElement('style');
        style.textContent = `
            .current-readings {
                display: flex;
                align-items: center;
                margin-left: auto;
                padding-right: 1rem;
            }
            .current-readings.no-data {
                color: #6b7280;
                font-style: italic;
            }
            .current-readings .temperature {
                width: 52px;
                text-align: right;
                color: #E67E22;
                font-weight: 500;
            }
            .current-readings .humidity {
                width: 44px;
                text-align: right;
                color: #3498DB;
                font-weight: 500;
            }
            .current-readings .battery {
                width: 68px;
                text-align: right;
                font-weight: 500;
            }
            .history-btn {
                padding: 0.5rem 1rem;
                background: #3498DB;
                color: white;
                border: none;
                border-radius: 4px;
                cursor: pointer;
                display: flex;
                align-items: center;
                gap: 0.5rem;
            }
            .history-btn:hover {
                background: #2980B9;
            }
        `;
        document.head.appendChild(style);

    } catch (error) {
        console.error('Error loading thermometer list:', error);
        showError('Failed to load thermometer list: ' + error.message);
    }
}

// The thermostat's row in the Sensors list: its readings (wired, so no battery) and, opened, its history and
// settings (its name and which rooms show its control card are set there). Room: the room whose header shows its
// reading, like a thermometer's
function thermostatSensorCardHtml(t, rooms = []) {
    const id = escapeHtml(String(t.id));
    const name = escapeHtml(t.name || 'Thermostat');
    const age = minutesSince(t.updated);
    const offline = t.online === false;
    const reading = (value, unit) => value === null || value === undefined ? '–' : `${Math.round(value)}${unit}`;
    return `
        <div class="room-card thermostat-sensor-card ${offline ? 'sensor-stale' : ''}" data-mac="thermostat:${id}">
            <div class="room-card-header" data-onclick="toggleThermometerCard('thermostat:${id}')">
                <div class="room-card-header-content">
                    <i class="fas fa-temperature-arrow-up"></i>
                    <span class="thermometer-title">${name}</span>${/thermostat/i.test(t.name || 'Thermostat') ? '' : ' <small class="sensor-hidden-tag">Thermostat</small>'}
                </div>
                <div class="current-readings">
                    <span class="temperature"${comfortColorStyle(t.temp)}>${reading(tempValue(t.temp), tempUnitLabel())}</span>
                    <span class="humidity"${humidityColorStyle(t.humidity)}>${reading(t.humidity, '%')}</span>
                    <span class="battery thermostat-wired" title="Wired: no battery"><i class="fas fa-plug"></i></span>
                </div>
            </div>
            ${offline ? `
            <div class="sensor-stale-strip" data-onclick="toggleThermometerCard('thermostat:${id}')">
                <i class="fas fa-triangle-exclamation"></i> Thermostat offline
            </div>` : ''}
            <div class="room-card-content">
                ${sensorRoomsPickerHtml(rooms, t.sensor_rooms || [])}
                <div class="sensor-details">
                    <small>Model: ${escapeHtml(t.model || 'Sensi')}</small>
                    <small>Last Update: ${age === null ? 'Never' : new Date(String(t.updated).replace(' ', 'T')).toLocaleString() + ' (' + formatAge(age) + ' ago)'}</small>
                    <small>Its name, and the rooms that show its controls, are in the thermostat's settings.</small>
                </div>
                <div class="room-actions">
                    <button data-onclick="showThermostatHistory('${id}')" class="history-btn">
                        <i class="fas fa-chart-line"></i> History
                    </button>
                    <button class="remote-hide-btn" data-onclick="showThermostatSettings('${id}')">
                        <i class="fas fa-gear"></i> Settings
                    </button>
                </div>
            </div>
        </div>`;
}

// A sensor's settings: name, rooms, window indicator, menu warning, its details, Hide. In its card (Cards view) and on
// the Settings tab of its history popup (the one menu a sensor opens; js/temperature.js setHistoryTab).
function sensorSettingsHtml(therm, rooms) {
    const displayName = therm.display_name || therm.name;
    const age = minutesSince(therm.updated);
    return `
                        <div class="group-rooms-field">
                            <label>Name</label>
                            <div class="room-input-group">
                                <input type="text" class="room-input thermometer-name" value="${escapeHtml(displayName)}"
                                       data-saved="${escapeHtml(displayName)}" placeholder="Display Name"
                                       data-onkeydown="if (event.key === 'Enter') this.blur()">
                                <span class="room-saved" aria-live="polite"></span>
                            </div>
                        </div>
                        ${sensorRoomsPickerHtml(rooms, therm.rooms || [])}
                        <div class="group-rooms-field">
                            <label>Where it is</label>
                            <div class="at-range sensor-place" role="group" aria-label="Where it is" data-mac="${escapeHtml(therm.mac)}">
                                ${[[false, 'fa-house', 'Inside'], [true, 'fa-tree', 'Outside']].map(([outside, icon, label]) => `
                                <button type="button" class="${sensorIsOutside(therm) === outside ? 'active' : ''}" aria-pressed="${sensorIsOutside(therm) === outside}"
                                        data-outside="${outside ? 1 : 0}" data-onclick="setSensorOutside('${escapeHtml(therm.mac)}', ${outside})"><i class="fas ${icon}"></i> ${label}</button>`).join('')}
                            </div>
                        </div>
                        ${isOutsideSensor(displayName) || therm.hidden ? '' : `
                        <label class="window-inside-toggle" title="Compared with the Outside sensor and the forecast to suggest when to open windows. Tick another sensor to switch.">
                            <input type="checkbox" class="window-inside-check" data-mac="${escapeHtml(therm.mac)}" data-onchange="toggleWindowSensor(this)">
                            <i class="fas fa-wind"></i> Use for window indicator
                        </label>`}
                        ${therm.has_humidity ? `
                        <label class="window-inside-toggle" title="Leaves its humidity out of its readings, graphs and tables. It's still recorded.">
                            <input type="checkbox" class="sensor-humidity-check" ${therm.humidity_hidden ? 'checked' : ''}
                                   data-onchange="setHumidityHidden('${escapeHtml(therm.mac)}', this)">
                            <i class="fas fa-droplet-slash"></i> Hide humidity
                        </label>` : ''}
                        <label class="window-inside-toggle" title="Stops this sensor turning on the warning on the Sensors menu. The warning on this card stays.">
                            <input type="checkbox" class="sensor-mute-check" ${therm.alert_muted ? 'checked' : ''}
                                   data-onchange="muteSensorAlert('${escapeHtml(therm.mac)}', this.checked)">
                            <i class="fas fa-bell-slash"></i> Mute menu warning
                        </label>
                        ${fridgeZoneSettingsHtml(therm.mac)}
                        <div class="sensor-details">
                            ${therm.hue ? `<small>Motion: ${therm.hue.motion ? 'now' : therm.hue.motion_at ? `last seen ${escapeHtml(formatAge(minutesSince(therm.hue.motion_at)))} ago` : 'none seen yet'}</small>
                            <small>Light: ${therm.hue.light_lux !== null ? `${therm.hue.light_lux} lux` : 'no reading yet'}</small>` : ''}
                            <small>Model: ${escapeHtml(therm.model || 'Unknown')}</small>
                            <small>MAC: ${escapeHtml(therm.mac)}</small>
                            <small>Last Update: ${age === null ? 'Never' : new Date(String(therm.updated).replace(' ', 'T')).toLocaleString() + ' (' + formatAge(age) + ' ago)'}</small>
                        </div>
                        <div class="room-actions">
                            <button class="remote-hide-btn" data-onclick="setSensorHidden('${escapeHtml(therm.mac)}', ${therm.hidden ? 'false' : 'true'})"
                                    title="${therm.hidden ? 'Show this sensor again everywhere' : 'Leave this sensor out of this list and the rest of HomeIO'}">
                                <i class="fas ${therm.hidden ? 'fa-eye' : 'fa-eye-slash'}"></i> ${therm.hidden ? 'Unhide' : 'Hide'}
                            </button>
                        </div>
    `;
}

// The button that opens its rooms (js/choice-popup.js): its reading shows in every room ticked
function sensorRoomsPickerHtml(rooms, selected) {
    return choiceButtonHtml({ label: 'Rooms', title: 'Rooms that show its reading', items: roomChoices(rooms), selected, inputClass: 'sensor-room-check' });
}

// The rooms ticked for a sensor
function sensorCardRooms(card) {
    return [...card.querySelectorAll('.sensor-room-check:checked')].map(c => Number(c.value));
}

// The thermostat card's rooms (its name is set in the thermostat's own settings)
async function saveThermostatSensorRooms(card) {
    const id = card.dataset.mac.slice('thermostat:'.length);
    const rooms = sensorCardRooms(card);
    try {
        const response = await apiFetch('thermostat-settings', { method: 'POST', body: JSON.stringify({ id, sensor_rooms: rooms }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const thermostat = (window.thermostats || []).find(t => String(t.id) === String(id));
        if (thermostat) thermostat.sensor_rooms = rooms;
        choiceSaved();
        if (typeof autoUpdate === 'function') autoUpdate();  // the room headers pick it up now
    } catch (error) {
        showError('Failed to save the thermostat\'s rooms: ' + error.message);
    }
}

function toggleThermometerCard(mac) {
    // A sensor opens its one menu (history, battery & signal, settings); the thermostat's card still opens in place
    if (!String(mac).startsWith('thermostat:')) {
        const therm = sensorTableData?.thermometers.find(t => t.mac === mac);
        return showTempHistory(mac, therm ? (therm.display_name || therm.name) : 'Sensor');
    }
    // Collapse the other thermometer cards only (forms and other popups' cards are .room-card too)
    document.querySelectorAll('.room-card[data-mac]').forEach(card => {
        if (card.dataset.mac !== mac) {
            card.classList.remove('expanded');
            const content = card.querySelector('.room-card-content');
            if (content) content.style.display = 'none';
        }
    });
    
    const clickedCard = document.querySelector(`div[data-mac="${mac}"]`);
    if (clickedCard) {
        const content = clickedCard.querySelector('.room-card-content');
        const isExpanded = content && content.style.display === 'block';
        clickedCard.classList.toggle('expanded', !isExpanded);
        if (content) content.style.display = isExpanded ? 'none' : 'block';
    }
}

// Name and room save as soon as they change, keeping the card open
async function saveThermometer(mac, card = null) {
    card = card || document.querySelector(`div[data-mac="${mac}"]`);
    if (!card) return;

    const nameInput = card.querySelector('.thermometer-name');
    const displayName = nameInput.value.trim();
    const rooms = sensorCardRooms(card);
    if (!displayName) {
        nameInput.value = nameInput.dataset.saved;  // a sensor needs a name
        return;
    }

    try {
        const response = await apiFetch('update-thermometer', {
            method: 'POST',
            body: JSON.stringify({
                mac: mac,
                display_name: displayName,
                rooms
            })
        });
        
        if (!response.success) {
            throw new Error(response.error || 'Failed to update thermometer');
        }

        nameInput.value = nameInput.dataset.saved = displayName;
        const title = card.querySelector('.thermometer-title');
        if (title) title.textContent = displayName;
        if (card.closest('#history-popup')) {  // the history popup's Settings tab: its title, and the list behind it
            document.getElementById('history-device-title').textContent = displayName;
            if (document.getElementById('thermometer-list')?.offsetParent) loadThermometerList();
        }
        choiceSaved();
        const saved = card.querySelector('.room-input-group .room-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        await loadInitialData();

    } catch (error) {
        console.error('Error saving thermometer:', error);
        showError('Failed to save thermometer: ' + error.message);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    // Sensor cards save a name change (Enter or leaving the field) or a room tick straight away; the thermostat's
    // card saves just its rooms
    document.getElementById('thermometer-list')?.addEventListener('change', e => {
        const card = e.target.closest('.room-card[data-mac]');
        if (!card) return;
        if (card.dataset.mac.startsWith('thermostat:')) {
            if (e.target.matches('.sensor-room-check')) saveThermostatSensorRooms(card);
            return;
        }
        const nameChanged = e.target.matches('.thermometer-name') && e.target.value.trim() !== e.target.dataset.saved;
        if (nameChanged || e.target.matches('.sensor-room-check')) {
            saveThermometer(card.dataset.mac, card);
        }
    });
    // ...and the same on the history popup's Settings tab
    document.getElementById('history-settings')?.addEventListener('change', e => {
        const panel = e.target.closest('[data-mac]');
        if (!panel) return;
        const nameChanged = e.target.matches('.thermometer-name') && e.target.value.trim() !== e.target.dataset.saved;
        if (nameChanged || e.target.matches('.sensor-room-check')) saveThermometer(panel.dataset.mac, panel);
    });
});

// Warning on the Sensors menu item while any sensor (other than muted ones) has stopped reporting;
// checked every minute
function updateSensorMenuAlert(thermometers) {
    const stale = thermometers.filter(therm => {
        if (therm.alert_muted || therm.hidden) return false;
        const age = minutesSince(therm.updated);
        return age === null || age >= SENSOR_STALE_MINUTES;
    });
    setMenuAlert('sensors', stale.length
        ? `${stale.length === 1 ? '1 sensor has' : stale.length + ' sensors have'} not updated in ${SENSOR_STALE_MINUTES} minutes`
        : '');
}

async function checkSensorHealth() {
    try {
        const response = await apiFetch('thermometer-list');
        if (response.success) {
            updateSensorMenuAlert(response.thermometers);
            showNewSensorReadings(response.thermometers);
        }
    } catch (error) {
        console.error('Sensor health check error:', error);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    checkSensorHealth();
    setInterval(checkSensorHealth, 10 * 1000);
});

// Mute or unmute one sensor's part in the Sensors menu warning
async function muteSensorAlert(mac, muted) {
    try {
        const response = await apiFetch('update-thermometer', {
            method: 'POST',
            body: JSON.stringify({ mac, alert_muted: muted })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
    } catch (error) {
        showError('Failed to change the warning: ' + error.message);
    }
    await loadThermometerList();  // redraws the cards and the menu warning
    toggleThermometerCard(mac);    // reopen the card the box was ticked in
}

// Hide or unhide a sensor. A hidden sensor is left out of this list (unless "Show hidden" is on) and of
// the rest of HomeIO: room headers, Sensor Data, Weather and the window indicator.
let showHiddenSensors = false;

function toggleShowHiddenSensors() {
    showHiddenSensors = !showHiddenSensors;
    loadThermometerList();
}

async function setSensorHidden(mac, hidden) {
    try {
        const response = await apiFetch('update-thermometer', {
            method: 'POST',
            body: JSON.stringify({ mac, hidden })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        if (document.getElementById('thermometer-list')) await loadThermometerList();
        if (document.getElementById('history-popup')?.style.display === 'block') loadTempHistory();  // its Settings tab
        loadInitialData();      // room headers
        loadWindowAdvice();     // window indicator
    } catch (error) {
        showError('Failed to change the sensor: ' + error.message);
    }
}

// Leave a sensor's humidity out of its readings, graphs and tables (one in the refrigerator, say), or show it again
async function setHumidityHidden(mac, box) {
    const hidden = box.checked;
    try {
        const response = await apiFetch('update-thermometer', {
            method: 'POST',
            body: JSON.stringify({ mac, humidity_hidden: hidden })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        if (document.getElementById('thermometer-list')) await loadThermometerList();
        if (document.getElementById('history-popup')?.style.display === 'block') loadTempHistory();
        loadInitialData();  // room headers
    } catch (error) {
        box.checked = !hidden;
        showError('Failed to change the sensor: ' + error.message);
    }
}

// A Hue motion sensor's extra readings in its card header: motion now (or how long ago) and the light level
function hueSensorReadingsHtml(hue) {
    const motion = hue.motion ? 'now' : hue.motion_at ? `${formatAge(minutesSince(hue.motion_at))} ago` : '–';
    return `<span class="sensor-motion${hue.motion ? ' active' : ''}" title="Motion"><i class="fas fa-person-walking"></i> ${escapeHtml(motion)}</span>
        ${hue.light_lux !== null ? `<span class="sensor-light" title="Light level"><i class="fas fa-sun"></i> ${hue.light_lux} lx</span>` : ''}`;
}

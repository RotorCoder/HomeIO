// js/temperature.js

async function showTempHistory(mac, deviceName) {
    const popup = document.getElementById('history-popup');
    document.getElementById('history-device-title').textContent = deviceName;  // the sensor's one menu: history, battery & signal, settings
    document.getElementById('history-now').innerHTML = '';  // filled in by loadTempHistory
    popup.dataset.mac = mac;
    setTempHistoryRange(24, false);
    popup.style.display = 'block';
    await loadTempHistory();
}

// Range buttons (60 min / 24 hours / 7 days / 30 days): highlight the chosen one and reload unless told not to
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
    el.innerHTML = `<span class="room-reading-temp"${comfortColorStyle(temp)}>${tempText(temp)}</span>`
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
try { historyTab = ['device', 'settings'].includes(localStorage.getItem('historyTab')) ? localStorage.getItem('historyTab') : 'climate'; } catch (e) { /* not remembered */ }
let historyTableData = null;
let historySignalVia = '';  // the Zigbee device the sensor is connected through: whose hearing Link quality is
let historyWifiSignal = false;  // the sensor's signal is Wi-Fi (an air conditioner's), rated on that scale
// Signal: Bluetooth or Wi-Fi strength in dBm; Link quality: a Zigbee sensor's (0-255, its own scale)
const HISTORY_TAB_SERIES = { climate: ['Temperature', 'Humidity'], device: ['Battery', 'Signal', 'Link quality'], settings: [] };

function setHistoryTab(tab) {
    historyTab = tab;
    try { localStorage.setItem('historyTab', tab); } catch (e) { /* not remembered */ }
    document.querySelectorAll('#history-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    const stats = document.getElementById('history-stats');
    if (stats) stats.hidden = tab !== 'climate';
    // Settings: the sensor's settings instead of the chart and table
    const settings = tab === 'settings';
    const popup = document.getElementById('history-popup');
    popup.querySelectorAll('.tstat-history-chart, #history-series, #history-range').forEach(el => el.classList.toggle('history-off', settings));
    const panel = document.getElementById('history-settings');
    if (panel) panel.hidden = !settings;
    if (settings) return;
    applyHistoryHiddenSeries();
    renderHistorySeriesToggles();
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
    const interval = hours == 24 ? 15 : (hours == 720 ? 240 : 60);
    
    data.sort((a, b) => new Date(a.timestamp) - new Date(b.timestamp));
    
    data.forEach(record => {
        const date = new Date(record.timestamp);
        if (interval === 15) {
            const minutes = date.getMinutes();
            date.setMinutes(Math.floor(minutes / 15) * 15, 0, 0);
        } else if (interval === 240) {
            const hours = date.getHours();
            date.setHours(Math.floor(hours / 4) * 4, 0, 0, 0);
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
            } else if (interval === 240) {
                time.setHours(time.getHours() + 4);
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
// whose points are averages), and new readings are put into the same chart, highs and lows and table. The line colors,
// hidden lines, tab and the point being looked at stay as they are; the Settings tab isn't touched.
const HISTORY_REFRESH_MS = { 1: 5000, 24: 60000, 168: 300000, 720: 300000 };
const HISTORY_FIELDS = { Temperature: 'temperature', Humidity: 'humidity', Battery: 'battery', Signal: 'rssi', 'Link quality': 'lqi' };
let historyRefresh = { key: '', at: 0, newest: '', busy: false };

function historyNewest(history) {
    return history.reduce((newest, r) => (r.timestamp > newest ? r.timestamp : newest), '');
}

async function refreshTempHistory() {
    const popup = document.getElementById('history-popup');
    if (document.hidden || historyRefresh.busy || !popup?.getClientRects().length || historyTab === 'settings') return;
    const mac = popup.dataset.mac;
    const hours = popup.dataset.hours || '24';
    const key = `${mac} ${hours}`;
    if (historyRefresh.key !== key || Date.now() - historyRefresh.at < (HISTORY_REFRESH_MS[hours] || 60000)) return;  // still loading, or not due
    historyRefresh.busy = true;
    try {
        const data = await apiFetch(`thermometer-history?mac=${encodeURIComponent(mac)}&hours=${hours}`);
        if (historyRefresh.key !== key || `${popup.dataset.mac} ${popup.dataset.hours || '24'}` !== key || !data.success) return;  // moved on meanwhile
        historyRefresh.at = Date.now();
        const chart = window.tempHistoryChart;
        if (!chart || !data.history.length) return;
        const looking = chart.getActiveElements()[0];
        const lookingAt = looking ? Number(chart.data.datasets[looking.datasetIndex].data[looking.index]?.x) : null;
        const newest = historyNewest(data.history);
        if (newest !== historyRefresh.newest || hours !== '1') {
            historyRefresh.newest = newest;
            renderHistoryStats(data.history, hours, data.stats);
            const readings = calculateHourlyAverages(data.history, hours);
            chart.data.datasets.forEach(set => {
                const field = HISTORY_FIELDS[set.label];
                set.data = readings.map(r => ({ x: r.timestamp, y: field === 'temperature' ? tempValue(r[field]) : r[field] }));
            });
            updateHistoryTable(readings);
        }
        chart.options.scales.x.min = Date.now() - Number(hours) * 3600000;  // the range still ends now
        chart.options.scales.x.max = Date.now();
        chart.update('none');
        // The tooltip stays on its reading (they've shifted along), or goes once that reading has left the chart
        if (lookingAt !== null) {
            const index = chart.data.datasets[0].data.findIndex(p => Number(p.x) === lookingAt);
            const points = index < 0 ? [] : chart.data.datasets.map((set, i) => ({ datasetIndex: i, index })).filter(p => chart.isDatasetVisible(p.datasetIndex));
            const at = points.length ? chart.getDatasetMeta(points[0].datasetIndex).data[index] : { x: 0, y: 0 };
            chart.setActiveElements(points);
            chart.tooltip.setActiveElements(points, { x: at.x, y: at.y });
            chart.update('none');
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
    
    try {
        const response = await apiFetch(`thermometer-history?mac=${encodeURIComponent(mac)}&hours=${hours}`);
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load temperature history');
        }

        // The battery level in the header, just before the reading now
        const thermResponse = await apiFetch('thermometer-list');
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
        const hasHumidity = has('humidity');
        // The Battery & Signal tab only for sensors that report either (an AC's: its Wi-Fi signal; not the thermostat)
        const hasDevice = has('battery') || has('rssi') || has('lqi');
        const deviceTab = document.querySelector('#history-tabs [data-tab="device"]');
        if (deviceTab) deviceTab.innerHTML = acSensor || !has('battery') ? '<i class="fas fa-wifi"></i> Signal'
            : '<i class="fas fa-battery-three-quarters"></i> Battery &amp; Signal';
        // Settings for any sensor (not the thermostat: its settings are on its own card)
        const settingsPanel = document.getElementById('history-settings');
        const settingsTab = document.querySelector('#history-tabs [data-tab="settings"]');
        const hasSettings = Boolean(therm);
        settingsTab.hidden = !hasSettings;
        if (hasSettings) {
            settingsPanel.innerHTML = `<div class="sensor-settings-panel" data-mac="${escapeHtml(therm.mac)}">${sensorSettingsHtml(therm, thermResponse.rooms || [])}</div>`;
            if (typeof renderWindowSensorSetting === 'function') renderWindowSensorSetting();
        } else {
            settingsPanel.innerHTML = '';
        }
        document.querySelector('#history-tabs [data-tab="device"]').hidden = !hasDevice;
        const tabs = document.getElementById('history-tabs');
        tabs.hidden = !hasDevice && !hasSettings;
        if (historyTab === 'device' && !hasDevice || historyTab === 'settings' && !hasSettings) historyTab = 'climate';

        if (hourlyData.length === 0) {
            document.getElementById('temp-history-chart').innerHTML =
                '<div style="text-align: center; padding: 20px;">No data available for selected time period</div>';
            return;
        }

        const canvas = document.getElementById('temp-history-chart');
        const ctx = canvas.getContext('2d');
        if (window.tempHistoryChart) window.tempHistoryChart.destroy();

        const hue = Math.floor(Math.random() * 360);
        const line = (label, field, color, extra = {}) => ({
            // temperatures in the person's unit (js/units.js); the comfort bands follow (chart.$tempC)
            label, data: hourlyData.map(record => ({ x: record.timestamp, y: field === 'temperature' ? tempValue(record[field]) : record[field] })),
            borderColor: color, tension: hours === '1' ? 0 : 0.3, pointRadius: hours === '1' ? 3 : 2, spanGaps: true, ...extra
        });
        const datasets = [
            line('Temperature', 'temperature', `hsl(${hue}, 70%, 50%)`),
            ...(hasHumidity ? [line('Humidity', 'humidity', `hsl(${(hue + 120) % 360}, 70%, 50%)`, { borderDash: [5, 5] })] : []),
            ...(has('battery') && hasDevice && !acSensor ? [line('Battery', 'battery', '#22c55e', { yAxisID: 'pct', stepped: true, tension: 0, pointRadius: 0 })] : []),
            ...(has('rssi') && hasDevice ? [line('Signal', 'rssi', '#94a3b8', { yAxisID: 'rssi', borderDash: [2, 3], pointRadius: 1.5 })] : []),
            ...(has('lqi') && hasDevice ? [line('Link quality', 'lqi', '#38bdf8', { yAxisID: 'lqi', borderDash: [2, 3], pointRadius: 1.5 })] : [])
        ];

        window.tempHistoryChart = new Chart(ctx, {
            type: 'line',
            plugins: [comfortZonesPlugin, signalZonesPlugin],  // comfort bands (Temperature & Humidity tab), signal levels (Battery & Signal)
            data: { datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },  // the points marked are the ones in the tooltip
                scales: {
                    // The whole range, ending now: readings sit where they happened (a sensor that only just started
                    // reporting is at the right, not stretched across the chart)
                    x: { type: 'time', time: { unit: hours === '1' ? 'minute' : hours === '24' ? 'hour' : 'day', stepSize: hours === '1' ? 10 : undefined },
                         min: Date.now() - Number(hours) * 3600000, max: Date.now(), display: true,
                         // On a phone the times are always slanted: a week's dates just fit side by side, with no space between them
                         ticks: window.innerWidth < 700 ? { minRotation: 45, maxRotation: 45 } : {} },
                    y: { display: true, title: { display: true, text: `Temperature (${tempUnitLabel()})` } },
                    // Battery, 0-100 %
                    pct: { position: 'left', display: false, suggestedMin: 0, suggestedMax: 100, title: { display: true, text: 'Battery (%)' } },
                    // Signal strength in dBm: about -60 is strong, -90 weak, near -100 at the edge of reception
                    // A Zigbee sensor's link quality, 0-255 (higher is better)
                    lqi: { position: 'right', display: false, min: 0, max: 255,
                           grid: { drawOnChartArea: false }, title: { display: true, text: 'Link quality (0-255)' } },
                    rssi: { position: 'right', display: false, suggestedMin: -105, suggestedMax: -55,
                            grid: { drawOnChartArea: false }, title: { display: true, text: 'Signal (dBm)' } }
                },
                plugins: {
                    tooltip: {
                        mode: 'index',
                        intersect: false,
                        callbacks: {
                            label: context => {
                                const label = context.dataset.label;
                                const y = context.parsed.y;
                                if (y === null) return `${label}: -`;
                                if (label === 'Link quality') return `${label}${historySignalVia ? ` to ${historySignalVia}` : ''}: ${Math.round(y)} of 255`;
                                return `${label}: ${label === 'Signal' ? `${Math.round(y)} dBm` : label === 'Battery' ? `${Math.round(y)}%`
                                    : y.toFixed(1) + (label === 'Temperature' ? tempUnitLabel() : '%')}`;
                            }
                        }
                    },
                    legend: { display: false }  // chips under the chart instead (renderHistorySeriesToggles)
                }
            }
        });

        window.tempHistoryChart.$wifiSignal = acSensor;
        window.tempHistoryChart.$tempC = tempUnitC();
        historyTableData = hourlyData;
        historyRefresh = { key: `${mac} ${hours}`, at: Date.now(), newest: historyNewest(data.history) };
        setHistoryTab(historyTab);  // shows the tab's lines, axes, chips and table

    } catch (error) {
        console.error('Error loading temperature history:', error);
        showError('Failed to load temperature history: ' + error.message);
    }
}

// ---- Show / hide each line of the tab with a chip above the chart: its colour and line style, dimmed while hidden.
// Only when the tab has more than one line. The choices are remembered.
let historyHiddenSeries = new Set();
try { historyHiddenSeries = new Set(JSON.parse(localStorage.getItem('historyHiddenSeries') || '[]')); } catch (e) { /* none */ }

function applyHistoryHiddenSeries() {
    const chart = window.tempHistoryChart;
    if (!chart) return;
    const inTab = HISTORY_TAB_SERIES[historyTab];
    chart.data.datasets.forEach((set, i) => chart.setDatasetVisibility(i, inTab.includes(set.label) && !historyHiddenSeries.has(set.label)));
    const shown = label => chart.data.datasets.some((set, i) => set.label === label && chart.isDatasetVisible(i));
    const climate = historyTab === 'climate';
    // The axes name what's shown; the comfort bands only behind temperature
    chart.options.scales.y.display = climate;
    const tempTitle = `Temperature (${tempUnitLabel()})`;
    chart.options.scales.y.title.text = [shown('Temperature') && tempTitle, shown('Humidity') && 'Humidity (%)'].filter(Boolean).join(' / ') || tempTitle;
    chart.options.scales.pct.display = !climate && shown('Battery');
    chart.options.scales.rssi.display = !climate && shown('Signal');
    chart.options.scales.rssi.position = shown('Battery') ? 'right' : 'left';
    chart.options.scales.lqi.display = !climate && shown('Link quality');
    chart.options.scales.lqi.title.text = `Link quality${historySignalVia ? ` to ${historySignalVia}` : ''} (0-255)`;
    chart.options.scales.lqi.position = shown('Battery') ? 'right' : 'left';
    chart.$noComfort = !climate;
    chart.$onlyHumidity = shown('Humidity') && !shown('Temperature');  // humidity's own zones behind it instead
    // The battery's zones when it's the only line (with Signal too, the bands are the signal's)
    chart.$onlyBattery = !climate && shown('Battery') && !shown('Signal') && !shown('Link quality');
    // Stop the opening animation first: left running, it finishes on the old scale and the points sit at the wrong height
    chart.stop();
    chart.update('none');
}

function renderHistorySeriesToggles() {
    const chart = window.tempHistoryChart;
    let box = document.getElementById('history-series');
    if (!box) {
        box = document.createElement('div');
        box.id = 'history-series';
        box.className = 'history-series';
        box.setAttribute('role', 'group');
        box.setAttribute('aria-label', 'Lines shown');
        document.querySelector('#history-popup .tstat-history-chart').before(box);  // above the chart: in view without scrolling
    }
    const inTab = HISTORY_TAB_SERIES[historyTab];
    const sets = chart ? chart.data.datasets.map((set, i) => ({ set, i })).filter(({ set }) => inTab.includes(set.label)) : [];
    box.hidden = !chart;
    const icons = { Signal: 'fa-signal', Battery: 'fa-battery-three-quarters' };
    // ...and the Table button, on the same row (js/data-table.js)
    const title = document.getElementById('history-device-title').textContent;
    box.innerHTML = (sets.length < 2 ? [] : sets).map(({ set, i }) => {
        const shown = chart.isDatasetVisible(i);
        return `<button type="button" class="history-series-chip${shown ? '' : ' off'}" aria-pressed="${shown}" data-onclick="toggleHistorySeries(${i})"
                    style="--series-color: ${set.borderColor}" title="${shown ? 'Hide' : 'Show'} ${escapeHtml(set.label)}">
                    <span class="history-series-swatch${set.borderDash ? ' dashed' : ''}"></span>${icons[set.label] ? `<i class="fas ${icons[set.label]}"></i> ` : ''}${escapeHtml(set.label)}</button>`;
    }).join('') + dataTableButton(title, 'history-table-box');
}

function toggleHistorySeries(index) {
    const chart = window.tempHistoryChart;
    if (!chart) return;
    const label = chart.data.datasets[index].label;
    const inTab = HISTORY_TAB_SERIES[historyTab];
    const visibleOthers = chart.data.datasets.filter((set, i) => i !== index && inTab.includes(set.label) && chart.isDatasetVisible(i)).length;
    if (chart.isDatasetVisible(index) && !visibleOthers) return;  // keep at least one line
    if (historyHiddenSeries.has(label)) historyHiddenSeries.delete(label); else historyHiddenSeries.add(label);
    try { localStorage.setItem('historyHiddenSeries', JSON.stringify([...historyHiddenSeries])); } catch (e) { /* not remembered */ }
    applyHistoryHiddenSeries();
    renderHistorySeriesToggles();
}

// ---- Signal strength levels (Bluetooth, as the server receives it): strong, OK, weak. Coloured in the table and as
// bands behind the Signal line, so good and bad readings stand out.
const SIGNAL_LEVELS = [
    { name: 'Strong', cls: 'good', min: -75, rgb: '34, 197, 94' },
    { name: 'OK', cls: 'fair', min: -88, rgb: '245, 158, 11' },
    { name: 'Weak', cls: 'weak', min: -200, rgb: '239, 68, 68' }
];
// Wi-Fi (the air conditioners' sensors: the unit's Wi-Fi signal), as rated elsewhere in HomeIO (device settings)
const WIFI_SIGNAL_LEVELS = [
    { name: 'Strong', cls: 'good', min: -60, rgb: '34, 197, 94' },
    { name: 'OK', cls: 'fair', min: -70, rgb: '245, 158, 11' },
    { name: 'Weak', cls: 'weak', min: -200, rgb: '239, 68, 68' }
];

function signalLevel(dbm, wifi = false) {
    return (wifi ? WIFI_SIGNAL_LEVELS : SIGNAL_LEVELS).find(level => dbm >= level.min).cls;
}

// A Zigbee link quality's level, for its color: roughly what Zigbee2MQTT's map shows as good, fair, poor
function lqiLevel(lqi) {
    return lqi >= 150 ? 'good' : lqi >= 80 ? 'fair' : 'weak';
}

// An air conditioner's own sensor (shared/lg.php acSensorReading): its signal is the unit's Wi-Fi, it has no battery
function isAcSensor(therm) {
    return Boolean(therm) && /^AC/.test(therm.mac) && / AC$/.test(therm.model || '');
}

const signalZonesPlugin = {
    id: 'signalZones',
    beforeDatasetsDraw(chart) {
        const scale = chart.scales.rssi;
        if (!scale || !scale.options.display) return;
        const { ctx, chartArea: area } = chart;
        ctx.save();
        ctx.font = '600 10px sans-serif';
        ctx.textAlign = 'right';
        ctx.textBaseline = 'top';
        let upper = scale.max;
        (chart.$wifiSignal ? WIFI_SIGNAL_LEVELS : SIGNAL_LEVELS).forEach(level => {
            const lower = Math.max(level.min, scale.min);
            const top = Math.max(area.top, scale.getPixelForValue(upper));
            const bottom = Math.min(area.bottom, scale.getPixelForValue(lower));
            upper = level.min;
            if (bottom <= top) return;
            ctx.fillStyle = `rgba(${level.rgb}, .10)`;
            ctx.fillRect(area.left, top, area.right - area.left, bottom - top);
            if (bottom - top >= 14) {
                ctx.fillStyle = `rgba(${level.rgb}, .85)`;
                ctx.fillText(`Signal ${level.name.toLowerCase()}`, area.right - 4, top + 2);
            }
        });
        ctx.restore();
    }
};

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

// ---- Inside the house or outside it (each sensor's settings): the Sensors tab lists them in two sections, and the
// Inside one says at its top whether anything needs a look. Not said yet: a sensor called Outside is outside.
function sensorIsOutside(therm) {
    return therm.outside ?? isOutsideSensor(therm.display_name || therm.name);
}

// What's worth a look inside: a temperature in the Cold, Freezing or Hot zone, humidity in an orange or red one (js/comfort-zones.js;
// Cool, Warm and yellow humidity are only a little off). A sensor that has stopped reporting isn't judged.
function indoorConcerns() {
    const inside = [
        ...(sensorTableData?.thermometers || []).filter(t => !sensorIsOutside(t) && !t.hidden).map(t => ({ ...t, label: t.display_name || t.name })),
        ...(window.thermostats || []).map(t => ({ ...t, label: t.name || 'Thermostat' }))
    ].filter(t => { const age = minutesSince(t.updated); return age !== null && age < SENSOR_STALE_MINUTES; });
    const concerns = [];
    inside.forEach(t => {
        const temp = t.temp === null || t.temp === undefined || t.temp === '' ? null : Math.round(Number(t.temp));
        const zone = comfortZoneFor(temp);
        if (zone && ['freezing', 'cold', 'hot'].includes(zone.key)) concerns.push({ text: `${t.label} ${tempText(temp)} ${zone.name.toLowerCase()}`, style: comfortColorStyle(temp) });
        if (['poor', 'bad'].includes(humidityLevel(t.humidity))) {
            const humidity = Math.round(Number(t.humidity));
            concerns.push({ text: `${t.label} ${humidity}% ${humidity > comfortLimits.humidity[3] ? 'humid' : 'dry'}`, style: humidityColorStyle(humidity) });
        }
    });
    return { count: inside.length, concerns };
}

function sensorSectionHtml(outside) {
    if (outside) return '<strong><i class="fas fa-tree"></i> Outside</strong>';
    const { count, concerns } = indoorConcerns();
    const verdict = !count ? '' : concerns.length
        ? `<span class="sensor-verdict look"><i class="fas fa-triangle-exclamation"></i> ${concerns.length} to look at</span>`
        : '<span class="sensor-verdict fine"><i class="fas fa-circle-check"></i> All fine</span>';
    return `<strong><i class="fas fa-house"></i> Inside</strong>${verdict}${concerns.length
        ? `<div class="sensor-concerns">${concerns.map(c => `<span${c.style}>${escapeHtml(c.text)}</span>`).join('')}</div>` : ''}`;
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
                    <td><span${r.temp !== null ? comfortColorStyle(r.temp) : ''}>${r.temp !== null ? `${Math.round(tempValue(r.temp))}${tempUnitLabel()}` : muted('—')}</span></td>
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
// stats (7 and 30 days, whose history comes averaged): the exact highs and lows, worked out on the server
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
    return `<span class="temperature"${comfortColorStyle(therm.temp)}>${Math.round(tempValue(therm.temp))}${tempUnitLabel()}</span>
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
        const head = document.querySelector('#thermometer-list .sensor-section-head[data-outside="0"]');
        if (head) head.innerHTML = sensorSectionHtml(false);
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
            return cards.length ? `<div class="sensor-section-head" data-outside="${outside ? 1 : 0}">${sensorSectionHtml(outside)}</div>${cards.map(card => card.html).join('')}` : '';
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

// A sensor card's Rooms: a dropdown (closed, one line naming them) with a checkbox per room; its reading shows in
// every room ticked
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
                        <label class="window-inside-toggle" title="Stops this sensor turning on the warning on the Sensors menu. The warning on this card stays.">
                            <input type="checkbox" class="sensor-mute-check" ${therm.alert_muted ? 'checked' : ''}
                                   data-onchange="muteSensorAlert('${escapeHtml(therm.mac)}', this.checked)">
                            <i class="fas fa-bell-slash"></i> Mute menu warning
                        </label>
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

function sensorRoomsPickerHtml(rooms, selected) {
    const ids = (selected || []).map(Number);
    const names = rooms.filter(room => ids.includes(Number(room.id))).map(room => room.room_name);
    return `
        <details class="room-sensors sensor-rooms-picker">
            <summary><span class="room-sensors-label">Rooms</span>
                <span class="room-sensors-summary">${escapeHtml(names.length ? names.join(', ') : 'None')}</span>
                <span class="room-saved" aria-live="polite"></span></summary>
            <div class="room-sensor-list">
                ${rooms.map(room => `
                <label class="room-sensor-item">
                    <input type="checkbox" class="sensor-room-check" value="${room.id}" ${ids.includes(Number(room.id)) ? 'checked' : ''}>
                    <span>${escapeHtml(room.room_name)}</span>
                </label>`).join('')}
            </div>
        </details>`;
}

// The rooms ticked on a sensor card, and its dropdown's line updated to match
function sensorCardRooms(card) {
    const checks = [...card.querySelectorAll('.sensor-room-check')];
    const names = checks.filter(c => c.checked).map(c => c.parentElement.textContent.trim());
    const summary = card.querySelector('.sensor-rooms-picker .room-sensors-summary');
    if (summary) summary.textContent = names.length ? names.join(', ') : 'None';
    return checks.filter(c => c.checked).map(c => Number(c.value));
}

// The thermostat card's rooms (its name is set in the thermostat's own settings)
async function saveThermostatSensorRooms(card) {
    const id = card.dataset.mac.slice('thermostat:'.length);
    const rooms = sensorCardRooms(card);
    const saved = card.querySelector('.sensor-rooms-picker .room-saved');
    try {
        const response = await apiFetch('thermostat-settings', { method: 'POST', body: JSON.stringify({ id, sensor_rooms: rooms }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const thermostat = (window.thermostats || []).find(t => String(t.id) === String(id));
        if (thermostat) thermostat.sensor_rooms = rooms;
        saved.textContent = 'Saved';
        setTimeout(() => { saved.textContent = ''; }, 1500);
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
// nameChangedOnly: the name was what changed, so "Saved" shows by the name (else by the rooms)
async function saveThermometer(mac, nameChangedOnly = false, card = null) {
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
        const saved = card.querySelector(nameChangedOnly ? '.room-input-group .room-saved' : '.sensor-rooms-picker .room-saved')
            || card.querySelector('.room-saved');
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
            saveThermometer(card.dataset.mac, nameChanged, card);
        }
    });
    // ...and the same on the history popup's Settings tab
    document.getElementById('history-settings')?.addEventListener('change', e => {
        const panel = e.target.closest('[data-mac]');
        if (!panel) return;
        const nameChanged = e.target.matches('.thermometer-name') && e.target.value.trim() !== e.target.dataset.saved;
        if (nameChanged || e.target.matches('.sensor-room-check')) saveThermometer(panel.dataset.mac, nameChanged, panel);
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

// A Hue motion sensor's extra readings in its card header: motion now (or how long ago) and the light level
function hueSensorReadingsHtml(hue) {
    const motion = hue.motion ? 'now' : hue.motion_at ? `${formatAge(minutesSince(hue.motion_at))} ago` : '–';
    return `<span class="sensor-motion${hue.motion ? ' active' : ''}" title="Motion"><i class="fas fa-person-walking"></i> ${escapeHtml(motion)}</span>
        ${hue.light_lux !== null ? `<span class="sensor-light" title="Light level"><i class="fas fa-sun"></i> ${hue.light_lux} lx</span>` : ''}`;
}

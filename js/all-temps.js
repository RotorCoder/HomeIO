// js/all-temps.js - Sensor Data page: every sensor's readings, stats and the outside forecast

// Fixed sensor colors: indoor sensors take these slots in name order, Outside is drawn as a neutral dashed reference line
const ALL_TEMPS_COLORS = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'];
const ALL_TEMPS_OUTSIDE_COLOR = '#bdbdbd';
const ALL_TEMPS_EXTRA_COLOR = '#a3a29c';
const ALL_TEMPS_STALE_MINUTES = 120;
const ALL_TEMPS_COMFORT = { temperature: [68, 76], humidity: [30, 60] };
const ALL_TEMPS_RANGES = ['today', '24', '48', '168', '720'];
const ALL_TEMPS_INK = '#9e9e9e';
let allTempsRequest = 0;
let allTempsSensors = [];
let allTempsRange = '24';
let allTempsSort = { key: 'name', dir: 1 };

// The chosen period and hidden sensors are remembered per browser
const allTempsView = (() => {
    try {
        const saved = JSON.parse(localStorage.getItem('allTempsView')) || {};
        return {
            range: ALL_TEMPS_RANGES.includes(saved.range) ? saved.range : '24',
            hidden: new Set(saved.hidden || [])
        };
    } catch (e) {
        return { range: '24', hidden: new Set() };
    }
})();

function saveAllTempsView() {
    try {
        localStorage.setItem('allTempsView', JSON.stringify({ range: allTempsView.range, hidden: [...allTempsView.hidden] }));
    } catch (e) {
        // Storage blocked (private mode); the view just isn't remembered
    }
}

// Configuration > Sensors: the Sensor Data and Sensors tabs (templates/all-temps-popup.php). Each loads when first
// shown after opening; the last tab used opens next time.
function showSensors(tab) {
    let saved = null;
    try { saved = localStorage.getItem('sensorsTab'); } catch (e) { /* storage blocked */ }
    tab = ['data', 'list'].includes(tab) ? tab : (saved === 'list' ? 'list' : 'data');
    const popup = document.getElementById('all-temps-popup');
    popup.querySelectorAll('#sensors-data-panel, #sensors-list-panel').forEach(panel => delete panel.dataset.loaded);
    popup.style.display = 'block';
    setSensorsTab(tab);
}

function setSensorsTab(tab) {
    try { localStorage.setItem('sensorsTab', tab); } catch (e) { /* not remembered */ }
    const popup = document.getElementById('all-temps-popup');
    popup.dataset.tab = tab;  // the header's hidden-sensors button belongs to the Sensors tab (styles.css)
    document.querySelectorAll('#sensors-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    ['data', 'list'].forEach(key => { document.getElementById(`sensors-${key}-panel`).hidden = key !== tab; });
    if (tab === 'list' && typeof setSensorsView === 'function') setSensorsView(sensorsView);
    const panel = document.getElementById(`sensors-${tab}-panel`);
    if (panel.dataset.loaded) return;
    panel.dataset.loaded = '1';
    if (tab === 'data') startAllTempHistory();
    else startThermometerManagement();
}

// Old names (menu actions elsewhere): open that tab
function showAllTempHistory() { showSensors('data'); }
function showThermometerManagement() { showSensors('list'); }

async function startAllTempHistory() {
    document.querySelectorAll('#all-temps-history-range button').forEach(b => {
        b.classList.toggle('active', b.dataset.hours === allTempsView.range);
        b.setAttribute('aria-pressed', b.dataset.hours === allTempsView.range);
    });
    await loadAllTempHistory();
}

function hideAllTempsPopup() {
    document.getElementById('all-temps-popup').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', () => {
    const range = document.getElementById('all-temps-history-range');
    if (!range) return;
    range.addEventListener('click', event => {
        const button = event.target.closest('button[data-hours]');
        if (!button || button.classList.contains('active')) return;
        range.querySelectorAll('button').forEach(b => {
            b.classList.toggle('active', b === button);
            b.setAttribute('aria-pressed', b === button);
        });
        allTempsView.range = button.dataset.hours;
        saveAllTempsView();
        loadAllTempHistory();
    });

    const table = document.getElementById('all-temps-table');
    // A row shows or hides that sensor on the charts (the sensor cards above are gone); hovering one brings it forward
    table.addEventListener('click', event => {
        const row = event.target.closest('tr[data-mac]');
        if (row) toggleAllTempsSensor(row);
    });
    table.addEventListener('keydown', event => {
        const row = event.target.closest('tr[data-mac]');
        if (row && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); toggleAllTempsSensor(row); }
    });
    table.addEventListener('mouseover', event => {
        const row = event.target.closest('tr[data-mac]');
        if (row && !row.classList.contains('off')) highlightAllTempsSensor(row.dataset.mac);
    });
    table.addEventListener('mouseleave', () => highlightAllTempsSensor(null));
    table.addEventListener('click', event => {
        const th = event.target.closest('th[data-sort]');
        if (!th) return;
        allTempsSort = { key: th.dataset.sort, dir: allTempsSort.key === th.dataset.sort ? -allTempsSort.dir : 1 };
        renderAllTempsTable();
    });
});

function setAllTempsStatus(message) {
    const status = document.getElementById('all-temps-status');
    status.textContent = message || '';
    status.style.display = message ? 'block' : 'none';
}

async function loadAllTempHistory() {
    const range = allTempsView.range;
    const wrap = document.querySelector('#all-temps-popup .at-wrap');
    const request = ++allTempsRequest;
    // Short periods also show the outside forecast: to midnight for Today, half the period ahead otherwise
    const forecastHours = { today: null, '24': 12, '48': 24 }[range];
    const showForecast = range in { today: 1, '24': 1, '48': 1 };

    wrap.classList.add('loading');
    setAllTempsStatus(range === '720' ? 'Loading 30 days of readings…' : 'Loading…');

    try {
        const [data, advice] = await Promise.all([
            apiFetch(`all-thermometer-history?hours=${range}`),
            showForecast ? apiFetch('window-advice').catch(() => null) : null
        ]);
        if (request !== allTempsRequest) return;  // a newer range was picked while this one loaded

        if (!data.success) {
            throw new Error(data.error || 'Failed to load temperature history');
        }

        const bucketMs = (data.bucket_minutes || 15) * 60000;

        // Group the averaged readings by sensor
        const series = new Map();
        data.history.forEach(record => {
            if (!series.has(record.mac)) {
                series.set(record.mac, { mac: record.mac, name: record.device_name, points: [] });
            }
            series.get(record.mac).points.push({
                x: parseLocalTimestamp(record.timestamp).getTime(),
                temperature: record.temperature,
                humidity: record.humidity
            });
        });

        // Color follows the sensor, not its position in this range, so colors never shift between ranges
        const latest = new Map((data.sensors || []).map(s => [s.mac, s]));
        const allNames = [...new Set([
            ...(data.sensors || []).map(s => s.name),
            ...[...series.values()].map(s => s.name)
        ])].filter(name => !isOutsideSensor(name)).sort((a, b) => a.localeCompare(b));

        allTempsRange = range;
        allTempsSensors = [...series.values()].map(s => {
            const current = latest.get(s.mac);
            const outside = isOutsideSensor(s.name);
            const slot = allNames.indexOf(s.name);
            const lastPoint = s.points[s.points.length - 1];
            const updated = current ? parseLocalTimestamp(current.updated) : new Date(lastPoint.x);
            return {
                ...s,
                outside,
                color: outside ? ALL_TEMPS_OUTSIDE_COLOR : (ALL_TEMPS_COLORS[slot] || ALL_TEMPS_EXTRA_COLOR),
                temp: current && current.temp !== null ? Number(current.temp) : lastPoint.temperature,
                humidity: current && current.humidity !== null ? Number(current.humidity) : lastPoint.humidity,
                battery: current && current.battery !== null ? Number(current.battery) : null,
                stats: (data.stats || {})[s.mac] || {},
                updated,
                stale: (Date.now() - updated) > ALL_TEMPS_STALE_MINUTES * 60000
            };
        }).sort((a, b) => (b.outside - a.outside) || a.name.localeCompare(b.name));

        renderAllTempsSensors();
        renderAllTempsTable();

        if (!allTempsSensors.length) {
            destroyAllTempsCharts();
            setAllTempsStatus('No readings in this time range.');
            return;
        }

        // Outside forecast from the window advice timeline (already shifted toward the Outside sensor)
        const now = Date.now();
        const xMin = parseLocalTimestamp(data.start).getTime();
        let xMax = parseLocalTimestamp(data.end).getTime();
        let forecast = [];
        if (showForecast && advice && advice.success) {
            xMax = range === 'today'
                ? new Date().setHours(24, 0, 0, 0)
                : now + forecastHours * 3600000;
            forecast = (advice.timeline || [])
                .filter(h => h.forecast && h.outside_temp !== null)
                .map(h => ({ x: parseLocalTimestamp(h.time).getTime(), temperature: h.outside_temp, humidity: h.outside_humidity }))
                .filter(p => p.x <= xMax);
        }

        const view = {
            range, bucketMs, xMin, xMax, forecast,
            nights: range === '720' ? [] : (data.nights || []).map(n => n.map(t => parseLocalTimestamp(t).getTime()))
        };
        window.allTempsChart = renderAllTempsChart('all-temps-chart', window.allTempsChart, 'temperature', '°', view);
        window.allHumidityChart = renderAllTempsChart('all-humidity-chart', window.allHumidityChart, 'humidity', '%', view);
        document.getElementById('all-temps-forecast-key').style.display = forecast.length ? '' : 'none';
        setAllTempsStatus('');

    } catch (error) {
        if (request !== allTempsRequest) return;
        console.error('Error loading temperature history:', error);
        setAllTempsStatus('Could not load temperature history.');
        showError('Failed to load temperature history: ' + error.message);
    } finally {
        if (request === allTempsRequest) wrap.classList.remove('loading');
    }
}

// "4 PM" today, "Mon 4 PM" on other days, just the date for 7 and 30 days (their buckets are an hour or more)
function formatAllTempsTime(value) {
    if (!value) return '';
    const date = parseLocalTimestamp(value);
    if (allTempsRange === '168' || allTempsRange === '720') {
        return date.toLocaleDateString([], { month: 'short', day: 'numeric' });
    }
    const time = date.toLocaleTimeString([], { hour: 'numeric', minute: date.getMinutes() ? '2-digit' : undefined });
    return date.toDateString() === new Date().toDateString()
        ? time
        : `${date.toLocaleDateString([], { weekday: 'short' })} ${time}`;
}

function allTempsTrendIcon(trend) {
    if (trend === undefined || Math.abs(trend) < 0.5) return '';
    const up = trend > 0;
    return `<i class="fas fa-arrow-trend-${up ? 'up' : 'down'} at-trend ${up ? 'up' : 'down'}"
               title="${up ? 'Up' : 'Down'} ${Math.abs(tempDelta(trend)).toFixed(1)}° in the last hour"></i>`;
}

function renderAllTempsSensors() {
    const container = document.getElementById('all-temps-sensors');
    container.innerHTML = allTempsSensors.map(s => {
        const hidden = allTempsView.hidden.has(s.mac);
        const st = s.stats;
        const extremes = st.temp_max !== undefined
            ? `<span title="High"><i class="fas fa-arrow-up"></i> ${tempText(st.temp_max)} <small>${formatAllTempsTime(st.temp_max_at)}</small></span>
               <span title="Low"><i class="fas fa-arrow-down"></i> ${tempText(st.temp_min)} <small>${formatAllTempsTime(st.temp_min_at)}</small></span>`
            : '';
        const details = s.stale
            ? `<span class="at-sensor-stale"><i class="fas fa-circle-exclamation"></i> Last seen ${escapeHtml(formatLastSeen(s.updated))}</span>`
            : `${st.humidity_min !== undefined ? `<span title="Humidity range">${Math.round(st.humidity_min)}–${Math.round(st.humidity_max)}%</span>` : ''}
               ${s.battery !== null ? `<span title="Battery" style="color: ${getBatteryColor(s.battery)}"><i class="fas ${getBatteryIcon(s.battery)}"></i> ${s.battery}%</span>` : ''}`;
        return `
            <button type="button" class="at-sensor${hidden ? ' off' : ''}${s.stale ? ' stale' : ''}${s.outside ? ' outside' : ''}"
                    data-mac="${escapeHtml(s.mac)}" aria-pressed="${!hidden}" style="--sensor-color: ${s.color}">
                <span class="at-sensor-name"><span class="at-swatch${s.outside ? ' dashed' : ''}"></span>${escapeHtml(s.name)}</span>
                <span class="at-sensor-now">
                    <span class="at-sensor-temp">${tempText(s.temp)}</span>
                    ${allTempsTrendIcon(st.trend)}
                    ${s.humidity !== null && s.humidity !== undefined ? `<span class="at-sensor-humidity"><i class="fas fa-droplet"></i> ${Math.round(s.humidity)}%</span>` : ''}
                </span>
                <span class="at-sensor-meta">${extremes}</span>
                <span class="at-sensor-meta">${details}</span>
            </button>`;
    }).join('');

    container.querySelectorAll('.at-sensor').forEach(card => {
        card.addEventListener('click', () => toggleAllTempsSensor(card));
        // Phones fire mouseenter on tap, which would leave a line highlighted, so only real hover counts
        if (window.matchMedia('(hover: hover)').matches) {
            card.addEventListener('mouseenter', () => highlightAllTempsSensor(card.dataset.mac));
            card.addEventListener('mouseleave', () => highlightAllTempsSensor(null));
        }
    });
}

// card: a sensor card or a table row (data-mac)
function toggleAllTempsSensor(card) {
    const mac = card.dataset.mac;
    const show = allTempsView.hidden.has(mac);
    if (show) {
        allTempsView.hidden.delete(mac);
    } else {
        allTempsView.hidden.add(mac);
    }
    saveAllTempsView();
    card.classList.toggle('off', !show);
    card.setAttribute('aria-pressed', show);

    allTempsCharts().forEach(chart => {
        chart.data.datasets.forEach(ds => {
            if (ds.mac === mac) ds.hidden = !show;
        });
        chart.update();
    });
    renderAllTempsTable();
}

// Hovering a sensor card brings its line forward and fades the rest
function highlightAllTempsSensor(mac) {
    allTempsCharts().forEach(chart => {
        chart.data.datasets.forEach(ds => {
            ds.borderColor = !mac || ds.mac === mac ? ds.baseColor : `${ds.baseColor}33`;
            ds.borderWidth = mac && ds.mac === mac ? ds.baseWidth + 1.5 : ds.baseWidth;
        });
        chart.update('none');
    });
}

const ALL_TEMPS_COLUMNS = [
    { key: 'name', label: 'Sensor', value: s => s.name.toLowerCase() },
    { key: 'temp', label: 'Now', value: s => s.temp, unit: '°' },
    { key: 'temp_min', label: 'Low', value: s => s.stats.temp_min, unit: '°', group: 'Temperature' },
    { key: 'temp_avg', label: 'Avg', value: s => s.stats.temp_avg, unit: '°', decimals: 1, group: 'Temperature' },
    { key: 'temp_max', label: 'High', value: s => s.stats.temp_max, unit: '°', group: 'Temperature' },
    { key: 'humidity', label: 'Now', value: s => s.humidity, unit: '%', group: 'Humidity' },
    { key: 'humidity_min', label: 'Low', value: s => s.stats.humidity_min, unit: '%', group: 'Humidity' },
    { key: 'humidity_avg', label: 'Avg', value: s => s.stats.humidity_avg, unit: '%', decimals: 1, group: 'Humidity' },
    { key: 'humidity_max', label: 'High', value: s => s.stats.humidity_max, unit: '%', group: 'Humidity' },
    { key: 'trend', label: 'Last hour', value: s => s.stats.trend, unit: '°', decimals: 1, signed: true },
    { key: 'battery', label: 'Battery', value: s => s.battery, unit: '%' },
    { key: 'updated', label: 'Updated', value: s => s.updated.getTime() }
];

function renderAllTempsTable() {
    const table = document.getElementById('all-temps-table');
    const column = ALL_TEMPS_COLUMNS.find(c => c.key === allTempsSort.key) || ALL_TEMPS_COLUMNS[0];
    const rows = [...allTempsSensors].sort((a, b) => {
        const va = column.value(a), vb = column.value(b);
        if (va === undefined || va === null) return 1;
        if (vb === undefined || vb === null) return -1;
        return (va < vb ? -1 : va > vb ? 1 : 0) * allTempsSort.dir;
    });

    const cell = (c, s) => {
        if (c.key === 'name') {
            return `<td><span class="at-swatch${s.outside ? ' dashed' : ''}" style="--sensor-color: ${s.color}"></span>${escapeHtml(s.name)}</td>`;
        }
        if (c.key === 'updated') {
            return `<td class="${s.stale ? 'at-cell-stale' : ''}">${escapeHtml(formatLastSeen(s.updated))}</td>`;
        }
        const raw = c.value(s);
        if (raw === undefined || raw === null) return '<td>–</td>';
        const v = c.unit !== '°' ? raw : c.signed ? tempDelta(raw) : tempValue(raw);  // °F in the person's unit (js/units.js)
        const text = `${c.signed && v > 0 ? '+' : ''}${v.toFixed(c.decimals || 0)}${c.unit}`;
        return `<td>${text}</td>`;
    };

    const sortMark = c => c.key === allTempsSort.key ? (allTempsSort.dir > 0 ? ' ▲' : ' ▼') : '';
    table.innerHTML = `
        <thead>
            <tr class="at-table-groups">
                <th colspan="2"></th><th colspan="3">Temperature</th><th colspan="4">Humidity</th><th colspan="3"></th>
            </tr>
            <tr>${ALL_TEMPS_COLUMNS.map(c => `<th data-sort="${c.key}">${c.label}${sortMark(c)}</th>`).join('')}</tr>
        </thead>
        <tbody>
            ${rows.map(s => `<tr class="at-row${allTempsView.hidden.has(s.mac) ? ' off' : ''}" data-mac="${escapeHtml(s.mac)}" tabindex="0"
                aria-pressed="${!allTempsView.hidden.has(s.mac)}" title="Show or hide on the charts">${ALL_TEMPS_COLUMNS.map(c => cell(c, s)).join('')}</tr>`).join('')}
        </tbody>`;
}

function allTempsCharts() {
    return [window.allTempsChart, window.allHumidityChart].filter(Boolean);
}

function destroyAllTempsCharts() {
    ['allTempsChart', 'allHumidityChart'].forEach(key => {
        if (window[key]) {
            window[key].destroy();
            window[key] = null;
        }
    });
}

// Behind the lines: night shading, the comfort band, midnight lines and "now". In front: the shared hover line.
const allTempsBackdropPlugin = {
    id: 'allTempsBackdrop',
    beforeDatasetsDraw(chart) {
        const { ctx, chartArea: area, scales: { x, y } } = chart;
        const view = chart.$view;
        if (!view) return;  // first draw can come before renderAllTempsChart attaches the view
        const vline = (value, color, dash) => {
            const px = x.getPixelForValue(value);
            if (px < area.left || px > area.right) return;
            ctx.strokeStyle = color;
            ctx.setLineDash(dash || []);
            ctx.beginPath(); ctx.moveTo(px, area.top); ctx.lineTo(px, area.bottom); ctx.stroke();
        };
        ctx.save();

        ctx.fillStyle = 'rgba(0, 0, 0, 0.22)';
        view.nights.forEach(([dusk, dawn]) => {
            const left = Math.max(x.getPixelForValue(dusk), area.left);
            const right = Math.min(x.getPixelForValue(dawn), area.right);
            if (right > left) ctx.fillRect(left, area.top, right - left, area.bottom - area.top);
        });

        if (chart.$field === 'temperature') {
            // Cold to hot comfort bands (js/comfort-zones.js), a little fainter on this dark chart
            drawComfortZones(chart, 'y', { fillOpacity: 0.09, labelOpacity: 0.6 });
        } else {
            const [low, high] = ALL_TEMPS_COMFORT[chart.$field];
            const top = Math.max(y.getPixelForValue(high), area.top);
            const bottom = Math.min(y.getPixelForValue(low), area.bottom);
            if (bottom > top) {
                ctx.fillStyle = 'rgba(111, 207, 151, 0.07)';
                ctx.fillRect(area.left, top, area.right - area.left, bottom - top);
            }
        }

        ctx.lineWidth = 1;
        if (view.range !== '720') {
            for (let day = new Date(view.xMin).setHours(24, 0, 0, 0); day < view.xMax; day = new Date(day).setHours(24, 0, 0, 0)) {
                vline(day, 'rgba(255, 255, 255, 0.1)');
            }
        }
        if (view.xMax > Date.now() + 60000) {
            vline(Date.now(), 'rgba(255, 255, 255, 0.5)', [3, 3]);
        }
        ctx.restore();
    },
    afterDatasetsDraw(chart) {
        if (chart.$crossX === null || chart.$crossX === undefined) return;
        const { ctx, chartArea: area, scales: { x } } = chart;
        const px = x.getPixelForValue(chart.$crossX);
        if (px < area.left || px > area.right) return;
        ctx.save();
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.35)';
        ctx.lineWidth = 1;
        ctx.beginPath(); ctx.moveTo(px, area.top); ctx.lineTo(px, area.bottom); ctx.stroke();
        ctx.restore();
    },
    // Pointing at one chart shows the same moment on the other
    afterEvent(chart, args) {
        if (!chart.$view) return;
        const event = args.event;
        const area = chart.chartArea;
        if (event.type === 'mouseout' || (event.type === 'mousemove' && (event.x < area.left || event.x > area.right))) {
            syncAllTempsCharts(chart, null);
            args.changed = true;
        } else if (event.type === 'mousemove') {
            syncAllTempsCharts(chart, chart.scales.x.getValueForPixel(event.x));
            args.changed = true;
        }
    }
};

function syncAllTempsCharts(source, xValue) {
    allTempsCharts().forEach(chart => {
        chart.$crossX = xValue;
        if (chart === source) return;
        if (xValue === null) {
            chart.setActiveElements([]);
            chart.tooltip.setActiveElements([], { x: 0, y: 0 });
        } else {
            const elements = nearestAllTempsElements(chart, xValue);
            chart.setActiveElements(elements);
            chart.tooltip.setActiveElements(elements, { x: chart.scales.x.getPixelForValue(xValue), y: chart.chartArea.top });
        }
        chart.update('none');
    });
}

// Each visible line's point nearest to x, skipping lines with no reading close by
function nearestAllTempsElements(chart, x) {
    const elements = [];
    chart.data.datasets.forEach((ds, datasetIndex) => {
        if (!chart.isDatasetVisible(datasetIndex) || !ds.data.length) return;
        let lo = 0, hi = ds.data.length - 1;
        while (lo < hi) {
            const mid = (lo + hi) >> 1;
            if (ds.data[mid].x < x) lo = mid + 1; else hi = mid;
        }
        const index = lo > 0 && Math.abs(ds.data[lo - 1].x - x) < Math.abs(ds.data[lo].x - x) ? lo - 1 : lo;
        if (Math.abs(ds.data[index].x - x) <= chart.$view.bucketMs * 1.5) {
            elements.push({ datasetIndex, index });
        }
    });
    return elements;
}

function renderAllTempsChart(canvasId, existing, field, unit, view) {
    if (existing) existing.destroy();

    const decimals = field === 'temperature' ? 1 : 0;
    const datasets = allTempsSensors.map(s => ({
        label: s.name,
        mac: s.mac,
        data: s.points.filter(p => p[field] !== null).map(p => ({ x: p.x, y: p[field] })),
        baseColor: s.color,
        baseWidth: s.outside ? 2.5 : 2,
        borderColor: s.color,
        backgroundColor: s.color,
        borderWidth: s.outside ? 2.5 : 2,
        borderDash: s.outside ? [6, 4] : [],
        tension: 0.3,
        pointRadius: 0,
        pointHoverRadius: 4,
        pointHoverBorderWidth: 2,
        pointHoverBorderColor: '#ffffff',
        spanGaps: view.bucketMs * 2.5,  // break the line when a sensor stops reporting
        hidden: allTempsView.hidden.has(s.mac),
        order: s.outside ? 1 : 0
    }));

    // Forecast continues the Outside line, dotted, from its last reading
    const outside = allTempsSensors.find(s => s.outside);
    if (outside && view.forecast.length) {
        const last = outside.points.filter(p => p[field] !== null).pop();
        datasets.push({
            label: 'Outside forecast',
            mac: outside.mac,
            data: [...(last ? [{ x: last.x, y: last[field] }] : []), ...view.forecast.map(p => ({ x: p.x, y: p[field] }))],
            baseColor: ALL_TEMPS_OUTSIDE_COLOR,
            baseWidth: 2,
            borderColor: ALL_TEMPS_OUTSIDE_COLOR,
            backgroundColor: ALL_TEMPS_OUTSIDE_COLOR,
            borderWidth: 2,
            borderDash: [2, 4],
            tension: 0.3,
            pointRadius: 0,
            pointHoverRadius: 4,
            spanGaps: true,
            hidden: allTempsView.hidden.has(outside.mac),
            order: 2
        });
    }

    const short = view.range === 'today' || view.range === '24' || view.range === '48';
    const chart = new Chart(document.getElementById(canvasId).getContext('2d'), {
        type: 'line',
        data: { datasets },
        plugins: [allTempsBackdropPlugin],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 300 },
            interaction: { mode: 'nearest', axis: 'x', intersect: false },
            layout: { padding: { top: 4, right: 4 } },
            scales: {
                x: {
                    type: 'time',
                    min: view.xMin,
                    max: view.xMax,
                    time: {
                        unit: short ? 'hour' : 'day',
                        displayFormats: { hour: 'h a', day: 'MMM d' },
                        tooltipFormat: short ? 'EEE h:mm a' : 'EEE MMM d, h a'
                    },
                    grid: { display: false },
                    ticks: { color: ALL_TEMPS_INK, maxRotation: 0, autoSkipPadding: 16, font: { size: 11 } }
                },
                y: {
                    grace: '5%',
                    grid: { color: 'rgba(255, 255, 255, 0.08)', drawBorder: false },
                    ticks: { color: ALL_TEMPS_INK, maxTicksLimit: 6, font: { size: 11 }, callback: value => unit === '°' ? tempText(value) : `${value}${unit}` }
                }
            },
            plugins: {
                legend: { display: false },  // the sensor cards above act as the legend
                tooltip: {
                    backgroundColor: '#242424',
                    titleColor: '#e6e6e6',
                    bodyColor: '#e6e6e6',
                    borderColor: '#3a3a3a',
                    borderWidth: 1,
                    padding: 10,
                    boxWidth: 10,
                    boxHeight: 10,
                    boxPadding: 4,
                    usePointStyle: true,
                    itemSort: (a, b) => b.parsed.y - a.parsed.y,
                    callbacks: {
                        label: context => ` ${context.dataset.label}  ${unit === '°' ? tempText(context.parsed.y, decimals) : `${context.parsed.y.toFixed(decimals)}${unit}`}`,
                        labelColor: context => ({
                            borderColor: context.dataset.baseColor,
                            backgroundColor: context.dataset.baseColor
                        })
                    }
                }
            }
        }
    });
    chart.$view = view;
    chart.$field = field;
    chart.$crossX = null;
    return chart;
}

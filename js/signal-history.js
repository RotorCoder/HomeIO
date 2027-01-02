// js/signal-history.js - A device's signal over time, in a popup from the Connection row of its settings (js/config.js): Wi-Fi in dBm
// or Zigbee link quality, over the same zones as the sensors' signal graphs (js/temperature.js, js/comfort-zones.js; set in
// Sensors > Config). api device-signal-history, shared/device_signal.php. Hue bulbs and wired devices have none.

const SIGNAL_REFRESH_MS = 30000;
let signalView = null;  // { device, hours, chart, timer } while it's open

const SIGNAL_KINDS = {
    wifi: { levels: () => WIFI_SIGNAL_LEVELS, open: 15, text: v => `${Math.round(v)} dBm`, title: 'Wi-Fi signal <span>dBm, nearer 0 is stronger</span>' },
    zigbee: { levels: () => LINK_LEVELS, open: 255, ends: [0, 255], text: v => String(Math.round(v)), title: 'Zigbee link quality <span>0–255, higher is better</span>' }
};

function showSignalHistory(deviceId, name) {
    hideSignalHistory();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay choice-popup';
    popup.id = 'signal-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-signal"></i> ${escapeHtml(name)} signal</h3>
                <button data-onclick="hideSignalHistory()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="tstat-history power-view">
                    <div class="time-row">
                        <div class="history-controls">
                            <div class="at-range pv-range" role="group" aria-label="Time range">
                                ${[[1, '60 min'], [24, '24 hours'], [168, '7 days'], [720, '30 days'], [2160, '90 days'], [8760, '1 year']].map(([hours, label]) => `
                                    <button type="button" data-hours="${hours}" data-onclick="loadSignalHistory(${hours})">${label}</button>`).join('')}
                            </div>
                        </div>
                        ${periodNavHtml('signal')}
                    </div>
                    <div class="history-stats signal-stats"></div>
                    <div class="history-graph-head"><h4 class="signal-title"></h4>
                        ${dataTableButton(`${name} signal`, 'signal-table')}
                    </div>
                    <div class="tstat-history-chart">
                        <canvas class="signal-canvas"></canvas>
                        <div class="power-empty signal-empty" style="display: none;">No signal readings in this period.</div>
                    </div>
                    <div class="data-table-source" id="signal-table"></div>
                </div>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) hideSignalHistory();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    resetPeriod('signal');
    signalView = { device: deviceId, hours: 24, popup, chart: null };
    signalView.timer = setInterval(() => {
        if (signalView && !document.hidden && periodSpan('signal', signalView.hours).current) loadSignalHistory(signalView.hours);
    }, SIGNAL_REFRESH_MS);
    loadSignalHistory(24);
}

function hideSignalHistory() {
    if (!signalView) return;
    clearInterval(signalView.timer);
    signalView.chart?.destroy();
    if (document.getElementById('data-table-popup')?.querySelector('#signal-table')) closeDataTable();
    signalView.popup.remove();
    signalView = null;
}

async function loadSignalHistory(hours) {
    const view = signalView;
    if (!view) return;
    view.hours = hours;
    view.popup.querySelectorAll('.pv-range button').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.hours) === hours));
    showPeriodNav('signal', hours, loadSignalHistory);
    const asked = periodQuery('signal', hours);
    try {
        const response = await apiFetch(`device-signal-history?device=${encodeURIComponent(view.device)}&hours=${hours}${asked}`);
        if (!response.success) throw new Error(response.error || 'Failed to load the signal history');
        if (signalView !== view || view.hours !== hours || asked !== periodQuery('signal', hours)) return;  // closed or changed meanwhile
        renderSignalStats(view, response);
        renderSignalChart(view, response);
        renderSignalTable(response, hours);
    } catch (error) {
        if (signalView !== view) return;
        console.error('Signal history error:', error);
        view.popup.querySelector('.signal-stats').innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function signalValueHtml(kind, value) {
    if (value === null || value === undefined) return '–';
    return `<span class="zigbee-lqi ${kind.levels().find(level => value >= level.min).cls}">${kind.text(value)}</span>`;
}

function signalWhen(at, hours) {
    return parseLocalTimestamp(at).toLocaleString([], hours <= 24 ? { hour: 'numeric', minute: '2-digit' }
        : hours === 8760 ? { month: 'short', day: 'numeric', year: 'numeric' }
        : { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

function renderSignalStats(view, { kind, now, points }) {
    const k = SIGNAL_KINDS[kind], hours = view.hours;
    const low = points.length ? points.reduce((a, b) => (b.low < a.low ? b : a)) : null;
    const high = points.length ? points.reduce((a, b) => (b.high > a.high ? b : a)) : null;
    const average = points.length ? points.reduce((sum, p) => sum + p.avg, 0) / points.length : null;
    // The latest isn't about a chosen day; one from a while ago (the device is off or away) says when
    const nowAt = now ? parseLocalTimestamp(now.at) : null;
    const old = nowAt && Date.now() - nowAt > 20 * 60000;
    const stat = (label, value, at, shown = true) => `
        <div class="history-stat" ${shown ? '' : 'style="display: none"'}>
            <span class="history-stat-label">${label}</span><span>${signalValueHtml(k, value)}${at ? ` <small>${at}</small>` : ''}</span>
        </div>`;
    view.popup.querySelector('.signal-title').innerHTML = k.title;
    view.popup.querySelector('.signal-stats').innerHTML =
        stat(old ? 'Last heard' : 'Now', now?.signal, nowAt ? signalWhen(now.at, old ? 168 : 24) : '', !periodSpan('signal', hours).chosen)
        + stat('Average', average, '')
        + stat('Weakest', low?.low, low ? signalWhen(low.at, hours) : '')
        + stat('Strongest', high?.high, high ? signalWhen(high.at, hours) : '');
}

function renderSignalChart(view, { kind, points }) {
    const k = SIGNAL_KINDS[kind], hours = view.hours;
    view.popup.querySelector('.signal-empty').style.display = points.length ? 'none' : '';
    const canvas = view.popup.querySelector('.signal-canvas');
    canvas.style.visibility = points.length ? '' : 'hidden';
    view.chart?.destroy();
    view.chart = null;
    if (!points.length) return;
    const data = points.map(p => ({ x: parseLocalTimestamp(p.at).getTime(), y: p.avg, low: p.low, high: p.high }));
    const graph = { limits: () => levelLimits(k.levels()), open: k.open, ends: k.ends };
    const span = periodSpan('signal', hours);
    const ink = document.documentElement.dataset.theme === 'light' ? '#1f2937' : '#f1f5f9';
    const dots = points.length < 40 ? 2 : 0;
    view.chart = new Chart(canvas.getContext('2d'), {
        type: 'line',
        plugins: [{ id: 'signalZones', beforeDatasetsDraw: chart => drawLevelZones(chart, k.levels()) }],
        data: { datasets: [{ data, borderColor: ink, backgroundColor: ink, borderWidth: 2, tension: hours === 1 ? 0 : 0.3,
            // A gap is a time it wasn't connected. (Before HomeIO kept it, Wi-Fi's is an average a day: longer ranges join those.)
            spanGaps: (hours <= 24 ? 1.5 : hours <= 168 ? 4 : 60) * 3600000,
            pointRadius: dots, pointBorderWidth: 0, pointHoverRadius: 5 }] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { type: 'time', min: span.start, max: span.end,
                     time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : hours === 8760 ? 'month' : 'day', stepSize: hours === 1 ? 10 : undefined,
                             ...(hours === 8760 ? { displayFormats: { month: 'MMM' }, tooltipFormat: 'EEE MMM d, yyyy' } : {}) },
                     ticks: window.innerWidth < 700 ? { minRotation: 45, maxRotation: 45 } : {} },
                y: { ...historyScale(graph, data.flatMap(p => [{ y: p.y }])), ticks: { maxTicksLimit: 7, precision: 0, includeBounds: false },
                     afterFit: scale => { scale.width = chartOnPhone() ? 30 : 40; } }
            },
            plugins: {
                legend: { display: false },
                tooltip: { displayColors: false, callbacks: { label: item => (item.raw.low === item.raw.high ? k.text(item.raw.y)
                    : [`Average ${k.text(item.raw.y)}`, `${k.text(item.raw.low)} to ${k.text(item.raw.high)}`]) } }
            }
        }
    });
}

function renderSignalTable({ kind, points }, hours) {
    const k = SIGNAL_KINDS[kind];
    document.getElementById('signal-table').innerHTML = points.length ? `
        <div class="history-table-container"><table class="history-table">
            <thead><tr><th>Time</th><th>Average</th><th>Weakest</th><th>Strongest</th></tr></thead>
            <tbody>${[...points].reverse().map(p => `<tr><td>${signalWhen(p.at, hours === 24 && periodSpan('signal', hours).chosen ? 24 : Math.max(hours, 168))}</td>
                <td>${signalValueHtml(k, p.avg)}</td><td>${signalValueHtml(k, p.low)}</td><td>${signalValueHtml(k, p.high)}</td></tr>`).join('')}</tbody>
        </table></div>` : '<p class="choice-none">No signal readings in this period.</p>';
}

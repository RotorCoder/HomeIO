// js/windows.js - Window open/close indicator in the room headers and its details popup

let windowAdvice = null;

const WINDOW_STATE_TEXT = {
    open: 'Open the windows',
    close: 'Keep the windows closed',
    unknown: 'Not sure right now'
};

// Header button; ui.js puts one in every room header
function windowIndicatorHtml() {
    return `<button type="button" class="window-indicator${windowAdvice && windowAdvice.close_soon ? ' close-soon' : ''}" data-onclick="showWindowPopup()"
                data-state="${windowAdvice ? windowAdvice.state : 'unknown'}"
                title="${windowAdvice ? escapeHtml(windowIndicatorTitle()) : 'Windows'}">
            <i class="fas fa-wind"></i>
        </button>`;
}

function windowIndicatorTitle() {
    const a = windowAdvice;
    if (a.close_soon) return `Windows: close by ${formatWindowTime(a.next_change.time)}`;
    return `Windows: ${a.state === 'open' ? 'open' : a.state === 'close' ? 'closed' : 'unknown'} - ${a.reason}`;
}

async function loadWindowAdvice() {
    try {
        const response = await apiFetch('window-advice');
        if (!response.success) throw new Error(response.error || 'Failed to load window advice');
        windowAdvice = response;
        document.querySelectorAll('.window-indicator').forEach(button => {
            button.dataset.state = windowAdvice.state;
            button.classList.toggle('close-soon', !!windowAdvice.close_soon);
            button.title = windowIndicatorTitle();
        });
        if (document.getElementById('window-popup').style.display === 'block') {
            renderWindowPopup();
        }
        renderWindowSensorSetting();
    } catch (error) {
        console.error('Window advice error:', error);
    }
}

// "1 PM", "tomorrow 1 PM" or "Wed 1 PM"
function formatWindowTime(value) {
    const date = parseLocalTimestamp(value);
    const time = date.toLocaleTimeString([], { hour: 'numeric', minute: date.getMinutes() ? '2-digit' : undefined });
    const days = Math.round((new Date(date).setHours(0, 0, 0, 0) - new Date().setHours(0, 0, 0, 0)) / 86400000);
    if (days === 0) return time;
    if (days === 1) return `tomorrow ${time}`;
    return `${date.toLocaleDateString([], { weekday: 'short' })} ${time}`;
}

async function showWindowPopup() {
    document.getElementById('window-popup').style.display = 'block';
    renderWindowPopup();
    await loadWindowAdvice();
}

function hideWindowPopup() {
    document.getElementById('window-popup').style.display = 'none';
}

function renderWindowPopup() {
    const container = document.getElementById('window-advice-content');
    const a = windowAdvice;
    if (!a) {
        container.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading forecast...</div>';
        return;
    }

    const reading = (label, sensor) => sensor ? `
        <div class="window-reading${sensor.stale ? ' stale' : ''}">
            <span class="window-reading-label">${escapeHtml(label)}</span>
            <span class="window-reading-value">${tempText(sensor.temp)} <small>${Math.round(sensor.humidity)}%</small></span>
            ${sensor.stale ? `<small>Last seen ${escapeHtml(formatLastSeen(parseLocalTimestamp(sensor.updated)))}</small>` : ''}
        </div>` : '';

    let forecast;
    if (!a.weather) {
        forecast = 'Forecast unavailable';
    } else if (a.close_soon) {
        forecast = `<strong>Close by ${formatWindowTime(a.next_change.time)}</strong>: ${escapeHtml(a.next_change.reason)}`;
    } else if (a.next_change) {
        const verb = a.next_change.state === 'open' ? 'Open' : 'Close';
        forecast = `<strong>${verb} around ${formatWindowTime(a.next_change.time)}</strong>: ${escapeHtml(a.next_change.reason)}
            <small>(outside about ${tempText(a.next_change.outside_temp)}, ${a.next_change.outside_humidity}%)</small>`;
    } else if (a.state !== 'unknown') {
        forecast = 'No change expected in the next 24 hours';
    } else {
        forecast = 'No forecast until the sensors report again';
    }

    const s = a.settings;

    container.innerHTML = `
        <div class="window-status" data-state="${a.state}">
            <i class="fas fa-wind"></i>
            <div>
                <div class="window-status-title">${WINDOW_STATE_TEXT[a.state]}</div>
                <div class="window-status-reason">${escapeHtml(a.reason)}</div>
            </div>
        </div>

        <div class="window-forecast${a.close_soon ? ' close-soon' : ''}">
            <i class="fas fa-clock"></i> <span>${forecast}</span>
        </div>

        ${a.timeline.length ? `
        <div class="window-chart-card">
            <div class="window-chart"><canvas id="window-chart"></canvas></div>
            <div class="window-legend">
                <span><i style="background: ${WINDOW_CHART_COLORS.outside}"></i>Outside</span>
                <span><i style="background: ${WINDOW_CHART_COLORS.inside}"></i>Inside</span>
                <span><i style="background: ${WINDOW_CHART_COLORS.humidity}"></i>Humidity</span>
                <span><i class="band"></i>Windows open</span>
                <span class="window-muted">Dashed = forecast</span>
            </div>
        </div>` : ''}

        <div class="window-readings">
            ${reading(a.inside ? `Inside (${a.inside.name})` : 'Inside', a.inside)}
            ${reading('Outside', a.outside)}
            ${a.weather ? `
            <div class="window-reading">
                <span class="window-reading-label">Forecast now</span>
                <span class="window-reading-value">${tempText(a.weather.temp)} <small>${Math.round(a.weather.humidity)}%</small></span>
                <small><i class="fas fa-cloud-rain"></i> ${a.weather.rain_chance ?? 0}% chance of rain</small>
            </div>` : ''}
        </div>

        <p class="window-muted">
            Target ${tempText(s.target)}. Opens when outside is ${tempText(tempDelta(s.margin))} better than inside, or ${Math.round(tempValue(s.range_low))}-${tempText(s.range_high)}
            when inside is near target. Closes when outside humidity is above ${s.humidity_limit}% or rain is likely.
            Changes show after holding for 15 minutes. The inside sensor is set in Sensors (Use for window indicator).
        </p>`;

    renderWindowChart(a.timeline);
}

// Today and the next 2 days: outside/inside temperature and outside humidity, with open-window hours shaded.
// Dashed lines are forecast; the inside line is assumed to stay flat.
const WINDOW_CHART_COLORS = { outside: '#f5b942', inside: '#cfcfcf', humidity: '#7cb7ff', open: 'rgba(111, 207, 151, 0.18)' };
let windowChart = null;
let windowChartHours = [];

const windowBandsPlugin = {
    id: 'windowBands',
    beforeDatasetsDraw(chart) {
        const { ctx, chartArea, scales: { x } } = chart;
        const hours = windowChartHours;
        ctx.save();
        ctx.fillStyle = WINDOW_CHART_COLORS.open;
        hours.forEach(h => {
            if (h.state !== 'open') return;
            const start = parseLocalTimestamp(h.time).getTime();
            const left = Math.max(x.getPixelForValue(start), chartArea.left);
            const right = Math.min(x.getPixelForValue(start + 3600000), chartArea.right);
            ctx.fillRect(left, chartArea.top, right - left, chartArea.bottom - chartArea.top);
        });

        // Midnight separators and a "now" line
        ctx.lineWidth = 1;
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.12)';
        hours.forEach(h => {
            const time = parseLocalTimestamp(h.time);
            if (time.getHours() !== 0 || h === hours[0]) return;
            const px = x.getPixelForValue(time.getTime());
            ctx.beginPath(); ctx.moveTo(px, chartArea.top); ctx.lineTo(px, chartArea.bottom); ctx.stroke();
        });
        const now = x.getPixelForValue(Date.now());
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.55)';
        ctx.setLineDash([3, 3]);
        ctx.beginPath(); ctx.moveTo(now, chartArea.top); ctx.lineTo(now, chartArea.bottom); ctx.stroke();
        ctx.restore();
    }
};

function renderWindowChart(hours) {
    if (windowChart) {
        windowChart.destroy();
        windowChart = null;
    }
    const canvas = document.getElementById('window-chart');
    if (!canvas || !hours.length) return;
    windowChartHours = hours;

    const ink = '#9e9e9e';
    const isForecast = index => hours[index] && hours[index].forecast;
    const line = (label, field, color, axis, width) => ({
        label,
        data: hours.map(h => ({ x: parseLocalTimestamp(h.time).getTime(), y: h[field] })),
        yAxisID: axis,
        borderColor: color,
        backgroundColor: color,
        borderWidth: width,
        tension: 0.3,
        pointRadius: 0,
        pointHoverRadius: 3,
        spanGaps: false,
        segment: { borderDash: ctx => isForecast(ctx.p1DataIndex) ? [5, 4] : undefined }
    });
    const first = parseLocalTimestamp(hours[0].time).getTime();
    const last = parseLocalTimestamp(hours[hours.length - 1].time).getTime() + 3600000;

    windowChart = new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: {
            datasets: [
                line('Outside', 'outside_temp', WINDOW_CHART_COLORS.outside, 'y', 2),
                line('Inside', 'inside_temp', WINDOW_CHART_COLORS.inside, 'y', 1.5),
                line('Humidity', 'outside_humidity', WINDOW_CHART_COLORS.humidity, 'humidity', 1.5)
            ]
        },
        plugins: [windowBandsPlugin],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    min: first,
                    max: last,
                    time: { unit: 'hour', stepSize: 6, tooltipFormat: 'EEE h a' },
                    grid: { display: false },
                    ticks: {
                        color: ink,
                        maxRotation: 0,
                        autoSkipPadding: 12,
                        font: { size: 11 },
                        // Time scales pass the formatted label first; the timestamp is in ticks[index]
                        callback: (label, index, ticks) => {
                            const date = new Date(ticks[index].value);
                            return date.getHours() === 0
                                ? date.toLocaleDateString([], { weekday: 'short' })
                                : date.toLocaleTimeString([], { hour: 'numeric' });
                        }
                    }
                },
                y: {
                    position: 'left',
                    grace: '5%',
                    grid: { color: 'rgba(255, 255, 255, 0.08)', drawBorder: false },
                    ticks: { color: ink, maxTicksLimit: 6, font: { size: 11 }, callback: value => tempText(value) }
                },
                humidity: {
                    position: 'right',
                    min: 0,
                    max: 100,
                    grid: { display: false, drawBorder: false },
                    ticks: { color: ink, maxTicksLimit: 6, font: { size: 11 }, callback: value => `${value}%` }
                }
            },
            plugins: {
                legend: { display: false },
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
                    callbacks: {
                        label: context => context.parsed.y === null ? null
                            : ` ${context.dataset.label}  ${context.dataset.yAxisID === 'humidity' ? `${Math.round(context.parsed.y)}%` : tempText(context.parsed.y)}`,
                        afterBody: items => {
                            const h = hours[items[0].dataIndex];
                            const lines = [`Windows: ${h.state === 'open' ? 'open' : h.state === 'close' ? 'closed' : 'unknown'}`];
                            if (h.rain_chance) lines.push(`Rain chance: ${h.rain_chance}%`);
                            if (h.forecast) lines.push('Forecast');
                            return lines;
                        }
                    }
                }
            }
        }
    });
}

// "Use for window indicator" checkboxes on the Sensor Management cards: exactly one inside sensor
// is used, so ticking one moves it there and the ticked one can't be cleared
function renderWindowSensorSetting() {
    const insideMac = windowAdvice?.inside?.mac;
    document.querySelectorAll('.window-inside-check').forEach(cb => {
        cb.checked = cb.dataset.mac === insideMac;
    });
}

async function toggleWindowSensor(checkbox) {
    if (!checkbox.checked) {
        checkbox.checked = true;  // tick another sensor to switch
        return;
    }
    document.querySelectorAll('.window-inside-check').forEach(cb => {
        cb.checked = cb === checkbox;
    });
    await saveWindowSensor(checkbox.dataset.mac);
}

async function saveWindowSensor(mac) {
    try {
        const response = await apiFetch('window-settings', {
            method: 'POST',
            body: JSON.stringify({ inside_mac: mac })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
    } catch (error) {
        showError('Failed to save inside sensor: ' + error.message);
    }
    await loadWindowAdvice();  // also puts the checkboxes back if the save failed
}

document.addEventListener('DOMContentLoaded', () => {
    loadWindowAdvice();
    setInterval(loadWindowAdvice, 60 * 1000);
});

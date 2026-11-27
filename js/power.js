// js/power.js - Power history: what a plug that measures power (VeSync outlets) has been drawing

let powerHistoryDevice = null;
let powerHistoryHours = 24;
let powerHistoryChart = null;

// Opened from a plug's settings, over that popup
function showPowerHistory(deviceId, name) {
    document.getElementById('power-popup')?.remove();
    powerHistoryDevice = deviceId;
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'power-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-bolt"></i> ${escapeHtml(name)} power</h3>
                <button onclick="hidePowerHistory()" class="close-popup-btn" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="tstat-history">
                    <div class="history-controls">
                        <div class="at-range" id="power-range" role="group" aria-label="Time range">
                            ${[[24, '24 hours'], [168, '7 days'], [720, '30 days']].map(([hours, label]) => `
                                <button type="button" data-hours="${hours}" onclick="loadPowerHistory(${hours})">${label}</button>`).join('')}
                        </div>
                    </div>
                    <div id="power-stats" class="history-stats"></div>
                    <div class="tstat-history-chart">
                        <canvas id="power-history-chart"></canvas>
                        <div id="power-empty" class="power-empty" style="display: none;">No power readings in this period yet.</div>
                    </div>
                    <div id="power-cycles"></div>
                </div>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) hidePowerHistory();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadPowerHistory(24);
}

function hidePowerHistory() {
    powerHistoryChart?.destroy();
    powerHistoryChart = null;
    document.getElementById('power-popup')?.remove();
}

// "$0.21" for kWh at the rate ($ per kWh); under a cent shows as "<$0.01"
function formatEnergyCost(kwh, rate) {
    const cost = kwh * rate;
    if (cost > 0 && cost < 0.005) return '<$0.01';
    return '$' + cost.toFixed(cost >= 100 ? 0 : 2);
}

// The rate costs use, changed from the Energy figure ("at $0.25/kWh")
async function editElectricityRate(current) {
    const answer = prompt('What does electricity cost you, in dollars per kWh?', String(current));
    if (answer === null) return;
    const rate = Number(String(answer).replace(/[$\s]/g, ''));
    if (!isFinite(rate) || rate < 0 || rate > 5) {
        showError('Enter a rate like 0.25 (dollars per kWh)');
        return;
    }
    try {
        const response = await apiFetch('electricity-rate', { method: 'POST', body: JSON.stringify({ rate }) });
        if (!response.success) throw new Error(response.error || 'Failed to save the rate');
        loadPowerHistory(powerHistoryHours);
    } catch (error) {
        showError(error.message);
    }
}

function formatWatts(watts) {
    if (watts === null || watts === undefined) return '–';
    return watts >= 100 ? `${Math.round(watts)} W` : `${Number(watts).toFixed(1)} W`;
}

async function loadPowerHistory(hours) {
    powerHistoryHours = hours;
    document.querySelectorAll('#power-range button').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.hours) === hours));
    const stats = document.getElementById('power-stats');
    if (!stats) return;
    try {
        const response = await apiFetch(`power-history?device=${encodeURIComponent(powerHistoryDevice)}&hours=${hours}`);
        if (!response.success) throw new Error(response.error || 'Failed to load power history');
        if (!document.getElementById('power-popup') || hours !== powerHistoryHours) return;  // closed or changed meanwhile
        renderPowerStats(response, hours);
        renderPowerChart(response, hours);
        renderPowerCycles(response, hours);
    } catch (error) {
        console.error('Power history error:', error);
        stats.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function renderPowerStats(data, hours) {
    const points = data.points;
    const current = data.current;
    const when = at => parseLocalTimestamp(at).toLocaleString([], hours === 24
        ? { hour: 'numeric', minute: '2-digit' }
        : { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });

    let now = formatWatts(current.power);
    if (!current.online) now = 'Offline';
    else if (!current.on) now = 'Off (0 W)';
    const peak = points.length ? points.reduce((a, b) => b.max > a.max ? b : a) : null;
    const average = points.length ? points.reduce((sum, p) => sum + p.avg, 0) / points.length : null;

    document.getElementById('power-stats').innerHTML = `
        <div class="history-stat">
            <span class="history-stat-label">Now</span>
            <span><i class="fas fa-bolt"></i> ${escapeHtml(now)}${current.at ? ` <small>${when(current.at)}</small>` : ''}</span>
            ${current.online && current.on && current.voltage ? `<span><small>${current.voltage.toFixed(1)} V</small></span>` : ''}
        </div>
        <div class="history-stat">
            <span class="history-stat-label">Peak</span>
            <span><i class="fas fa-arrow-up"></i> ${formatWatts(peak?.max)}${peak ? ` <small>${when(peak.at)}</small>` : ''}</span>
            <span><small>Average ${formatWatts(average)}</small></span>
        </div>
        <div class="history-stat">
            <span class="history-stat-label">Energy</span>
            <span><i class="fas fa-plug"></i> ≈ ${data.energy_kwh.toFixed(data.energy_kwh < 10 ? 2 : 1)} kWh</span>
            <span><small>${hours === 24 ? 'last 24 hours' : hours === 168 ? 'last 7 days' : 'last 30 days'}</small></span>
        </div>
        <div class="history-stat">
            <span class="history-stat-label">Cost</span>
            <span><i class="fas fa-dollar-sign"></i> ${formatEnergyCost(data.energy_kwh, data.rate)}</span>
            <span><button type="button" class="power-rate-btn" onclick="editElectricityRate(${data.rate})"
                title="Change the rate">$${Number(data.rate).toFixed(2)}/kWh&nbsp;<i class="fas fa-pen"></i></button></span>
        </div>`;
}

// Appliances: each run in the period (start, length, energy, peak), newest first
function renderPowerCycles(data, hours) {
    const container = document.getElementById('power-cycles');
    if (!data.appliance) {
        container.innerHTML = '';
        return;
    }
    const period = hours === 24 ? 'the last 24 hours' : hours === 168 ? 'the last 7 days' : 'the last 30 days';
    if (!data.cycles.length) {
        container.innerHTML = `<p class="tstat-note">No ${escapeHtml(data.appliance.label.toLowerCase())} cycles in ${period}.
            It counts as running above ${data.appliance.watts} W.</p>`;
        return;
    }
    const total = data.cycles.reduce((sum, cycle) => sum + cycle.energy_kwh, 0);
    const rows = data.cycles.map(cycle => {
        const start = parseLocalTimestamp(cycle.started_at);
        const when = start.toLocaleString([], hours === 24
            ? { hour: 'numeric', minute: '2-digit' }
            : { weekday: 'short', month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        return `
            <tr${cycle.ended_at ? '' : ' class="power-cycle-running"'}>
                <td>${escapeHtml(when)}</td>
                <td>${cycle.ended_at ? formatApplianceMinutes(cycle.minutes) : `Running ${formatApplianceMinutes(cycle.minutes)}`}</td>
                <td>${cycle.energy_kwh.toFixed(2)} kWh <small class="power-cycle-cost">${formatEnergyCost(cycle.energy_kwh, data.rate)}</small></td>
                <td>${formatWatts(cycle.peak_power)}</td>
            </tr>`;
    }).join('');
    container.innerHTML = `
        <h4 class="power-cycles-title">${data.cycles.length} cycle${data.cycles.length === 1 ? '' : 's'} in ${period}
            <small>${total.toFixed(2)} kWh · ${formatEnergyCost(total, data.rate)}</small></h4>
        <div class="history-table-container">
            <table class="history-table power-cycles-table">
                <thead><tr><th>Started</th><th>Length</th><th>Energy</th><th>Peak</th></tr></thead>
                <tbody>${rows}</tbody>
            </table>
        </div>`;
}

function renderPowerChart(data, hours) {
    powerHistoryChart?.destroy();
    powerHistoryChart = null;
    const canvas = document.getElementById('power-history-chart');
    const empty = document.getElementById('power-empty');
    empty.style.display = data.points.length ? 'none' : '';
    canvas.style.display = data.points.length ? '' : 'none';
    if (!data.points.length) return;

    // A step with no reading (plug offline, or before recording started) breaks the line instead of joining
    const stepMs = data.step * 1000;
    const average = [];
    const peak = [];
    let last = null;
    data.points.forEach(point => {
        const x = parseLocalTimestamp(point.at).getTime();
        if (last !== null && x - last > stepMs * 3) {
            average.push({ x: last + stepMs, y: null });
            peak.push({ x: last + stepMs, y: null });
        }
        average.push({ x, y: point.avg });
        peak.push({ x, y: point.max });
        last = x;
    });

    const dark = document.documentElement.dataset.theme === 'dark';
    const datasets = [{
        label: 'Average',
        data: average,
        borderColor: '#f59e0b',
        backgroundColor: 'rgba(245, 158, 11, .18)',
        fill: true,
        stepped: hours === 24,
        tension: 0,
        pointRadius: 0,
        borderWidth: 2
    }];
    {  // each step's highest reading, so short spikes (and the Peak figure) show on the line
        datasets.push({
            label: 'Peak',
            data: peak,
            borderColor: dark ? 'rgba(248, 113, 113, .7)' : 'rgba(220, 38, 38, .55)',
            borderDash: [4, 4],
            fill: false,
            tension: 0,
            pointRadius: 0,
            borderWidth: 1.5,
            stepped: hours === 24
        });
    }

    powerHistoryChart = new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: { datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    min: Date.now() - hours * 3600000,
                    max: Date.now(),
                    time: { unit: hours === 24 ? 'hour' : 'day' }
                },
                y: {
                    beginAtZero: true,
                    title: { display: true, text: 'Watts' }
                }
            },
            plugins: {
                legend: { display: true, position: 'bottom', labels: { boxWidth: 12 } },
                tooltip: {
                    callbacks: {
                        label: context => `${context.dataset.label}: ${formatWatts(context.parsed.y)}`
                    }
                }
            }
        }
    });
}

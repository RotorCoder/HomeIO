// js/power.js - Power history: what a plug that measures power (VeSync and Kasa outlets) has been drawing.
// One view at a time: in a plug's settings (the Power tab) or in a popup (a Washer & Dryer half, the House Map).
// Its parts are found inside its own box, so the two places never get each other's elements.

const POWER_DEFAULT_HOURS = 1;  // power graphs open on the last 60 minutes
let powerView = null;      // { root, device, hours } of the view showing now
let powerHistoryChart = null;

// Back-compat names: the hours shown, and the device
Object.defineProperty(window, 'powerHistoryHours', { get: () => powerView?.hours ?? POWER_DEFAULT_HOURS });

function powerViewHtml() {
    return `
        <div class="tstat-history power-view">
            <div class="history-controls">
                <div class="at-range pv-range" role="group" aria-label="Time range">
                    ${[[1, '60 min'], [24, '24 hours'], [168, '7 days'], [720, '30 days']].map(([hours, label]) => `
                        <button type="button" data-hours="${hours}" data-onclick="loadPowerHistory(${hours})">${label}</button>`).join('')}
                </div>
            </div>
            <div class="history-stats pv-stats"></div>
            <div class="tstat-history-chart">
                <canvas class="pv-canvas"></canvas>
                <div class="power-empty pv-empty" style="display: none;">No power readings in this period yet.</div>
            </div>
            <div class="pv-line" hidden>
                <h4 class="pv-line-title"><i class="fas fa-wave-square"></i> Line voltage</h4>
                <div class="history-stats pv-line-stats"></div>
                <div class="tstat-history-chart pv-line-chart"><canvas class="pv-line-canvas"></canvas></div>
            </div>
            <div class="pv-cycles"></div>
        </div>`;
}

// The line feeding the plug (renderPowerLine): its voltage, for plugs that log the line (Third Reality Gen3).
let powerLineChart = null;

function pv(selector) {
    return powerView?.root.querySelector(selector) || null;
}

// Show a device's power history in a box (the settings' Power tab), replacing any view showing
function mountPowerView(container, deviceId, hours = POWER_DEFAULT_HOURS) {
    unmountPowerView();
    container.innerHTML = powerViewHtml();
    powerView = { root: container, device: deviceId, hours };
    loadPowerHistory(hours);
}

function unmountPowerView() {
    powerHistoryChart?.destroy();
    powerHistoryChart = null;
    powerLineChart?.destroy();
    powerLineChart = null;
    pumpRunsChart?.destroy();
    pumpRunsChart = null;
    powerView = null;
}

// The popup: from a Washer & Dryer half or the House Map
function showPowerHistory(deviceId, name) {
    document.getElementById('power-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'power-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-bolt"></i> ${escapeHtml(name)} power</h3>
                <button data-onclick="hidePowerHistory()" class="close-popup-btn" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content"></div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) hidePowerHistory();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    mountPowerView(popup.querySelector('.popup-content'), deviceId);
}

function hidePowerHistory() {
    if (powerView && document.getElementById('power-popup')?.contains(powerView.root)) unmountPowerView();
    document.getElementById('power-popup')?.remove();
}

// "$0.21" for kWh at the rate ($ per kWh); under a cent shows as "<$0.01"
function formatEnergyCost(kwh, rate) {
    const cost = kwh * rate;
    if (cost > 0 && cost < 0.005) return '<$0.01';
    return '$' + cost.toFixed(cost >= 100 ? 0 : 2);
}

function formatWatts(watts) {
    if (watts === null || watts === undefined) return '–';
    return watts >= 100 ? `${Math.round(watts)} W` : `${Number(watts).toFixed(1)} W`;
}

async function loadPowerHistory(hours) {
    if (!powerView) return;
    const view = powerView;
    view.hours = hours;
    view.root.querySelectorAll('.pv-range button').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.hours) === hours));
    const stats = pv('.pv-stats');
    if (!stats) return;
    try {
        const response = await apiFetch(`power-history?device=${encodeURIComponent(view.device)}&hours=${hours}`);
        if (!response.success) throw new Error(response.error || 'Failed to load power history');
        if (powerView !== view || hours !== view.hours || !view.root.isConnected) return;  // closed or changed meanwhile
        renderPowerStats(response, hours);
        renderPowerChart(response, hours);
        renderPowerLine(response, hours);
        renderPowerCycles(response, hours);
    } catch (error) {
        console.error('Power history error:', error);
        stats.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function renderPowerStats(data, hours) {
    const points = data.points;
    const current = data.current;
    const when = at => parseLocalTimestamp(at).toLocaleString([], hours <= 24
        ? { hour: 'numeric', minute: '2-digit' }
        : { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });

    let now = formatWatts(current.power);
    if (!current.online) now = 'Offline';
    else if (!current.on) now = 'Off (0 W)';
    const peak = points.length ? points.reduce((a, b) => b.max > a.max ? b : a) : null;
    const average = points.length ? points.reduce((sum, p) => sum + p.avg, 0) / points.length : null;

    pv('.pv-stats').innerHTML = `
        <div class="history-stat">
            <span class="history-stat-label">Now</span>
            <span><i class="fas fa-bolt"></i> ${escapeHtml(now)}${current.at ? ` <small>${when(current.at)}</small>` : ''}</span>
            ${current.online && current.voltage ? `<span><small>${current.voltage.toFixed(1)} V</small></span>` : ''}
        </div>
        <div class="history-stat">
            <span class="history-stat-label">Peak</span>
            <span><i class="fas fa-arrow-up"></i> ${formatWatts(peak?.max)}${peak ? ` <small>${when(peak.at)}</small>` : ''}</span>
            <span><small>Average ${formatWatts(average)}</small></span>
        </div>
        <div class="history-stat">
            <span class="history-stat-label">Energy</span>
            <span>${data.energy_measured ? '' : '≈ '}${data.energy_kwh.toFixed(data.energy_kwh < 10 ? 2 : 1)} kWh · ${formatEnergyCost(data.energy_kwh, data.rate)}</span>
            <span><small>${hours === 1 ? '60 min' : hours === 24 ? '24 h' : hours === 168 ? '7 days' : '30 days'}</small></span>
        </div>`;
}

// Appliances: each run in the period (start, length, energy, peak), newest first
// How many hours of the period (hours long) the stats cover: from its start, or from the first run if that was later
// (a device added during the period: the hours before it was watched don't count)
function statsHours(runs, hours) {
    if (hours <= 1) return hours;  // the last hour: it was watched throughout
    const starts = runs.map(run => parseLocalTimestamp(run.started_at).getTime()).filter(t => !isNaN(t));
    if (!starts.length) return hours;
    const covered = (Date.now() - Math.max(Math.min(...starts), Date.now() - hours * 3600000)) / 3600000;
    return Math.max(covered, 1 / 60);
}

// Seconds of a run inside the period (the last `hours`): one that began before it counts from the period's start
function secondsInPeriod(run, hours) {
    const from = Date.now() - hours * 3600000;
    const start = parseLocalTimestamp(run.started_at).getTime();
    const end = start + run.seconds * 1000;
    return isNaN(start) ? run.seconds : Math.max(0, (end - Math.max(start, from)) / 1000);
}

// A long time as "15 h 5 min", a short one as "45 s" / "3 min 16 s"
function formatLongSeconds(seconds) {
    return seconds >= 3600 ? formatApplianceMinutes(seconds / 60) : formatRunSeconds(seconds);
}

// A sump pump's runs in a period (hours long), summed up: how many, how many an hour, the average length (finished
// runs) and the total time. Shared with Activity.
function runStatsHtml(runs, hours, perDay = null) {  // perDay: 7 or 30 days, each day's (then it's runs per day, of whole days)
    const whole = perDay?.length > 1 ? perDay.slice(0, -1) : null;
    const daily = whole ? whole.reduce((sum, d) => sum + d.runs, 0) / whole.length : null;
    const span = statsHours(runs, hours);
    const done = runs.filter(run => run.ended_at);
    const average = done.length ? done.reduce((sum, run) => sum + run.seconds, 0) / done.length : null;
    const total = runs.reduce((sum, run) => sum + secondsInPeriod(run, hours), 0);
    const perHour = runs.length / span;
    return `
        <div class="history-stats pump-stats">
            <div class="history-stat"><span class="history-stat-label">Runs</span><span>${runs.length}</span></div>
            <div class="history-stat"><span class="history-stat-label">${whole ? 'Runs per day' : 'Runs per hour'}</span>
                <span>${(n => n >= 10 ? Math.round(n) : n.toFixed(1))(daily ?? perHour)}</span></div>
            <div class="history-stat"><span class="history-stat-label">Average run</span>
                <span>${average === null ? '–' : formatRunSeconds(average)}</span></div>
            <div class="history-stat"><span class="history-stat-label">Total run time</span><span>${formatLongSeconds(total)}</span></div>
        </div>`;
}

// A dehumidifier's drying (its compressor on) in a period (hours long): how long it dries per hour on average, the
// share of the time, and the total. Shared with Activity.
function dryingStatsHtml(drying, hours) {
    const span = statsHours(drying, hours);
    const total = drying.reduce((sum, run) => sum + secondsInPeriod(run, hours), 0);
    const perHour = total / span / 60;  // minutes
    const share = total / (span * 3600) * 100;
    return `
        <div class="history-stats pump-stats">
            <div class="history-stat"><span class="history-stat-label">Drying per hour</span>
                <span>${perHour < 1 ? Math.round(perHour * 60) + ' s' : Math.round(perHour) + ' min'}
                <small>${share >= 10 ? Math.round(share) : share.toFixed(1)}% of the time</small></span></div>
            <div class="history-stat"><span class="history-stat-label">Total drying</span><span>${formatLongSeconds(total)}</span></div>
        </div>`;
}

// The refrigerator's cooling and heating in a period (hours long): the time each ran, its share of the time watched, how many
// runs and their average, and what it cost. modes: its stretches, idle ones too. Shared with Activity.
function fridgeStatsHtml(modes, hours, rate) {
    const watched = modes.reduce((sum, run) => sum + secondsInPeriod(run, hours), 0);
    return `<div class="history-stats pump-stats fridge-stats">${[['cooling', 'Cooling', 'fa-snowflake'], ['heating', 'Heating', 'fa-fire']].map(([mode, label, icon]) => {
        const runs = modes.filter(run => run.mode === mode);
        const total = runs.reduce((sum, run) => sum + secondsInPeriod(run, hours), 0);
        const done = runs.filter(run => run.ended_at);
        const average = done.length ? done.reduce((sum, run) => sum + run.seconds, 0) / done.length : null;
        const share = watched ? total / watched * 100 : 0;
        const kwh = runs.reduce((sum, run) => sum + run.energy_kwh, 0);
        return `
            <div class="history-stat"><span class="history-stat-label"><i class="fas ${icon} fridge-${mode}"></i> ${label}</span>
                <span>${total ? formatLongSeconds(total) : 'None'}${total ? ` <small>${share >= 10 ? Math.round(share) : share.toFixed(1)}%</small>` : ''}</span>
                ${runs.length ? `<span><small>${runs.length} run${runs.length === 1 ? '' : 's'}${average === null ? '' : ` · avg ${average < 120 ? formatRunSeconds(average) : formatApplianceMinutes(average / 60)}`} · ${formatEnergyCost(kwh, rate)}</small></span>` : ''}
            </div>`;
    }).join('')}</div>`;
}

// A washer's or dryer's loads in a period, summed up: how many, the average length and cost, and the total cost.
// Averages count finished loads only (one still running would pull them down). Shared with the Activity view.
function applianceLoadStatsHtml(cycles, rate) {
    const total = cycles.reduce((sum, cycle) => sum + cycle.energy_kwh, 0);
    const done = cycles.filter(cycle => cycle.ended_at);
    const averageMinutes = done.length ? done.reduce((sum, cycle) => sum + cycle.minutes, 0) / done.length : null;
    const averageKwh = done.length ? done.reduce((sum, cycle) => sum + cycle.energy_kwh, 0) / done.length : null;
    return `
        <div class="history-stats pump-stats">
            <div class="history-stat"><span class="history-stat-label">Loads</span><span>${cycles.length}</span></div>
            <div class="history-stat"><span class="history-stat-label">Average load</span>
                <span>${averageMinutes === null ? '–' : formatApplianceMinutes(averageMinutes)}</span></div>
            <div class="history-stat"><span class="history-stat-label">Cost per load</span>
                <span>${averageKwh === null ? '–' : formatEnergyCost(averageKwh, rate)}
                ${averageKwh === null ? '' : `<small>${averageKwh.toFixed(2)} kWh</small>`}</span></div>
            <div class="history-stat"><span class="history-stat-label">Total cost</span>
                <span>${formatEnergyCost(total, rate)} <small>${total.toFixed(2)} kWh</small></span></div>
        </div>`;
}

function renderPowerCycles(data, hours) {
    const container = pv('.pv-cycles');
    if (!data.appliance) {
        container.innerHTML = '';
        return;
    }
    if (data.appliance.type === 'fridge') {
        const period = hours === 1 ? 'the last 60 minutes' : hours === 24 ? 'the last 24 hours' : hours === 168 ? 'the last 7 days' : 'the last 30 days';
        container.innerHTML = `<h4 class="power-cycles-title">Cooling and heating in ${period}</h4>${fridgeStatsHtml(data.modes || [], hours, data.rate)}`;
        return;
    }
    if (data.appliance.type === 'dehumidifier') {  // no loads list: how much it dried
        const period = hours === 1 ? 'the last 60 minutes' : hours === 24 ? 'the last 24 hours' : hours === 168 ? 'the last 7 days' : 'the last 30 days';
        container.innerHTML = `<h4 class="power-cycles-title">Drying in ${period}</h4>${dryingStatsHtml(data.drying || [], hours)}`;
        return;
    }
    if (data.appliance.type === 'pump') {
        renderPumpRuns(data, hours);
        return;
    }
    const period = hours === 1 ? 'the last 60 minutes' : hours === 24 ? 'the last 24 hours' : hours === 168 ? 'the last 7 days' : 'the last 30 days';
    if (!data.cycles.length) {
        container.innerHTML = `<p class="tstat-note">No ${escapeHtml(data.appliance.label.toLowerCase())} cycles in ${period}.
            It counts as running above ${data.appliance.watts} W.</p>`;
        return;
    }
    const rows = data.cycles.map(cycle => {
        const start = parseLocalTimestamp(cycle.started_at);
        const when = start.toLocaleString([], hours <= 24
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
        <h4 class="power-cycles-title">Loads in ${period}</h4>
        ${applianceLoadStatsHtml(data.cycles, data.rate)}
        ${dataTableButton(`Loads in ${period}`)}
        <div class="history-table-container data-table-source">
            <table class="history-table power-cycles-table">
                <thead><tr><th>Started</th><th>Length</th><th>Energy</th><th>Peak</th></tr></thead>
                <tbody>${rows}</tbody>
            </table>
        </div>`;
}

// A sump pump: every run in the period as a bar (when it started, how long it ran), and a summary. Runs are
// measured from the 2-second readings, so short ones the per-minute power line misses still show here.
let pumpRunsChart = null;

// How often the pump ran, as runs per day, with the average of the whole days as a dashed line. 30 days: a bar a day. 7 days
// (blocks: its runs in each 6 hours): four bars a day, each the pace of its 6 hours (its runs, times four), over the day's name
// and total. 24 hours (blocks of an hour, no days): its runs each hour, as they are (one run more would be 24 a day more). The last bar is lighter: its time isn't up. Shared
// with Activity.
function pumpDaysChart(canvas, days, blocks = null) {
    const hourly = !days;
    const size = hourly ? 1 : 6;  // hours in a block
    const whole = (hourly ? blocks.filter(b => b.runs !== null) : days).slice(0, -1);
    const average = whole.length ? whole.reduce((sum, d) => sum + d.runs, 0) / whole.length : null;
    const date = d => parseLocalTimestamp(`${d.day} 12:00:00`);
    const total = Object.fromEntries((days || []).map(d => [d.day, d.runs]));
    const bars = blocks ? blocks.map(b => {
        const start = parseLocalTimestamp(b.at);
        const hour = h => new Date(2000, 0, 1, h).toLocaleTimeString([], { hour: 'numeric' });
        return { runs: b.runs, value: b.runs === null ? null : hourly ? b.runs : b.runs * 24 / size, seconds: b.seconds, hour: start.getHours(),
                 label: hourly ? (start.getHours() % 6 ? '' : hour(start.getHours())) : start.getHours() === 12 ? [start.toLocaleDateString([], { weekday: 'short' }), String(total[b.at.slice(0, 10)] ?? '–')] : '',
                 title: `${start.toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' })}, ${hour(start.getHours())} to ${hour(start.getHours() + size)}` };
    }) : days.map(d => ({ runs: d.runs, value: d.runs, seconds: d.seconds, label: date(d).toLocaleDateString([], { month: 'short', day: 'numeric' }),
                          title: date(d).toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' }) }));
    // The rest of today still has its place, so its name is under the middle of it
    while (blocks && !hourly && bars.length % 4) {
        const hour = bars.length % 4 * 6, today = new Date();
        bars.push({ runs: null, value: null, hour, title: '', label: hour === 12 ? [today.toLocaleDateString([], { weekday: 'short' }), String(days[days.length - 1].runs)] : '' });
    }
    const now = blocks ? blocks.length - 1 : days.length - 1;
    const dark = document.documentElement.dataset.theme === 'dark';
    return new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: bars.map(b => b.label),
            datasets: [{
                data: bars.map(b => b.value),
                backgroundColor: bars.map((b, i) => i === now ? 'rgba(14, 165, 233, .4)' : '#0ea5e9'),
                borderColor: '#0ea5e9',
                borderWidth: bars.map((b, i) => i === now ? 1 : 0),
                borderRadius: 2,
                categoryPercentage: .92,
                barPercentage: .88
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    // a line where each day begins
                    grid: blocks ? { offset: true, drawTicks: false, color: context => bars[context.index]?.hour === 0 && context.index
                        ? (dark ? 'rgba(255, 255, 255, .14)' : 'rgba(0, 0, 0, .12)') : 'transparent' } : { display: false },
                    ticks: blocks ? { autoSkip: false, maxRotation: 0, font: { size: 11 } } : { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 14 }
                },
                y: { beginAtZero: true, title: { display: true, text: hourly ? 'Runs per hour' : 'Runs per day', font: { size: 11 } }, ticks: { precision: 0, maxTicksLimit: 6, font: { size: 10 } } }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    displayColors: false,
                    filter: item => item.raw !== null,
                    callbacks: {
                        title: items => (items.length ? bars[items[0].dataIndex].title : ''),
                        label: item => `${bars[item.dataIndex].runs} run${bars[item.dataIndex].runs === 1 ? '' : 's'}${item.dataIndex === now ? ' so far' : ''}`,
                        afterLabel: item => [blocks && !hourly && item.dataIndex !== now ? `A pace of ${item.raw} a day` : '',
                            bars[item.dataIndex].seconds ? `${formatLongSeconds(bars[item.dataIndex].seconds)} in all` : ''].filter(Boolean)
                    }
                }
            }
        },
        plugins: [{
            id: 'pumpAverage',
            afterDatasetsDraw(chart) {
                if (average === null) return;
                const { ctx, chartArea: area, scales: { y } } = chart;
                const at = y.getPixelForValue(average);
                const text = `Average ${average >= 10 ? Math.round(average) : average.toFixed(1)}`;
                ctx.save();
                ctx.strokeStyle = '#f59e0b';
                ctx.lineWidth = 1.5;
                ctx.setLineDash([5, 4]);
                ctx.beginPath();
                ctx.moveTo(area.left, at);
                ctx.lineTo(area.right, at);
                ctx.stroke();
                ctx.font = '600 10px system-ui, sans-serif';
                ctx.fillStyle = dark ? 'rgba(36, 36, 36, .85)' : 'rgba(255, 255, 255, .85)';
                ctx.fillRect(area.left + 1, at - 17, ctx.measureText(text).width + 8, 14);
                ctx.fillStyle = dark ? '#f59e0b' : '#b45309';
                ctx.fillText(text, area.left + 5, at - 6);
                ctx.restore();
            }
        }]
    });
}

function renderPumpRuns(data, hours) {
    const container = pv('.pv-cycles');
    pumpRunsChart?.destroy();
    pumpRunsChart = null;
    const period = hours === 1 ? 'the last 60 minutes' : hours === 24 ? 'the last 24 hours' : hours === 168 ? 'the last 7 days' : 'the last 30 days';
    const runs = data.cycles;
    if (!runs.length) {
        container.innerHTML = `<p class="tstat-note">The pump hasn't run in ${period}. A run counts above ${data.appliance.watts} W.</p>`;
        return;
    }
    const longest = runs.reduce((a, b) => (b.seconds > a.seconds ? b : a));
    const last = runs[0];
    const when = at => parseLocalTimestamp(at).toLocaleString([], hours <= 24
        ? { hour: 'numeric', minute: '2-digit' }
        : { weekday: 'short', month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    const sinceLast = (Date.now() - parseLocalTimestamp(last.ended_at || last.started_at).getTime()) / 60000;
    container.innerHTML = `
        <h4 class="power-cycles-title">Runs in ${period}</h4>
        ${runStatsHtml(runs, hours, data.runs_per_day)}
        <div class="history-stats pump-stats">
            <div class="history-stat"><span class="history-stat-label">Longest</span>
                <span>${formatRunSeconds(longest.seconds)} <small>${escapeHtml(when(longest.started_at))}</small></span></div>
            <div class="history-stat"><span class="history-stat-label">Last run</span>
                <span>${last.ended_at ? formatAgo(sinceLast) : 'running now'}
                <small>${formatRunSeconds(last.seconds)}</small></span></div>
        </div>
        <div class="tstat-history-chart pump-runs-chart"><canvas class="pv-pump-canvas"></canvas></div>
        ${dataTableButton(`Runs in ${period}`)}
        <div class="history-table-container data-table-source">
            <table class="history-table power-cycles-table">
                <thead><tr><th>Started</th><th>Ran for</th><th>Peak</th></tr></thead>
                <tbody>${runs.slice(0, 100).map(run => `
                    <tr${run.ended_at ? '' : ' class="power-cycle-running"'}>
                        <td>${escapeHtml(when(run.started_at))}</td>
                        <td>${formatRunSeconds(run.seconds)}${run.ended_at ? '' : ' (running)'}</td>
                        <td>${formatWatts(run.peak_power)}</td>
                    </tr>`).join('')}</tbody>
            </table>
            ${runs.length > 100 ? '<p class="tstat-note">The latest 100 runs; the chart shows them all.</p>' : ''}
        </div>`;

    if (data.runs_per_day || data.runs_per_block) {  // 24 hours, 7 or 30 days
        pumpRunsChart = pumpDaysChart(pv('.pv-pump-canvas'), data.runs_per_day, data.runs_per_block);
        return;
    }
    // One bar per run: its start time across, how long it ran up
    pumpRunsChart = new Chart(pv('.pv-pump-canvas').getContext('2d'), {
        type: 'bar',
        data: {
            datasets: [{
                label: 'Run length',
                data: runs.map(run => ({ x: parseLocalTimestamp(run.started_at).getTime(), y: run.seconds })),
                backgroundColor: '#0ea5e9',
                barThickness: hours <= 24 ? 4 : 2,
                minBarLength: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            scales: {
                x: {
                    type: 'time',
                    min: Date.now() - hours * 3600000,
                    max: Date.now(),
                    time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : 'day', stepSize: hours === 1 ? 10 : undefined }
                },
                y: { beginAtZero: true, title: { display: true, text: 'Seconds' } }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: items => new Date(items[0].parsed.x).toLocaleString([], { weekday: 'short', hour: 'numeric', minute: '2-digit', second: '2-digit' }),
                        label: item => `Ran ${formatRunSeconds(item.parsed.y)}`
                    }
                }
            }
        }
    });
}

// Line voltage: its low and high over the period, and a chart. Only for the plugs that report the line's frequency too (not
// shown: they measure whole hertz, so it always reads 60); a plug with voltage alone keeps it in the Now figure.
function renderPowerLine(data, hours) {
    powerLineChart?.destroy();
    powerLineChart = null;
    const box = pv('.pv-line');
    if (!box) return;
    const line = data.line || [];
    const hasHz = line.some(p => p.hz !== null) || data.current?.frequency;
    box.hidden = !hasHz;
    if (!hasHz) return;
    const range = (lowKey, highKey, unit, digits) => {
        const lows = line.map(p => p[lowKey]).filter(v => v !== null);
        const highs = line.map(p => p[highKey]).filter(v => v !== null);
        if (!lows.length) return '–';
        return `${Math.min(...lows).toFixed(digits)}–${Math.max(...highs).toFixed(digits)} ${unit}`;
    };
    const period = hours === 1 ? '60 min' : hours === 24 ? '24 h' : hours === 168 ? '7 days' : '30 days';
    pv('.pv-line-stats').innerHTML = `
        <div class="history-stat">
            <span class="history-stat-label">Voltage</span>
            <span>${data.current?.voltage ? `${data.current.voltage.toFixed(1)} V` : '–'}</span>
            <span><small>${range('volts_min', 'volts_max', 'V', 1)} · ${period}</small></span>
        </div>`;
    const canvas = pv('.pv-line-canvas');
    pv('.pv-line-chart').style.display = line.length ? '' : 'none';
    if (!line.length) return;
    const stepMs = data.step * 1000;
    const series = key => {
        const out = [];
        let last = null;
        line.forEach(p => {
            const x = parseLocalTimestamp(p.at).getTime();
            if (last !== null && x - last > stepMs * 3) out.push({ x: last + stepMs, y: null });  // a gap, not a join
            out.push({ x, y: p[key] });
            last = x;
        });
        return out;
    };
    powerLineChart = new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: { datasets: [
            { label: 'Voltage', data: series('volts'), yAxisID: 'v', borderColor: '#38bdf8', tension: 0, pointRadius: 0, borderWidth: 1.5 }
        ] },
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
                    time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : 'day', stepSize: hours === 1 ? 10 : undefined },
                    ticks: { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 12 }
                },
                v: { position: 'left', grace: 1, title: { display: true, text: 'Volts', font: { size: 11 } }, ticks: { font: { size: 10 } } }
            },
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: context => context.parsed.y === null ? null : `${context.parsed.y.toFixed(1)} V` } }
            }
        }
    });
}

function renderPowerChart(data, hours) {
    powerHistoryChart?.destroy();
    powerHistoryChart = null;
    const canvas = pv('.pv-canvas');
    const empty = pv('.pv-empty');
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
        stepped: hours <= 24,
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
            stepped: hours <= 24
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
                    time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : 'day', stepSize: hours === 1 ? 10 : undefined },
                    ticks: { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 12 }
                },
                y: {
                    beginAtZero: true,
                    title: { display: true, text: 'Watts', font: { size: 11 } },
                    ticks: { font: { size: 10 } }
                }
            },
            plugins: {
                legend: { display: true, position: 'bottom', labels: { boxWidth: 10, padding: 8, font: { size: 11 } } },
                tooltip: {
                    callbacks: {
                        label: context => `${context.dataset.label}: ${formatWatts(context.parsed.y)}`
                    }
                }
            }
        }
    });
}

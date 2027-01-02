// js/power.js - Power history: what a plug that measures power (VeSync and Kasa outlets) has been drawing.
// One view at a time: in a plug's settings (the Power tab) or in a popup (a Washer & Dryer half, the House Map).
// Its parts are found inside its own box, so the two places never get each other's elements.

const POWER_DEFAULT_HOURS = 168;  // power graphs open on 7 days, as Activity does
let powerView = null;      // { root, device, hours } of the view showing now
let powerHistoryChart = null;

// Back-compat names: the hours shown, and the device
Object.defineProperty(window, 'powerHistoryHours', { get: () => powerView?.hours ?? POWER_DEFAULT_HOURS });

function powerViewHtml() {
    return `
        <div class="tstat-history power-view">
            <div class="time-row">
                <div class="history-controls">
                    <div class="at-range pv-range" role="group" aria-label="Time range">
                        ${[[1, '60 min'], [24, '24 hours'], [168, '7 days'], [720, '30 days'], [2160, '90 days'], [8760, '1 year']].map(([hours, label]) => `
                            <button type="button" data-hours="${hours}" data-onclick="loadPowerHistory(${hours})">${label}</button>`).join('')}
                    </div>
                </div>
                ${periodNavHtml('power')}
            </div>
            <div class="history-stats pv-stats"></div>
            <div class="tstat-history-chart">
                <canvas class="pv-canvas"></canvas>
                <div class="power-empty pv-empty" style="display: none;">No power readings in this period yet.</div>
            </div>
            <div class="pv-line" hidden>
                <div class="history-stats pv-line-stats"></div>
                <div class="tstat-history-chart pv-line-chart"><canvas class="pv-line-canvas"></canvas></div>
            </div>
        </div>`;
}

// The line feeding the plug (renderPowerLine): its voltage, for plugs that log the line (Third Reality Gen3).
let powerLineChart = null;

// Whether a plug has that second graph, as last seen (or by its kind, a Zigbee one), so both have their place from the start
function hasPowerLine(deviceId, seen = null) {
    const key = `powerLine:${deviceId}`;
    try {
        if (seen !== null) localStorage.setItem(key, seen ? '1' : '');
        const kept = localStorage.getItem(key);
        if (kept !== null) return kept === '1';
    } catch (e) { /* storage blocked */ }
    return seen ?? deviceId.startsWith('0x');
}

// With the second graph, the two share the screen (styles.css .has-line)
function showPowerLine(shown) {
    pv('.pv-line').hidden = !shown;
    powerView.root.querySelector('.power-view').classList.toggle('has-line', shown);
}

function powerLineStatsHtml(voltage, range) {
    return `
        <div class="history-stat">
            <span class="history-stat-label">Voltage</span>
            <span>${voltage ? `${voltage.toFixed(1)} V` : '–'}</span>
            <span><small>${range}</small></span>
        </div>`;
}

function pv(selector) {
    return powerView?.root.querySelector(selector) || null;
}

// Show a device's power history in a box (the settings' Power tab), replacing any view showing
function mountPowerView(container, deviceId, hours = POWER_DEFAULT_HOURS) {
    unmountPowerView();
    resetPeriod('power');
    container.innerHTML = powerViewHtml();
    powerView = { root: container, device: deviceId, hours };
    // The figures' places, blank until they're in, so the graph doesn't move
    renderPowerStats({ points: [], current: { online: true, on: true, power: 0 }, energy_kwh: 0, rate: 0 }, hours);
    pv('.pv-stats').classList.add('stats-loading');
    pv('.pv-line-stats').innerHTML = powerLineStatsHtml(null, '–');
    pv('.pv-line-stats').classList.add('stats-loading');
    showPowerLine(hasPowerLine(deviceId));
    loadPowerHistory(hours);
}

function unmountPowerView() {
    powerHistoryChart?.destroy();
    powerHistoryChart = null;
    powerLineChart?.destroy();
    powerLineChart = null;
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
    showPeriodNav('power', hours, loadPowerHistory);
    const asked = periodQuery('power', hours);
    const stats = pv('.pv-stats');
    if (!stats) return;
    try {
        const year = hours === 8760;  // by the month (js/year-history.js)
        const response = await apiFetch(`${year ? 'year-history' : 'power-history'}?device=${encodeURIComponent(view.device)}&hours=${hours}${asked}`);
        if (!response.success) throw new Error(response.error || 'Failed to load power history');
        if (powerView !== view || hours !== view.hours || asked !== periodQuery('power', hours) || !view.root.isConnected) return;  // closed or changed meanwhile
        stats.classList.remove('stats-loading');
        if (year) return renderPowerYear(response);
        renderPowerStats(response, hours);
        renderPowerChart(response, hours);
        renderPowerLine(response, hours);
    } catch (error) {
        console.error('Power history error:', error);
        stats.classList.remove('stats-loading');
        stats.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// "24 h", or the day chosen
function powerPeriodText(hours, key = 'power') {
    return periodSpan(key, hours).chosen ? periodText(key, hours) : hours === 1 ? '60 min' : hours === 24 ? '24 h' : hours === 8760 ? '12 months' : `${hours / 24} days`;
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

    // What it draws now isn't about a chosen day
    pv('.pv-stats').innerHTML = `
        <div class="history-stat" ${periodSpan('power', hours).chosen ? 'style="display: none"' : ''}>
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
            <span><small>${powerPeriodText(hours)}</small></span>
        </div>`;
}

// An appliance's runs, summed up for its Activity tab (js/activity.js); the Power tab is about power alone
// How many hours of the period (hours long) the stats cover: from its start, or from the first run if that was later
// (a device added during the period: the hours before it was watched don't count)
function statsHours(runs, hours) {
    const { start, to, chosen, current } = periodSpan('activity', hours);
    if (hours <= 1 || (chosen && hours <= 48)) return current ? Math.max((to - start) / 3600000, 1 / 60) : (to - start) / 3600000;  // the last hour, or a day chosen: it was watched throughout
    const starts = runs.map(run => parseLocalTimestamp(run.started_at).getTime()).filter(t => !isNaN(t));
    if (!starts.length) return (to - start) / 3600000;
    const covered = (to - Math.max(Math.min(...starts), start)) / 3600000;
    return Math.max(covered, 1 / 60);
}

// Seconds of a run inside the period (Activity's: js/date-range.js): one that began before it counts from the period's start
function secondsInPeriod(run, hours) {
    const { start: from, to } = periodSpan('activity', hours);
    const start = parseLocalTimestamp(run.started_at).getTime();
    const end = start + run.seconds * 1000;
    return isNaN(start) ? run.seconds : Math.max(0, (Math.min(end, to) - Math.max(start, from)) / 1000);
}

// A long time as "15 h 5 min", a short one as "45 s" / "3 min 16 s"
function formatLongSeconds(seconds) {
    return seconds >= 3600 ? formatApplianceMinutes(seconds / 60) : formatRunSeconds(seconds);
}

// A sump pump's runs in a period (hours long), summed up: how many, how many a day, the average length (finished
// runs) and the total time. Shared with Activity.
// Runs a day at the average time between runs, start to start: the runs given (newest first) and the one before them. The
// wait since the last run counts too once it's longer than that average, so the number drops as the pump slows down
function runsPerDayByGap(runs, before, now = Date.now()) {
    const starts = [...new Set([...runs.map(run => run.started_at), before])].filter(Boolean)  // (one under way as the hour began is both)
       .map(at => parseLocalTimestamp(at).getTime()).sort((a, b) => a - b);
    if (!starts.length) return 0;
    const between = starts[starts.length - 1] - starts[0], gaps = starts.length - 1;
    const waited = now - starts[starts.length - 1];
    const gap = !gaps ? waited : waited > between / gaps ? (between + waited) / (gaps + 1) : between / gaps;
    return 86400000 / Math.max(gap, 1000);
}

function runStatsHtml(runs, hours, perDay = null, before = null) {  // perDay: 7, 30 or 90 days, each day's (the average is then of whole days; else the pace of the period; the last hour's from the time between runs, before: the run ahead of it)
    const { current, to } = periodSpan('activity', hours);
    const whole = !current && perDay?.length ? perDay : perDay?.length > 1 ? perDay.slice(0, -1) : null;  // (today isn't)
    const daily = whole ? whole.reduce((sum, d) => sum + d.runs, 0) / whole.length : null;
    const span = statsHours(runs, hours);
    const done = runs.filter(run => run.ended_at);
    const average = done.length ? done.reduce((sum, run) => sum + run.seconds, 0) / done.length : null;
    const total = runs.reduce((sum, run) => sum + secondsInPeriod(run, hours), 0);
    const pace = hours <= 1 ? runsPerDayByGap(runs, before, to) : runs.length / span * 24;
    return `
        <div class="history-stats pump-stats">
            <div class="history-stat"><span class="history-stat-label">Runs</span><span>${runs.length}</span></div>
            <div class="history-stat"><span class="history-stat-label">Runs per day</span>
                <span>${(n => n >= 10 ? Math.round(n) : n.toFixed(1))(daily ?? pace)}</span></div>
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

// Rain and estimated snowmelt (api rain-history, api/weather.php) for the pump's 90, 30 and 7 days: each day ('2026-12-28') and each
// 6 hours ('2026-12-28 06') -> {rain, melt, snow} in inches, or null when there's none to be had (the graph is drawn without)
let pumpWaterCache = null;
let pumpWaterFailed = false;  // the last try: no room is kept for the strip (js/activity.js reserveActivityLayout)
async function pumpWater() {
    if (pumpWaterCache && Date.now() - pumpWaterCache.at < 600000) return pumpWaterCache.days;
    try {
        const response = await apiFetch('rain-history');
        pumpWaterFailed = !response.success || !response.days?.length;
        if (pumpWaterFailed) return null;
        pumpWaterCache = { at: Date.now(), days: Object.fromEntries([...response.days.map(d => [d.day, d]), ...(response.blocks || []).map(b => [b.at, b])]) };
        return pumpWaterCache.days;
    } catch (error) {
        pumpWaterFailed = true;
        console.warn('Rain history:', error.message);
        return null;
    }
}

// How often the pump ran, as runs per day. 90 or 30 days: a bar a day. 7 days
// (blocks: its runs in each 6 hours): four bars a day, each the pace of its 6 hours (its runs, times four), over the day's name
// and total. 24 hours (blocks of an hour, no days): its runs each hour, as they are (one run more would be 24 a day more). The last bar is lighter: its time isn't up.
// water (90, 30 or 7 days: pumpWater): rain and snowmelt in a strip of their own above, over the same days or 6 hours. Drawn by js/activity.js.
// current: the last bar is still going (not in a period that's over).
function pumpDaysChart(canvas, days, blocks = null, water = null, current = true) {
    const hourly = !days;
    const size = hourly ? 1 : 6;  // hours in a block
    const date = d => parseLocalTimestamp(`${d.day} 12:00:00`);
    const total = Object.fromEntries((days || []).map(d => [d.day, d.runs]));
    const bars = blocks ? blocks.map(b => {
        const start = parseLocalTimestamp(b.at);
        const hour = h => new Date(2000, 0, 1, h).toLocaleTimeString([], { hour: 'numeric' });
        return { runs: b.runs, value: b.runs === null ? null : hourly ? b.runs : b.runs * 24 / size, seconds: b.seconds, hour: start.getHours(),
                 label: hourly ? (start.getHours() % 6 ? '' : hour(start.getHours())) : start.getHours() === 12 ? [start.toLocaleDateString([], { weekday: 'short' }), String(total[b.at.slice(0, 10)] ?? '–')] : '',
                 title: `${start.toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' })}, ${hour(start.getHours())} to ${hour(start.getHours() + size)}`, water: water?.[b.at.slice(0, 13)] };
    }) : days.map(d => ({ runs: d.runs, value: d.runs, seconds: d.seconds, label: date(d).toLocaleDateString([], { month: 'short', day: 'numeric' }),
                          title: date(d).toLocaleDateString([], { weekday: 'long', month: 'short', day: 'numeric' }), water: water?.[d.day] }));
    const inches = value => `${value < 0.1 ? value.toFixed(2) : value.toFixed(1)} in`;
    const wettest = water ? Math.max(0.25, ...bars.map(b => (b.water ? b.water.rain + b.water.melt : 0))) : 0;
    const strip = { yAxisID: 'water', stack: 'water', grouped: false, categoryPercentage: .92, barPercentage: .88 };
    // The rest of today still has its place, so its name is under the middle of it
    while (blocks && !hourly && current && bars.length % 4) {
        const hour = bars.length % 4 * 6, today = new Date();
        bars.push({ runs: null, value: null, hour, title: '', label: hour === 12 ? [today.toLocaleDateString([], { weekday: 'short' }), String(days[days.length - 1].runs)] : '' });
    }
    const now = !current ? -1 : blocks ? blocks.length - 1 : days.length - 1;
    const dark = document.documentElement.dataset.theme === 'dark';
    return new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: bars.map(b => b.label),
            datasets: [{
                label: hourly ? 'Runs per hour' : 'Runs per day',
                yAxisID: 'y',
                grouped: false,  // full width, not beside the rain
                data: bars.map(b => b.value),
                backgroundColor: bars.map((b, i) => i === now ? 'rgba(14, 165, 233, .4)' : '#0ea5e9'),
                borderColor: '#0ea5e9',
                borderWidth: bars.map((b, i) => i === now ? 1 : 0),
                borderRadius: 2,
                categoryPercentage: .92,
                barPercentage: .88
            }, ...(water ? [
                { label: 'Rain, inches', data: bars.map(b => b.water?.rain || null), backgroundColor: '#818cf8', ...strip },
                { label: 'Snowmelt (estimated)', data: bars.map(b => b.water?.melt || null), backgroundColor: dark ? '#e2e8f0' : '#94a3b8', ...strip }
            ] : [])]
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
                y: { ...(water ? { stack: 'pump', stackWeight: 2.4 } : {}), beginAtZero: true, title: { display: true, text: hourly ? 'Runs per hour' : 'Runs per day', font: { size: 11 } }, ticks: { precision: 0, maxTicksLimit: 6, font: { size: 10 } } },
                // The strip above the runs: the two share the height, one over the other
                ...(water ? { water: { position: 'left', stack: 'pump', stackWeight: 1, offset: true, stacked: true, min: 0, max: Math.ceil(wettest * 2) / 2,
                    title: { display: true, text: 'Inches', font: { size: 11 } }, ticks: { maxTicksLimit: 3, font: { size: 10 } } } } : {})
            },
            plugins: {
                legend: water || chartOnPhone() ? { position: 'bottom', labels: { boxWidth: 10, padding: 10, font: { size: 11 } }, onClick: () => {} } : { display: false },
                tooltip: {
                    displayColors: false,
                    filter: item => item.raw !== null && item.datasetIndex === 0,
                    callbacks: {
                        title: items => (items.length ? bars[items[0].dataIndex].title : ''),
                        label: item => `${bars[item.dataIndex].runs} run${bars[item.dataIndex].runs === 1 ? '' : 's'}${item.dataIndex === now ? ' so far' : ''}`,
                        afterLabel: item => [blocks && !hourly && item.dataIndex !== now ? `A pace of ${item.raw} a day` : '',
                            bars[item.dataIndex].seconds ? `${formatLongSeconds(bars[item.dataIndex].seconds)} in all` : '',
                            ...(w => (w ? [w.rain ? `Rain: ${inches(w.rain)}` : '', w.melt ? `Snowmelt: about ${inches(w.melt)}` : '',
                                           w.snow ? `Snowfall: ${inches(w.snow)}` : ''] : []))(bars[item.dataIndex].water)].filter(Boolean)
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
    hasPowerLine(powerView.device, Boolean(hasHz));
    showPowerLine(Boolean(hasHz));
    if (!hasHz) return;
    const range = (lowKey, highKey, unit, digits) => {
        const lows = line.map(p => p[lowKey]).filter(v => v !== null);
        const highs = line.map(p => p[highKey]).filter(v => v !== null);
        if (!lows.length) return '–';
        return `${Math.min(...lows).toFixed(digits)}–${Math.max(...highs).toFixed(digits)} ${unit}`;
    };
    const span = periodSpan('power', hours);
    const period = powerPeriodText(hours);
    const measured = line.filter(p => p.volts !== null);  // a chosen period: its average
    const volts = span.chosen ? measured.reduce((sum, p) => sum + p.volts, 0) / measured.length || null : data.current?.voltage;
    pv('.pv-line-stats').classList.remove('stats-loading');
    pv('.pv-line-stats').innerHTML = powerLineStatsHtml(volts, `${range('volts_min', 'volts_max', 'V', 1)} · ${period}`);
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
                    min: periodSpan('power', hours).start,
                    max: periodSpan('power', hours).end,
                    time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : 'day', stepSize: hours === 1 ? (innerWidth < 700 ? 20 : 10) : undefined },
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
                    min: periodSpan('power', hours).start,
                    max: periodSpan('power', hours).end,
                    time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : 'day', stepSize: hours === 1 ? (innerWidth < 700 ? 20 : 10) : undefined },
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

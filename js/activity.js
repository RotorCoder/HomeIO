// js/activity.js - Activity: what was done to devices, groups and the thermostat, and by whom
// (a person in HomeIO, a remote button, or an automation like the fan timer)

const ACTIVITY_SOURCES = {
    user: { icon: 'fa-user', label: 'People' },
    remote: { icon: 'fa-gamepad', label: 'Remotes' },
    auto: { icon: 'fa-robot', label: 'Automatic' }
};
let activityEntries = [];
let activityFilter = 'all';
let activityDays = 7;  // opens on 7 days
let activityVersion = null;
let activityTimer = null;
let activitySeen = null;  // keys of entries already shown, so new ones can be highlighted
let activityTarget = null;  // { type, id, name }: only that device or group (from its settings), else everything
let activityStateChart = null;  // a device's state over time, above its actions
let activityHoursChart = null;  // a heater's second graph: its hours a day (drawPlugActivity)
let activityStateKey = null;    // what that chart shows now, so live updates only redraw when it changed

const ACTIVITY_CHECK_MS = 1000;
const ACTIVITY_HOUR = 1 / 24;  // the 60-minute range, in days

// The range for the API: days=1/7/30/90, or hours=1 for the last 60 minutes
// and the period chosen (js/date-range.js)
function activityRangeQuery(days) {
    return (days < 1 ? 'hours=1' : `days=${days}`) + periodQuery('activity', days * 24);
}

function activityKey(entry) {
    return [entry.at, entry.source_type, entry.source_name, entry.button, entry.target_name, entry.action].join('|');
}

// While the Activity view is showing (and the page visible), new actions load as they happen: the live connection
// (js/api-secure.js) says when the newest entry changes; without it, it's checked every ACTIVITY_CHECK_MS
if (typeof liveHandlers !== 'undefined') {
    liveHandlers.activity = async body => {
        if (!document.getElementById('activity-list') || body.update?.version === activityVersion) return;
        activityVersion = body.update?.version;
        try {
            await loadActivity(activityDays, true);
        } catch (error) {
            console.error('Activity update error:', error);
        }
    };
}

function startActivityUpdates() {
    clearInterval(activityTimer);
    activityTimer = setInterval(async () => {
        if (!document.getElementById('activity-list')) {
            clearInterval(activityTimer);
            return;
        }
        if (document.hidden || (typeof liveEventsOpen === 'function' && liveEventsOpen())) return;
        try {
            const response = await apiFetch('activity-version');
            if (response.success && response.version !== activityVersion) {
                activityVersion = response.version;
                await loadActivity(activityDays, true);
            }
        } catch (error) {
            console.error('Activity check error:', error);
        }
    }, ACTIVITY_CHECK_MS);
}

// A plug with thermostat mode set up (js/plug-thermostat.js plugClimates), such as a heater, or any other that measures power
// (target.power): what it does ("heat", or "plug") if its Activity has the two graphs of drawPlugActivity, else null
function activityPlugKind() {
    if (activityTarget?.type === 'thermostat') return 'thermostat';  // (its heating, cooling and fan: drawn the same way)
    if (activityTarget?.type !== 'device' || activityTarget.runs || activityTarget.loads) return null;
    return (typeof plugClimates !== 'undefined' && plugClimates[activityTarget.id]?.mode) || (activityTarget.power ? 'plug' : null);
}

// What a plug's device does while it draws power
function plugWorkingWord(kind) {
    return PLUG_WORKING[kind] || 'In use';
}

function activityViewHtml() {
    const filter = `
                <div class="at-range" id="activity-filter" role="group" aria-label="Who">
                    ${[['all', 'All'], ...Object.entries(ACTIVITY_SOURCES).map(([key, s]) => [key, s.label])].map(([key, label]) => `
                        <button type="button" data-filter="${key}" data-onclick="setActivityFilter('${key}')">${label}</button>`).join('')}
                </div>`;
    // A device or group: its graph says it all, so every action is behind a button, in a popup (js/data-table.js), with the
    // choice of whose. Without a graph (everything) the list is the page.
    const graph = ['device', 'group', 'thermostat'].includes(activityTarget?.type);
    const list = graph ? `
            ${dataTableButton(`${activityTarget.name} events`, 'activity-events', 'Events', 'fa-list')}
            <div class="data-table-source" id="activity-events">${filter}<div id="activity-list"></div></div>` : '<div id="activity-list"></div>';
    return `
        <div class="activity-wrap">
            <div class="time-row">
                <div class="history-controls">
                    <div class="at-range" id="activity-range" role="group" aria-label="Time range">
                        ${[[ACTIVITY_HOUR, '60 min'], [1, '24 hours'], [7, '7 days'], [30, '30 days'], [90, '90 days'], ...(activityTarget?.loads || activityTarget?.runs ? [[365, '1 year']] : [])].map(([days, label]) => `
                            <button type="button" data-days="${days}" data-onclick="loadActivity(${days})">${label}</button>`).join('')}
                    </div>
                    ${graph ? '' : filter}
                </div>
                ${periodNavHtml('activity')}
            </div>
            ${activityTarget?.loads || activityTarget?.runs || activityPlugKind() ? '<div id="activity-loads"></div>' : ''}
            ${graph ? `
                <div class="activity-state${activityPlugKind() ? ' plug-activity' : ''}" id="activity-state">
                    <div class="tstat-history-chart activity-state-chart"><canvas></canvas></div>
                    ${activityPlugKind() ? `
                        <div class="activity-hours-head">
                            <h4 class="activity-hours-title"></h4>
                            <button type="button" class="activity-outside activity-cost" data-onclick="toggleActivityCost()" aria-pressed="${activityCost}"
                                title="Show what it cost instead of how long it ran"><i class="fas fa-dollar-sign"></i> Cost</button>
                            <button type="button" class="activity-outside" data-onclick="toggleActivityOutside()" aria-pressed="${activityOutside}"
                                title="Show the temperature outside over the bars"><i class="fas fa-temperature-half"></i> Outside</button>
                        </div>
                        <div class="tstat-history-chart activity-hours-chart"><canvas></canvas></div>` : ''}
                    <p class="tstat-note activity-state-note"></p>
                </div>` : ''}
            ${list}
        </div>`;
}

// Show the Activity view in a box: everything, or (target { type: 'device' | 'group', id, name }) just that one's
// actions, as in a device's settings (the Activity tab). One view at a time, so their parts never clash.
let activityBox = null;

function mountActivityView(container, target = null, days = 7) {  // days: the range it opens on
    unmountActivityView();
    resetPeriod('activity');
    activityBox = container;
    activityTarget = target;
    container.innerHTML = activityViewHtml();
    activityFilter = 'all';
    activityVersion = null;
    activitySeen = null;
    loadActivity(days);
    startActivityUpdates();
}

function unmountActivityView() {
    clearInterval(activityTimer);
    activityStateChart?.destroy();
    activityStateChart = null;
    activityHoursChart?.destroy();
    activityHoursChart = null;
    activityStateKey = null;
    if (activityBox) activityBox.innerHTML = '';
    activityBox = null;
}

// The Activity menu: every action, in a popup
function showActivity(target = null) {
    document.getElementById('activity-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay' + (target ? ' activity-target-popup' : '');
    popup.id = 'activity-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-clock-rotate-left"></i> ${target ? `${escapeHtml(target.name)} activity` : 'Activity'}</h3>
                <button data-onclick="unmountActivityView(); this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content"></div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    mountActivityView(popup.querySelector('.popup-content'), target);
}

// Everything has its place from the start, so nothing moves when the numbers arrive: the stats' labels show with their values
// left blank (after that, the last range's stay until the new ones are in), and the graph has its final height
function reserveActivityLayout(days) {
    const target = activityTarget;
    const stats = document.getElementById('activity-loads');
    if (stats && (!stats.childElementCount || stats.classList.contains('stats-loading'))) {
        stats.innerHTML = activityPlugKind() ? plugStatsHtml({ kind: activityPlugKind(), on: [], working: [], auto: activityPlugKind() === 'plug' ? null : [] })
            : target.runs === 'fridge' ? fridgeStatsHtml([], days * 24, 0)
            : target.runs === 'dehumidifier' ? dryingStatsHtml([], days * 24)
            : target.runs ? runStatsHtml([], days * 24)
            : applianceLoadStatsHtml([], 0);
        stats.classList.add('stats-loading');
    }
    const state = document.getElementById('activity-state');
    if (!state) return;
    if (activityPlugKind()) state.querySelector('.activity-hours-title').textContent = activityHoursTitle(activityBuckets(days), activityCost);
    // A sump pump's 24 hours, 7, 30 or 90 days: its runs per day (drawn by loadActivityLoads), all but the first with rain above
    const pumpDays = (target.runs === 'pump' && days >= 1) || days === 365;  // (a year: a bar a month, js/year-history.js)
    const pumpRain = pumpDays && days >= 7 && days < 365 && !pumpWaterFailed;
    if (state.classList.contains('pump-days') === pumpDays && state.classList.contains('pump-water') === pumpRain) return;
    activityStateChart?.destroy();  // not stretched to the new height meanwhile
    activityStateChart = null;
    activityStateKey = null;
    state.classList.toggle('pump-days', pumpDays);
    state.classList.toggle('pump-water', pumpRain);
}

// quiet: a live update, so no "Loading" flash and new entries get highlighted
async function loadActivity(days, quiet = false) {
    if (days !== activityDays) activitySeen = null;  // a different range isn't "new" activity
    activityDays = days;
    document.querySelectorAll('#activity-range button').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.days) === days));
    showPeriodNav('activity', Math.round(days * 24), hours => loadActivity(hours <= 1 ? ACTIVITY_HOUR : hours / 24));
    const asked = activityRangeQuery(days);
    const list = document.getElementById('activity-list');
    if (!list) return;
    if (!quiet) {
        reserveActivityLayout(days);
        list.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading activity...</div>';
    }
    try {
        const filter = activityTarget
            ? `&type=${encodeURIComponent(activityTarget.type)}&id=${encodeURIComponent(activityTarget.id)}` : '';
        const response = await apiFetch(`activity?${asked}${filter}`);
        if (days !== activityDays || asked !== activityRangeQuery(days)) return;  // moved on meanwhile
        if (!response.success) throw new Error(response.error || 'Failed to load activity');
        activityEntries = response.entries;
        list.dataset.limited = response.limited ? '1' : '';
        renderActivity();
        const pumpDays = (activityTarget?.runs === 'pump' && days >= 1) || days === 365;  // drawn by loadActivityLoads
        if (['device', 'group', 'thermostat'].includes(activityTarget?.type) && !pumpDays) loadActivityState(days);
        if (activityTarget?.loads || activityTarget?.runs) loadActivityLoads(days, quiet);
    } catch (error) {
        console.error('Activity error:', error);
        list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// A washer or dryer (target.loads): its loads in the range summed up above the chart (power.js applianceLoadStatsHtml);
// a sump pump or dehumidifier (target.runs): its runs or drying stretches (power.js runStatsHtml)
async function loadActivityLoads(days, quiet) {
    const box = document.getElementById('activity-loads');
    if (!box) return;
    try {
        const target = activityTarget, asked = activityRangeQuery(days), span = periodSpan('activity', days * 24);
        if (days === 365) {
            const year = await apiFetch(`year-history?device=${encodeURIComponent(target.id)}${periodQuery('activity', 8760)}`);
            if (activityTarget !== target || days !== activityDays || asked !== activityRangeQuery(days)) return;
            if (!year.success) throw new Error(year.error || 'Failed to load the year');
            box.innerHTML = applianceYearStatsHtml(year, target.runs);
            box.classList.remove('stats-loading');
            const state = document.getElementById('activity-state'), key = JSON.stringify(['year', asked, year.months]);
            if (!state || (key === activityStateKey && activityStateChart)) return;
            activityStateKey = key;
            state.querySelector('.activity-state-note').textContent = '';
            activityStateChart?.destroy();
            activityStateChart = applianceYearChart(state.querySelector('canvas'), year, target.runs);
            return;
        }
        const [response, rain] = await Promise.all([
            apiFetch(`power-history?device=${encodeURIComponent(target.id)}&hours=${Math.round(days * 24)}${periodQuery('activity', days * 24)}`),
            target.runs === 'pump' && days >= 7 ? pumpWater() : null]);
        if (activityTarget !== target || days !== activityDays || asked !== activityRangeQuery(days)) return;  // moved on meanwhile
        if (!response.success) throw new Error(response.error || 'Failed to load the loads');
        // The weather goes back 90 days: before that, the graph is drawn without
        const water = rain && [...(response.runs_per_day || []).map(d => d.day), ...(response.runs_per_block || []).map(b => b.at.slice(0, 13))].some(at => rain[at]) ? rain : null;
        box.innerHTML = target.runs === 'fridge' ? fridgeStatsHtml(response.modes || [], days * 24, response.rate)
            : target.runs === 'dehumidifier' ? dryingStatsHtml(response.drying || [], days * 24)
            : target.runs ? runStatsHtml(response.cycles || [], days * 24, response.runs_per_day, response.run_before)
            : applianceLoadStatsHtml(response.cycles || [], response.rate);
        box.classList.remove('stats-loading');
        const state = document.getElementById('activity-state');
        if ((response.runs_per_day || response.runs_per_block) && state) {
            state.classList.toggle('pump-water', !!water);
            const key = JSON.stringify(['pump-days', response.runs_per_day, response.runs_per_block, water, span.current]);
            if (key === activityStateKey && activityStateChart) return;  // nothing new: whoever is reading a bar isn't disturbed
            activityStateKey = key;
            activityStateChart?.destroy();
            activityStateChart = pumpDaysChart(state.querySelector('canvas'), response.runs_per_day, response.runs_per_block, water, span.current);
        }
    } catch (error) {
        console.error('Activity loads error:', error);
        box.innerHTML = '';
    }
}

function setActivityFilter(filter) {
    activityFilter = filter;
    renderActivity();
}

// "Today", "Yesterday" or "Fri, Oct 30"
function activityDayLabel(date) {
    const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(date).setHours(0, 0, 0, 0)) / 86400000);
    if (days === 0) return 'Today';
    if (days === 1) return 'Yesterday';
    return date.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
}

// "9:26:34.123 PM"; an entry from before milliseconds were kept (2026-12-24) goes without them
function activityTime(at) {
    return at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit', ...(at.getMilliseconds() ? { fractionalSecondDigits: 3 } : {}) });
}

function renderActivity() {
    document.querySelectorAll('#activity-filter button').forEach(button =>
        button.classList.toggle('active', button.dataset.filter === activityFilter));
    const list = document.getElementById('activity-list');
    if (!list) return;  // the Activity view was closed while its data loaded
    const entries = activityEntries.filter(e => activityFilter === 'all' || e.source_type === activityFilter);
    if (!entries.length) {
        list.innerHTML = '<div class="login-all-clear">No activity in this period.</div>';
        return;
    }

    let html = '';
    let currentDay = '';
    const seen = activitySeen;
    entries.forEach(entry => {
        const at = parseLocalTimestamp(entry.at);
        const day = activityDayLabel(at);
        if (day !== currentDay) {
            if (currentDay) html += '</div>';
            html += `<h4 class="activity-day">${escapeHtml(day)}</h4><div class="activity-group">
                <div class="activity-row activity-head" aria-hidden="true">
                    <span class="activity-time">Time</span><span class="activity-source-icon"></span>
                    <span class="activity-text"><span>Device</span><span>Action</span><span>By</span></span>
                </div>`;
            currentDay = day;
        }
        const source = ACTIVITY_SOURCES[entry.source_type] || { icon: 'fa-circle-question' };
        const by = entry.source_type === 'remote'
            ? `${entry.source_name}${entry.button !== null ? ` · button ${entry.button}` : ''}`
            : entry.source_name;
        html += `
            <div class="activity-row ${seen && !seen.has(activityKey(entry)) ? 'activity-new' : ''}">
                <span class="activity-time">${activityTime(at)}</span>
                <i class="fas ${source.icon} activity-source-icon activity-${escapeHtml(entry.source_type)}" title="${escapeHtml(source.label || '')}"></i>
                <span class="activity-text">
                    <strong class="activity-device">${escapeHtml(entry.target_name || 'Unknown device')}</strong>
                    <span class="activity-action">${escapeHtml(entry.action)}</span>
                    <small class="activity-by">${escapeHtml(by || '')}</small>
                </span>
            </div>`;
    });
    html += '</div>';
    if (list.dataset.limited) {
        html += '<p class="tstat-note">Showing the latest 1000 actions.</p>';
    }
    list.innerHTML = html;
    activitySeen = new Set(activityEntries.map(activityKey));
}

// A device's (or group's) state over the period as a step line: brightness (0-100%) for dimmable lights, else Off / On, with
// gaps while it was offline. It comes from every change to the device (whatever made it), noted as it happens.
async function loadActivityState(days) {
    const box = document.getElementById('activity-state');
    if (!box || !activityTarget) return;
    try {
        const target = activityTarget, asked = activityRangeQuery(days);
        const plug = activityPlugKind();
        const outside = plug && activityOutside;
        const [response, temps] = await Promise.all([apiFetch(target.type === 'thermostat' ? `thermostat-timeline?id=${encodeURIComponent(target.id)}&${asked}`
            : `device-state-history?${target.type}=${encodeURIComponent(target.id)}&${asked}${plug ? '&plug=1' : ''}`),
            outside ? apiFetch(`outside-temperature?${asked}`).catch(() => null) : null]);
        if (activityTarget !== target || days !== activityDays || asked !== activityRangeQuery(days) || !box.isConnected) return;  // moved on meanwhile
        if (!response.success) throw new Error(response.error || 'Failed to load state history');
        if (plug && response.kind) {
            if (outside !== activityOutside) return;  // switched meanwhile: that load draws it
            response.outside = outside ? temps?.temps || [] : null;
            box.querySelector('.activity-state-note').textContent = outside && !response.outside.length ? 'No outside temperatures in this period.' : '';
            drawPlugActivity(box, response, days);
            return;
        }
        const key = JSON.stringify([asked, response.points]);
        if (key === activityStateKey && activityStateChart) {
            // nothing changed but the time: slide the window along
            const span = periodSpan('activity', days * 24);
            activityStateChart.options.scales.x.min = span.start;
            activityStateChart.options.scales.x.max = span.end;
            activityStateChart.update('none');
            return;
        }
        activityStateKey = key;
        drawActivityState(box, response, days);
    } catch (error) {
        console.error('State history error:', error);
        box.querySelector('.activity-state-note').textContent = error.message;
    }
}

// The temperature outside as a line over the bars (the Outside button; remembered on this device). api outside-temperature
let activityOutside = false;
try { activityOutside = localStorage.getItem('activityOutside') === '1'; } catch (e) { /* storage blocked */ }

function toggleActivityOutside() {
    activityOutside = !activityOutside;
    try { localStorage.setItem('activityOutside', activityOutside ? '1' : '0'); } catch (e) { /* not remembered */ }
    document.querySelector('.activity-outside:not(.activity-cost)')?.setAttribute('aria-pressed', activityOutside);
    loadActivityState(activityDays);
}

// The bars as what it cost instead of how long it ran (the Cost button; remembered on this device)
let activityCost = false;
try { activityCost = localStorage.getItem('activityCost') === '1'; } catch (e) { /* storage blocked */ }

function toggleActivityCost() {
    activityCost = !activityCost;
    try { localStorage.setItem('activityCost', activityCost ? '1' : '0'); } catch (e) { /* not remembered */ }
    document.querySelector('.activity-cost')?.setAttribute('aria-pressed', activityCost);
    loadActivityState(activityDays);
}

// Over the bars: "Hours each day", or "Cost each day: $15.20"
function activityHoursTitle(buckets, cost, total = null) {
    if (!cost) return buckets.title;
    return (buckets.most === 5 ? 'Cost every 5 min' : buckets.most === 60 ? 'Cost each hour' : 'Cost each day') + (total === null ? '' : `: ${formatEnergyCost(total, 1)}`);
}

// What an hour of the thermostat's heating, cooling or fan by itself costs, as in its Efficiency tab (js/efficiency.js)
function thermostatHourCost(name, costs) {
    if (name === 'Fan by itself') return efficiencyBlowerCost(0, 1, costs);
    return efficiencyDayCost({ hours: 1, fan: 0 }, name === 'Cooling' ? 'cool' : 'heat', costs).reduce((a, b) => a + b);
}

// Seconds of the stretches [[from, to], ...] between two moments (Unix time)
function secondsWithin(stretches, from, to) {
    return stretches.reduce((sum, [a, b]) => sum + Math.max(0, Math.min(b, to) - Math.max(a, from)), 0);
}

// The bars of a heater's second graph: 5 minutes, an hour or a day each, the last still going
function activityBuckets(days) {
    const [title, unit, size] = days < 1 ? ['Minutes in every 5', 'min', 60] : days === 1 ? ['Minutes each hour', 'min', 60] : ['Hours each day', 'h', 3600];
    const starts = [], count = days < 1 ? 12 : days === 1 ? 24 : days;
    const { start, end, chosen } = periodSpan('activity', days * 24);
    if (chosen) {  // from its start: every 5 minutes, hour or day in it
        for (let at = new Date(start); at < end;) {
            starts.push(new Date(at));
            if (days < 1) at = new Date(at.getTime() + 300000);
            else if (days === 1) at = new Date(at.getTime() + 3600000);
            else at.setDate(at.getDate() + 1);
        }
        return { title, unit, size, starts: starts.map(d => d.getTime() / 1000), most: days < 1 ? 5 : days === 1 ? 60 : 24 };
    }
    const now = new Date();
    for (let i = count - 1; i >= 0; i--) {
        starts.push(days < 1 ? new Date(now.getFullYear(), now.getMonth(), now.getDate(), now.getHours(), Math.floor(now.getMinutes() / 5) * 5 - i * 5)
            : days === 1 ? new Date(now.getFullYear(), now.getMonth(), now.getDate(), now.getHours() - i)
            : new Date(now.getFullYear(), now.getMonth(), now.getDate() - i));
    }
    return { title, unit, size, starts: starts.map(d => d.getTime() / 1000), most: days < 1 ? 5 : days === 1 ? 60 : 24 };
}

// The thermostat's rows: heating, cooling (each only if it did, heating when neither), the fan and holds of its schedule
function thermostatRows(data) {
    const rows = [['Heating', data.heating || [], '#f97316'], ['Cooling', data.cooling || [], '#3b82f6'], ['Fan', data.fan || [], '#10b981'],
        ['On hold', data.hold || [], '#818cf8']];
    return rows.filter(([label, stretches]) => label === 'Heating' ? stretches.length || !data.cooling?.length : label !== 'Cooling' || stretches.length);
}

// Above the graphs: how long it worked, how long the plug was on, and with thermostat mode how long it was in Auto
function plugStatsHtml(data) {
    const total = stretches => secondsWithin(stretches, 0, Infinity);
    const stat = (label, seconds, note) => `
        <div class="history-stat"><span class="history-stat-label">${label}</span>
            <span>${seconds ? formatLongSeconds(seconds) : 'None'} <small>${note || '&nbsp;'}</small></span></div>`;
    if (data.kind === 'thermostat') {
        const time = data.since ? data.until - data.since - total(data.offline) : 0;
        const share = seconds => (seconds && time > 0 ? `${Math.max(1, Math.round(seconds / time * 100))}% of the time` : '');
        const alone = total(data.fan_only || []);
        return `
        <div class="history-stats pump-stats">
            ${thermostatRows(data).map(([label, stretches]) => {
                const seconds = total(stretches);
                return stat(label, seconds, label === 'Fan' && alone >= 60 && alone < seconds ? `${formatLongSeconds(alone)} by itself` : share(seconds));
            }).join('')}
        </div>`;
    }
    const on = total(data.on), working = data.working ? total(data.working) : null;
    return `
        <div class="history-stats pump-stats">
            ${working === null ? '' : stat(plugWorkingWord(data.kind), working, on ? `${Math.round(working / on * 100)}% of plug on` : '')}
            ${stat('Plug on', on, '')}
            ${data.auto ? stat('In Auto', total(data.auto), '') : ''}
        </div>`;
}

// A plug (or the thermostat, api thermostat-timeline): a timeline with a row each for when it was really heating (or in use), when the plug was on and, with thermostat mode,
// when it was in Auto (api plugTimeline), and under it how long it was heating and how long just on, bar by bar
function drawPlugActivity(box, data, days) {
    const stats = document.getElementById('activity-loads');
    stats.innerHTML = plugStatsHtml(data);
    stats.classList.remove('stats-loading');
    const dark = document.documentElement.dataset.theme === 'dark';
    const word = plugWorkingWord(data.kind);
    const workingColor = data.kind === 'plug' ? '#f59e0b' : '#f97316';
    const thermostat = data.kind === 'thermostat';
    const rows = thermostat ? thermostatRows(data) : [...(data.working ? [[word, data.working, workingColor]] : []), ['Plug on', data.on, '#10b981'], ...(data.auto ? [['Auto', data.auto, '#818cf8']] : [])];
    const spans = rows.flatMap(([label, stretches, color]) => stretches.map(([a, b]) => ({ x: [a * 1000, b * 1000], y: label, color })));
    const clock = (at, day) => new Date(at).toLocaleString([], { ...(day ? { month: 'short', day: 'numeric' } : {}), hour: 'numeric', minute: '2-digit' });
    const phone = chartOnPhone(), thick = phone ? .5 : .62;  // on a phone each row's name is over it, not beside it
    activityStateChart?.destroy();
    activityStateChart = new Chart(box.querySelector('.activity-state-chart canvas').getContext('2d'), {
        type: 'bar',
        data: {
            labels: rows.map(([label]) => label),
            datasets: [{ data: spans, backgroundColor: spans.map(s => s.color), borderSkipped: false, minBarLength: 1.5, barPercentage: thick, categoryPercentage: 1 }]
        },
        options: {
            indexAxis: 'y',
            layout: { padding: { top: phone ? 8 : 0 } },
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'nearest', axis: 'xy', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    min: data.since * 1000,
                    max: Math.max(data.until * 1000, periodSpan('activity', days * 24).end),
                    time: { unit: days < 1 ? 'minute' : days === 1 ? 'hour' : 'day', stepSize: days < 1 && innerWidth < 700 ? 20 : undefined },
                    ticks: { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 12 }
                },
                y: { display: !phone, grid: { display: false }, ticks: { autoSkip: false, font: { size: 11 } } }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    displayColors: false,
                    callbacks: {
                        title: items => items[0]?.label || '',
                        label: ({ raw: { x: [from, to] } }) => {
                            const twoDays = new Date(from).toDateString() !== new Date(to).toDateString();
                            const start = from <= data.since * 1000 ? 'Before ' + clock(from, true) : clock(from, true);
                            return [`${start} to ${to >= data.until * 1000 ? (periodSpan('activity', days * 24).current ? 'now' : 'after ' + clock(to, twoDays)) : clock(to, twoDays)}`, formatLongSeconds(Math.round((to - from) / 1000))];
                        }
                    }
                }
            }
        },
        plugins: [{
            id: 'plugRows',  // a faint track under each row, and a shaded band while the plug wasn't answering
            beforeDatasetsDraw({ ctx, chartArea: area, scales: { x, y } }) {
                ctx.save();
                ctx.fillStyle = dark ? 'rgba(255, 255, 255, .05)' : 'rgba(0, 0, 0, .05)';
                const tall = area.height / rows.length * thick;
                rows.forEach(([label], i) => {
                    const top = y.getPixelForValue(i) - tall / 2;
                    ctx.fillStyle = dark ? 'rgba(255, 255, 255, .05)' : 'rgba(0, 0, 0, .05)';
                    ctx.fillRect(area.left, top, area.width, tall);
                    if (!phone) return;
                    ctx.fillStyle = dark ? '#a3a3a3' : '#52525b';
                    ctx.font = '11px system-ui, sans-serif';
                    ctx.textBaseline = 'bottom';
                    ctx.fillText(label, area.left + 1, top - 1);
                });
                data.offline.forEach(([a, b]) => {
                    const from = x.getPixelForValue(a * 1000), to = x.getPixelForValue(b * 1000);
                    ctx.fillStyle = dark ? 'rgba(148, 163, 184, .22)' : 'rgba(100, 116, 139, .16)';
                    ctx.fillRect(from, area.top, to - from, area.height);
                    if (to - from < 60) return;
                    ctx.fillStyle = dark ? '#cbd5e1' : '#475569';
                    ctx.font = '11px system-ui, sans-serif';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    ctx.fillText(thermostat ? 'No readings' : 'Offline', (from + to) / 2, area.top + area.height / 2);
                });
                ctx.restore();
            }
        }]
    });

    const buckets = activityBuckets(days);
    const amounts = stretches => buckets.starts.map((from, i) => secondsWithin(stretches, from, buckets.starts[i + 1] ?? data.until) / buckets.size);
    const on = thermostat ? null : amounts(data.on), working = data.working ? amounts(data.working) : null;
    const bars = thermostat ? [...rows.filter(([name]) => ['Heating', 'Cooling'].includes(name)), ['Fan by itself', data.fan_only, '#10b981']]
        .map(([name, stretches, color]) => ({ label: name, data: amounts(stretches), backgroundColor: color })) : null;
    const costs = thermostat ? data.costs : data.energy;  // (a plug that doesn't measure its power has none)
    box.querySelector('.activity-cost').hidden = !costs;
    const cost = activityCost && Boolean(costs);
    const longest = Math.max(...(bars ? buckets.starts.map((from, i) => bars.reduce((sum, b) => sum + b.data[i], 0)) : on));
    const label = at => new Date(at * 1000).toLocaleString([], days < 1 ? { hour: 'numeric', minute: '2-digit' } : days === 1 ? { hour: 'numeric' }
        : { month: 'short', day: 'numeric' });
    // Each bar's average outside, in the person's unit, on its own scale at the right
    const outsideAt = new Map(data.outside || []), ink = dark ? '#f3f4f6' : '#1f2937';
    const outside = data.outside?.length ? [{ type: 'line', label: 'Outside', yAxisID: 'outside', order: -1,
        data: buckets.starts.map(at => tempValue(outsideAt.get(at) ?? null)), borderColor: ink, backgroundColor: ink, borderWidth: 2,
        pointRadius: days <= 7 ? 2.5 : 0, pointHoverRadius: 4, tension: .3, spanGaps: false }] : [];
    let sets = bars || (working
        ? [{ label: data.kind === 'plug' ? `In use (${data.watts} W or more)` : word, data: working, backgroundColor: workingColor },
           { label: `Plug on, not ${word.toLowerCase()}`, data: on.map((v, i) => Math.max(0, v - working[i])), backgroundColor: '#10b981' }]
        : [{ label: 'Plug on', data: on, backgroundColor: '#10b981' }]);
    if (cost) {
        const energy = new Map(thermostat ? [] : data.energy.map(([at, ...kwh]) => [at, kwh]));
        sets = sets.map((set, n) => ({ ...set, data: thermostat ? set.data.map(v => v * buckets.size / 3600 * thermostatHourCost(set.label, costs))
            : buckets.starts.map(at => (energy.get(at)?.[n] ?? 0) * data.rate) }));
    }
    const costAt = i => sets.reduce((sum, set) => sum + set.data[i], 0);
    box.querySelector('.activity-hours-title').textContent = activityHoursTitle(buckets, cost, cost ? buckets.starts.reduce((sum, at, i) => sum + costAt(i), 0) : null);
    const bar = { stack: 'on', categoryPercentage: .92, barPercentage: .88 };
    activityHoursChart?.destroy();
    activityHoursChart = new Chart(box.querySelector('.activity-hours-chart canvas').getContext('2d'), {
        type: 'bar',
        data: {
            labels: buckets.starts.map(label),
            datasets: [...outside, ...sets.map(set => ({ ...set, ...bar }))]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { stacked: true, grid: { display: false }, ticks: { font: { size: 10 }, maxRotation: 0, autoSkip: days !== 7, autoSkipPadding: 12 } },
                y: cost ? { stacked: true, beginAtZero: true, ticks: { maxTicksLimit: 6, font: { size: 10 }, callback: value => `$${value >= 1 || !value ? Number(value.toFixed(2)) : value.toFixed(value < .1 ? 3 : 2)}` } }
                    : { stacked: true, beginAtZero: true, suggestedMax: buckets.unit === 'h' ? 1 : buckets.most, max: longest > buckets.most * .8 ? buckets.most : undefined,
                     title: { display: true, text: buckets.unit === 'h' ? 'Hours' : 'Minutes', font: { size: 11 } }, ticks: { maxTicksLimit: 6, font: { size: 10 } } },
                ...(outside.length ? { outside: { position: 'right', grace: '8%', grid: { drawOnChartArea: false },
                    ticks: { maxTicksLimit: 6, precision: 0, font: { size: 10 }, callback: value => `${value}°` } } } : {})
            },
            plugins: {
                legend: { position: 'bottom', labels: { boxWidth: 10, padding: 10, font: { size: 11 } }, onClick: () => {} },
                tooltip: {
                    filter: item => item.dataset.yAxisID === 'outside' ? item.raw !== null : item.raw > 0,
                    callbacks: {
                        title: items => (items.length ? new Date(buckets.starts[items[0].dataIndex] * 1000).toLocaleString([], days <= 1
                            ? { hour: 'numeric', minute: '2-digit' } : { weekday: 'long', month: 'short', day: 'numeric' }) : ''),
                        label: item => item.dataset.yAxisID === 'outside' ? `Outside: ${Math.round(item.raw)}°`
                            : `${item.dataset.label}: ${cost ? formatEnergyCost(item.raw, 1) : formatLongSeconds(Math.round(item.raw * buckets.size))}`,
                        footer: items => (cost && items.filter(item => item.dataset.yAxisID !== 'outside').length > 1 ? `Total: ${formatEnergyCost(costAt(items[0].dataIndex), 1)}` : '')
                    }
                }
            }
        }
    });
}

function drawActivityState(box, data, days) {
    const dimmable = data.dimmable;
    const running = data.mode === 'running';  // an appliance's loads: Running / Idle
    const dehumidifier = data.mode === 'dehumidifier';  // Off / Fan (50) / Drying (100)
    const fridge = data.mode === 'fridge';  // Heating (0) / Idle (50) / Cooling (100)
    const fridgeWord = value => value >= 100 ? 'Cooling' : value >= 50 ? 'Idle' : 'Heating';
    const level = point => fridge ? point.brightness : point.on ? ((dimmable || dehumidifier) && point.brightness !== null ? Math.max(1, point.brightness) : 100) : 0;
    const dehumidifierWord = value => value >= 100 ? 'Drying' : value >= 50 ? 'Fan' : 'Off';
    const { start, to: end, end: graphEnd } = periodSpan('activity', days * 24);
    const line = [];
    const offline = [];  // a shaded band while the device wasn't answering
    // Each state is held until the next change (the last one until now), drawn as its own flat stretch
    data.points.forEach((point, i) => {
        const x0 = Math.max(point.t * 1000, start);
        const x1 = i + 1 < data.points.length ? Math.max(data.points[i + 1].t * 1000, start) : end;
        if (point.online) {
            line.push({ x: x0, y: level(point) }, { x: x1, y: level(point) });
            offline.push({ x: x0, y: null });
        } else {
            offline.push({ x: x0, y: 100 }, { x: x1, y: 100 });
            line.push({ x: x0, y: null });
        }
    });
    const last = data.points[data.points.length - 1];

    const note = box.querySelector('.activity-state-note');
    const recorded = data.recorded_since ? Number(data.recorded_since) * 1000 : null;
    const noteText = !last ? 'No state recorded in this period yet.'
        : recorded && recorded > start
            ? `State recorded since ${new Date(recorded).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}.`
            : '';
    note.textContent = '';  // (an error's); this one is written inside the graph, so it takes no room of its own

    activityStateChart?.destroy();
    const dark = document.documentElement.dataset.theme === 'dark';
    const color = fridge ? '#94a3b8' : dimmable ? '#f59e0b' : running ? '#3b82f6' : '#10b981';
    activityStateChart = new Chart(box.querySelector('canvas').getContext('2d'), {
        type: 'line',
        data: {
            datasets: [{
                label: dimmable ? 'Brightness' : 'State',
                data: line,
                borderColor: color,
                backgroundColor: dimmable ? 'rgba(245, 158, 11, .18)' : running ? 'rgba(59, 130, 246, .2)' : 'rgba(16, 185, 129, .18)',
                fill: fridge ? { target: { value: 50 }, above: 'rgba(59, 130, 246, .45)', below: 'rgba(249, 115, 22, .45)' } : true,  // from idle
                pointRadius: 0,
                borderWidth: fridge ? .75 : 2,
                spanGaps: false
            }, {
                label: 'Offline',
                data: offline,
                borderWidth: 0,
                backgroundColor: dark ? 'rgba(148, 163, 184, .22)' : 'rgba(100, 116, 139, .16)',
                fill: 'origin',
                pointRadius: 0,
                spanGaps: false
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    min: start,
                    max: graphEnd,
                    time: { unit: days < 1 ? 'minute' : days === 1 ? 'hour' : 'day' },
                    ticks: { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 12 }
                },
                y: {
                    min: 0,
                    max: 100,
                    ticks: dimmable
                        ? { font: { size: 10 }, stepSize: 50, callback: value => `${value}%` }
                        : fridge ? { font: { size: 10 }, stepSize: 50, callback: fridgeWord }
                        : dehumidifier ? { font: { size: 10 }, stepSize: 50, callback: dehumidifierWord }
                        : { font: { size: 10 }, stepSize: 100, callback: value => value === 100 ? (running ? 'Running' : 'On')
                            : value === 0 ? (running ? 'Idle' : 'Off') : '' }
                }
            },
            plugins: {
                legend: { display: false },
                title: { display: !!noteText, text: noteText, position: 'bottom', padding: { top: 4, bottom: 0 }, font: { size: 11, weight: 'normal' } },
                tooltip: {
                    filter: item => item.parsed.y !== null && (item.datasetIndex === 0 || item.parsed.y > 0),
                    callbacks: {
                        label: context => context.datasetIndex === 1 ? 'Offline'
                            : fridge ? fridgeWord(context.parsed.y)
                            : dehumidifier ? dehumidifierWord(context.parsed.y)
                            : running ? (context.parsed.y ? 'Running' : 'Idle')
                            : context.parsed.y === 0 ? 'Off' : dimmable ? `On · ${context.parsed.y}%` : 'On'
                    }
                }
            }
        }
    });
}

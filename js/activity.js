// js/activity.js - Activity: what was done to devices, groups and the thermostat, and by whom
// (a person in HomeIO, a remote button, or an automation like the fan timer)

const ACTIVITY_SOURCES = {
    user: { icon: 'fa-user', label: 'People' },
    remote: { icon: 'fa-gamepad', label: 'Remotes' },
    auto: { icon: 'fa-robot', label: 'Automatic' }
};
let activityEntries = [];
let activityFilter = 'all';
let activityDays = 1;
let activityVersion = null;
let activityTimer = null;
let activitySeen = null;  // keys of entries already shown, so new ones can be highlighted
let activityTarget = null;  // { type, id, name }: only that device or group (from its settings), else everything

const ACTIVITY_CHECK_MS = 2000;

function activityKey(entry) {
    return [entry.at, entry.source_type, entry.source_name, entry.button, entry.target_name, entry.action].join('|');
}

// While the Activity view is showing (and the page visible), check every 2 seconds for new actions and reload when
// there are any
function startActivityUpdates() {
    clearInterval(activityTimer);
    activityTimer = setInterval(async () => {
        if (!document.getElementById('activity-list')) {
            clearInterval(activityTimer);
            return;
        }
        if (document.hidden) return;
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

function activityViewHtml() {
    return `
        <div class="activity-wrap">
            <div class="history-controls">
                <div class="at-range" id="activity-range" role="group" aria-label="Time range">
                    ${[[1, '24 hours'], [7, '7 days'], [30, '30 days']].map(([days, label]) => `
                        <button type="button" data-days="${days}" onclick="loadActivity(${days})">${label}</button>`).join('')}
                </div>
                <div class="at-range" id="activity-filter" role="group" aria-label="Who">
                    ${[['all', 'All'], ...Object.entries(ACTIVITY_SOURCES).map(([key, s]) => [key, s.label])].map(([key, label]) => `
                        <button type="button" data-filter="${key}" onclick="setActivityFilter('${key}')">${label}</button>`).join('')}
                </div>
            </div>
            <div id="activity-list"></div>
        </div>`;
}

// Show the Activity view in a box: everything, or (target { type: 'device' | 'group', id, name }) just that one's
// actions, as in a device's settings (the Activity tab). One view at a time, so their parts never clash.
let activityBox = null;

function mountActivityView(container, target = null) {
    unmountActivityView();
    activityBox = container;
    activityTarget = target;
    container.innerHTML = activityViewHtml();
    activityFilter = 'all';
    activityVersion = null;
    activitySeen = null;
    loadActivity(1);
    startActivityUpdates();
}

function unmountActivityView() {
    clearInterval(activityTimer);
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
                <button onclick="unmountActivityView(); this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content"></div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    mountActivityView(popup.querySelector('.popup-content'), target);
}

// quiet: a live update, so no "Loading" flash and new entries get highlighted
async function loadActivity(days, quiet = false) {
    if (days !== activityDays) activitySeen = null;  // a different range isn't "new" activity
    activityDays = days;
    document.querySelectorAll('#activity-range button').forEach(button =>
        button.classList.toggle('active', Number(button.dataset.days) === days));
    const list = document.getElementById('activity-list');
    if (!list) return;
    if (!quiet) {
        list.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading activity...</div>';
    }
    try {
        const filter = activityTarget
            ? `&type=${encodeURIComponent(activityTarget.type)}&id=${encodeURIComponent(activityTarget.id)}` : '';
        const response = await apiFetch(`activity?days=${days}${filter}`);
        if (!response.success) throw new Error(response.error || 'Failed to load activity');
        activityEntries = response.entries;
        list.dataset.limited = response.limited ? '1' : '';
        renderActivity();
    } catch (error) {
        console.error('Activity error:', error);
        list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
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

function renderActivity() {
    document.querySelectorAll('#activity-filter button').forEach(button =>
        button.classList.toggle('active', button.dataset.filter === activityFilter));
    const list = document.getElementById('activity-list');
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
                <span class="activity-time">${at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</span>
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

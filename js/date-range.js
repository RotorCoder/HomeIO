// js/date-range.js - The date bar under every history's time buttons: the time buttons say how long, this says when. It starts
// at the latest (the past 24 hours, up to now); the arrows step to earlier and later ones, and tapping the date picks any: an
// hour, a day, 7 days (ending that day), a month, 3 months (ending with that one), or a year. A line under the date says which. "Latest" goes back to now. Changing how long keeps the date.
//
// A view has <div data-period-nav="key"> (periodNavHtml) and calls showPeriodNav(key, hours, load) each time it loads; it adds
// periodQuery(key, hours) to its request (shared/history_period.php) and draws over periodSpan(key, hours). resetPeriod(key)
// when it opens.

const periodPicks = {};  // key -> a moment in the period chosen; none: the latest
const PERIOD_YEAR = 8760;  // hours
const PERIOD_FIRST_YEAR = 2024;  // nothing was recorded before
const periodNavs = {};   // key -> { hours, load, live }

function resetPeriod(key) {
    delete periodPicks[key];
}

function periodNavHtml(key) {
    return `<div class="period-nav" data-period-nav="${key}" role="group" aria-label="Date"></div>`;
}

// The calendar period of that length around a moment
function periodAround(hours, at) {
    const y = at.getFullYear(), m = at.getMonth(), d = at.getDate();
    if (hours <= 1) return [new Date(y, m, d, at.getHours()), new Date(y, m, d, at.getHours() + 1)];
    if (hours >= PERIOD_YEAR) return [new Date(y, 0, 1), new Date(y + 1, 0, 1)];
    if (hours < 720) return [new Date(y, m, d - Math.round(hours / 24) + 1), new Date(y, m, d + 1)];  // ending that day
    return [new Date(y, m - Math.round(hours / 720) + 1, 1), new Date(y, m + 1, 1)];  // calendar months
}

// { start, end, to: ms; chosen; current }. to: how far it has got (now, unless it's over); end: where its graph ends
function periodSpan(key, hours) {
    hours = Number(hours);
    const now = Date.now(), pick = periodPicks[key];
    if (!pick && hours === PERIOD_YEAR) {  // whole months, this one last
        const y = new Date().getFullYear(), m = new Date().getMonth();
        return { start: Number(new Date(y, m - 11, 1)), end: Number(new Date(y, m + 1, 1)), to: now, chosen: false, current: true };
    }
    if (!pick) return { start: now - hours * 3600000, end: now, to: now, chosen: false, current: true };
    const [start, end] = periodAround(hours, pick).map(Number);
    return { start, end, to: Math.min(end, now), chosen: true, current: end > now };
}

function periodQuery(key, hours) {
    const span = periodSpan(key, hours);
    return span.chosen || Number(hours) === PERIOD_YEAR ? `&start=${span.start / 1000}&end=${span.end / 1000}` : '';
}

// "Tue, Dec 29", "Dec 23 – 29", "December 2026"; the latest: "Past 24 hours"
function periodText(key, hours, live = null) {
    hours = Number(hours);
    const span = periodSpan(key, hours);
    if (!span.chosen) return live || (hours <= 1 ? 'Past 60 minutes' : hours <= 48 ? `Past ${hours} hours` : hours === PERIOD_YEAR ? 'Past 12 months' : `Past ${hours / 24} days`);
    if (hours === PERIOD_YEAR) return String(new Date(span.start).getFullYear());
    const start = new Date(span.start), last = new Date(span.end - 1);
    const year = last.getFullYear() === new Date().getFullYear() ? {} : { year: 'numeric' };
    const show = (date, options) => date.toLocaleDateString([], options);
    if (hours <= 24) {
        const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(start).setHours(0, 0, 0, 0)) / 86400000);
        const day = days === 0 ? 'Today' : days === 1 ? 'Yesterday' : show(start, { weekday: 'short', month: 'short', day: 'numeric', ...year });
        const clock = at => new Date(at).toLocaleTimeString([], { hour: 'numeric' });
        return hours <= 1 ? `${day}, ${clock(span.start)} – ${clock(span.end)}` : day;
    }
    if (hours === 720) return show(start, { month: 'long', year: 'numeric' });
    if (hours > 720) return `${show(start, { month: 'short', ...(start.getFullYear() === last.getFullYear() ? {} : { year: 'numeric' }) })} – ${show(last, { month: 'short', year: 'numeric' })}`;
    return `${show(start, { month: 'short', day: 'numeric' })} – ${show(last, { ...(start.getMonth() === last.getMonth() ? {} : { month: 'short' }), day: 'numeric', ...year })}`;
}

// Under the date: what a tap picks. For several days or months it's the last one, so once picked that's spelled out.
function periodHint(key, hours) {
    const span = periodSpan(key, hours);
    if (hours <= 1) return 'Pick an hour';
    if (hours <= 24) return 'Pick a day';
    if (hours === 720) return 'Pick a month';
    if (hours === PERIOD_YEAR) return 'Pick a year';
    if (!span.chosen) return hours < 720 ? 'Pick the end date' : 'Pick the last month';
    const last = new Date(span.end - 1);
    return hours < 720 ? `${Math.round(hours / 24)} days ending ${last.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' })}`
        : `${Math.round(hours / 720)} months ending ${last.toLocaleDateString([], { month: 'short' })}`;
}

// The input a tap opens: the phone's or browser's own hour, day or month picker
function periodInput(hours) {
    const type = hours <= 1 ? 'datetime-local' : hours < 720 ? 'date' : 'month';
    const probe = document.createElement('input');
    probe.type = type;
    return probe.type === type ? type : 'date';  // (no month picker in some browsers: any day of it)
}

function periodInputValue(type, date) {
    const two = n => String(n).padStart(2, '0');
    const month = `${date.getFullYear()}-${two(date.getMonth() + 1)}`;
    return type === 'month' ? month : `${month}-${two(date.getDate())}${type === 'date' ? '' : `T${two(date.getHours())}:00`}`;
}

// load: called when another period is chosen. live: the latest's name, if not "Past ..."
function showPeriodNav(key, hours, load, live = null) {
    hours = Number(hours);
    periodNavs[key] = { hours, load, live };
    const nav = document.querySelector(`[data-period-nav="${key}"]`);
    if (!nav) return;
    const span = periodSpan(key, hours), text = periodText(key, hours, live);
    const shown = `${hours} ${text} ${span.current}`;
    if (nav.dataset.shown === shown) return;  // a refresh: the picker may be open
    nav.dataset.shown = shown;
    const type = periodInput(hours), pick = `data-onchange="pickPeriod('${key}', this.value)"`;
    const what = hours <= 1 ? 'an hour' : hours <= 24 ? 'a day' : hours < 720 ? 'the end date' : hours === 720 ? 'a month' : hours === PERIOD_YEAR ? 'a year' : 'the last month';
    const thisYear = new Date().getFullYear(), chosenYear = span.chosen ? new Date(span.start).getFullYear() : null;
    const input = hours === PERIOD_YEAR ? `
            <select aria-label="Choose a year" ${pick}><option value="">Past 12 months</option>${Array.from({ length: thisYear - PERIOD_FIRST_YEAR + 1 }, (_, i) => thisYear - i).map(year =>
                `<option value="${year}"${year === chosenYear ? ' selected' : ''}>${year}</option>`).join('')}</select>` : `
            <input type="${type}" value="${periodInputValue(type, new Date(span.to - 1))}" max="${periodInputValue(type, new Date())}"
                   aria-label="Choose ${what}" data-onclick="openPeriodPicker(this)" ${pick}>`;
    nav.innerHTML = `
        <button type="button" class="period-step" data-onclick="stepPeriod('${key}', -1)" aria-label="Earlier"><i class="fas fa-chevron-left"></i></button>
        <span class="period-date${span.chosen ? ' chosen' : ''}"><i class="fas fa-calendar-day" aria-hidden="true"></i> <span>${escapeHtml(text)}<small>${escapeHtml(periodHint(key, hours))}</small></span>${input}</span>
        <button type="button" class="period-step" data-onclick="stepPeriod('${key}', 1)" aria-label="Later" ${span.current ? 'disabled' : ''}><i class="fas fa-chevron-right"></i></button>
        <button type="button" class="period-latest" data-onclick="latestPeriod('${key}')" ${span.chosen ? '' : 'disabled'}>Latest</button>`;
}

function openPeriodPicker(input) {
    try { input.showPicker(); } catch (error) { /* an older browser: the tap itself opens it */ }
}

function setPeriod(key, at) {
    if (at) periodPicks[key] = new Date(Math.min(at, Date.now()));
    else delete periodPicks[key];
    const nav = periodNavs[key];
    nav?.load(nav.hours);
}

function latestPeriod(key) {
    setPeriod(key, null);
}

function pickPeriod(key, value) {
    if (!value) return latestPeriod(key);  // cleared
    const [y, m, d, hour] = value.split(/[-T:]/).map(Number);
    if (!(y >= 2000)) return;  // still being typed
    const hours = periodNavs[key].hours;
    if (hours === PERIOD_YEAR) return setPeriod(key, new Date(y, 11, 31, 12));
    setPeriod(key, hours >= 720 ? new Date(y, m, 0, 12) : new Date(y, m - 1, d || 1, hour ?? 12));  // a month: its last day
}

// The period before or after this one; from the latest, back to the last whole one
function stepPeriod(key, direction) {
    const { hours } = periodNavs[key];
    const at = new Date(periodPicks[key] || Date.now());
    if (hours <= 1) at.setTime(at.getTime() + direction * 3600000);
    else if (hours === PERIOD_YEAR) return setPeriod(key, new Date(at.getFullYear() + direction, 11, 31, 12));
    else if (hours < 720) at.setDate(at.getDate() + direction * Math.round(hours / 24));
    else return setPeriod(key, new Date(at.getFullYear(), at.getMonth() + 1 + direction * Math.round(hours / 720), 0, 12));
    setPeriod(key, at);
}

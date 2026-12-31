// js/electricity.js - Configuration > Electricity, four tabs: House power (the voltage the plugs measure), UPS
// (the server's battery and the power cuts), Generator, and Config (the House power alerts, and what electricity costs).
// Each keeps itself up to date while it's shown; the last tab used opens next time.
const ELECTRICITY_TABS = [['house', 'fa-wave-square', 'House power'], ['ups', 'fa-car-battery', 'UPS'],
                          ['generator', 'fa-bolt', 'Generator'], ['config', 'fa-sliders', 'Config']];
let electricityTab = 'house';
let electricityTimer = null;

function showElectricitySettings(tab) {
    document.getElementById('electricity-popup')?.remove();
    resetPeriod('house');
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'electricity-popup';
    popup.innerHTML = `
        <div class="popup-container electricity-container">
            <div class="popup-header">
                <h3><i class="fas fa-bolt"></i> Electricity</h3>
                <button data-onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="config-tabs" id="electricity-tabs" role="tablist" aria-label="Electricity">
                    ${ELECTRICITY_TABS.map(([key, icon, label]) => `
                        <button type="button" role="tab" data-tab="${key}" data-onclick="setElectricityTab('${key}')"><i class="fas ${icon}"></i> ${label}</button>`).join('')}
                </div>
                <div id="electricity-house-panel" class="house-line" hidden>
                    <div class="at-range house-line-range" role="group" aria-label="Time range">
                        ${[[1, '60 min'], [24, '24 hours'], [168, '7 days'], [720, '30 days'], [2160, '90 days'], [8760, '1 year']].map(([hours, label]) => `
                            <button type="button" data-hours="${hours}" data-onclick="loadHouseLine(${hours})">${label}</button>`).join('')}
                    </div>
                    ${periodNavHtml('house')}
                    <div class="house-line-source">${powerSourceLine(houseLineSource)}</div>
                    <div class="history-stats house-line-stats stats-loading">${houseLineStatsHtml(null, [], houseLineHours)}</div>
                    <div class="tstat-history-chart house-line-chart"><canvas id="house-line-canvas"></canvas></div>
                    <small class="schedule-hint">Averaged across the plugs that measure it. The shaded band is the lowest to highest any plug read.</small>
                    <details class="house-line-plugs"><summary>Each plug now</summary><div class="house-line-plug-list"></div></details>
                </div>
                <div id="electricity-ups-panel" hidden><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                <div id="electricity-generator-panel" hidden><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                <div id="electricity-config-panel" hidden>
                    <div class="house-line-alerts"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                    <div class="form-group electricity-rate-section" hidden>
                        <h4 class="house-line-alerts-title"><i class="fas fa-dollar-sign"></i> Cost</h4>
                        <label for="electricity-rate">Cost per kWh</label>
                        <div class="room-input-group electricity-rate-group">
                            <span class="electricity-currency">$</span>
                            <input type="number" id="electricity-rate" class="room-input" min="0" max="5" step="0.001" inputmode="decimal"
                                   data-onkeydown="if (event.key === 'Enter') saveElectricityRate()" data-oninput="electricityRateChanged()">
                            <span class="room-saved" id="electricity-saved" aria-live="polite"></span>
                        </div>
                        <small class="schedule-hint">Used for the costs in each plug's Power view, on washer and dryer loads and for the furnace's blower.
                            For closer numbers, use your bill's total cost divided by the kWh it charges for.</small>
                    </div>
                </div>
            </div>
            <div class="device-picker-buttons">
                <button type="button" class="cancel-btn" data-onclick="this.closest('.popup-overlay').remove()">Close</button>
                <button type="button" class="save-btn" id="electricity-save" data-onclick="saveElectricityRate()" hidden>Save</button>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) popup.remove();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    let saved = null;
    try { saved = localStorage.getItem('electricityTab'); } catch (e) { /* storage blocked */ }
    const known = key => ELECTRICITY_TABS.some(([k]) => k === key);
    setElectricityTab(known(tab) ? tab : known(saved) ? saved : 'house');

    let tick = 0;
    clearInterval(electricityTimer);
    electricityTimer = setInterval(() => {
        if (!popup.isConnected) return clearInterval(electricityTimer);
        if (document.hidden) return;
        tick++;
        if (electricityTab === 'ups' || electricityTab === 'generator') loadPowerStatus();  // every 2 s
        // House power every 10 s, but not under someone reading a point on the chart
        else if (electricityTab === 'house' && tick % 5 === 0 && !houseLineChart?.getActiveElements().length) loadHouseLine(houseLineHours);
    }, 2000);
}

function setElectricityTab(tab) {
    electricityTab = tab;
    try { localStorage.setItem('electricityTab', tab); } catch (e) { /* not remembered */ }
    document.querySelectorAll('#electricity-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    ELECTRICITY_TABS.forEach(([key]) => { document.getElementById(`electricity-${key}-panel`).hidden = key !== tab; });
    if (tab === 'house') loadHouseLine(houseLineHours);
    else if (tab === 'config') loadElectricityConfig();
    else loadPowerStatus();
    electricityRateChanged();
}

// Config: the alerts and the rate, as they are now
async function loadElectricityConfig() {
    const panel = document.getElementById('electricity-config-panel');
    const load = async (path, show) => {
        try {
            const response = await apiFetch(path);
            if (!response.success) throw new Error(response.error || 'Failed to load');
            if (panel.isConnected) show(response);
        } catch (error) {
            const waiting = path === 'line-power?hours=1' && panel.querySelector('.house-line-alerts .loading-state');
            if (waiting) {
                waiting.innerHTML = escapeHtml(error.message);
                panel.querySelector('.electricity-rate-section').hidden = false;
            }
            else showError('Failed to load the electricity settings: ' + error.message);
        }
    };
    load('line-power?hours=1', line => {
        renderHouseLineAlerts(panel, line.alerts);
        panel.querySelector('.electricity-rate-section').hidden = false;  // under the alerts, so not before they're in
    });
    load('electricity-rate', ({ rate }) => {
        const input = document.getElementById('electricity-rate');
        input.value = rate;
        input.dataset.saved = String(rate);
        electricityRateChanged();
    });
}

// UPS and Generator (api power-status)
async function loadPowerStatus() {
    try {
        const status = await apiFetch('power-status');
        if (!status.success) throw new Error(status.error || 'Failed to load');
        const ups = document.getElementById('electricity-ups-panel'), generator = document.getElementById('electricity-generator-panel');
        if (!ups || !generator) return;
        ups.innerHTML = upsPanelHtml(status);
        generator.innerHTML = generatorPanelHtml(status);
    } catch (error) {
        const panel = document.getElementById(`electricity-${electricityTab}-panel`);
        if (panel?.querySelector('.loading-state')) panel.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

const powerWhen = value => new Date(value.replace(' ', 'T')).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
const powerLength = s => s < 60 ? `${s} s` : s < 3600 ? `${Math.floor(s / 60)} min${s % 60 ? ` ${s % 60} s` : ''}` : `${Math.floor(s / 3600)} h ${Math.floor(s % 3600 / 60)} min`;

// The server's UPS (shared/ups.php, NUT): on utility power or battery, charge, minutes left, and the last power cuts
function upsPanelHtml({ ups, outages }) {
    const cuts = `
        <div class="server-section-head power-list-head"><h4><i class="fas fa-plug-circle-xmark"></i> Power cuts</h4></div>
        ${outages.length ? `<ul class="power-list">${outages.map(o => `
            <li><span>${powerWhen(o.started_at)}</span><strong>${o.ended_at ? powerLength(Number(o.seconds)) : 'now'}</strong>
                <small>${o.lowest_charge !== null ? `battery to ${o.lowest_charge}%` : ''}</small></li>`).join('')}</ul>` : '<small>None recorded yet.</small>'}`;
    if (!ups) return `<div class="error-message"><i class="fas fa-exclamation-circle"></i> Can't read the UPS</div>${cuts}`;
    // The battery as measured in a power cut (shared/ups.php upsWithMeasured), not the UPS's guess (it assumes a new
    // battery): time left until the server shuts down, and how the battery compares with a new one
    const measured = ups.measured;
    // Whole minutes, seconds for the last two; the charge until there's a measurement
    const minutes = seconds => seconds < 120 ? `${seconds} s` : `${Math.floor(seconds / 60)} min`;
    const left = measured ? minutes(measured.to_shutdown_seconds) : `${ups.charge}%`;
    const summary = ups.on_battery ? `On battery · ${left} left`
        : `Power on${ups.charging ? ' · charging' : ''}${measured?.health !== null && measured?.health !== undefined && measured.health < 50 ? ` · worn (${measured.health}%)` : ''}`;
    // Drawn like the server's other meters (js/ui.js renderServerStats): the battery's charge, then the load
    const charge = Math.max(0, Math.min(100, ups.charge ?? 0));
    const level = ups.on_battery || charge < 30 ? 'high' : charge < 70 ? 'warn' : 'ok';
    return `
        <div class="server-section-head"><h4><i class="fas fa-car-battery"></i> Server UPS</h4><small class="server-summary">${summary}</small></div>
        <div class="server-meters">
        <div class="server-meter">
            <div class="server-meter-label"><span>Battery${ups.on_battery ? ' (in use)' : ''}</span><strong>${left}</strong></div>
            <div class="server-meter-bar ${level}"><span style="width: ${charge}%"></span></div>
            <small>${measured ? `Until the server shuts down · ${charge}% charged, ${minutes(Math.round(measured.full_seconds * (100 - ups.charge_low) / 100))} when full` : `${charge}% charged`} · ${measured
                ? `measured ${powerWhen(measured.at)}`
                : 'how long it lasts is measured in the first power cut'}${ups.replace_battery ? ' · <strong>replace the battery</strong>' : ''}</small>
        </div>
        ${measured && measured.health !== null ? `
        <div class="server-meter">
            <div class="server-meter-label"><span>Battery health</span><strong>${measured.health}%</strong></div>
            <div class="server-meter-bar ${measured.health < 30 ? 'high' : measured.health < 60 ? 'warn' : 'ok'}"><span style="width: ${Math.min(100, measured.health)}%"></span></div>
            <small>${measured.health < 30 ? `<strong>Replace the battery</strong>: it lasts ${powerLength(measured.full_seconds)} where a new one lasts about ${powerLength(measured.new_full_seconds)} at this load. A 12 V 7 Ah sealed lead-acid (CyberPower RB1270A); the next power cut measures it again.`
                : measured.health < 60 ? 'Getting weak: plan on a new battery.' : 'Holding its charge well.'}${measured.new_at ? ` Compared with when it was new (${new Date(measured.new_at.replace(' ', 'T')).toLocaleDateString()}).` : ''}</small>
        </div>` : ''}
        <div class="server-meter">
            <div class="server-meter-label"><span>Load</span><strong>${ups.load}%</strong></div>
            <div class="server-meter-bar ${ups.load >= 90 ? 'high' : ups.load >= 70 ? 'warn' : 'ok'}"><span style="width: ${Math.min(100, ups.load ?? 0)}%"></span></div>
            <small>${escapeHtml(ups.model)}${ups.input_voltage ? ` · ${ups.input_voltage} V in` : ''}</small>
        </div>
        </div>
        ${cuts}`;
}

// "On generator since 6:28 AM", or for a day after it, "Back on utility" (shared/line_power.php powerSource). On the
// House power and Generator tabs.
function powerSourceLine(source) {
    if (!source) return '';
    const time = seconds => {
        const at = new Date(seconds * 1000);
        const today = at.toDateString() === new Date().toDateString();
        return at.toLocaleString([], { ...(today ? {} : { month: 'short', day: 'numeric' }), hour: 'numeric', minute: '2-digit' });
    };
    const ran = (from, to) => { const m = Math.max(1, Math.floor((to - from) / 60)); return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`; };
    return source.source === 'generator'
        ? `<div class="power-source generator"><i class="fas fa-bolt"></i> <span><strong>On generator</strong> since ${time(source.since)} <small>${ran(source.since, Date.now() / 1000)}, judging by the voltage</small></span></div>`
        : `<div class="power-source"><i class="fas fa-plug-circle-check"></i> <span><strong>Back on utility</strong> since about ${time(source.since)} <small>after ${ran(source.generator_since, source.since)} on the generator</small></span></div>`;
}

// The generator: whether it's feeding the house (judged from the voltage after a power cut), its runs, and its Mobile Link
// Wi-Fi module, from the router (shared/generator.php). Its exercise and alarm alerts come from the Mobile Link app;
// HomeIO alerts if the module drops off Wi-Fi.
function generatorPanelHtml({ source, voltage, generator: gen, outages }) {
    const row = (label, value, note = '') => `<li><span>${label}</span><strong>${value}</strong><small>${note}</small></li>`;
    const wifi = !gen?.known ? row('Its Wi-Fi', 'Not seen', 'the router has never listed it')
        : !gen.fresh ? row('Its Wi-Fi', 'Unknown', 'the router list is out of date')
        : gen.online ? row('Its Wi-Fi', 'Connected', [gen.signal ? `${gen.signal} dBm` : '', gen.ap ? escapeHtml(gen.ap) : ''].filter(Boolean).join(' · '))
        : row('Its Wi-Fi', 'Off the network', gen.last_seen ? `last seen ${new Date(gen.last_seen * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })}` : '');
    const runs = outages.filter(o => o.generator_from);
    const seconds = o => Math.round((new Date(o.generator_to.replace(' ', 'T')) - new Date(o.generator_from.replace(' ', 'T'))) / 1000);
    return `
        ${powerSourceLine(source) || '<div class="power-source"><i class="fas fa-plug-circle-check"></i> <span><strong>Not feeding the house</strong></span></div>'}
        <ul class="power-list">
            ${row('House voltage', voltage ? `${voltage.avg.toFixed(1)} V` : '–', voltage ? `${voltage.plugs} plugs` : '')}
            ${wifi}
        </ul>
        <div class="server-section-head power-list-head"><h4><i class="fas fa-clock-rotate-left"></i> Runs in power cuts</h4></div>
        ${runs.length ? `<ul class="power-list">${runs.map(o => `
            <li><span>${powerWhen(o.generator_from)}</span><strong>${o.generator_to ? powerLength(seconds(o)) : 'running'}</strong>
                <small>${Number(o.generator_volts).toFixed(1)} V, was ${Number(o.usual_volts).toFixed(1)}</small></li>`).join('')}</ul>` : '<small>None recorded yet.</small>'}
        <small class="schedule-hint">HomeIO works this out from the plugs' voltage after a power cut, which takes about 8 minutes. The generator's own
            exercise runs don't feed the house, so they don't show here: see the Mobile Link app.</small>`;
}

// Electricity > House power (api line-power, shared/line_power.php): the voltage now and over the period (not the
// frequency: the plugs measure it in whole hertz, so it always reads 60; it only has an alert, in Config),
// a chart of the averages with the plugs' spread as a band, the alerts (admins change them), and each plug's reading
let houseLineHours = 24;
let houseLineChart = null;
let houseLineSource = null;  // what fed the house when last asked, so its line is there from the start next time

async function loadHouseLine(hours) {
    houseLineHours = hours;
    const box = document.getElementById('electricity-house-panel');
    if (!box) return;
    box.querySelectorAll('.house-line-range button').forEach(b => b.classList.toggle('active', Number(b.dataset.hours) === hours));
    showPeriodNav('house', hours, loadHouseLine);
    const asked = periodQuery('house', hours);
    try {
        const response = await apiFetch(`line-power?hours=${hours}${asked}`);
        if (!response.success) throw new Error(response.error || 'Failed to load');
        if (!box.isConnected || hours !== houseLineHours || asked !== periodQuery('house', hours)) return;
        renderHouseLine(box, response, hours);
    } catch (error) {
        box.querySelector('.house-line-stats').classList.remove('stats-loading');
        box.querySelector('.house-line-stats').innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function houseLineStatsHtml(volts, points, hours) {
    const period = powerPeriodText(hours, 'house');  // js/power.js
    const lows = points.map(p => p.volts_min).filter(v => v !== null), highs = points.map(p => p.volts_max).filter(v => v !== null);
    return `
        <div class="history-stat">
            <span class="history-stat-label">Voltage</span>
            <span>${volts ? `${volts.avg.toFixed(1)} V <small>${volts.plugs ? `${volts.plugs} plug${volts.plugs === 1 ? '' : 's'}` : 'average'}</small>` : '–'}</span>
            <span><small>${lows.length ? `${Math.min(...lows).toFixed(1)}–${Math.max(...highs).toFixed(1)} V` : '–'} · ${period}</small></span>
        </div>`;
}

function renderHouseLine(box, data, hours) {
    const now = data.now;
    const points = data.history.points;
    // A chosen period: its average, not the voltage now
    const span = periodSpan('house', hours), measured = points.filter(p => p.volts !== null);
    const volts = !span.chosen ? now.voltage : measured.length ? { avg: measured.reduce((sum, p) => sum + p.volts, 0) / measured.length } : null;
    houseLineSource = data.source;
    box.querySelector('.house-line-source').innerHTML = powerSourceLine(data.source);
    box.querySelector('.house-line-stats').classList.remove('stats-loading');
    box.querySelector('.house-line-stats').innerHTML = houseLineStatsHtml(volts, points, hours);

    houseLineChart?.destroy();
    houseLineChart = null;
    const stepMs = data.history.step * 1000;
    const series = key => {
        const out = [];
        let last = null;
        points.forEach(p => {
            const x = parseLocalTimestamp(p.at).getTime();
            if (last !== null && x - last > stepMs * 3) out.push({ x: last + stepMs, y: null });  // a gap, not a join
            out.push({ x, y: p[key] });
            last = x;
        });
        return out;
    };
    houseLineChart = new Chart(document.getElementById('house-line-canvas').getContext('2d'), {
        type: 'line',
        data: { datasets: [
            { label: 'Voltage low', data: series('volts_min'), yAxisID: 'v', borderWidth: 0, pointRadius: 0, tension: 0 },
            { label: 'Voltage range', data: series('volts_max'), yAxisID: 'v', borderWidth: 0, pointRadius: 0, tension: 0,
              fill: '-1', backgroundColor: 'rgba(56, 189, 248, .15)' },
            { label: 'Voltage', data: series('volts'), yAxisID: 'v', borderColor: '#38bdf8', borderWidth: 1.8, pointRadius: 0, tension: 0 }
        ] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    min: span.start,
                    max: span.end,
                    time: { unit: hours === 1 ? 'minute' : hours === 24 ? 'hour' : hours === 8760 ? 'month' : 'day', stepSize: hours === 1 ? 10 : undefined, ...(hours === 8760 ? { displayFormats: { month: 'MMM' }, tooltipFormat: 'EEE MMM d, yyyy' } : {}) },
                    ticks: { font: { size: 10 }, maxRotation: 0, autoSkipPadding: 12 }
                },
                v: { position: 'left', grace: 1, title: { display: true, text: 'Volts', font: { size: 11 } }, ticks: { font: { size: 10 } } }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    filter: item => item.dataset.label !== 'Voltage low',
                    callbacks: { label: context => context.parsed.y === null ? null : context.dataset.label === 'Voltage range'
                        ? ` Highest plug: ${context.parsed.y.toFixed(1)} V`
                        : ` Average: ${context.parsed.y.toFixed(1)} V` }
                }
            }
        }
    });

    box.querySelector('.house-line-plug-list').innerHTML = now.plugs.some(p => p.voltage) ? now.plugs.filter(p => p.voltage).map(p => `
        <div class="house-line-plug"><span>${escapeHtml(p.name)}</span>
            <span>${p.voltage.toFixed(1)} V</span></div>`).join('')
        : '<p class="schedule-hint">No plug has reported in the last few minutes.</p>';
}

// Alerts (Power, sent by scripts/ups_monitor.php): the average outside a range for a while. Admins change them.
function renderHouseLineAlerts(box, alerts) {
    const admin = !!window.homeioUser?.is_admin && !window.homeioUser?.view_only;
    const row = (kind, label, unit, step) => `
        <div class="house-line-alert" data-kind="${kind}">
            <label class="checkbox-item"><input type="checkbox" class="hl-enabled" ${alerts[kind].enabled ? 'checked' : ''} ${admin ? '' : 'disabled'}>
                ${label} outside</label>
            <input type="number" class="room-input hl-low" value="${alerts[kind].low}" step="${step}" ${admin ? '' : 'disabled'} aria-label="${label} low">
            <span>to</span>
            <input type="number" class="room-input hl-high" value="${alerts[kind].high}" step="${step}" ${admin ? '' : 'disabled'} aria-label="${label} high">
            <span>${unit}</span>
        </div>`;
    box.querySelector('.house-line-alerts').innerHTML = `
        <h4 class="house-line-alerts-title"><i class="fas fa-bell"></i> Alerts <span class="room-saved" id="house-line-saved" aria-live="polite"></span></h4>
        ${row('frequency', 'Frequency', 'Hz', 0.1)}
        ${row('voltage', 'Voltage', 'V', 1)}
        <div class="house-line-alert">
            <span>for at least</span>
            <input type="number" class="room-input hl-seconds" value="${alerts.seconds}" min="5" max="3600" step="5" ${admin ? '' : 'disabled'} aria-label="Seconds">
            <span>seconds</span>
        </div>
        <small class="schedule-hint">Sent to everyone with Power alerts (Notifications › Settings), and again when it's back to normal.</small>`;
    if (!admin) return;
    box.querySelector('.house-line-alerts').onchange = () => saveHouseLineAlerts(box);
}

async function saveHouseLineAlerts(box) {
    const read = kind => {
        const row = box.querySelector(`.house-line-alert[data-kind="${kind}"]`);
        return { enabled: row.querySelector('.hl-enabled').checked, low: Number(row.querySelector('.hl-low').value),
                 high: Number(row.querySelector('.hl-high').value) };
    };
    try {
        const response = await apiFetch('line-alerts', { method: 'POST', body: JSON.stringify({
            frequency: read('frequency'), voltage: read('voltage'), seconds: Number(box.querySelector('.hl-seconds').value) }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const saved = document.getElementById('house-line-saved');
        saved.textContent = 'Saved';
        setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        showError(error.message);
    }
}

// Save shows only while the cost differs from the saved one (alerts above save as they change)
function electricityRateChanged() {
    const input = document.getElementById('electricity-rate');
    const button = document.getElementById('electricity-save');
    if (!input || !button) return;
    button.hidden = electricityTab !== 'config' || input.dataset.saved === undefined || input.value === '' || Number(input.value) === Number(input.dataset.saved);
}

async function saveElectricityRate() {
    const input = document.getElementById('electricity-rate');
    const rate = Number(input.value);
    if (input.value === '' || !isFinite(rate) || rate < 0 || rate > 5) {
        showError('Enter a cost like 0.25 (dollars per kWh)');
        return;
    }
    try {
        const response = await apiFetch('electricity-rate', { method: 'POST', body: JSON.stringify({ rate }) });
        if (!response.success) throw new Error(response.error || 'Failed to save the rate');
        input.value = response.rate;
        input.dataset.saved = String(response.rate);
        electricityRateChanged();
        const saved = document.getElementById('electricity-saved');
        saved.textContent = 'Saved';
        setTimeout(() => { saved.textContent = ''; }, 1500);
        if (powerView) loadPowerHistory(powerView.hours);
    } catch (error) {
        showError(error.message);
    }
}

// js/efficiency.js - The thermostat's Efficiency tab: hours of heating (or cooling) a day against how cold (hot) it was outside. A dot
// a day over the house's own usual line, so a day, a month or a change (a filter, insulation) can be judged with the weather taken out.
// api thermostat-efficiency, shared/efficiency.php. Gas is estimated from the furnace's size (the Config button).

let efficiencyView = null;  // { root, id, hours, mode, chart, data }
const EFFICIENCY_COLORS = { heat: '#f97316', cool: '#3b82f6', line: '#9e9e9e' };

function mountEfficiency(container, id) {
    unmountEfficiency();
    resetPeriod('efficiency');
    container.innerHTML = `
        <div class="tstat-history tsv-compact efficiency">
            <div class="time-row">
                <div class="history-controls">
                    <div class="at-range" role="group" aria-label="Time range">
                        ${[[168, '7 days'], [720, '30 days'], [2160, '90 days'], [8760, '1 year']].map(([hours, label]) =>
                            `<button type="button" class="login-range-btn" data-hours="${hours}" data-onclick="loadEfficiency(${hours})">${label}</button>`).join('')}
                    </div>
                </div>
                ${periodNavHtml('efficiency')}
            </div>
            <div class="efficiency-head">
            <div class="at-range efficiency-modes" role="group" aria-label="Heating or cooling">
                <button type="button" class="login-range-btn" data-mode="heat" data-onclick="setEfficiencyMode('heat')"><i class="fas fa-fire"></i> Heating</button>
                <button type="button" class="login-range-btn" data-mode="cool" data-onclick="setEfficiencyMode('cool')"><i class="fas fa-snowflake"></i> Cooling</button>
            </div>
            <button type="button" class="efficiency-config-btn" data-onclick="openChoice(this)" aria-haspopup="dialog"><i class="fas fa-cog"></i> Config</button>
            <div class="popup-overlay choice-popup efficiency-config" role="dialog" aria-label="Efficiency config" style="display: none;">
                <div class="popup-container">
                    <div class="popup-header">
                        <h3><i class="fas fa-cog"></i> Efficiency config</h3>
                        <span class="choice-saved" aria-live="polite"></span>
                        <button type="button" data-onclick="closeChoice(this)" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
                    </div>
                    <div class="popup-content"><div class="efficiency-cost"></div></div>
                </div>
            </div>
            </div>
            <div class="login-summary efficiency-summary stats-loading">${efficiencyTiles([['–', 'Ran'], ['–', 'For the weather'], ['–', 'Avg outside'], ['–', 'Gas + blower']])}</div>
            <div class="tstat-history-chart"><canvas class="efficiency-canvas"></canvas><div class="power-empty efficiency-empty" style="display: none;"></div></div>
            <div class="tstat-history-legend efficiency-legend"></div>
            <div class="efficiency-daily">
                <h4>Cost a day by outside temperature</h4>
                <div class="tstat-history-chart"><canvas class="efficiency-daily-canvas"></canvas></div>
            </div>
            <div class="efficiency-more"></div>
        </div>`;
    efficiencyView = { root: container, id, hours: 2160, mode: 'heat', chart: null, costChart: null, data: null };
    loadEfficiency(2160);
}

function unmountEfficiency() {
    if (!efficiencyView) return;
    efficiencyView.chart?.destroy();
    efficiencyView.costChart?.destroy();
    efficiencyView.root.innerHTML = '';
    efficiencyView = null;
}

function efficiencyTiles(tiles) {
    return tiles.map(([value, label, cls = '']) => `<div class="login-tile"><div class="login-tile-value ${cls}">${value}</div><div>${label}</div></div>`).join('');
}

function setEfficiencyMode(mode) {
    if (!efficiencyView) return;
    efficiencyView.mode = mode;
    loadEfficiency(efficiencyView.hours);
}

async function loadEfficiency(hours) {
    const view = efficiencyView;
    if (!view) return;
    view.hours = hours;
    const mode = view.mode;
    view.root.querySelectorAll('[data-hours]').forEach(b => b.classList.toggle('active', Number(b.dataset.hours) === hours));
    view.root.querySelectorAll('[data-mode]').forEach(b => b.classList.toggle('active', b.dataset.mode === mode));
    showPeriodNav('efficiency', hours, loadEfficiency);
    const asked = periodQuery('efficiency', hours);
    try {
        const response = await apiFetch(`thermostat-efficiency?id=${encodeURIComponent(view.id)}&mode=${mode}&hours=${hours}${asked}`);
        if (!response.success) throw new Error(response.error || 'Failed to load efficiency');
        if (efficiencyView !== view || view.hours !== hours || view.mode !== mode || asked !== periodQuery('efficiency', hours)) return;  // closed or changed meanwhile
        view.data = response;
        view.root.querySelector('.efficiency-summary').classList.remove('stats-loading');
        renderEfficiency(view);
    } catch (error) {
        if (efficiencyView !== view) return;
        console.error('Efficiency error:', error);
        view.root.querySelector('.efficiency-more').innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// 1.08 -> "8% more", within 3%: "As usual". cls: colored once it's past what days normally vary by
function efficiencyScore(ratio) {
    if (ratio === null || ratio === undefined) return { text: '–', cls: '' };
    const percent = Math.round((ratio - 1) * 100);
    if (Math.abs(percent) < 3) return { text: 'As usual', cls: '' };
    return { text: `${Math.abs(percent)}% ${percent > 0 ? 'more' : 'less'}`, cls: percent >= 15 ? 'efficiency-over' : percent <= -15 ? 'efficiency-under' : '' };
}

function efficiencyGasCost(hours, settings) {
    return hours * settings.furnace_btu / settings.btu_per_ccf * settings.gas_price;
}

// The furnace's electricity, kWh: its blower while heating, and the fan by itself
function efficiencyBlowerKwh(hours, fan, settings) {
    return (hours * settings.blower_watts + fan * settings.fan_watts) / 1000;
}

function efficiencyBlowerCost(hours, fan, settings) {
    return efficiencyBlowerKwh(hours, fan, settings) * settings.electric_price;
}

// A day's cost, by what it's for: heating's gas or cooling's air conditioner, and the blower (with the fan by itself)
function efficiencyDayCost(day, mode, settings) {
    return [mode === 'heat' ? efficiencyGasCost(day.hours, settings) : day.hours * settings.ac_watts / 1000 * settings.electric_price,
        efficiencyBlowerCost(day.hours, day.fan, settings)];
}

const efficiencyRunText = hours => formatRunTime(hours * 3600);
const efficiencyDollars = cost => `$${cost.toFixed(cost >= 20 ? 0 : 2)}`;
const efficiencyDay = (day, options = { weekday: 'short', month: 'short', day: 'numeric' }) => parseLocalTimestamp(`${day} 12:00:00`).toLocaleDateString([], options);

function renderEfficiency(view) {
    const { data, mode, root } = view, { total, fit, latest, degree, months, settings } = data;
    const heat = mode === 'heat', word = heat ? 'heating' : 'cooling';
    const score = efficiencyScore(total.ratio);
    root.querySelector('.efficiency-summary').innerHTML = efficiencyTiles([
        [total.days ? efficiencyRunText(total.hours) : '–', heat ? 'Heat ran' : 'Cooling ran'],
        [score.text, 'For the weather', score.cls],
        [tempText(total.out), 'Avg outside'],
        heat ? [total.days ? `≈ ${efficiencyDollars(efficiencyGasCost(total.hours, settings) + efficiencyBlowerCost(total.hours, total.fan, settings))}` : '–', 'Gas + blower'] : [tempText(total.in), 'Avg inside']]);
    drawEfficiencyChart(view);
    drawEfficiencyCosts(view);

    const ran = months.filter(m => m.hours > 0);
    const lines = [];
    if (latest?.expected) {
        const s = efficiencyScore(latest.hours / latest.expected);
        lines.push(`<strong>${efficiencyDay(latest.day)}:</strong> ${efficiencyRunText(latest.hours)} of ${word}, <span class="${s.cls}">${s.text.toLowerCase()}</span>${s.text === 'As usual' ? '' : ' than expected'} at ${tempText(latest.out)} outside (about ${efficiencyRunText(latest.expected)}). A day can differ by ${efficiencyRunText(fit.sd)} either way.`);
    }
    if (degree) {
        const step = tempUnitC() ? 1.8 : 1;  // a degree in the person's unit
        // What would come off the bills: not their fixed charges
        const changing = { ...settings, gas_price: settings.gas_price - settings.gas_fixed, electric_price: Math.max(0, settings.electric_price - settings.electric_fixed) };
        const cost = heat ? `, about ${efficiencyDollars(efficiencyGasCost(degree.hours * step * 30, changing) + efficiencyBlowerCost(degree.hours * step * 30, 0, changing))} a month off your bills` : '';
        lines.push(`<strong>1° ${heat ? 'lower' : 'higher'}, all day:</strong> about ${efficiencyRunText(degree.hours * step)} less ${word} a day (${Math.round(degree.share * step * 100)}%)${cost}.`);
        lines.push(`<strong>3° ${heat ? 'lower' : 'higher'} for 8 hours a night:</strong> at most about the same, as the house takes a while to ${heat ? 'cool' : 'warm'}.`);
    }
    if (heat && total.days) {
        const cost = (hours, fan) => efficiencyDollars(efficiencyBlowerCost(hours, fan, settings));
        lines.splice(latest?.expected ? 1 : 0, 0, `<strong>Blower, this period:</strong> about ${Math.round(efficiencyBlowerKwh(total.hours, total.fan, settings))} kWh, ${cost(total.hours, total.fan)}: ${cost(total.hours, 0)} while heating (${efficiencyRunText(total.hours)}) and ${cost(0, total.fan)} for the fan by itself (${efficiencyRunText(total.fan)}).`);
    }
    root.querySelector('.efficiency-more').innerHTML = `
        ${lines.map(line => `<p>${line}</p>`).join('')}
        ${ran.length ? `<h4>By month</h4>
        <div class="history-table-container"><table class="history-table">
            <thead><tr><th>Month</th><th>Ran a day</th><th>Outside</th><th>For the weather</th>${heat ? '<th>Gas</th><th>Blower</th>' : ''}</tr></thead>
            <tbody>${ran.map(m => {
                const s = efficiencyScore(m.ratio);
                return `<tr><td>${efficiencyDay(`${m.month}-15`, { month: 'short', year: 'numeric' })}</td><td>${efficiencyRunText(m.hours / m.days)}</td><td>${tempText(m.out)}</td>
                    <td class="${s.cls}">${s.text}</td>${heat ? `<td>$${Math.round(efficiencyGasCost(m.hours, settings))}</td><td>$${Math.round(efficiencyBlowerCost(m.hours, m.fan, settings))}</td>` : ''}</tr>`;
            }).join('')}</tbody>
        </table></div>` : ''}
        ${fit ? `<small class="schedule-hint">Expected is this house's own usual for the weather, from ${fit.n} days in the last year; the weather explains ${Math.round(fit.r2 * 100)}% of the differences. Space heaters, cooking and sun can make a day look better than it was. Whole days only.</small>` : ''}`;
    renderEfficiencyCost(view);
}

function renderEfficiencyCost(view) {
    const box = view.root.querySelector('.efficiency-cost'), { settings } = view.data;
    if (box.contains(document.activeElement)) return;  // being typed in
    if (view.mode === 'cool') {
        box.innerHTML = `
        <div class="efficiency-cost-fields">
            <label>Air conditioner, watts<input type="number" class="room-input" data-efficiency="ac_watts" min="0" max="10000" step="50" inputmode="numeric" value="${settings.ac_watts}" data-onchange="saveEfficiencyCost()"></label>
            <label>Blower while cooling, watts<input type="number" class="room-input" data-efficiency="blower_watts" min="0" max="2000" step="10" inputmode="numeric" value="${settings.blower_watts}" data-onchange="saveEfficiencyCost()"></label>
            <label class="efficiency-wide">Electricity, $ per kWh<input type="number" class="room-input" data-efficiency="electric_price" min="0" max="5" step="0.001" inputmode="decimal" value="${settings.electric_price}" data-onchange="saveEfficiencyCost()"></label>
        </div>
        <small class="schedule-hint">The air conditioner's watts are the unit outside, without the blower: 2,500 is a guess until you enter yours. From its label, multiply the volts by the compressor's RLA plus the fan's FLA (it usually draws a little less). The blower's watts are the ones used for heating too.</small>`;
        return;
    }
    box.innerHTML = `
        <div class="efficiency-cost-fields">
            <label class="efficiency-wide">Furnace size, BTU an hour<input type="number" class="room-input" data-efficiency="furnace_btu" min="10000" max="300000" step="1000" inputmode="numeric" value="${settings.furnace_btu}" data-onchange="saveEfficiencyCost()"></label>
            <label>Gas, $ per Ccf<input type="number" class="room-input" data-efficiency="gas_price" min="0" max="20" step="0.01" inputmode="decimal" value="${settings.gas_price}" data-onchange="saveEfficiencyCost()"></label>
            <label>Fixed charges in that, $<input type="number" class="room-input" data-efficiency="gas_fixed" min="0" max="20" step="0.01" inputmode="decimal" value="${settings.gas_fixed}" data-onchange="saveEfficiencyCost()"></label>
            <label>Electricity, $ per kWh<input type="number" class="room-input" data-efficiency="electric_price" min="0" max="5" step="0.001" inputmode="decimal" value="${settings.electric_price}" data-onchange="saveEfficiencyCost()"></label>
            <label>Fixed charges in that, $<input type="number" class="room-input" data-efficiency="electric_fixed" min="0" max="5" step="0.001" inputmode="decimal" value="${settings.electric_fixed}" data-onchange="saveEfficiencyCost()"></label>
            <label>Blower while heating, watts<input type="number" class="room-input" data-efficiency="blower_watts" min="0" max="2000" step="10" inputmode="numeric" value="${settings.blower_watts}" data-onchange="saveEfficiencyCost()"></label>
            <label>Fan by itself, watts<input type="number" class="room-input" data-efficiency="fan_watts" min="0" max="2000" step="10" inputmode="numeric" value="${settings.fan_watts}" data-onchange="saveEfficiencyCost()"></label>
        </div>
        <small class="schedule-hint">Gas used is estimated from the run time. Furnace size is the input on its label. For each price, divide the bill's whole total by the Ccf or kWh used. Its fixed charges (the monthly customer or system charge, divided the same way) count in every cost here, but not in savings, as using less doesn't lower them. The electricity price is the one in Electricity settings, used for every plug. The watts are estimates for this furnace; a reading with a power meter would be better.</small>`;
}

async function saveEfficiencyCost() {
    const view = efficiencyView;
    if (!view) return;
    const body = {};
    view.root.querySelectorAll('[data-efficiency]').forEach(input => { if (input.value !== '') body[input.dataset.efficiency] = Number(input.value); });
    try {
        const response = await apiFetch('efficiency-settings', { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        if (efficiencyView !== view) return;
        Object.assign(view.data.settings, response.settings);
        document.activeElement?.blur();
        renderEfficiency(view);
        choiceSaved();  // (js/choice-popup.js: "Saved" in the open popup)
    } catch (error) {
        showError(error.message);
    }
}

// What a day costs at each temperature outside: a bar for every 5 degrees (3 in Celsius), the average of the days in it
function drawEfficiencyCosts(view) {
    const { days, settings } = view.data, box = view.root.querySelector('.efficiency-daily');
    view.costChart?.destroy();
    view.costChart = null;
    box.style.display = days.some(d => d.hours > 0) ? '' : 'none';
    if (box.style.display) return;
    const step = tempUnitC() ? 3 : 5, band = d => Math.floor(tempValue(d.out) / step) * step, bands = days.map(band);
    const rows = [];
    for (let from = Math.min(...bands); from <= Math.max(...bands); from += step) {  // the coldest at the left
        const here = days.filter(d => band(d) === from);
        const average = i => here.reduce((sum, d) => sum + efficiencyDayCost(d, view.mode, settings)[i], 0) / here.length;
        rows.push({ label: from < 0 ? `${from} to ${from + step - 1}` : `${from}–${from + step - 1}`, days: here.length, cost: here.length ? average(0) + average(1) : null });
    }
    const ink = document.documentElement.dataset.theme === 'dark' ? '#e5e7eb' : '#374151';
    view.costChart = new Chart(box.querySelector('canvas').getContext('2d'), {
        type: 'bar',
        data: { labels: rows.map(r => r.label), datasets: [{ data: rows.map(r => r.cost), backgroundColor: EFFICIENCY_COLORS[view.mode], categoryPercentage: .9, barPercentage: .85 }] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { grid: { display: false }, title: { display: true, text: `Average outside, ${tempUnitLabel()}`, font: { size: 11 } }, ticks: { maxRotation: 0, autoSkipPadding: 2, font: { size: 10 } } },
                y: { beginAtZero: true, grace: '8%', title: { display: true, text: 'Cost a day', font: { size: 11 } }, ticks: { maxTicksLimit: 7, font: { size: 10 }, callback: value => `$${Number(value.toFixed(2))}` } }
            },
            plugins: {
                legend: { display: false },
                tooltip: { displayColors: false, filter: item => item.raw !== null, callbacks: {
                    title: items => (items.length ? `${items[0].label}° outside` : ''),
                    label: item => [`$${item.raw.toFixed(2)} a day`, `Average of ${rows[item.dataIndex].days} day${rows[item.dataIndex].days === 1 ? '' : 's'}`]
                } }
            }
        },
        plugins: [{
            id: 'costs',  // each bar's cost over it, where they fit
            afterDatasetsDraw({ ctx, scales: { x, y } }) {
                if (x.width / rows.length < 31) return;
                ctx.save();
                ctx.fillStyle = ink;
                ctx.font = '11px system-ui, sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'bottom';
                rows.forEach((r, i) => { if (r.cost !== null) ctx.fillText(`$${r.cost.toFixed(2)}`, x.getPixelForValue(i), y.getPixelForValue(r.cost) - 3); });
                ctx.restore();
            }
        }]
    });
}

function drawEfficiencyChart(view) {
    const { days, fit, total } = view.data, heat = view.mode === 'heat', color = EFFICIENCY_COLORS[view.mode];
    view.chart?.destroy();
    view.chart = null;
    const canvas = view.root.querySelector('.efficiency-canvas'), empty = view.root.querySelector('.efficiency-empty');
    empty.style.display = days.length ? 'none' : '';
    empty.textContent = 'No whole days in this period.';
    const none = !days.some(d => d.hours > 0);
    if (days.length && none) {
        empty.style.display = '';
        empty.textContent = heat ? 'The heat didn’t run in this period.' : 'No cooling in this period. Its tracking starts with the first days it runs.';
    }
    canvas.style.visibility = days.length && !none ? '' : 'hidden';
    const legend = view.root.querySelector('.efficiency-legend');
    legend.innerHTML = '';
    if (!days.length || none) return;
    // The last 7 days stand out, to see where it's going
    const newest = days[days.length - 1].day, recent = d => (parseLocalTimestamp(`${newest} 12:00:00`) - parseLocalTimestamp(`${d.day} 12:00:00`)) / 86400000 < 6.5;
    const split = days.length > 7;
    const outs = days.map(d => d.out), low = Math.min(...outs) - 2, high = Math.max(...outs) + 2;
    // The usual hours at each temperature outside, with the house kept as warm as it was on average
    const usual = [];
    if (fit) for (let i = 0; i <= 40; i++) {
        const out = low + (high - low) * i / 40;
        usual.push({ x: tempValue(out), y: Math.max(0, fit.base + fit.slope * (heat ? total.in - out : out - total.in)) });
    }
    view.chart = new Chart(canvas.getContext('2d'), {
        type: 'scatter',
        data: { datasets: [
            { data: days.map(d => ({ x: tempValue(d.out), y: d.hours, d })), pointRadius: 4, pointHoverRadius: 6, pointHitRadius: 10, borderWidth: 1.5, borderColor: color,
              backgroundColor: days.map(d => (!split || recent(d) ? color : `${color}40`)) },
            { type: 'line', data: usual, borderColor: EFFICIENCY_COLORS.line, borderWidth: 2, borderDash: [6, 4], pointRadius: 0, pointHitRadius: 0, pointHoverRadius: 0 }
        ] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'nearest', intersect: false },
            scales: {
                x: { type: 'linear', min: Math.floor(tempValue(low)), max: Math.ceil(tempValue(high)), title: { display: true, text: `Average outside, ${tempUnitLabel()}`, font: { size: 11 } }, ticks: { maxTicksLimit: 9 } },
                y: { beginAtZero: true, title: { display: true, text: `Hours of ${heat ? 'heating' : 'cooling'} a day`, font: { size: 11 } }, ticks: { maxTicksLimit: 7 } }
            },
            plugins: {
                legend: { display: false },
                tooltip: { displayColors: false, filter: item => item.datasetIndex === 0, callbacks: {
                    title: items => (items.length ? efficiencyDay(items[0].raw.d.day) : ''),
                    label: item => {
                        const d = item.raw.d;
                        return [`Ran ${efficiencyRunText(d.hours)}`, d.expected ? `Expected ${efficiencyRunText(d.expected)}` : '', `${tempText(d.out)} outside, ${tempText(d.in)} inside`].filter(Boolean);
                    }
                } }
            }
        }
    });
    legend.innerHTML = `<span><i class="tstat-swatch" style="background:${color}"></i> ${split ? 'A day, the last 7' : 'A day'}</span>
        ${split ? `<span><i class="tstat-swatch" style="background:${color}40"></i> Earlier</span>` : ''}
        ${fit ? '<span><i class="tstat-swatch tstat-swatch-dashed"></i> Usual for the weather</span>' : ''}`;
}

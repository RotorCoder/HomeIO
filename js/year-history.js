// js/year-history.js - "1 year" in a plug's Power, an appliance's Activity and the thermostat's history: a bar a month, for the past
// 12 months or the calendar year chosen (js/date-range.js). api year-history and thermostat-history; shared/year_history.php.

// months: [{month: '2026-12', ...}]. series: [{label, color, value(m)}], stacked. axis: its unit. lines(m): under the month's name when pointed at
function yearBarsChart(canvas, months, series, axis, lines) {
    const date = m => new Date(Number(m.month.slice(0, 4)), Number(m.month.slice(5)) - 1, 1);
    const now = new Date();
    const going = months.map(m => date(m).getFullYear() === now.getFullYear() && date(m).getMonth() === now.getMonth());
    // The rest of a calendar year still has its place
    const bars = [...months];
    while (bars.length < 12) {
        const next = date(bars[bars.length - 1]);
        next.setMonth(next.getMonth() + 1);
        bars.push({ month: `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`, ahead: true });
    }
    return new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            labels: bars.map(m => date(m).toLocaleDateString([], { month: 'short' })),
            datasets: series.map(s => ({
                label: s.label,
                data: bars.map(m => (m.ahead ? null : s.value(m))),
                backgroundColor: bars.map((m, i) => (going[i] ? `${s.color}80` : s.color)),  // this month is lighter: it isn't over
                borderColor: s.color,
                borderWidth: bars.map((m, i) => (going[i] ? 1 : 0)),
                borderRadius: 3,
                categoryPercentage: .92,
                barPercentage: .88
            }))
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { stacked: true, grid: { display: false }, ticks: { autoSkip: false, maxRotation: 0, font: { size: 10 } } },
                y: { stacked: true, beginAtZero: true, title: { display: true, text: axis, font: { size: 11 } }, ticks: { maxTicksLimit: 6, font: { size: 10 } } }
            },
            plugins: {
                legend: { position: 'bottom', labels: { boxWidth: 10, padding: 10, font: { size: 11 },
                    generateLabels: chart => chart.data.datasets.map((d, i) => ({ text: series.length > 1 ? `${d.label}, ${axis.toLowerCase()}` : axis, fillStyle: series[i].color, strokeStyle: series[i].color, fontColor: Chart.defaults.color, datasetIndex: i })) }, onClick: () => {} },
                tooltip: {
                    displayColors: false,
                    filter: item => item.datasetIndex === 0 && !bars[item.dataIndex].ahead,
                    callbacks: {
                        title: items => (items.length ? date(bars[items[0].dataIndex]).toLocaleDateString([], { month: 'long', year: 'numeric' }) + (going[items[0].dataIndex] ? ', so far' : '') : ''),
                        label: item => lines(bars[item.dataIndex]).filter(Boolean)
                    }
                }
            }
        }
    });
}

function yearStatHtml(label, value, note = '') {
    return `<div class="history-stat"><span class="history-stat-label">${label}</span><span>${value}</span>${note ? `<span><small>${note}</small></span>` : ''}</div>`;
}

function yearSum(months, key) {
    return months.reduce((sum, m) => sum + (m[key] || 0), 0);
}

// ---- A plug's Power tab
function renderPowerYear(data) {
    powerHistoryChart?.destroy();
    powerHistoryChart = null;
    const months = data.months, used = months.filter(m => m.kwh !== null);
    const kwh = yearSum(months, 'kwh'), about = data.measured ? '' : '≈ ';
    const digits = value => value.toFixed(value < 10 ? 2 : 1);
    const peak = used.length ? used.reduce((a, b) => (b.peak > a.peak ? b : a)) : null;
    const days = yearSum(months, 'days');
    pv('.pv-stats').innerHTML =
        yearStatHtml('Energy', `${about}${digits(kwh)} kWh · ${formatEnergyCost(kwh, data.rate)}`, periodText('power', 8760))
        + yearStatHtml('A day', days ? `${about}${digits(kwh / days)} kWh · ${formatEnergyCost(kwh / days, data.rate)}` : '–', days ? `Average of ${days} day${days === 1 ? '' : 's'}` : '')
        + yearStatHtml('Peak', formatWatts(peak?.peak), peak ? parseLocalTimestamp(`${peak.peak_day} 12:00:00`).toLocaleDateString([], { month: 'short', day: 'numeric' }) : '');
    showPowerLine(false);
    const canvas = pv('.pv-canvas');
    pv('.pv-empty').style.display = used.length ? 'none' : '';
    canvas.style.display = used.length ? '' : 'none';
    if (!used.length) return;
    powerHistoryChart = yearBarsChart(canvas, months, [{ label: 'Energy', color: '#f59e0b', value: m => m.kwh }], 'kWh a month', m => (m.kwh === null ? ['No readings'] : [
        `${about}${digits(m.kwh)} kWh · ${formatEnergyCost(m.kwh, data.rate)}`,
        `${digits(m.kwh / m.days)} kWh a day over ${m.days} day${m.days === 1 ? '' : 's'}`,
        `Peak ${formatWatts(m.peak)}`]));
}

// ---- An appliance's Activity (kind: 'pump', 'dehumidifier', 'fridge', or none: a washer's or dryer's loads)
function applianceYearStatsHtml(data, kind) {
    const months = data.months, span = periodSpan('activity', 8760);
    const since = data.since ? Math.max(parseLocalTimestamp(data.since).getTime(), span.start) : span.start;
    const days = Math.max((span.to - since) / 86400000, 1);  // watched
    const runs = yearSum(months, 'runs'), done = yearSum(months, 'done'), average = done ? yearSum(months, 'done_seconds') / done : null;
    const cost = key => formatEnergyCost(yearSum(months, key), data.rate);
    const a = value => (value >= 10 ? Math.round(value) : value.toFixed(1));
    const stats = kind === 'pump' ? [['Runs', runs], ['Runs per day', a(runs / days)], ['Average run', average === null ? '–' : formatRunSeconds(average)],
                                     ['Total run time', formatLongSeconds(yearSum(months, 'seconds'))]]
        : kind === 'dehumidifier' ? [['Drying per day', formatLongSeconds(yearSum(months, 'drying_seconds') / days)], ['Total drying', formatLongSeconds(yearSum(months, 'drying_seconds'))]]
        : kind === 'fridge' ? ['cooling', 'heating'].map(mode => [mode === 'cooling' ? 'Cooling' : 'Heating', yearSum(months, `${mode}_seconds`) ? formatLongSeconds(yearSum(months, `${mode}_seconds`)) : 'None', cost(`${mode}_kwh`)])
        : [['Loads', runs], ['Loads per week', a(runs / days * 7)], ['Average load', average === null ? '–' : formatApplianceMinutes(average / 60)],
           ['Total cost', `${cost('run_kwh')} <small>${yearSum(months, 'run_kwh').toFixed(2)} kWh</small>`]];
    return `<div class="history-stats pump-stats">${stats.map(stat => yearStatHtml(...stat)).join('')}</div>`;
}

function applianceYearChart(canvas, data, kind) {
    const hours = key => m => m[key] / 3600;
    const count = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;
    const ran = (label, seconds, kwh) => (seconds ? `${label}: ${formatLongSeconds(seconds)}${kwh === undefined ? '' : ` · ${formatEnergyCost(kwh, data.rate)}`}` : `${label}: none`);
    if (kind === 'fridge') {
        return yearBarsChart(canvas, data.months, [{ label: 'Cooling', color: '#38bdf8', value: hours('cooling_seconds') }, { label: 'Heating', color: '#f97316', value: hours('heating_seconds') }],
            'Hours a month', m => [ran('Cooling', m.cooling_seconds, m.cooling_kwh), ran('Heating', m.heating_seconds, m.heating_kwh)]);
    }
    if (kind === 'dehumidifier') {
        return yearBarsChart(canvas, data.months, [{ label: 'Drying', color: '#0ea5e9', value: hours('drying_seconds') }], 'Hours a month', m => [ran('Drying', m.drying_seconds)]);
    }
    const word = kind === 'pump' ? 'run' : 'load';
    return yearBarsChart(canvas, data.months, [{ label: kind === 'pump' ? 'Runs' : 'Loads', color: '#0ea5e9', value: m => m.runs }], `${kind === 'pump' ? 'Runs' : 'Loads'} a month`,
        m => [count(m.runs, word), m.seconds ? `${formatLongSeconds(m.seconds)} in all` : '', m.run_kwh ? `${m.run_kwh.toFixed(2)} kWh · ${formatEnergyCost(m.run_kwh, data.rate)}` : '']);
}

// ---- The thermostat
function thermostatYearChart(canvas, months) {
    const hours = key => m => m[key] / 3600;
    return yearBarsChart(canvas, months, [{ label: 'Heating', color: '#f97316', value: hours('heat_seconds') }, { label: 'Cooling', color: '#3b82f6', value: hours('cool_seconds') }],
        'Hours a month', m => (!m.days ? ['No readings'] : [`Heat ran ${formatRunTime(m.heat_seconds)}`, `Cool ran ${formatRunTime(m.cool_seconds)}`, `Fan ran ${formatRunTime(m.fan_seconds)}`,
            m.avg_temp === null ? '' : `Average ${tempText(m.avg_temp, 1)}`]));
}

// js/temperature.js

async function showTempHistory(mac, deviceName) {
    const popup = document.getElementById('history-popup');
    document.getElementById('history-device-title').textContent = `Temperature/Humidity - ${deviceName} `;
    popup.dataset.mac = mac;
    popup.style.display = 'block';
    await loadTempHistory();
}

function hideHistoryPopup() {
    document.getElementById('history-popup').style.display = 'none';
    
    // Remove battery display so it doesn't duplicate next time
    const batteryEl = document.getElementById('history-battery');
    if (batteryEl) batteryEl.remove();
}

function toggleDataset(checkbox) {
    const chart = window.tempHistoryChart;
    const seriesName = checkbox.dataset.series;
    
    let datasetIndex;
    switch(seriesName) {
        case 'temp': datasetIndex = 0; break;
        case 'humidity': datasetIndex = 1; break;
        case 'battery': datasetIndex = 2; break;
        case 'rssi': datasetIndex = 3; break;
    }
    
    chart.data.datasets[datasetIndex].hidden = !checkbox.checked;
    
    const scale = chart.options.scales[seriesName];
    if (scale) {
        scale.display = checkbox.checked;
    }
    
    chart.update();
}

async function showAllTempHistory() {
    const popup = document.getElementById('all-temps-popup');
    popup.style.display = 'block';
    await Promise.all([
        loadAllTempHistory(),
        loadThermometerList()
    ]);
}

function hideAllTempsPopup() {
    document.getElementById('all-temps-popup').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', () => {
    const range = document.getElementById('all-temps-history-range');
    if (!range) return;
    range.addEventListener('click', event => {
        const button = event.target.closest('button[data-hours]');
        if (!button || button.classList.contains('active')) return;
        range.querySelectorAll('button').forEach(b => {
            b.classList.toggle('active', b === button);
            b.setAttribute('aria-pressed', b === button);
        });
        loadAllTempHistory();
    });
});

function calculateHourlyAverages(data, hours = 24) {
    const timeGroups = {};
    const interval = hours == 24 ? 15 : (hours == 720 ? 240 : 60);
    
    data.sort((a, b) => new Date(a.timestamp) - new Date(b.timestamp));
    
    data.forEach(record => {
        const date = new Date(record.timestamp);
        if (interval === 15) {
            const minutes = date.getMinutes();
            date.setMinutes(Math.floor(minutes / 15) * 15, 0, 0);
        } else if (interval === 240) {
            const hours = date.getHours();
            date.setHours(Math.floor(hours / 4) * 4, 0, 0, 0);
        } else {
            date.setMinutes(0, 0, 0);
        }
        const timeKey = date.getTime();
        
        if (!timeGroups[timeKey]) {
            timeGroups[timeKey] = {
                temps: [],
                humidities: [],
                timestamp: date
            };
        }
        
        timeGroups[timeKey].temps.push(parseFloat(record.temperature));
        timeGroups[timeKey].humidities.push(parseFloat(record.humidity));
    });
    
    const averagedData = Object.entries(timeGroups).map(([timestamp, data]) => ({
        timestamp: new Date(parseInt(timestamp)),
        temperature: data.temps.reduce((a, b) => a + b, 0) / data.temps.length,
        humidity: data.humidities.reduce((a, b) => a + b, 0) / data.humidities.length
    }));

    averagedData.sort((a, b) => a.timestamp - b.timestamp);
    
    if (averagedData.length > 1) {
        const filledData = [];
        const startTime = averagedData[0].timestamp;
        const endTime = averagedData[averagedData.length - 1].timestamp;
        
        for (let time = startTime; time <= endTime;) {
            const existingData = averagedData.find(d => d.timestamp.getTime() === time.getTime());
            if (existingData) {
                filledData.push(existingData);
            } else {
                filledData.push({
                    timestamp: new Date(time),
                    temperature: null,
                    humidity: null
                });
            }
            
            if (interval === 15) {
                time = new Date(time.setMinutes(time.getMinutes() + 15));
            } else if (interval === 240) {
                time = new Date(time.setHours(time.getHours() + 4));
            } else {
                time = new Date(time.setHours(time.getHours() + 1));
            }
        }
        return filledData;
    }

    return averagedData;
}

async function loadTempHistory() {
    const popup = document.getElementById('history-popup');
    const mac = popup.dataset.mac;
    const hours = document.getElementById('history-range').value;
    
    try {
        const response = await apiFetch(`thermometer-history?mac=${mac}&hours=${hours}`);
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load temperature history');
        }

        // Update battery display
        const thermResponse = await apiFetch('thermometer-list');
        if (thermResponse.success) {
            const therm = thermResponse.thermometers.find(t => t.mac === mac);
            if (therm) {
                let batteryEl = document.getElementById('history-battery');
                if (!batteryEl) {
                    batteryEl = document.createElement('div');
                    batteryEl.id = 'history-battery';
                    batteryEl.style.cssText = 'margin-left: auto; font-weight:500; font-size: 0.9rem;';
                    const controls = document.querySelector('.history-controls');
                    controls.style.display = 'flex';
                    controls.style.alignItems = 'center';
                    controls.appendChild(batteryEl);
                }
                batteryEl.style.color = getBatteryColor(therm.battery);
                batteryEl.innerHTML = `Battery: ${therm.battery}% <i class="fas ${getBatteryIcon(therm.battery)}"></i>`;
            }
        }

        function updateTable(chartInstance, historyData) {
            const tbody = document.querySelector('#history-table tbody');
            const thead = document.querySelector('#history-table thead tr');
            
            thead.innerHTML = `
                <th style="padding: 8px; text-align: left; border-bottom: 1px solid #ddd;">Time</th>
                <th style="padding: 8px; text-align: left; border-bottom: 1px solid #ddd;">Temperature</th>
                <th style="padding: 8px; text-align: left; border-bottom: 1px solid #ddd;">Humidity</th>
            `;
            
            tbody.innerHTML = [...historyData].reverse().map(record => {
                const date = record.timestamp;
                let formattedDate = date.toLocaleString([], {
                    month: 'numeric',
                    day: 'numeric',
                    hour: 'numeric',
                    minute: '2-digit'
                });
                
                const temp = record.temperature !== null && !isNaN(record.temperature) 
                    ? `${record.temperature.toFixed(1)}°F` 
                    : '-';
                const humidity = record.humidity !== null && !isNaN(record.humidity)
                    ? `${record.humidity.toFixed(1)}%` 
                    : '-';
                
                return `
                    <tr>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">${formattedDate}</td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">${temp}</td>
                        <td style="padding: 8px; border-bottom: 1px solid #ddd;">${humidity}</td>
                    </tr>
                `;
            }).join('');
        }

        renderHistoryStats(data.history, hours);
        const hourlyData = calculateHourlyAverages(data.history, hours);

        if (hourlyData.length === 0) {
            document.getElementById('temp-history-chart').innerHTML = 
                '<div style="text-align: center; padding: 20px;">No data available for selected time period</div>';
            return;
        }

        const canvas = document.getElementById('temp-history-chart');
        const ctx = canvas.getContext('2d');

        if (window.tempHistoryChart) {
            window.tempHistoryChart.destroy();
        }

        const hue = Math.floor(Math.random() * 360);
        const tempColor = `hsl(${hue}, 70%, 50%)`;
        const humidityColor = `hsl(${(hue + 120) % 360}, 70%, 50%)`;

        window.tempHistoryChart = new Chart(ctx, {
            type: 'line',
            data: {
                datasets: [
                    {
                        label: 'Temperature',
                        data: hourlyData.map(record => ({
                            x: record.timestamp,
                            y: record.temperature
                        })),
                        borderColor: tempColor,
                        tension: 0.3,
                        pointRadius: 2,
                        spanGaps: true
                    },
                    {
                        label: 'Humidity',
                        data: hourlyData.map(record => ({
                            x: record.timestamp,
                            y: record.humidity
                        })),
                        borderColor: humidityColor,
                        borderDash: [5, 5],
                        tension: 0.3,
                        pointRadius: 2,
                        spanGaps: true
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'nearest',
                    intersect: false
                },
                scales: {
                    x: {
                        type: 'time',
                        time: {
                            unit: hours === '24' ? 'hour' : 'day'
                        },
                        display: true
                    },
                    y: {
                        display: true,
                        title: {
                            display: true,
                            text: 'Temperature (°F) / Humidity (%)'
                        }
                    }
                },
                plugins: {
                    tooltip: {
                        mode: 'index',
                        intersect: false,
                        callbacks: {
                            label: function(context) {
                                let label = context.dataset.label || '';
                                if (label) label += ': ';
                                if (context.parsed.y !== null) {
                                    label += context.parsed.y.toFixed(1) + (context.dataset.label === 'Temperature' ? '°F' : '%');
                                }
                                return label;
                            }
                        }
                    },
                    legend: {
                        position: 'bottom',
                        labels: { boxWidth: 12 }
                    }
                }
            }
        });

        updateTable(window.tempHistoryChart, hourlyData);
        
    } catch (error) {
        console.error('Error loading temperature history:', error);
        showError('Failed to load temperature history: ' + error.message);
    }
}

// High and low for the selected period, from the raw readings rather than the averaged chart points
function renderHistoryStats(history, hours) {
    const container = document.getElementById('history-stats');
    const when = record => parseLocalTimestamp(record.timestamp).toLocaleString([], hours === '24'
        ? { hour: 'numeric', minute: '2-digit' }
        : { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });

    const stat = (field, label, unit) => {
        const readings = history.filter(r => r[field] !== null && !isNaN(parseFloat(r[field])));
        if (readings.length === 0) return '';
        const value = r => parseFloat(r[field]);
        const high = readings.reduce((a, b) => value(b) > value(a) ? b : a);
        const low = readings.reduce((a, b) => value(b) < value(a) ? b : a);
        return `
            <div class="history-stat">
                <span class="history-stat-label">${label}</span>
                <span><i class="fas fa-arrow-up"></i> ${value(high).toFixed(1)}${unit} <small>${when(high)}</small></span>
                <span><i class="fas fa-arrow-down"></i> ${value(low).toFixed(1)}${unit} <small>${when(low)}</small></span>
            </div>`;
    };

    container.innerHTML = stat('temperature', 'Temperature', '°F') + stat('humidity', 'Humidity', '%');
}

// Fixed sensor colors: indoor sensors take these slots in name order, Outside is drawn as a neutral dashed reference line
const ALL_TEMPS_COLORS = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'];
const ALL_TEMPS_OUTSIDE_COLOR = '#52514e';
const ALL_TEMPS_EXTRA_COLOR = '#a3a29c';
const ALL_TEMPS_STALE_MINUTES = 120;
const allTempsHidden = new Set();
let allTempsRequest = 0;

function isOutsideSensor(name) {
    return /outside|outdoor/i.test(name);
}

function parseLocalTimestamp(value) {
    return value ? new Date(value.replace(' ', 'T')) : null;
}

function formatLastSeen(date) {
    const minutes = Math.round((Date.now() - date) / 60000);
    if (minutes < 60) return `${minutes} min ago`;
    if (minutes < 48 * 60) return `${Math.round(minutes / 60)} h ago`;
    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}

function escapeHtml(text) {
    return String(text).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function setAllTempsStatus(message) {
    const status = document.getElementById('all-temps-status');
    status.textContent = message || '';
    status.style.display = message ? 'block' : 'none';
}

async function loadAllTempHistory() {
    const activeRange = document.querySelector('#all-temps-history-range button.active');
    const hours = activeRange ? activeRange.dataset.hours : '24';
    const wrap = document.querySelector('#all-temps-popup .at-wrap');
    const request = ++allTempsRequest;

    wrap.classList.add('loading');
    setAllTempsStatus(hours === '720' ? 'Loading 30 days of readings…' : 'Loading…');

    try {
        const data = await apiFetch(`all-thermometer-history?hours=${hours}`);
        if (request !== allTempsRequest) return;  // a newer range was picked while this one loaded

        if (!data.success) {
            throw new Error(data.error || 'Failed to load temperature history');
        }

        const bucketMs = (data.bucket_minutes || 15) * 60000;

        // Group the averaged readings by sensor
        const series = new Map();
        data.history.forEach(record => {
            if (!series.has(record.mac)) {
                series.set(record.mac, { mac: record.mac, name: record.device_name, points: [] });
            }
            series.get(record.mac).points.push({
                x: parseLocalTimestamp(record.timestamp),
                temperature: record.temperature,
                humidity: record.humidity
            });
        });

        // Color follows the sensor, not its position in this range, so colors never shift between ranges
        const latest = new Map((data.sensors || []).map(s => [s.mac, s]));
        const allNames = [...new Set([
            ...(data.sensors || []).map(s => s.name),
            ...[...series.values()].map(s => s.name)
        ])].filter(name => !isOutsideSensor(name)).sort((a, b) => a.localeCompare(b));

        const sensors = [...series.values()].map(s => {
            const current = latest.get(s.mac);
            const outside = isOutsideSensor(s.name);
            const slot = allNames.indexOf(s.name);
            const temps = s.points.map(p => p.temperature).filter(v => v !== null);
            const updated = current ? parseLocalTimestamp(current.updated) : s.points[s.points.length - 1].x;
            return {
                ...s,
                outside,
                color: outside ? ALL_TEMPS_OUTSIDE_COLOR : (ALL_TEMPS_COLORS[slot] || ALL_TEMPS_EXTRA_COLOR),
                temp: current && current.temp !== null ? Number(current.temp) : temps[temps.length - 1],
                humidity: current && current.humidity !== null ? Number(current.humidity) : s.points[s.points.length - 1].humidity,
                min: temps.length ? Math.min(...temps) : null,
                max: temps.length ? Math.max(...temps) : null,
                updated,
                stale: (Date.now() - updated) > ALL_TEMPS_STALE_MINUTES * 60000
            };
        }).sort((a, b) => (a.outside - b.outside) || a.name.localeCompare(b.name));

        renderAllTempsSensors(sensors);

        if (!sensors.length) {
            destroyAllTempsCharts();
            setAllTempsStatus('No readings in this time range.');
            return;
        }

        window.allTempsChart = renderAllTempsChart('all-temps-chart', window.allTempsChart, sensors, 'temperature', '°F', hours, bucketMs);
        window.allHumidityChart = renderAllTempsChart('all-humidity-chart', window.allHumidityChart, sensors, 'humidity', '%', hours, bucketMs);
        setAllTempsStatus('');

    } catch (error) {
        if (request !== allTempsRequest) return;
        console.error('Error loading temperature history:', error);
        setAllTempsStatus('Could not load temperature history.');
        showError('Failed to load temperature history: ' + error.message);
    } finally {
        if (request === allTempsRequest) wrap.classList.remove('loading');
    }
}

function renderAllTempsSensors(sensors) {
    const container = document.getElementById('all-temps-sensors');
    container.innerHTML = sensors.map(s => {
        const hidden = allTempsHidden.has(s.mac);
        const range = s.min !== null ? `${Math.round(s.min)}–${Math.round(s.max)}°` : '';
        const meta = s.stale
            ? `<span class="at-sensor-stale"><i class="fas fa-circle-exclamation"></i> Last seen ${escapeHtml(formatLastSeen(s.updated))}</span>`
            : `<span><i class="fas fa-droplet"></i> ${Math.round(s.humidity)}%</span><span class="at-sensor-range">${range}</span>`;
        return `
            <button type="button" class="at-sensor${hidden ? ' off' : ''}${s.stale ? ' stale' : ''}"
                    data-mac="${escapeHtml(s.mac)}" aria-pressed="${!hidden}" style="--sensor-color: ${s.color}">
                <span class="at-sensor-name"><span class="at-swatch${s.outside ? ' dashed' : ''}"></span>${escapeHtml(s.name)}</span>
                <span class="at-sensor-temp">${Math.round(s.temp)}°</span>
                <span class="at-sensor-meta">${meta}</span>
            </button>`;
    }).join('');

    container.querySelectorAll('.at-sensor').forEach(card => {
        card.addEventListener('click', () => toggleAllTempsSensor(card));
    });
}

function toggleAllTempsSensor(card) {
    const mac = card.dataset.mac;
    const show = allTempsHidden.has(mac);
    if (show) {
        allTempsHidden.delete(mac);
    } else {
        allTempsHidden.add(mac);
    }
    card.classList.toggle('off', !show);
    card.setAttribute('aria-pressed', show);

    [window.allTempsChart, window.allHumidityChart].forEach(chart => {
        if (!chart) return;
        chart.data.datasets.forEach(ds => {
            if (ds.mac === mac) ds.hidden = !show;
        });
        chart.update();
    });
}

function destroyAllTempsCharts() {
    ['allTempsChart', 'allHumidityChart'].forEach(key => {
        if (window[key]) {
            window[key].destroy();
            window[key] = null;
        }
    });
}

function renderAllTempsChart(canvasId, existing, sensors, field, unit, hours, bucketMs) {
    if (existing) existing.destroy();

    const ink = isDarkTheme() ? '#94a3b8' : '#52514e';
    const grid = isDarkTheme() ? 'rgba(255, 255, 255, 0.08)' : 'rgba(11, 11, 11, 0.07)';
    const decimals = field === 'temperature' ? 1 : 0;

    const datasets = sensors.map(s => ({
        label: s.name,
        mac: s.mac,
        data: s.points.filter(p => p[field] !== null).map(p => ({ x: p.x, y: p[field] })),
        borderColor: s.color,
        backgroundColor: s.color,
        borderWidth: s.outside ? 2.5 : 2,
        borderDash: s.outside ? [6, 4] : [],
        tension: 0.3,
        pointRadius: 0,
        pointHoverRadius: 4,
        pointHoverBorderWidth: 2,
        pointHoverBorderColor: '#ffffff',
        spanGaps: bucketMs * 2.5,  // break the line when a sensor stops reporting
        hidden: allTempsHidden.has(s.mac),
        order: s.outside ? 1 : 0
    }));

    return new Chart(document.getElementById(canvasId).getContext('2d'), {
        type: 'line',
        data: { datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 300 },
            // Buckets line up across sensors, so "nearest on x" returns every sensor at that time
            interaction: { mode: 'nearest', axis: 'x', intersect: false },
            layout: { padding: { top: 4, right: 4 } },
            scales: {
                x: {
                    type: 'time',
                    time: {
                        unit: hours === '24' ? 'hour' : 'day',
                        displayFormats: { hour: 'h a', day: 'MMM d' },
                        tooltipFormat: hours === '24' ? 'EEE h:mm a' : 'EEE MMM d, h a'
                    },
                    grid: { display: false },
                    border: { display: false },
                    ticks: { color: ink, maxRotation: 0, autoSkipPadding: 16, font: { size: 11 } }
                },
                y: {
                    grace: '5%',
                    grid: { color: grid, drawBorder: false },
                    ticks: {
                        color: ink,
                        maxTicksLimit: 6,
                        font: { size: 11 },
                        callback: value => `${value}${unit === '%' ? '%' : '°'}`
                    }
                }
            },
            plugins: {
                legend: { display: false },  // the sensor cards above act as the legend
                tooltip: {
                    backgroundColor: 'rgba(255, 255, 255, 0.97)',
                    titleColor: '#0b0b0b',
                    bodyColor: '#0b0b0b',
                    borderColor: 'rgba(11, 11, 11, 0.12)',
                    borderWidth: 1,
                    padding: 10,
                    boxWidth: 10,
                    boxHeight: 10,
                    boxPadding: 4,
                    usePointStyle: true,
                    itemSort: (a, b) => b.parsed.y - a.parsed.y,
                    callbacks: {
                        label: context => ` ${context.dataset.label}  ${context.parsed.y.toFixed(decimals)}${unit}`,
                        labelColor: context => ({
                            borderColor: context.dataset.borderColor,
                            backgroundColor: context.dataset.borderColor
                        })
                    }
                }
            }
        }
    });
}

function getBatteryIcon(level) {
    if (level >= 75) return 'fa-battery-full';
    if (level >= 50) return 'fa-battery-three-quarters';
    if (level >= 25) return 'fa-battery-half';
    if (level >= 10) return 'fa-battery-quarter';
    return 'fa-battery-empty';
}

function getBatteryColor(level) {
    if (level >= 50) return '#27ae60';
    if (level >= 25) return '#E67E22';
    return '#e74c3c';
}

const SENSOR_STALE_MINUTES = 30;

// Minutes since a MySQL DATETIME string, or null if it can't be parsed
function minutesSince(value) {
    if (!value) return null;
    const time = new Date(String(value).replace(' ', 'T')).getTime();
    return isNaN(time) ? null : Math.max(0, (Date.now() - time) / 60000);
}

function formatAge(minutes) {
    if (minutes < 60) return Math.floor(minutes) + ' min';
    if (minutes < 1440) return Math.floor(minutes / 60) + ' hr ' + Math.floor(minutes % 60) + ' min';
    const days = Math.floor(minutes / 1440);
    return days + (days === 1 ? ' day' : ' days');
}

function showThermometerManagement() {
    const popup = document.getElementById('thermometer-popup');
    popup.style.display = 'block';
    loadThermometerList();
    renderWindowSensorSetting();
    loadWindowAdvice();
}

function hideThermometerPopup() {
    document.getElementById('thermometer-popup').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', () => {
    const sensorsButtons = document.querySelectorAll('button[onclick="showAllTempHistory()"].config-button');
    sensorsButtons.forEach(button => {
        if (button.querySelector('i.fa-gamepad')) return;
        if (button.querySelector('i.fa-temperature-half')) return;
        button.onclick = () => showThermometerManagement();
    });
});

async function loadThermometerList() {
    try {
        const response = await apiFetch('thermometer-list');
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load thermometer list');
        }

        const thermometerList = document.getElementById('thermometer-list');
        if (!thermometerList) {
            console.error('Thermometer list element not found');
            return;
        }

        const sortedThermometers = data.thermometers.sort((a, b) => {
            const nameA = a.display_name || a.name;
            const nameB = b.display_name || b.name;
            return nameA.localeCompare(nameB);
        });

        const thermometerCardsHtml = sortedThermometers.map(therm => {
            const displayName = therm.display_name || therm.name;
            const safeName = displayName.replace(/'/g, "\\'");
            const age = minutesSince(therm.updated);
            const stale = age === null || age >= SENSOR_STALE_MINUTES;

            return `
                <div class="room-card ${stale ? 'sensor-stale' : ''}" data-mac="${therm.mac}">
                    <div class="room-card-header" onclick="toggleThermometerCard('${therm.mac}')">
                        <div class="room-card-header-content">
                            <i class="fas fa-temperature-half"></i>
                            <span>${displayName}</span>
                            ${stale ? `<span class="sensor-stale-badge" title="No update in over ${SENSOR_STALE_MINUTES} minutes"><i class="fas fa-triangle-exclamation"></i> ${age === null ? 'No data' : formatAge(age) + ' ago'}</span>` : ''}
                        </div>
                        <div class="current-readings">
                            <span class="temperature">${therm.temp}°F</span>
                            <span class="humidity">${therm.humidity}%</span>
                            <span class="battery" style="color:${getBatteryColor(therm.battery)}">${therm.battery}%<i class="fas ${getBatteryIcon(therm.battery)}" style="margin-left:3px"></i></span>
                        </div>
                    </div>
                    <div class="room-card-content">
                        Name
                        <div class="room-input-group">
                            <input type="text" class="room-input thermometer-name" 
                                   value="${displayName}" 
                                   placeholder="Display Name">
                        </div>
                        Room
                        <div class="room-input-group">
                            <select class="room-input thermometer-room">
                                <option value="">No Room</option>
                                ${data.rooms.map(room => `
                                    <option value="${room.id}" ${room.id == therm.room_id ? 'selected' : ''}>
                                        ${room.room_name}
                                    </option>
                                `).join('')}
                            </select>
                        </div>
                        <div class="device-info">
                            <small>Model: ${therm.model || 'Unknown'}</small><br>
                            <small>MAC: ${therm.mac}</small><br>
                            <small>Last Update: ${age === null ? 'Never' : new Date(String(therm.updated).replace(' ', 'T')).toLocaleString() + ' (' + formatAge(age) + ' ago)'}</small>
                        </div>
                        <div class="room-actions">
                            <button onclick="saveThermometer('${therm.mac}')" class="room-save-btn">
                                <i class="fas fa-save"></i> Save
                            </button>
                            <button onclick="showTempHistory('${therm.mac}', '${safeName}')" class="history-btn">
                                <i class="fas fa-chart-line"></i> History
                            </button>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        const staleNames = sortedThermometers
            .filter(therm => {
                const age = minutesSince(therm.updated);
                return age === null || age >= SENSOR_STALE_MINUTES;
            })
            .map(therm => escapeHtml(therm.display_name || therm.name));
        const staleBanner = staleNames.length ? `
            <div class="sensor-stale-banner">
                <i class="fas fa-triangle-exclamation"></i>
                <span>${staleNames.length === 1 ? '1 sensor has' : staleNames.length + ' sensors have'} not updated in the last ${SENSOR_STALE_MINUTES} minutes: <strong>${staleNames.join(', ')}</strong></span>
            </div>
        ` : '';

        thermometerList.querySelectorAll('.sensor-stale-banner').forEach(el => el.remove());
        const addButton = thermometerList.querySelector('.add-room-btn');
        if (addButton) {
            const cards = thermometerList.querySelectorAll('.room-card');
            cards.forEach(card => card.remove());
            addButton.insertAdjacentHTML('beforebegin', staleBanner + thermometerCardsHtml);
        } else {
            thermometerList.innerHTML = staleBanner + thermometerCardsHtml;
        }

        const style = document.createElement('style');
        style.textContent = `
            .current-readings {
                display: flex;
                align-items: center;
                margin-left: auto;
                padding-right: 1rem;
            }
            .current-readings.no-data {
                color: #6b7280;
                font-style: italic;
            }
            .current-readings .temperature {
                width: 52px;
                text-align: right;
                color: #E67E22;
                font-weight: 500;
            }
            .current-readings .humidity {
                width: 44px;
                text-align: right;
                color: #3498DB;
                font-weight: 500;
            }
            .current-readings .battery {
                width: 68px;
                text-align: right;
                font-weight: 500;
            }
            .history-btn {
                padding: 0.5rem 1rem;
                background: #3498DB;
                color: white;
                border: none;
                border-radius: 4px;
                cursor: pointer;
                display: flex;
                align-items: center;
                gap: 0.5rem;
            }
            .history-btn:hover {
                background: #2980B9;
            }
        `;
        document.head.appendChild(style);

    } catch (error) {
        console.error('Error loading thermometer list:', error);
        showError('Failed to load thermometer list: ' + error.message);
    }
}

function toggleThermometerCard(mac) {
    // Collapse the other thermometer cards only (forms and other popups' cards are .room-card too)
    document.querySelectorAll('.room-card[data-mac]').forEach(card => {
        if (card.dataset.mac !== mac) {
            card.classList.remove('expanded');
            const content = card.querySelector('.room-card-content');
            if (content) content.style.display = 'none';
        }
    });
    
    const clickedCard = document.querySelector(`div[data-mac="${mac}"]`);
    if (clickedCard) {
        const content = clickedCard.querySelector('.room-card-content');
        const isExpanded = content && content.style.display === 'block';
        clickedCard.classList.toggle('expanded', !isExpanded);
        if (content) content.style.display = isExpanded ? 'none' : 'block';
    }
}

async function saveThermometer(mac) {
    const card = document.querySelector(`div[data-mac="${mac}"]`);
    if (!card) return;

    const displayName = card.querySelector('.thermometer-name').value;
    const room = card.querySelector('.thermometer-room').value;

    try {
        const response = await apiFetch('update-thermometer', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                mac: mac,
                display_name: displayName,
                room: room
            })
        });
        
        if (!response.success) {
            throw new Error(response.error || 'Failed to update thermometer');
        }

        await Promise.all([
            loadThermometerList(),
            loadInitialData()
        ]);

    } catch (error) {
        console.error('Error saving thermometer:', error);
        showError('Failed to save thermometer: ' + error.message);
    }
}
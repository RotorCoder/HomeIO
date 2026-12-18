// js/weather.js - Weather page: current conditions, the next 48 hours and the 7-day forecast (Open-Meteo)

// WMO weather codes: [description, day icon, night icon]
const WEATHER_CODES = {
    0: ['Clear', 'fa-sun', 'fa-moon'],
    1: ['Mostly clear', 'fa-sun', 'fa-moon'],
    2: ['Partly cloudy', 'fa-cloud-sun', 'fa-cloud-moon'],
    3: ['Cloudy', 'fa-cloud', 'fa-cloud'],
    45: ['Fog', 'fa-smog', 'fa-smog'],
    48: ['Freezing fog', 'fa-smog', 'fa-smog'],
    51: ['Light drizzle', 'fa-cloud-rain', 'fa-cloud-rain'],
    53: ['Drizzle', 'fa-cloud-rain', 'fa-cloud-rain'],
    55: ['Heavy drizzle', 'fa-cloud-rain', 'fa-cloud-rain'],
    56: ['Freezing drizzle', 'fa-cloud-rain', 'fa-cloud-rain'],
    57: ['Freezing drizzle', 'fa-cloud-rain', 'fa-cloud-rain'],
    61: ['Light rain', 'fa-cloud-rain', 'fa-cloud-rain'],
    63: ['Rain', 'fa-cloud-rain', 'fa-cloud-rain'],
    65: ['Heavy rain', 'fa-cloud-showers-heavy', 'fa-cloud-showers-heavy'],
    66: ['Freezing rain', 'fa-cloud-rain', 'fa-cloud-rain'],
    67: ['Freezing rain', 'fa-cloud-showers-heavy', 'fa-cloud-showers-heavy'],
    71: ['Light snow', 'fa-snowflake', 'fa-snowflake'],
    73: ['Snow', 'fa-snowflake', 'fa-snowflake'],
    75: ['Heavy snow', 'fa-snowflake', 'fa-snowflake'],
    77: ['Snow grains', 'fa-snowflake', 'fa-snowflake'],
    80: ['Showers', 'fa-cloud-sun-rain', 'fa-cloud-moon-rain'],
    81: ['Showers', 'fa-cloud-showers-heavy', 'fa-cloud-showers-heavy'],
    82: ['Heavy showers', 'fa-cloud-showers-heavy', 'fa-cloud-showers-heavy'],
    85: ['Snow showers', 'fa-snowflake', 'fa-snowflake'],
    86: ['Snow showers', 'fa-snowflake', 'fa-snowflake'],
    95: ['Thunderstorm', 'fa-cloud-bolt', 'fa-cloud-bolt'],
    96: ['Thunderstorm, hail', 'fa-cloud-bolt', 'fa-cloud-bolt'],
    99: ['Thunderstorm, hail', 'fa-cloud-bolt', 'fa-cloud-bolt']
};
const WEATHER_COLORS = { temp: '#f5b942', feels: '#9e9e9e', rain: 'rgba(124, 183, 255, 0.55)' };
let weatherChart = null;
let weatherData = null;

function weatherCode(code, isDay = 1) {
    const [text, dayIcon, nightIcon] = WEATHER_CODES[code] || ['Unknown', 'fa-cloud', 'fa-cloud'];
    const icon = isDay ? dayIcon : nightIcon;
    // Sun and rain icons get a tint; the rest follow the text color
    const tone = icon === 'fa-sun' ? 'sun' : /rain|showers|bolt/.test(icon) ? 'rain' : icon === 'fa-snowflake' ? 'snow' : '';
    return { text, icon, tone };
}

function weatherIcon(code, isDay = 1, extraClass = '') {
    const w = weatherCode(code, isDay);
    return `<i class="fas ${w.icon} weather-icon ${w.tone} ${extraClass}" title="${w.text}"></i>`;
}

function windDirection(degrees) {
    return ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][Math.round(degrees / 45) % 8];
}

// Open-Meteo times are local "2026-10-27T15:00"
function weatherTime(value, options) {
    return new Date(value).toLocaleTimeString([], options || { hour: 'numeric' });
}

async function showWeather() {
    document.getElementById('weather-popup').style.display = 'block';
    if (!weatherData) {
        document.getElementById('weather-content').innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading weather...</div>';
    }
    await loadWeather();
}

function hideWeather() {
    document.getElementById('weather-popup').style.display = 'none';
}

async function loadWeather() {
    try {
        const response = await apiFetch('weather');
        if (!response.success) throw new Error(response.error || 'Failed to load weather');
        weatherData = response;
        renderWeather();
    } catch (error) {
        console.error('Weather error:', error);
        document.getElementById('weather-content').innerHTML =
            `<p class="weather-muted">Could not load the forecast: ${escapeHtml(error.message)}</p>`;
    }
}

function renderWeather() {
    const d = weatherData;
    const c = d.current;
    const now = weatherCode(c.weather_code, c.is_day);
    const today = d.daily.time ? 0 : null;
    const h = d.hourly;

    const current = `
        <div class="weather-current">
            ${weatherIcon(c.weather_code, c.is_day, 'weather-current-icon')}
            <div class="weather-current-main">
                <div class="weather-current-temp">${tempText(c.temperature_2m)}</div>
                <div class="weather-current-text">${now.text}</div>
                ${today !== null ? `<div class="weather-muted">High ${tempText(d.daily.temperature_2m_max[0])} · Low ${tempText(d.daily.temperature_2m_min[0])}</div>` : ''}
            </div>
            <div class="weather-current-details">
                <span><i class="fas fa-temperature-half"></i> Feels like ${tempText(c.apparent_temperature)}</span>
                <span><i class="fas fa-droplet"></i> Humidity ${Math.round(c.relative_humidity_2m)}%</span>
                <span><i class="fas fa-wind"></i> ${Math.round(c.wind_speed_10m)} mph ${windDirection(c.wind_direction_10m)}${c.wind_gusts_10m > c.wind_speed_10m + 5 ? `, gusts ${Math.round(c.wind_gusts_10m)}` : ''}</span>
                ${today !== null ? `
                <span><i class="fas fa-sun"></i> Sunrise ${weatherTime(d.daily.sunrise[0], { hour: 'numeric', minute: '2-digit' })}</span>
                <span><i class="fas fa-moon"></i> Sunset ${weatherTime(d.daily.sunset[0], { hour: 'numeric', minute: '2-digit' })}</span>
                <span><i class="fas fa-sun"></i> UV index ${Math.round(d.daily.uv_index_max[0])}</span>` : ''}
                ${d.outside ? `<span><i class="fas fa-house-signal"></i> Your Outside sensor ${tempText(d.outside.temp)} · ${Math.round(d.outside.humidity)}%</span>` : ''}
            </div>
        </div>`;

    // Next 24 hours as a scrollable strip; rain chance shows from 10%
    const strip = h.time.slice(0, 24).map((time, i) => `
        <div class="weather-hour">
            <span class="weather-muted">${i === 0 ? 'Now' : weatherTime(time)}</span>
            ${weatherIcon(h.weather_code[i], h.is_day[i])}
            <strong>${tempText(h.temperature_2m[i])}</strong>
            <small class="weather-rain">${h.precipitation_probability[i] >= 10 ? `${h.precipitation_probability[i]}%` : '&nbsp;'}</small>
        </div>`).join('');

    // 7 days with each day's low-high drawn on the week's overall range
    let days = '';
    if (d.daily.time) {
        const weekLow = Math.min(...d.daily.temperature_2m_min);
        const weekHigh = Math.max(...d.daily.temperature_2m_max);
        const span = Math.max(weekHigh - weekLow, 1);
        days = d.daily.time.map((day, i) => {
            const date = new Date(`${day}T12:00`);
            const name = i === 0 ? 'Today' : date.toLocaleDateString([], { weekday: 'short' });
            const low = d.daily.temperature_2m_min[i];
            const high = d.daily.temperature_2m_max[i];
            const rain = d.daily.precipitation_probability_max[i];
            const amount = d.daily.precipitation_sum[i];
            return `
                <div class="weather-day">
                    <span class="weather-day-name">${name}</span>
                    ${weatherIcon(d.daily.weather_code[i])}
                    <span class="weather-day-text">${weatherCode(d.daily.weather_code[i]).text}</span>
                    <span class="weather-rain" title="Chance of rain${amount ? `, ${amount.toFixed(2)} in` : ''}">${rain >= 10 ? `<i class="fas fa-droplet"></i> ${rain}%` : ''}</span>
                    <span class="weather-day-low">${tempText(low)}</span>
                    <span class="weather-day-bar"><span style="left: ${(low - weekLow) / span * 100}%; right: ${(weekHigh - high) / span * 100}%"></span></span>
                    <span class="weather-day-high">${tempText(high)}</span>
                    <span class="weather-day-wind weather-muted"><i class="fas fa-wind"></i> ${Math.round(d.daily.wind_speed_10m_max[i])} mph</span>
                </div>`;
        }).join('');
    }

    document.getElementById('weather-content').innerHTML = `
        ${d.location ? `<div class="weather-location weather-muted"><i class="fas fa-location-dot"></i> ${escapeHtml(d.location)} · updated ${weatherTime(d.fetched.replace(' ', 'T'), { hour: 'numeric', minute: '2-digit' })}</div>` : ''}
        ${current}
        <div class="weather-card">
            <div class="weather-card-title">Next 24 hours</div>
            <div class="weather-hours">${strip}</div>
        </div>
        <div class="weather-card">
            <div class="weather-card-title">Next 48 hours</div>
            <div class="weather-chart"><canvas id="weather-chart"></canvas></div>
            <div class="weather-key">
                <span><i style="background: ${WEATHER_COLORS.temp}"></i>Temperature</span>
                <span><i class="dashed"></i>Feels like</span>
                <span><i class="bar"></i>Chance of rain</span>
                <span><i class="night"></i>Night</span>
            </div>
        </div>
        ${days ? `
        <div class="weather-card">
            <div class="weather-card-title">7 days</div>
            <div class="weather-days">${days}</div>
        </div>` : ''}`;

    renderWeatherChart();
}

// Night shading from is_day, plus midnight and "now" lines
const weatherBackdropPlugin = {
    id: 'weatherBackdrop',
    beforeDatasetsDraw(chart) {
        if (!weatherData) return;
        const { ctx, chartArea: area, scales: { x } } = chart;
        const h = weatherData.hourly;
        ctx.save();
        ctx.fillStyle = 'rgba(0, 0, 0, 0.22)';
        h.time.forEach((time, i) => {
            if (h.is_day[i]) return;
            const start = new Date(time).getTime();
            const left = Math.max(x.getPixelForValue(start - 1800000), area.left);
            const right = Math.min(x.getPixelForValue(start + 1800000), area.right);
            if (right > left) ctx.fillRect(left, area.top, right - left, area.bottom - area.top);
        });
        ctx.lineWidth = 1;
        const vline = (value, color, dash) => {
            const px = x.getPixelForValue(value);
            if (px < area.left || px > area.right) return;
            ctx.strokeStyle = color;
            ctx.setLineDash(dash || []);
            ctx.beginPath(); ctx.moveTo(px, area.top); ctx.lineTo(px, area.bottom); ctx.stroke();
        };
        h.time.forEach(time => {
            const date = new Date(time);
            if (date.getHours() === 0) vline(date.getTime(), 'rgba(255, 255, 255, 0.12)');
        });
        vline(Date.now(), 'rgba(255, 255, 255, 0.5)', [3, 3]);
        ctx.restore();
    }
};

function renderWeatherChart() {
    if (weatherChart) {
        weatherChart.destroy();
        weatherChart = null;
    }
    const canvas = document.getElementById('weather-chart');
    if (!canvas) return;
    const h = weatherData.hourly;
    const points = field => h.time.map((time, i) => ({ x: new Date(time).getTime(), y: h[field][i] }));
    const ink = '#9e9e9e';

    weatherChart = new Chart(canvas.getContext('2d'), {
        type: 'bar',  // rain chance bars; the temperature datasets set type: 'line'
        data: {
            datasets: [
                {
                    type: 'line', label: 'Temperature', data: points('temperature_2m'), yAxisID: 'y',
                    borderColor: WEATHER_COLORS.temp, backgroundColor: WEATHER_COLORS.temp,
                    borderWidth: 2.5, tension: 0.35, pointRadius: 0, pointHoverRadius: 4, order: 0
                },
                {
                    type: 'line', label: 'Feels like', data: points('apparent_temperature'), yAxisID: 'y',
                    borderColor: WEATHER_COLORS.feels, backgroundColor: WEATHER_COLORS.feels,
                    borderWidth: 1.5, borderDash: [5, 4], tension: 0.35, pointRadius: 0, pointHoverRadius: 3, order: 1
                },
                {
                    type: 'bar', label: 'Chance of rain', data: points('precipitation_probability'), yAxisID: 'rain',
                    backgroundColor: WEATHER_COLORS.rain, borderWidth: 0, barPercentage: 1, categoryPercentage: 0.9, order: 2
                }
            ]
        },
        plugins: [weatherBackdropPlugin],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    type: 'time',
                    offset: false,
                    time: { unit: 'hour', stepSize: 6, displayFormats: { hour: 'EEE h a' }, tooltipFormat: 'EEE h a' },
                    grid: { display: false },
                    ticks: { color: ink, maxRotation: 0, autoSkipPadding: 16, font: { size: 11 } }
                },
                y: {
                    position: 'left',
                    grace: '10%',
                    grid: { color: 'rgba(255, 255, 255, 0.08)', drawBorder: false },
                    ticks: { color: ink, maxTicksLimit: 6, font: { size: 11 }, callback: value => tempText(value) }
                },
                rain: {
                    position: 'right',
                    min: 0,
                    max: 100,
                    grid: { display: false, drawBorder: false },
                    ticks: { color: ink, maxTicksLimit: 5, font: { size: 11 }, callback: value => `${value}%` }
                }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#242424',
                    titleColor: '#e6e6e6',
                    bodyColor: '#e6e6e6',
                    borderColor: '#3a3a3a',
                    borderWidth: 1,
                    padding: 10,
                    boxWidth: 10,
                    boxHeight: 10,
                    boxPadding: 4,
                    callbacks: {
                        label: context => ` ${context.dataset.label}  ${context.dataset.yAxisID === 'rain' ? `${Math.round(context.parsed.y)}%` : tempText(context.parsed.y)}`,
                        afterBody: items => {
                            const i = items[0].dataIndex;
                            return [`${weatherCode(h.weather_code[i], h.is_day[i]).text}, wind ${Math.round(h.wind_speed_10m[i])} mph`];
                        }
                    }
                }
            }
        }
    });
}

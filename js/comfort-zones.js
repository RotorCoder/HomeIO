// js/comfort-zones.js
// Temperature comfort zones (°F), shared by the sensor history chart, the Sensor Data chart and
// the House Map badges and the temperature on thermostat and thermostat-mode plug cards, so a temperature has
// the same color everywhere.

const COMFORT_ZONES = [
    { key: 'freezing', name: 'Freezing', max: 32, rgb: '167, 139, 250' },
    { key: 'cold', name: 'Cold', min: 32, max: 62, rgb: '59, 130, 246' },
    { key: 'cool', name: 'Cool', min: 62, max: 67, rgb: '6, 182, 212' },
    { key: 'comfy', name: 'Comfortable', min: 67, max: 76, rgb: '34, 197, 94' },
    { key: 'warm', name: 'Warm', min: 76, max: 82, rgb: '249, 115, 22' },
    { key: 'hot', name: 'Hot', min: 82, rgb: '239, 68, 68' }
];

// The zone a temperature falls in, or null without a reading
function comfortZoneFor(temp) {
    if (temp === null || temp === undefined || temp === '' || isNaN(Number(temp))) return null;
    const t = Number(temp);
    return COMFORT_ZONES.find(zone => (zone.min === undefined || t >= zone.min) && (zone.max === undefined || t < zone.max));
}

// An inline color style for a temperature shown as whole degrees (the cards' readings), or '' without a reading
function comfortColorStyle(temp) {
    const zone = comfortZoneFor(temp === null || temp === undefined || temp === '' ? temp : Math.round(Number(temp)));
    return zone ? ` style="color: rgb(${zone.rgb}); opacity: 1"` : '';
}

// Indoor humidity by how near ideal it is: 'ok' 40-60% (HUMIDITY_COMFORT); below it 'fair' 38-39, 'poor' 31-37, 'bad' 30 and under;
// above it 'fair' 61-65, 'poor' 66-70, 'bad' over 70. Null without a reading. (Cards color it with humidityColorStyle;
// the House Map with its hm-hum-<level> classes, shaded for each theme.)
function humidityLevel(humidity) {
    if (humidity === null || humidity === undefined || humidity === '' || isNaN(Number(humidity))) return null;
    const h = Math.round(Number(humidity));
    if (h >= HUMIDITY_COMFORT.min && h <= HUMIDITY_COMFORT.max) return 'ok';
    if (h > 60) return h <= 65 ? 'fair' : h <= 70 ? 'poor' : 'bad';
    return h >= 38 ? 'fair' : h >= 31 ? 'poor' : 'bad';
}

// An inline color style for a whole-percent humidity reading (green, yellow, orange, red), or '' without one
const HUMIDITY_LEVEL_RGB = { ok: '34, 197, 94', fair: '234, 179, 8', poor: '249, 115, 22', bad: '239, 68, 68' };
function humidityColorStyle(humidity) {
    const level = humidityLevel(humidity);
    return level ? ` style="color: rgb(${HUMIDITY_LEVEL_RGB[level]}); opacity: 1"` : '';
}

// Shade each zone as a horizontal band across a chart's plot area, with a line between it and the next, with its name at the right edge where
// the band is tall enough. scaleId: the temperature axis.
function drawComfortZones(chart, scaleId = 'y', options = {}) {
    const { ctx, chartArea: area } = chart;
    const y = chart.scales[scaleId];
    if (!area || !y) return;
    const fill = options.fillOpacity ?? 0.2;
    const text = options.labelOpacity ?? 1;
    ctx.save();
    ctx.font = '600 10px system-ui, sans-serif';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'top';
    // A chart drawn in °C (chart.$tempC: a °C person's history, js/units.js) has its bands moved to match
    const at = f => y.getPixelForValue(chart.$tempC ? tempValue(f) : f);
    COMFORT_ZONES.forEach(zone => {
        const top = Math.max(zone.max === undefined ? area.top : at(zone.max), area.top);
        const bottom = Math.min(zone.min === undefined ? area.bottom : at(zone.min), area.bottom);
        if (bottom <= top) return;
        ctx.fillStyle = `rgba(${zone.rgb}, ${fill})`;
        ctx.fillRect(area.left, top, area.right - area.left, bottom - top);
        if (options.labels !== false && bottom - top >= 16) {
            ctx.fillStyle = `rgba(${zone.rgb}, ${text})`;
            ctx.fillText(zone.name, area.right - 4, top + 4);
        }
    });
    // A line across the chart where each zone starts, in the color of the zone further from comfortable
    ctx.lineWidth = options.lineWidth ?? 2;
    COMFORT_ZONES.slice(1).forEach((zone, i) => {
        const line = at(zone.min);
        if (line < area.top || line > area.bottom) return;
        ctx.strokeStyle = `rgb(${(zone.min >= 76 ? zone : COMFORT_ZONES[i]).rgb})`;
        ctx.beginPath();
        ctx.moveTo(area.left, line);
        ctx.lineTo(area.right, line);
        ctx.stroke();
    });
    ctx.restore();
}

// Humidity's comfortable range (%): a band with a line at each end, on charts showing only humidity
const HUMIDITY_COMFORT = { min: 40, max: 60, name: 'Comfortable', rgb: '34, 197, 94' };

function drawHumidityComfort(chart, scaleId = 'y', options = {}) {
    const { ctx, chartArea: area } = chart;
    const y = chart.scales[scaleId];
    if (!area || !y) return;
    const { min, max, name, rgb } = HUMIDITY_COMFORT;
    const top = Math.max(y.getPixelForValue(max), area.top);
    const bottom = Math.min(y.getPixelForValue(min), area.bottom);
    ctx.save();
    if (bottom > top) {
        ctx.fillStyle = `rgba(${rgb}, ${options.fillOpacity ?? 0.2})`;
        ctx.fillRect(area.left, top, area.right - area.left, bottom - top);
        if (bottom - top >= 16) {
            ctx.font = '600 10px system-ui, sans-serif';
            ctx.textAlign = 'right';
            ctx.textBaseline = 'top';
            ctx.fillStyle = `rgb(${rgb})`;
            ctx.fillText(name, area.right - 4, top + 4);
        }
    }
    ctx.strokeStyle = `rgb(${rgb})`;
    ctx.lineWidth = options.lineWidth ?? 2;
    [min, max].forEach(value => {
        const line = y.getPixelForValue(value);
        if (line < area.top || line > area.bottom) return;
        ctx.beginPath();
        ctx.moveTo(area.left, line);
        ctx.lineTo(area.right, line);
        ctx.stroke();
    });
    ctx.restore();
}

// Chart.js plugin for charts whose y axis is temperature (or, with chart.$onlyHumidity, just humidity)
const comfortZonesPlugin = {
    id: 'comfortZones',
    beforeDatasetsDraw(chart) {
        if (chart.$noComfort) return;  // a chart showing something else on y for now (a sensor's Battery & Signal tab)
        if (chart.$onlyHumidity) drawHumidityComfort(chart, 'y');
        else drawComfortZones(chart, 'y');
    }
};

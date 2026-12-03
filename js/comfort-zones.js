// js/comfort-zones.js
// Temperature comfort zones (°F), shared by the sensor history chart, the Sensor Data chart and
// the House Map badges and the temperature on thermostat and thermostat-mode plug cards, so a temperature has
// the same color everywhere.

const COMFORT_ZONES = [
    { key: 'cold', name: 'Cold', max: 65, rgb: '59, 130, 246' },
    { key: 'cool', name: 'Cool', min: 65, max: 67, rgb: '6, 182, 212' },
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

// Indoor humidity by how near ideal it is: green 45-60%; below it yellow 38-44, orange 31-37, red 30 and under;
// above it yellow 61-65, orange 66-70, red over 70. An inline color style for a whole-percent reading, or '' without one.
function humidityColorStyle(humidity) {
    if (humidity === null || humidity === undefined || humidity === '' || isNaN(Number(humidity))) return '';
    const h = Math.round(Number(humidity));
    const level = h >= 45 && h <= 60 ? 0 : h > 60 ? (h <= 65 ? 1 : h <= 70 ? 2 : 3) : (h >= 38 ? 1 : h >= 31 ? 2 : 3);
    const rgb = ['34, 197, 94', '234, 179, 8', '249, 115, 22', '239, 68, 68'][level];
    return ` style="color: rgb(${rgb}); opacity: 1"`;
}

// Shade each zone as a horizontal band across a chart's plot area, with its name at the right edge where
// the band is tall enough. scaleId: the temperature axis.
function drawComfortZones(chart, scaleId = 'y', options = {}) {
    const { ctx, chartArea: area } = chart;
    const y = chart.scales[scaleId];
    if (!area || !y) return;
    const fill = options.fillOpacity ?? 0.1;
    const text = options.labelOpacity ?? 0.75;
    ctx.save();
    ctx.font = '600 10px system-ui, sans-serif';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'top';
    COMFORT_ZONES.forEach(zone => {
        const top = Math.max(zone.max === undefined ? area.top : y.getPixelForValue(zone.max), area.top);
        const bottom = Math.min(zone.min === undefined ? area.bottom : y.getPixelForValue(zone.min), area.bottom);
        if (bottom <= top) return;
        ctx.fillStyle = `rgba(${zone.rgb}, ${fill})`;
        ctx.fillRect(area.left, top, area.right - area.left, bottom - top);
        if (options.labels !== false && bottom - top >= 14) {
            ctx.fillStyle = `rgba(${zone.rgb}, ${text})`;
            ctx.fillText(zone.name, area.right - 4, top + 2);
        }
    });
    ctx.restore();
}

// Chart.js plugin for charts whose y axis is temperature
const comfortZonesPlugin = {
    id: 'comfortZones',
    beforeDatasetsDraw(chart) {
        drawComfortZones(chart, 'y');
    }
};

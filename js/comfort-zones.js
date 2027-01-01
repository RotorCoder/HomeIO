// js/comfort-zones.js
// Temperature comfort zones (°F), shared by the sensor history chart, the Sensor Data chart and
// the House Map badges and the temperature on thermostat and thermostat-mode plug cards, so a temperature has
// the same color everywhere.

// Where each zone starts is set in Sensors > Config (shared/comfort_zones.php; js/zone-settings.js): these are the
// defaults, and setComfortZones puts in the house's, from the page's first data and each dashboard update.
const COMFORT_ZONES = [
    { key: 'freezing', name: 'Freezing', rgb: '167, 139, 250' },
    { key: 'cold', name: 'Cold', rgb: '59, 130, 246' },
    { key: 'cool', name: 'Cool', rgb: '6, 182, 212' },
    { key: 'comfy', name: 'Comfortable', rgb: '34, 197, 94' },
    { key: 'warm', name: 'Warm', rgb: '249, 115, 22' },
    { key: 'hot', name: 'Hot', rgb: '239, 68, 68' }
];
const COMFORT_LIMIT_DEFAULTS = { temp: [32, 62, 67, 76, 82], humidity: [31, 38, 45, 55, 62, 69], battery: [10, 20],
                                 signal: [-95, -75], wifi: [-70, -60], link: [80, 150] };
// A sensor's signal, best first: Bluetooth and Wi-Fi (the air conditioners' sensors) in dBm, Zigbee link quality 0-255.
// min: from setComfortZones; the last has none that matters
const signalLevels = (...names) => [
    { name: names[0], cls: 'good', rgb: '34, 197, 94' }, { name: names[1], cls: 'fair', rgb: '245, 158, 11' }, { name: 'Weak', cls: 'weak', min: -Infinity, rgb: '239, 68, 68' }];
const SIGNAL_LEVELS = signalLevels('Strong', 'OK');
const WIFI_SIGNAL_LEVELS = signalLevels('Strong', 'OK');
const LINK_LEVELS = signalLevels('Good', 'Fair');
let comfortLimits = COMFORT_LIMIT_DEFAULTS;

// Returns whether they changed
function setComfortZones(limits) {
    if (limits?.temp?.length !== 5 || limits?.humidity?.length !== 6) return false;
    const before = JSON.stringify(comfortLimits);
    comfortLimits = Object.fromEntries(Object.entries(COMFORT_LIMIT_DEFAULTS).map(([kind, defaults]) =>
        [kind, (limits[kind]?.length === defaults.length ? limits[kind] : comfortLimits[kind]).map(Number)]));
    [[SIGNAL_LEVELS, 'signal'], [WIFI_SIGNAL_LEVELS, 'wifi'], [LINK_LEVELS, 'link']].forEach(([levels, kind]) => {
        [levels[1].min, levels[0].min] = comfortLimits[kind];
    });
    const changed = JSON.stringify(comfortLimits) !== before;
    COMFORT_ZONES.forEach((zone, i) => {
        zone.min = i ? comfortLimits.temp[i - 1] : undefined;
        zone.max = comfortLimits.temp[i];
    });
    const key = document.getElementById('all-temps-comfort-key');
    if (key) key.textContent = `Comfortable (${comfortLimits.temp[2]}–${comfortLimits.temp[3]}°F, ${comfortLimits.humidity[2]}–${comfortLimits.humidity[3]}%)`;
    return changed;
}
setComfortZones(COMFORT_LIMIT_DEFAULTS);
try { setComfortZones(JSON.parse(document.getElementById('homeio-start').textContent)?.comfort_zones); } catch (e) { /* with the first update */ }

// The zone a temperature falls in, or null without a reading
function comfortZoneFor(temp) {
    if (temp === null || temp === undefined || temp === '' || isNaN(Number(temp))) return null;
    const t = Number(temp);
    return COMFORT_ZONES.find(zone => (zone.min === undefined || t >= zone.min) && (zone.max === undefined || t < zone.max));
}

// The refrigerator's and freezer's own zones: good, a little outside that orange, beyond red. They replace the comfort
// zones for the sensors picked on the Refrigerator card (js/fridge.js), and are set on those sensors' Settings tab
// (fridge_card.php): °F where Cold and Good start, and up to where Good and Warm go.
const FRIDGE_LIMIT_DEFAULTS = { fridge: [29, 32, 40, 43], freezer: [-10, -5, 5, 10] };
let fridgeLimits = FRIDGE_LIMIT_DEFAULTS;

// through: the zone's max is still in it
function fridgeZones(space) {
    const [cold, good, goodTo, warmTo] = fridgeLimits[space];
    return [
        { name: 'Too cold', state: 'freezing', rgb: '239, 68, 68', max: cold },
        { name: 'Cold', state: 'cold', rgb: '249, 115, 22', min: cold, max: good },
        { name: 'Good', state: 'ok', rgb: '34, 197, 94', min: good, max: goodTo, through: true },
        { name: 'Warm', state: 'warm', rgb: '249, 115, 22', min: goodTo, max: warmTo, through: true },
        { name: 'Too warm', state: 'hot', rgb: '239, 68, 68', min: warmTo }
    ];
}

// 'fridge' or 'freezer' for the sensor in it, or null. (The rooms are first drawn before js/fridge.js has loaded.)
function fridgeSpaceOf(mac) {
    if (!mac || typeof fridgeCardData === 'undefined') return null;
    return ['fridge', 'freezer'].find(space => fridgeCardData[space]?.mac === mac) || null;
}

// A sensor's own zones, or null for one that goes by the comfort zones
function sensorOwnZones(mac) {
    const space = fridgeSpaceOf(mac);
    return space ? fridgeZones(space) : null;
}

// The one of those a reading falls in, as whole degrees like it's shown
function ownZoneFor(zones, temp) {
    const t = Math.round(Number(temp));
    return zones.find(zone => zone.max === undefined || t < zone.max || (zone.through && t === zone.max));
}

// An inline color style for a temperature shown as whole degrees (the cards' readings), or '' without a reading. mac: the
// sensor's, where it may be in the refrigerator or freezer
function comfortColorStyle(temp, mac = null) {
    const none = temp === null || temp === undefined || temp === '' || isNaN(Number(temp));
    const own = sensorOwnZones(mac);
    const zone = none ? null : own ? ownZoneFor(own, temp) : comfortZoneFor(Math.round(Number(temp)));
    return zone ? ` style="color: rgb(${zone.rgb}); opacity: 1"` : '';
}

// Indoor humidity by how near ideal it is: 'ok' in the comfortable range, 'fair' a little outside it, 'poor' further,
// 'bad' beyond (comfortLimits.humidity). Null without a reading. (Cards color it with humidityColorStyle; the House Map
// with its hm-hum-<level> classes, shaded for each theme.)
function humidityLevel(humidity) {
    if (humidity === null || humidity === undefined || humidity === '' || isNaN(Number(humidity))) return null;
    const h = Math.round(Number(humidity));
    const [dry, slightlyDry, from, to, slightlyHumid, humid] = comfortLimits.humidity;
    if (h >= from && h <= to) return 'ok';
    if (h > to) return h <= slightlyHumid ? 'fair' : h <= humid ? 'poor' : 'bad';
    return h >= slightlyDry ? 'fair' : h >= dry ? 'poor' : 'bad';
}

// An inline color style for a whole-percent humidity reading (green, yellow, orange, red), or '' without one
const HUMIDITY_LEVEL_RGB = { ok: '34, 197, 94', fair: '234, 179, 8', poor: '249, 115, 22', bad: '239, 68, 68' };
function humidityColorStyle(humidity) {
    const level = humidityLevel(humidity);
    return level ? ` style="color: rgb(${HUMIDITY_LEVEL_RGB[level]}); opacity: 1"` : '';
}

// Shade each zone ({name, rgb, min?, max?}, lowest first) as a horizontal band across a chart's plot area, with a line
// between it and the next, and its name at the right edge where the band is tall enough. at: a limit's pixel.
function drawZones(chart, zones, at, options = {}) {
    const { ctx, chartArea: area } = chart;
    const comfortable = zones.findIndex(zone => ['Comfortable', 'Good', 'Strong'].includes(zone.name));
    ctx.save();
    ctx.font = '600 10px system-ui, sans-serif';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'top';
    zones.forEach(zone => {
        const top = Math.max(zone.max === undefined ? area.top : at(zone.max), area.top);
        const bottom = Math.min(zone.min === undefined ? area.bottom : at(zone.min), area.bottom);
        if (bottom <= top) return;
        ctx.fillStyle = `rgba(${zone.rgb}, ${options.fillOpacity ?? 0.2})`;
        ctx.fillRect(area.left, top, area.right - area.left, bottom - top);
        if (bottom - top >= 15) {
            ctx.fillStyle = `rgb(${zone.rgb})`;
            ctx.fillText(zone.name, area.right - 4, top + 4);
        }
    });
    // A line across the chart where each zone starts, in the color of the zone further from comfortable
    ctx.lineWidth = options.lineWidth ?? 2;
    zones.slice(1).forEach((zone, i) => {
        const line = at(zone.min);
        if (line <= area.top || line >= area.bottom) return;  // at the edge there's nothing beyond it to separate
        ctx.strokeStyle = `rgb(${(i >= comfortable ? zone : zones[i]).rgb})`;
        ctx.beginPath();
        ctx.moveTo(area.left, line);
        ctx.lineTo(area.right, line);
        ctx.stroke();
    });
    ctx.restore();
}

// The temperature zones (options.zones: others than the comfort zones). A chart drawn in °C (chart.$tempC: a °C person's history, js/units.js) has them moved to match
function drawComfortZones(chart, scaleId = 'y', options = {}) {
    const y = chart.scales[scaleId];
    if (!chart.chartArea || !y) return;
    drawZones(chart, options.zones || COMFORT_ZONES, f => y.getPixelForValue(chart.$tempC ? tempValue(f) : f), options);
}

// The humidity zones, in the colors of the readings (humidityLevel), on humidity charts
function drawHumidityZones(chart, scaleId = 'y', options = {}) {
    const y = chart.scales[scaleId];
    if (!chart.chartArea || !y) return;
    const names = [['Very dry', 'bad'], ['Dry', 'poor'], ['Slightly dry', 'fair'], ['Comfortable', 'ok'], ['Slightly humid', 'fair'], ['Humid', 'poor'], ['Very humid', 'bad']];
    const limits = comfortLimits.humidity;
    drawZones(chart, names.map(([name, level], i) => ({ name, rgb: HUMIDITY_LEVEL_RGB[level], min: limits[i - 1], max: limits[i] })),
        value => y.getPixelForValue(value), options);
}

// A sensor's battery: low, fair and good, in the colors of its level (js/temperature.js getBatteryColor)
function drawBatteryZones(chart, scaleId = 'y') {
    const y = chart.scales[scaleId];
    if (!chart.chartArea || !y) return;
    const [fair, good] = comfortLimits.battery;
    drawZones(chart, [{ name: 'Low', rgb: '231, 76, 60', max: fair }, { name: 'Fair', rgb: '230, 126, 34', min: fair, max: good },
                      { name: 'Good', rgb: '39, 174, 96', min: good }], value => y.getPixelForValue(value));
}

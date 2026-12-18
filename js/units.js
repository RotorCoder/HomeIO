// js/units.js - Temperatures in each person's unit (Users > a user > Temperature: °F or °C, window.homeioUser.temp_unit).
// Everything HomeIO stores and every setting (automations, thermostat and AC set points, comfort colors) stays in °F;
// only what's shown is converted, so the same reading reads 68° for one person and 20° for another.

function tempUnitC() {
    return window.homeioUser?.temp_unit === 'C';
}

// A °F reading in the person's unit (null stays null)
function tempValue(f) {
    if (f === null || f === undefined || f === '' || isNaN(f)) return f;
    return tempUnitC() ? (Number(f) - 32) * 5 / 9 : Number(f);
}

// A °F difference (a rise, a margin) in the person's unit
function tempDelta(f) {
    if (f === null || f === undefined || isNaN(f)) return f;
    return tempUnitC() ? Number(f) * 5 / 9 : Number(f);
}

// "68°" / "20°": a °F reading, rounded (or to `decimals` places), with the degree sign
function tempText(f, decimals = 0) {
    const v = tempValue(f);
    if (v === null || v === undefined || v === '' || isNaN(v)) return '–';
    return `${decimals ? Number(v).toFixed(decimals) : Math.round(v)}°`;
}

// "°F" / "°C"
function tempUnitLabel() {
    return tempUnitC() ? '°C' : '°F';
}

// js/house-map.js
// House Map: both floor plans (house-map-image.php?floor=, logged-in only) with each temperature sensor's
// latest reading placed where it is. Positions are percentages of their floor's image plus the floor,
// saved by "Arrange" (settings house_map_layout); sensors without a position are listed under the maps.

const HOUSE_MAP_REFRESH_MS = 60000;
const HOUSE_MAP_STALE_MINUTES = 30;   // same as the Sensors screen
const HOUSE_MAP_FLOORS = { main: 'Main', basement: 'Basement' };

let houseMapLayout = {};      // sensor id -> {x, y, floor}; no floor means the main floor
let houseMapSensors = [];     // [{id, name, temp, humidity, updated, kind}]
let houseMapEditing = false;
let houseMapEditStart = null; // the layout when Arrange started, for Cancel
let houseMapTimer = null;
let houseMapDrag = null;

async function showHouseMap() {
    document.getElementById('house-map-popup').style.display = 'block';
    cancelHouseMapEdit();
    try {
        const response = await apiFetch('house-map-layout');
        houseMapLayout = (response.success && response.layout) || {};
    } catch (error) {
        console.error('House map layout error:', error);
    }
    await refreshHouseMap();
    clearInterval(houseMapTimer);
    houseMapTimer = setInterval(() => { if (!houseMapEditing) refreshHouseMap(); }, HOUSE_MAP_REFRESH_MS);
}

function hideHouseMap() {
    document.getElementById('house-map-popup').style.display = 'none';
    clearInterval(houseMapTimer);
    houseMapTimer = null;
    houseMapEditing = false;
}

function setHouseMapStatus(message) {
    const status = document.getElementById('house-map-status');
    status.textContent = message || '';
    status.style.display = message ? 'block' : 'none';
}

function houseMapSpotFloor(spot) {
    return spot.floor || 'main';
}

// Thermometers plus thermostats, as one list of readings
async function refreshHouseMap() {
    try {
        const [therms, dashboard] = await Promise.all([apiFetch('thermometer-list'), apiFetch('dashboard-update')]);
        if (!therms.success) {
            throw new Error(therms.error || 'Failed to load sensors');
        }
        houseMapSensors = (therms.thermometers || [])
            .filter(t => !t.hidden)
            .map(t => ({
                id: t.mac,
                name: t.display_name || t.name,
                temp: t.temp,
                humidity: t.humidity,
                updated: t.updated,
                kind: 'sensor'
            }));
        (dashboard.thermostats || []).forEach(t => houseMapSensors.push({
            id: `thermostat:${t.id}`,
            name: t.name || 'Thermostat',
            temp: t.temp,
            humidity: t.humidity,
            updated: t.updated,
            kind: 'thermostat',
            offline: t.online === false
        }));
        setHouseMapStatus('');
        document.getElementById('house-map-updated').textContent =
            `Updated ${new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
        renderHouseMap();
    } catch (error) {
        console.error('House map error:', error);
        setHouseMapStatus('Could not load readings: ' + error.message);
    }
}

function houseMapMinutesOld(updated) {
    const when = new Date(String(updated || '').replace(' ', 'T'));
    return isNaN(when) ? Infinity : (Date.now() - when) / 60000;
}

// Badge color from the temperature (°F): cold blue through comfortable green to hot red
function houseMapTempClass(temp) {
    if (temp === null || temp === undefined || temp === '') return 'hm-none';
    const t = Number(temp);
    if (t < 50) return 'hm-cold';
    if (t < 62) return 'hm-cool';
    if (t <= 74) return 'hm-comfy';
    if (t <= 80) return 'hm-warm';
    return 'hm-hot';
}

function houseMapBadgeHtml(sensor) {
    const spot = houseMapLayout[sensor.id];
    const minutes = houseMapMinutesOld(sensor.updated);
    const stale = sensor.offline || minutes > HOUSE_MAP_STALE_MINUTES;
    const hasHumidity = sensor.humidity !== null && sensor.humidity !== undefined;
    const temp = sensor.temp !== null && sensor.temp !== undefined ? `${Math.round(sensor.temp)}°` : '–';
    const title = `${sensor.name}: ${temp}` +
        (hasHumidity ? `, ${Math.round(sensor.humidity)}% humidity` : '') +
        (stale ? (isFinite(minutes) ? ` (no reading for ${Math.round(minutes)} min)` : ' (no reading)') : '');
    // Outside Arrange a badge opens the sensor's history, so it acts as a button
    const button = houseMapEditing ? '' : `role="button" tabindex="0" aria-label="${escapeHtml(title)}. Show history"`;
    return `
        <div class="house-map-badge ${houseMapTempClass(sensor.temp)} ${stale ? 'hm-stale' : ''}"
             style="left: ${spot.x}%; top: ${spot.y}%;" data-id="${escapeHtml(sensor.id)}" ${button}
             title="${escapeHtml(title)}${houseMapEditing ? '' : ' (click for history)'}">
            <span class="hm-name">${sensor.kind === 'thermostat' ? '<i class="fas fa-temperature-arrow-up"></i> ' : ''}${escapeHtml(sensor.name)}</span>
            <span class="hm-temp">${temp}</span>
            ${hasHumidity ? `<span class="hm-humidity"><i class="fas fa-droplet"></i>${Math.round(sensor.humidity)}%</span>` : ''}
            ${houseMapEditing ? `<button type="button" class="hm-remove" title="Take off the map"
                onpointerdown="event.stopPropagation()" onclick="unplaceHouseMapSensor(this.parentElement.dataset.id)">
                <i class="fas fa-times"></i></button>` : ''}
        </div>`;
}

function renderHouseMap() {
    // Each floor's readings on its own plan
    document.querySelectorAll('.house-map[data-floor]').forEach(map => {
        const floor = map.dataset.floor;
        const badges = map.querySelector('.house-map-badges');
        badges.innerHTML = houseMapSensors
            .filter(s => houseMapLayout[s.id] && houseMapSpotFloor(houseMapLayout[s.id]) === floor)
            .map(houseMapBadgeHtml)
            .join('');
        badges.querySelectorAll('.house-map-badge').forEach(badge => {
            if (houseMapEditing) {
                badge.addEventListener('pointerdown', startHouseMapDrag);
            } else {
                addHouseMapHistoryOpener(badge);
            }
        });
    });

    // Sensors on neither floor: just listed, or with a button per floor while arranging
    const missing = houseMapSensors.filter(s => !houseMapLayout[s.id]);
    document.getElementById('house-map-missing').innerHTML = missing.length ? `
        <h4>Not on the map</h4>
        <div class="house-map-missing-list">
            ${missing.map(sensor => `
                <span class="house-map-missing-item ${houseMapTempClass(sensor.temp)}" data-id="${escapeHtml(sensor.id)}"
                      ${houseMapEditing ? '' : `role="button" tabindex="0" title="Show history"`}>
                    ${escapeHtml(sensor.name)}
                    <strong>${sensor.temp !== null && sensor.temp !== undefined ? Math.round(sensor.temp) + '°' : '–'}</strong>
                    ${houseMapEditing ? Object.entries(HOUSE_MAP_FLOORS).map(([floor, label]) => `
                        <button type="button" class="hm-add" data-id="${escapeHtml(sensor.id)}" data-floor="${floor}"
                            onclick="placeHouseMapSensor(this.dataset.id, this.dataset.floor)" title="Add to the ${label.toLowerCase()} plan">
                            <i class="fas fa-plus"></i> ${label}</button>`).join('') : ''}
                </span>`).join('')}
        </div>` : '';
    if (!houseMapEditing) {
        document.querySelectorAll('#house-map-missing .house-map-missing-item').forEach(addHouseMapHistoryOpener);
    }
}

// Click, Enter or Space on a reading opens its history: the sensor's chart, or the thermostat's
function addHouseMapHistoryOpener(element) {
    const open = () => showHouseMapHistory(element.dataset.id);
    element.addEventListener('click', open);
    element.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            open();
        }
    });
}

function showHouseMapHistory(id) {
    const sensor = houseMapSensors.find(s => s.id === id);
    if (!sensor) return;
    if (sensor.kind === 'thermostat') {
        showThermostatHistory(id.slice('thermostat:'.length));
    } else {
        showTempHistory(sensor.id, sensor.name);
    }
}

function setHouseMapEditControls(editing) {
    document.querySelectorAll('.house-map[data-floor]').forEach(map => map.classList.toggle('editing', editing));
    document.getElementById('house-map-save-btn').hidden = !editing;
    document.getElementById('house-map-edit-hint').hidden = !editing;
    document.getElementById('house-map-updated').hidden = editing;
}

// Long press (hold still for HOUSE_MAP_HOLD_MS) on either plan starts Arrange. Moving more than a few
// pixels (scrolling) cancels it, and the click that ends a long press doesn't also open a history.
const HOUSE_MAP_HOLD_MS = 550;
let houseMapHold = null;
let houseMapSkipClick = false;

function setupHouseMapLongPress() {
    document.querySelectorAll('.house-map[data-floor]').forEach(map => {
        map.addEventListener('pointerdown', event => {
            houseMapSkipClick = false;  // a new press: nothing left over from the last long press
            if (houseMapEditing || event.button > 0) return;
            clearTimeout(houseMapHold?.timer);
            houseMapHold = {
                x: event.clientX,
                y: event.clientY,
                timer: setTimeout(() => {
                    houseMapHold = null;
                    houseMapSkipClick = true;
                    navigator.vibrate?.(30);
                    startHouseMapEdit();
                }, HOUSE_MAP_HOLD_MS)
            };
        });
        map.addEventListener('pointermove', event => {
            if (houseMapHold && Math.hypot(event.clientX - houseMapHold.x, event.clientY - houseMapHold.y) > 10) {
                clearTimeout(houseMapHold.timer);
                houseMapHold = null;
            }
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(type => map.addEventListener(type, () => {
            clearTimeout(houseMapHold?.timer);
            houseMapHold = null;
            // The redrawn badges may never get that click, so don't keep waiting for it
            if (houseMapSkipClick) setTimeout(() => { houseMapSkipClick = false; }, 400);
        }));
        // A long press on a phone would otherwise bring up the save-image menu
        map.addEventListener('contextmenu', event => event.preventDefault());
        // Swallow the click that ends a long press (capture phase, before a badge sees it)
        map.addEventListener('click', event => {
            if (houseMapSkipClick) {
                houseMapSkipClick = false;
                event.stopPropagation();
                event.preventDefault();
            }
        }, true);
    });

    // Esc leaves Arrange without saving
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && houseMapEditing
            && document.getElementById('house-map-popup').style.display === 'block') {
            cancelHouseMapEdit();
        }
    });
}

document.addEventListener('DOMContentLoaded', setupHouseMapLongPress);

function startHouseMapEdit() {
    houseMapEditing = true;
    houseMapEditStart = JSON.parse(JSON.stringify(houseMapLayout));
    setHouseMapEditControls(true);
    renderHouseMap();
}

function cancelHouseMapEdit() {
    if (houseMapEditing && houseMapEditStart) {
        houseMapLayout = houseMapEditStart;
    }
    endHouseMapEdit();
}

function endHouseMapEdit() {
    houseMapEditing = false;
    houseMapEditStart = null;
    setHouseMapEditControls(false);
    renderHouseMap();
}

async function saveHouseMapLayout() {
    try {
        const response = await apiFetch('save-house-map-layout', {
            method: 'POST',
            body: JSON.stringify({ layout: houseMapLayout })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to save the layout');
        }
        houseMapLayout = response.layout || houseMapLayout;
        endHouseMapEdit();
    } catch (error) {
        showError('Failed to save the house map: ' + error.message);
    }
}

function placeHouseMapSensor(id, floor) {
    houseMapLayout[id] = { x: 50, y: 50, floor };  // middle of that floor's plan, ready to drag
    renderHouseMap();
}

function unplaceHouseMapSensor(id) {
    delete houseMapLayout[id];
    renderHouseMap();
}

// Drag a badge with mouse, pen or finger; its center follows the pointer, kept inside its floor's plan
function startHouseMapDrag(event) {
    if (!houseMapEditing || event.button > 0) return;
    const badge = event.currentTarget;
    const map = badge.closest('.house-map');
    event.preventDefault();
    badge.setPointerCapture(event.pointerId);
    badge.classList.add('dragging');
    houseMapDrag = { badge, map, id: badge.dataset.id, floor: map.dataset.floor };
    badge.addEventListener('pointermove', moveHouseMapDrag);
    badge.addEventListener('pointerup', endHouseMapDrag);
    badge.addEventListener('pointercancel', endHouseMapDrag);
}

function moveHouseMapDrag(event) {
    if (!houseMapDrag) return;
    const rect = houseMapDrag.map.getBoundingClientRect();
    const x = Math.max(0, Math.min(100, (event.clientX - rect.left) / rect.width * 100));
    const y = Math.max(0, Math.min(100, (event.clientY - rect.top) / rect.height * 100));
    houseMapLayout[houseMapDrag.id] = { x: Math.round(x * 100) / 100, y: Math.round(y * 100) / 100, floor: houseMapDrag.floor };
    houseMapDrag.badge.style.left = `${x}%`;
    houseMapDrag.badge.style.top = `${y}%`;
}

function endHouseMapDrag() {
    if (!houseMapDrag) return;
    const badge = houseMapDrag.badge;
    badge.classList.remove('dragging');
    badge.removeEventListener('pointermove', moveHouseMapDrag);
    badge.removeEventListener('pointerup', endHouseMapDrag);
    badge.removeEventListener('pointercancel', endHouseMapDrag);
    houseMapDrag = null;
}

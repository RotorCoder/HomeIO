// js/house-map.js
// House Map: both floor plans (house-map-image.php?floor=, logged-in only) with three layers, one shown at a time:
//   temps   - each temperature sensor's latest reading; tapping one opens its history
//   cameras - cameras placed where they are; tapping one shows its card (live or snapshots) under the plans
//   devices - devices and groups placed where they are, with their state; tapping one shows its card (with buttons)
// Positions are percentages of their floor's image plus the floor, one layout per layer, saved by Arrange (a long
// press on a plan; settings house_map_layout / house_map_cameras / house_map_devices). In Arrange, things not on
// the map are listed under it with a button per floor.

const HOUSE_MAP_REFRESH_MS = 3000;  // live sensor readings refresh every few seconds
const HOUSE_MAP_STALE_MINUTES = 30;   // same as the Sensors screen
const HOUSE_MAP_FLOORS = { main: 'Main', basement: 'Basement' };
const HOUSE_MAP_LAYERS = {
    temps: { hint: 'Drag readings to where each sensor is.', empty: 'No sensors on the map yet.' },
    cameras: { hint: 'Drag cameras to where they are. Add more from the list below.', empty: 'No cameras on the map yet. Hold the map to add them.' },
    devices: { hint: 'Drag devices to where they are. Add more from the list below.', empty: 'No devices on the map yet. Hold the map to add them.' }
};

// Put away for now (the owner, 2026-12-29): their places on the map are kept. Empty this to bring them back.
const HOUSE_MAP_LAYERS_OFF = ['cameras', 'devices'];

let houseMapLayer = 'temps';
let houseMapLayouts = { temps: {}, cameras: {}, devices: {} };  // layer -> {id: {x, y, floor}}
let houseMapSelected = { cameras: null, devices: null };       // the camera / device whose card shows
let houseMapSensors = [];     // [{id, name, temp, humidity, updated, kind}]
let houseMapDevices = [];     // the dashboard's device list
let houseMapEditing = false;
let houseMapEditStart = null; // the layer's layout when Arrange started, for Cancel
let houseMapTimer = null;
let houseMapDrag = null;
let houseMapUpdatedText = '';

try {
    const saved = localStorage.getItem('houseMapLayer');
    if (HOUSE_MAP_LAYERS[saved] && !HOUSE_MAP_LAYERS_OFF.includes(saved)) houseMapLayer = saved;
    houseMapSelected = { ...houseMapSelected, ...JSON.parse(localStorage.getItem('houseMapSelected') || '{}') };
} catch (e) { /* storage unavailable: start on temps with nothing picked */ }

function houseMapLayout() {
    return houseMapLayouts[houseMapLayer];
}

async function showHouseMap() {
    document.getElementById('house-map-popup').style.display = 'block';
    cancelHouseMapEdit();
    try {
        const response = await apiFetch('house-map-layout');
        if (response.success) {
            houseMapLayouts = { temps: {}, cameras: {}, devices: {}, ...(response.layers || { temps: response.layout || {} }) };
        }
    } catch (error) {
        console.error('House map layout error:', error);
    }
    setHouseMapLayer(houseMapLayer, false);
    await refreshHouseMap();
    clearInterval(houseMapTimer);
    // Pushed changes redraw it as they come (houseMapLiveChange); this covers a page without the live connection
    houseMapTimer = setInterval(() => {
        if (!houseMapEditing && !(typeof liveEventsOpen === 'function' && liveEventsOpen())) refreshHouseMap();
    }, HOUSE_MAP_REFRESH_MS);
}

// The dashboard changed (js/api-secure.js applyDashboardUpdate): an open House Map redraws with the new readings
function houseMapLiveChange() {
    if (houseMapTimer && !houseMapEditing) refreshHouseMap();
}

function hideHouseMap() {
    document.getElementById('house-map-popup').style.display = 'none';
    clearInterval(houseMapTimer);
    houseMapTimer = null;
    houseMapEditing = false;
    document.getElementById('house-map-detail').replaceChildren();  // a camera card stops loading once detached
}

// Phones, as a tab (js/ui.js openTabPage): both plans and the list under them on one screen. The plans' share of the
// width (styles.css --map-fit) is what the rest of the page leaves room for, down to HOUSE_MAP_MIN_FIT (the readings keep
// their size, so much smaller and they'd cover each other); past that, or with a card open under the plans, it scrolls.
const HOUSE_MAP_MIN_FIT = .8;
function fitHouseMap() {
    const popup = document.getElementById('house-map-popup');
    const content = popup.querySelector('.popup-content');
    const fit = () => Number(popup.style.getPropertyValue('--map-fit')) || 1;
    if (!popup.classList.contains('as-tab') || houseMapEditing || document.getElementById('house-map-detail').children.length) {
        popup.style.removeProperty('--map-fit');
        return;
    }
    if (!content.clientHeight) return;
    const plans = [...popup.querySelectorAll('.house-map')].reduce((sum, map) => sum + map.offsetHeight, 0) / fit();
    if (!plans) return;
    const style = getComputedStyle(content);
    const inner = content.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
    const parts = [...content.children].filter(el => el.offsetHeight);
    const used = parts.length ? parts[parts.length - 1].getBoundingClientRect().bottom - parts[0].getBoundingClientRect().top : 0;
    const room = inner - (used - plans * fit()) - 1;
    const next = Math.floor(Math.max(HOUSE_MAP_MIN_FIT, Math.min(1, room / plans)) * 1000) / 1000;
    if (Math.abs(next - fit()) > .002) popup.style.setProperty('--map-fit', next);
}

document.addEventListener('DOMContentLoaded', () => {
    const content = document.querySelector('#house-map-popup .popup-content');
    if (!content || !window.ResizeObserver) return;
    // The page's size (the phone turned), the plans arriving, the list changing
    const observer = new ResizeObserver(() => requestAnimationFrame(fitHouseMap));
    [content, ...content.children].forEach(el => observer.observe(el));
});

function houseMapOpen() {
    return document.getElementById('house-map-popup')?.style.display === 'block';
}

// Temps / Cameras / Devices: show that layer (leaving Arrange without saving)
// Views hidden from this user (Users > Pages: map-temps / map-cameras / map-devices) aren't offered
function houseMapLayerAllowed(layer) {
    return !!HOUSE_MAP_LAYERS[layer] && !HOUSE_MAP_LAYERS_OFF.includes(layer) && !(typeof userPageHidden === 'function' && userPageHidden(`map-${layer}`));
}

function setHouseMapLayer(layer, render = true) {
    if (!houseMapLayerAllowed(layer)) layer = Object.keys(HOUSE_MAP_LAYERS).find(houseMapLayerAllowed);
    if (!layer) return;
    if (houseMapEditing && layer !== houseMapLayer) cancelHouseMapEdit();
    houseMapLayer = layer;
    try { localStorage.setItem('houseMapLayer', layer); } catch (e) { /* not remembered */ }
    const allowed = Object.keys(HOUSE_MAP_LAYERS).filter(houseMapLayerAllowed);
    const switcher = document.getElementById('house-map-layers');
    if (switcher) switcher.style.display = allowed.length < 2 ? 'none' : '';  // one view: nothing to switch between
    document.querySelectorAll('#house-map-layers button').forEach(button => {
        button.style.display = allowed.includes(button.dataset.layer) ? '' : 'none';
        const on = button.dataset.layer === layer;
        button.classList.toggle('active', on);
        button.setAttribute('aria-selected', String(on));
    });
    document.getElementById('house-map-popup').dataset.layer = layer;
    document.getElementById('house-map-edit-hint').textContent = HOUSE_MAP_LAYERS[layer].hint;
    if (render) renderHouseMap();
}

function setHouseMapStatus(message) {
    const status = document.getElementById('house-map-status');
    status.textContent = message || '';
    status.style.display = message ? 'block' : 'none';
}

function houseMapSpotFloor(spot) {
    return spot.floor || 'main';
}

// Thermometers plus thermostats, as one list of readings; and the devices for that layer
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
        if (dashboard.devices) houseMapDevices = dashboard.devices;
        setHouseMapStatus('');
        houseMapUpdatedText = `Updated ${new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
        renderHouseMap();
    } catch (error) {
        console.error('House map error:', error);
        setHouseMapStatus('Could not load readings: ' + error.message);
    }
}

// From the dashboard's live update (js/api-secure.js): device states change on the map as they happen
function houseMapDevicesChanged(devices) {
    houseMapDevices = devices || houseMapDevices;
    if (houseMapOpen() && houseMapLayer === 'devices' && !houseMapEditing) renderHouseMap();
}

function houseMapMinutesOld(updated) {
    const when = new Date(String(updated || '').replace(' ', 'T'));
    return isNaN(when) ? Infinity : (Date.now() - when) / 60000;
}

// A sensor's humidity, on its badge or in the Not on the map list
function houseMapHumidityHtml(humidity, stale) {
    if (humidity === null || humidity === undefined) return '';
    return `<span class="hm-humidity${stale ? '' : ` hm-hum-${humidityLevel(humidity)}`}"><i class="fas fa-droplet"></i>${Math.round(humidity)}%</span>`;
}

// Badge color from the comfort zone (js/comfort-zones.js), the same bands the temperature charts shade
// (by the whole degrees the badge shows, so "68°" is never colored as Cool)
function houseMapTempClass(temp) {
    const zone = comfortZoneFor(temp === null || temp === undefined || temp === '' ? temp : Math.round(Number(temp)));
    return zone ? `hm-${zone.key}` : 'hm-none';
}

// The things the current layer can place: {id, name} plus what each kind needs to draw itself
function houseMapItems() {
    if (houseMapLayer === 'cameras') {
        return (typeof cameraList !== 'undefined' ? cameraList : []).map(camera => ({ id: camera.id, name: camera.name, camera }));
    }
    if (houseMapLayer === 'devices') {
        // Devices, then groups (ids "group:<id>", so they can't clash with a device's), each sorted by name
        const name = device => (device.preferredName || device.device_name || '').trim();
        const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
        const deviceMap = new Map(houseMapDevices.map(device => [device.device, device]));
        const groups = (window.apiResponse?.groups || [])
            .map(group => groupCardDevice(group, deviceMap))
            .filter(Boolean)
            .map(group => ({ id: `group:${group.device}`, name: group.device_name, device: group, group: true }));
        return [
            ...houseMapDevices.map(device => ({ id: device.device, name: name(device), device })).sort(byName),
            ...groups.sort(byName)
        ];
    }
    return houseMapSensors;
}

function houseMapRemoveButton() {
    return houseMapEditing ? `<button type="button" class="hm-remove" title="Take off the map"
        data-onpointerdown="event.stopPropagation()" data-onclick="unplaceHouseMapItem(this.parentElement.dataset.id)">
        <i class="fas fa-times"></i></button>` : '';
}

function houseMapBadgeHtml(sensor) {
    const spot = houseMapLayout()[sensor.id];
    const minutes = houseMapMinutesOld(sensor.updated);
    const stale = sensor.offline || minutes > HOUSE_MAP_STALE_MINUTES;
    const hasHumidity = sensor.humidity !== null && sensor.humidity !== undefined;
    const temp = sensor.temp !== null && sensor.temp !== undefined ? tempText(sensor.temp) : '–';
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
            ${houseMapHumidityHtml(sensor.humidity, stale)}
            ${houseMapRemoveButton()}
        </div>`;
}

// A device's state for its marker: { cls, text }. A plug watching the washer or dryer shows the machine's status
// (as the Washer & Dryer card does) rather than whether the plug is on.
function houseMapDeviceState(device) {
    if (device.appliance && !device.isGroup) {
        const plugOn = (device.preferredPowerState || device.powerState) === 'on';
        const status = applianceCardStatus(device.appliance, Boolean(device.online), plugOn);
        const cls = { running: 'hm-on', door: 'hm-door', done: 'hm-done', offline: 'hm-offline', 'plug-off': 'hm-offline' }[status.state] || 'hm-off';
        return { cls, text: status.state === 'running' && status.detail ? `${status.text} · ${status.detail}${status.left ? ` · ${status.left}` : ''}` : status.text };
    }
    if (!device.online) return { cls: 'hm-offline', text: 'Offline' };
    if ((device.preferredPowerState || device.powerState) !== 'on') return { cls: 'hm-off', text: 'Off' };
    let cmds = [];
    try { cmds = JSON.parse(device.supportCmds || '[]') || []; } catch (e) { /* none */ }
    return { cls: 'hm-on', text: cmds.includes('brightness') && device.preferredBrightness ? `${device.preferredBrightness}%` : 'On' };
}

// A camera or device on the map: its icon and name (a device also its state); tapping it shows its card
function houseMapMarkerHtml(item) {
    const spot = houseMapLayout()[item.id];
    const selected = houseMapSelected[houseMapLayer] === item.id;
    let icon = 'fa-video';
    let state = { cls: 'hm-camera', text: '' };
    if (item.device) {
        icon = item.group ? 'fa-layer-group'
            : item.device.appliance ? { washer: 'fa-shirt', dryer: 'fa-wind' }[item.device.appliance.type] || 'fa-plug-circle-bolt'
            : item.device.icon || getDefaultDeviceIcon(item.device.device_name);
        state = houseMapDeviceState(item.device);
    }
    const label = `${item.name}${state.text ? `: ${state.text}` : ''}`;
    const button = houseMapEditing ? '' : `role="button" tabindex="0" aria-pressed="${selected}" aria-label="${escapeHtml(label)}. Show card"`;
    return `
        <div class="house-map-badge hm-marker ${state.cls} ${selected ? 'hm-selected' : ''}"
             style="left: ${spot.x}%; top: ${spot.y}%;" data-id="${escapeHtml(item.id)}" ${button} title="${escapeHtml(label)}">
            <span class="hm-marker-icon"><i class="fa-solid ${escapeHtml(icon)}"></i></span>
            <span class="hm-marker-text">
                <span class="hm-name">${escapeHtml(item.name)}</span>
                ${state.text ? `<span class="hm-state">${escapeHtml(state.text)}</span>` : ''}
            </span>
            ${houseMapRemoveButton()}
        </div>`;
}

function renderHouseMap() {
    const layout = houseMapLayout();
    const items = houseMapItems();
    const temps = houseMapLayer === 'temps';
    // Each floor's things on its own plan
    document.querySelectorAll('.house-map[data-floor]').forEach(map => {
        const floor = map.dataset.floor;
        const badges = map.querySelector('.house-map-badges');
        badges.innerHTML = items
            .filter(item => layout[item.id] && houseMapSpotFloor(layout[item.id]) === floor)
            .map(temps ? houseMapBadgeHtml : houseMapMarkerHtml)
            .join('');
        badges.querySelectorAll('.house-map-badge').forEach(badge => {
            if (houseMapEditing) {
                badge.addEventListener('pointerdown', startHouseMapDrag);
            } else {
                addHouseMapOpener(badge);
            }
        });
    });

    // Not on the map: temperatures are always listed (with their reading); cameras and devices only while
    // arranging, to pick from. Arrange adds a button per floor.
    const missing = items.filter(item => !layout[item.id]);
    const showMissing = missing.length && (temps || houseMapEditing);
    document.getElementById('house-map-missing').innerHTML = showMissing ? `
        <h4>Not on the map</h4>
        <div class="house-map-missing-list">
            ${missing.map(item => `
                <span class="house-map-missing-item ${temps ? houseMapTempClass(item.temp) : ''}" data-id="${escapeHtml(item.id)}"
                      ${temps && !houseMapEditing ? `role="button" tabindex="0" title="Show history"` : ''}>
                    ${item.group ? '<i class="fas fa-layer-group" title="Group"></i>' : ''}${escapeHtml(item.name)}
                    ${temps ? `<strong>${item.temp !== null && item.temp !== undefined ? tempText(item.temp) : '–'}</strong>${houseMapHumidityHtml(item.humidity, item.offline || houseMapMinutesOld(item.updated) > HOUSE_MAP_STALE_MINUTES)}` : ''}
                    ${houseMapEditing ? Object.entries(HOUSE_MAP_FLOORS).map(([floor, label]) => `
                        <button type="button" class="hm-add" data-id="${escapeHtml(item.id)}" data-floor="${floor}"
                            data-onclick="placeHouseMapItem(this.dataset.id, this.dataset.floor)" title="Add to the ${label.toLowerCase()} plan">
                            <i class="fas fa-plus"></i> ${label}</button>`).join('') : ''}
                </span>`).join('')}
        </div>` : '';
    if (temps && !houseMapEditing) {
        document.querySelectorAll('#house-map-missing .house-map-missing-item').forEach(addHouseMapOpener);
    }

    // The last update's time, or how to get started on an empty layer
    const placed = items.some(item => layout[item.id]);
    const updated = document.getElementById('house-map-updated');
    updated.hidden = houseMapEditing;
    updated.textContent = !placed && !temps ? HOUSE_MAP_LAYERS[houseMapLayer].empty : houseMapUpdatedText;
    renderHouseMapDetail();
}

// The picked camera's or device's card, under the plans
function renderHouseMapDetail() {
    const container = document.getElementById('house-map-detail');
    const id = houseMapSelected[houseMapLayer];
    const item = !houseMapEditing && id && houseMapLayout()[id] ? houseMapItems().find(i => i.id === id) : null;
    if (!item) {
        container.replaceChildren();
        return;
    }
    if (item.camera) {
        // The same card a room shows (js/cameras.js), kept as one node so its video carries on between redraws
        const card = cameraRoomCard(item.camera, 'map');
        card.classList.add('house-map-camera-card');
        if (container.firstElementChild !== card) container.replaceChildren(card);
        refreshCameraRoomCards();
    } else {
        container.innerHTML = `<div class="house-map-device-card">${createDeviceCard(item.device)}</div>`;
    }
}

// Click, Enter or Space: a reading opens its history; a camera or device shows (or hides) its card
function addHouseMapOpener(element) {
    const open = () => {
        if (houseMapLayer === 'temps') {
            showHouseMapHistory(element.dataset.id);
        } else {
            selectHouseMapItem(element.dataset.id);
        }
    };
    element.addEventListener('click', open);
    element.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            open();
        }
    });
}

function selectHouseMapItem(id) {
    houseMapSelected[houseMapLayer] = houseMapSelected[houseMapLayer] === id ? null : id;  // tap again to hide
    try { localStorage.setItem('houseMapSelected', JSON.stringify(houseMapSelected)); } catch (e) { /* not remembered */ }
    renderHouseMap();
    if (houseMapSelected[houseMapLayer]) {
        document.getElementById('house-map-detail').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
}

function showHouseMapHistory(id) {
    const sensor = houseMapSensors.find(s => s.id === id);
    if (sensor) showTempHistory(sensor.id, sensor.name);  // the thermostat ("thermostat:<id>") too, like any other sensor
}

function setHouseMapEditControls(editing) {
    document.querySelectorAll('.house-map[data-floor]').forEach(map => map.classList.toggle('editing', editing));
    document.getElementById('house-map-save-btn').hidden = !editing;
    document.getElementById('house-map-edit-hint').hidden = !editing;
    document.getElementById('house-map-updated').hidden = editing;
    fitHouseMap();
}

// Long press (hold still for HOUSE_MAP_HOLD_MS) on either plan starts Arrange for the current layer. Moving more
// than a few pixels (scrolling) cancels it, and the click that ends a long press doesn't also open anything.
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
        if (event.key === 'Escape' && houseMapEditing && houseMapOpen()) {
            cancelHouseMapEdit();
        }
    });
}

document.addEventListener('DOMContentLoaded', setupHouseMapLongPress);

function startHouseMapEdit() {
    houseMapEditing = true;
    houseMapEditStart = JSON.parse(JSON.stringify(houseMapLayout()));
    setHouseMapEditControls(true);
    renderHouseMap();
}

function cancelHouseMapEdit() {
    if (houseMapEditing && houseMapEditStart) {
        houseMapLayouts[houseMapLayer] = houseMapEditStart;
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
            body: JSON.stringify({ layer: houseMapLayer, layout: houseMapLayout() })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to save the layout');
        }
        houseMapLayouts[houseMapLayer] = response.layout || houseMapLayout();
        endHouseMapEdit();
    } catch (error) {
        showError('Failed to save the house map: ' + error.message);
    }
}

function placeHouseMapItem(id, floor) {
    houseMapLayout()[id] = { x: 50, y: 50, floor };  // middle of that floor's plan, ready to drag
    renderHouseMap();
}

function unplaceHouseMapItem(id) {
    delete houseMapLayout()[id];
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
    houseMapLayout()[houseMapDrag.id] = { x: Math.round(x * 100) / 100, y: Math.round(y * 100) / 100, floor: houseMapDrag.floor };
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

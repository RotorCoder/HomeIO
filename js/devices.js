// js/devices.js

// Default icon picked from the device name; a device's own icon setting overrides it
function getDefaultDeviceIcon(deviceName) {
    deviceName = (deviceName || '').toLowerCase();
    if (deviceName.includes('fan')) return 'fa-fan';
    if (deviceName.includes('tv') || deviceName.includes('glow')) return 'fa-tv';
    if (deviceName.includes('light') || deviceName.includes('lamp')) return 'fa-lightbulb';
    if (deviceName.includes('heater')) return 'fa-temperature-arrow-up';
    if (deviceName.includes('filter')) return 'fa-head-side-mask';
    if (deviceName.includes('dehumidifier')) return 'fa-droplet-slash';
    if (deviceName.includes('humidifier')) return 'fa-droplet';
    return 'fa-plug';
}

// spin_when_on is null until set in the device settings; by default only fans spin
function iconSpinsWhenOn(device) {
    if (device.spin_when_on !== null && device.spin_when_on !== undefined && device.spin_when_on !== '') {
        return Number(device.spin_when_on) === 1;
    }
    return (device.device_name || '').toLowerCase().includes('fan');
}

// The icon a device's card shows (its own or the default for its name)
function deviceBaseIcon(device) {
    return device.icon || getDefaultDeviceIcon(device.device_name);
}

// A device in thermostat mode shows the thermostat card's icons, whatever its own icon: a heater or fan/AC a
// thermometer (with an up or down arrow while working, where its flame or snowfall animation can't be drawn), a
// humidifier or dehumidifier a water drop. Colored by deviceIconColor: its mode's color while working, white when
// ready (in Auto, waiting for its sensor), grey when off.
function deviceIconName(id, baseIcon, online, powerState) {
    const climate = typeof plugClimates !== 'undefined' ? plugClimates[id] : null;
    if (!climate) return baseIcon;
    if (climate.mode !== 'heat' && climate.mode !== 'cool') return 'fa-droplet';
    return online && climateIconState(id, powerState) === 'active'
        ? (climate.mode === 'heat' ? 'fa-temperature-arrow-up' : 'fa-temperature-arrow-down') : 'fa-temperature-half';
}

function getDeviceIcon(device, isOn = false) {
    let icon = deviceIconName(device.device, deviceBaseIcon(device), device.online, device.preferredPowerState);
    if (isCustomIcon(icon)) icon = CUSTOM_ICONS[icon].fallback;  // a drawn icon, where only a font icon fits
    const burning = flameIconBurning(device.device, deviceBaseIcon(device), device.online, device.preferredPowerState);
    return `fa-solid fa-2x ${icon}${isOn && iconSpinsWhenOn(device) ? ' fa-spin' : ''}${burning ? ' thermostat-flame' : ''}`;
}

// A device with a flame icon (a heater, a stove...) flickers like the thermostat card's flame (styles.css
// .thermostat-flame) while it's on and drawing power, e.g. the garage heaters. Plugs in thermostat mode keep their own
// icons (climateIconInner). The watts come from the live power readings (applyPowerWatts).
const FLAME_ICONS = ['fa-fire', 'fa-fire-flame-curved', 'fa-fire-flame-simple'];
const FLAME_WATTS = 10;
function flameIconBurning(id, baseIcon, online, powerState) {
    if (!FLAME_ICONS.includes(baseIcon) || (typeof plugClimates !== 'undefined' && plugClimates[id])) return false;
    return !!Number(online) && powerState === 'on' && (powerBadgeWatts.get(id) ?? 0) > FLAME_WATTS;
}

// The drawn battery charger charges (js/custom-icons.js) while it's on and drawing more than a full battery's trickle
const CHARGING_WATTS = 5;
function chargingIcon(id, baseIcon, online, powerState) {
    return baseIcon === 'fa-car-battery-charger' && !!Number(online) && powerState === 'on' && (powerBadgeWatts.get(id) ?? 0) > CHARGING_WATTS;
}

// Start or stop the flicker on every flame-icon card (and the charging on a battery charger's), after new power readings or a switch
function refreshFlameIcons() {
    document.querySelectorAll('.device-card:not([data-group-id]) .device-icon[data-base-icon]').forEach(box => {
        const charger = box.dataset.baseIcon === 'fa-car-battery-charger';
        if (!charger && !FLAME_ICONS.includes(box.dataset.baseIcon)) return;
        const id = box.closest('.device-card').id.replace(/^device-/, '');
        if (charger) {
            const plug = deviceStates.get(id);
            box.classList.toggle('icon-charging', chargingIcon(id, box.dataset.baseIcon, plug?.online, plug?.preferredPowerState));
            return;
        }
        // A thermostat-mode heater's icon is the Auto animation's (refreshClimateIcons): its flame keeps its own class
        // (toggling it here turned the flame white after every power reading, until the card was drawn again)
        if (typeof plugClimates !== 'undefined' && plugClimates[id]) return;
        const state = deviceStates.get(id);
        box.querySelector('i')?.classList.toggle('thermostat-flame',
            flameIconBurning(id, box.dataset.baseIcon, state?.online, state?.preferredPowerState));
    });
}

function handleDevicesUpdate(devices) {
    if (devices.length === 0) return;
    
    // First, collect all rooms that need updating
    const updatedRooms = new Set();
    
    // Add rooms containing individual devices
    devices.forEach(device => {
        if (device.room_ids) {
            device.room_ids.split(',').forEach(roomId => updatedRooms.add(roomId));
        }
    });
    
    // Always include ALL rooms that have groups
    if (window.apiResponse && window.apiResponse.groups) {
        window.apiResponse.groups.forEach(group => {
            try {
                const groupRooms = JSON.parse(group.rooms || '[]');
                groupRooms.forEach(roomId => updatedRooms.add(roomId.toString()));
            } catch (e) {
                console.error('Error parsing group rooms:', e);
            }
        });
    }
    
    // Every room is redrawn, so a group moved out of a room it was alone in doesn't leave a stale card
    rooms.forEach(room => updatedRooms.add(String(room.id)));

    // Clear ALL affected room containers - this ensures rooms with only groups get cleared too
    updatedRooms.forEach(roomId => {
        const roomGrid = document.getElementById(`room-${roomId}-devices`);
        if (roomGrid) {
            // Clear the room grid completely
            roomGrid.innerHTML = '';
        }
    });

    // Create map of devices by device ID for quick lookup
    const deviceMap = new Map();
    devices.forEach(device => {
        deviceMap.set(device.device, device);
    });

    // Handle individual devices first
    devices.forEach(device => {
        // Skip devices that will be shown in groups unless explicitly set to show_in_room
        if (!device.group_id || device.show_in_room === 1) {
            // Add device to all its assigned rooms
            if (device.room_ids) {
                const roomIds = device.room_ids.split(',');
                roomIds.forEach(roomId => {
                    const roomGrid = document.getElementById(`room-${roomId}-devices`);
                    if (roomGrid) {
                        roomGrid.insertAdjacentHTML('beforeend', createDeviceCard(device, getRoomName(roomId)));
                    }
                });
            }
            
            deviceStates.set(device.device, {
                online: device.online ?? false,
                waiting: device.waiting,  // offline, with a change kept until it's back (shared/device_resume.php)
                preferredPowerState: device.preferredPowerState || 'off',
                preferredBrightness: device.preferredBrightness,
                brand: device.brand,
                light_color: device.light_color  // a color light's color, for its icon (deviceIconColor)
            });
        }
    });

    // In handleDevicesUpdate function in devices.js - modify the groups processing section
    if (window.apiResponse && window.apiResponse.groups) {
        //console.log('Processing all groups:', window.apiResponse.groups);
        window.apiResponse.groups.forEach(group => {
            // Parse devices array
            const groupDevices = Array.isArray(group.devices) ? 
                               group.devices : 
                               JSON.parse(group.devices || '[]');
            
            if (groupDevices.length === 0) {
                console.log('Skipping group - no devices:', group.name);
                return;
            }
    
            // Parse rooms array from the rooms column
            const groupRooms = JSON.parse(group.rooms || '[]');
            if (groupRooms.length === 0) {
                console.log('Skipping group - no rooms:', group.name);
                return;
            }
    
            const groupDeviceObjects = groupDevices
                .map(deviceId => deviceMap.get(deviceId))
                .filter(d => d);
    
            if (groupDeviceObjects.length === 0) {
                return;
            }
    
            const groupDevice = {
                ...groupCardDevice(group, deviceMap),
                room_ids: groupRooms.join(','), // Use rooms from group.rooms
                room_names: groupRooms.map(roomId => {
                    const room = rooms.find(r => r.id === roomId);
                    return room ? room.room_name : '';
                }).join(',')
            };
    
            // Add group to all its assigned rooms
            groupRooms.forEach(roomId => {
                const roomGrid = document.getElementById(`room-${roomId}-devices`);
                if (roomGrid) {
                    const groupHtml = createDeviceCard(groupDevice, getRoomName(roomId));
                    roomGrid.insertAdjacentHTML('beforeend', groupHtml);
                }
            });
    
            deviceStates.set(String(group.id), {  // a string, as its card's buttons pass it
                online: groupDevice.online,
                waiting: groupDevice.waiting,
                preferredPowerState: groupDevice.preferredPowerState,
                preferredBrightness: groupDevice.preferredBrightness,
                brand: groupDevice.brand
            });
        });
    }

    // Thermostat cards go in after the devices and groups, then the saved card order applies to all of them
    if (typeof renderThermostatCards === 'function') renderThermostatCards();
    if (typeof renderCameraRoomCards === 'function') renderCameraRoomCards();
    if (typeof renderLaundryCards === 'function') renderLaundryCards(devices);
    if (typeof renderFridgeCards === 'function') renderFridgeCards();
    if (typeof renderSceneCards === 'function') renderSceneCards();

    updatedRooms.forEach(roomId => applyRoomCardOrder(roomId));
}

// A group as a card draws it: online while any member is, otherwise like its first member (its commands, state
// and presets). deviceMap: device id -> device. Null when none of its members exist. (Also the House Map.)
function groupCardDevice(group, deviceMap) {
    let ids = [];
    try { ids = Array.isArray(group.devices) ? group.devices : JSON.parse(group.devices || '[]') || []; } catch (e) { ids = []; }
    const members = ids.map(id => deviceMap.get(id)).filter(Boolean);
    if (!members.length) return null;
    const primary = members[0];
    return {
        device: group.id,
        device_name: group.name,
        model: 'group',
        online: members.some(device => device.online),
        waiting: members.some(device => device.waiting),
        supportCmds: primary.supportCmds,
        preferredPowerState: primary.preferredPowerState || 'off',
        preferredBrightness: primary.preferredBrightness,
        low: primary.low,
        medium: primary.medium,
        high: primary.high,
        brand: primary.brand,
        icon: group.icon || null,  // its own icon, if set in its settings
        isGroup: true
    };
}

// Key used in rooms.card_order: "g:<group id>" for group cards, "d:<device id>" for devices
function roomCardKey(card) {
    return card.dataset.groupId ? 'g:' + card.dataset.groupId : 'd:' + card.id.replace(/^device-/, '');
}

// Sort a room's cards by its saved order; cards not in the saved order keep
// their current relative order after the ordered ones
function applyRoomCardOrder(roomId) {
    const grid = document.getElementById(`room-${roomId}-devices`);
    const room = rooms.find(r => String(r.id) === String(roomId));
    if (!grid || !room || !room.card_order) return;

    let order = [];
    try { order = JSON.parse(room.card_order) || []; } catch (e) { return; }
    if (!order.length) return;

    const rank = new Map(order.map((key, i) => [key, i]));
    [...grid.children]
        .map((card, i) => ({ card, rank: rank.has(roomCardKey(card)) ? rank.get(roomCardKey(card)) : order.length + i }))
        .sort((a, b) => a.rank - b.rank)
        .forEach(item => grid.appendChild(item.card));
}

// The preset closest to the current brightness, so e.g. 60% highlights Medium (50) rather than nothing
function nearestPreset(brightness, presets) {
    const level = Number(brightness);
    if (brightness === null || brightness === undefined || isNaN(level)) return null;
    return presets.reduce((best, preset) =>
        Math.abs(preset - level) < Math.abs(best - level) ? preset : best);
}

function getRoomName(roomId) {
    const room = rooms.find(r => String(r.id) === String(roomId));
    return room ? room.room_name : null;
}

// "Bedroom - Lights" shows as "Lights" inside the Bedroom; everywhere else keeps the full name
function getDisplayName(name, roomName) {
    if (!roomName) return name;
    const escaped = roomName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = name.match(new RegExp(`^\\s*${escaped}\\s*[-–—:]\\s*(.+)$`, 'i'));
    return match ? match[1] : name;
}

// Machines watched through a plug that measures power (the Washer & Dryer card, js/laundry.js), with running /
// idle worked out on the server from the plug's power (shared/power.php)
const APPLIANCE_DONE_HOURS = 3;   // "Done 12 min ago" this long after a cycle, then plain "Idle"...
const APPLIANCE_DONE_SENSED_HOURS = 48;  // ...or, for a machine that can tell it was emptied, until it is (2 days at most)

// Timers running (shared/timers.php), "device:<id>" / "group:<id>" -> off time, from the dashboard data: a card that's
// on shows "· off in 42 min" after its state, counted down here
let deviceTimers = {};
let plugClimates = {};  // plugs in thermostat mode (shared/climate.php): device -> {mode, measure, low, high, value}
let cardSensors = {};   // devices showing a sensor's humidity just for reading: device -> {sensor, sensor_name, humidity, stale}

function setDeviceTimers(timers, climates, sensors) {
    deviceTimers = timers || {};
    plugClimates = climates || {};
    cardSensors = sensors || {};
    refreshClimateReadings();
    refreshClimateIcons();
    refreshTimerButtons();
}

function refreshTimerButtons() {
    document.querySelectorAll('.device-controls .btn[data-timer]').forEach(button => {
        const id = button.closest('.device-card').id.slice('device-'.length);
        const html = plugTimerButtonHtml(id);  // js/plug-thermostat.js
        if (button.innerHTML !== html) button.innerHTML = html;
        button.classList.toggle('active', Boolean(deviceTimers[`device:${id}`]));
    });
}

// A plug with thermostat mode shows its sensor's reading on the right of its card, the one it switches on large and
// (one run by humidity: the temperature smaller next to it); a temperature takes its comfort zone's
// color and humidity its distance from ideal (js/comfort-zones.js); tapping it opens that sensor's history
// (the same popup as a room's reading)
function climateReadingHtml(id) {
    const climate = plugClimates[id];
    if (!climate?.sensor) return cardSensorHtml(id);
    if (climate.value === null || climate.value === undefined) return '';
    const name = climate.sensor_name || 'Sensor';
    const valueText = climate.measure === 'humidity' ? `${Math.round(climate.value)}%` : tempText(climate.value);  // js/units.js
    const otherValue = climate.measure === 'humidity' ? climate.temp : null;
    const other = otherValue === null || otherValue === undefined ? ''
        : `<small class="card-climate-other"${comfortColorStyle(otherValue)}>${tempText(otherValue)}</small>`;
    return `<button type="button" class="card-climate-reading${climate.stale ? ' stale' : ''}" data-mac="${escapeHtml(climate.sensor)}"
                data-name="${escapeHtml(name)}" title="${escapeHtml(climate.stale ? `${name} isn't updating: Auto keeps it off` : `${name} history`)}"
                data-onclick="showRoomReadingHistory(this.dataset.mac, this.dataset.name)"><span${climate.measure === 'humidity' ? humidityColorStyle(climate.value) : comfortColorStyle(climate.value)}>${climate.stale ? '<i class="fas fa-triangle-exclamation"></i>' : ''}${valueText}</span>${other}</button>`;
}

// A device with a sensor chosen just to show its humidity (its General settings): the humidity, colored by how near
// ideal it is, in the same spot as a thermostat-mode reading; tapping it opens the sensor's history
function cardSensorHtml(id) {
    const reading = cardSensors[id];
    if (!reading || reading.humidity === null || reading.humidity === undefined) return '';
    const name = reading.sensor_name || 'Sensor';
    return `<button type="button" class="card-climate-reading${reading.stale ? ' stale' : ''}" data-mac="${escapeHtml(reading.sensor)}"
                data-name="${escapeHtml(name)}" title="${escapeHtml(reading.stale ? `${name} isn't updating` : `${name} history`)}"
                data-onclick="showRoomReadingHistory(this.dataset.mac, this.dataset.name)"><span${humidityColorStyle(reading.humidity)}>${reading.stale ? '<i class="fas fa-triangle-exclamation"></i>' : ''}${Math.round(reading.humidity)}%</span></button>`;
}

// Cards already showing: add, update or remove the reading as the dashboard data changes
function refreshClimateReadings() {
    document.querySelectorAll('.device-card[id^="device-"]:not([data-group-id])').forEach(card => {
        const id = card.id.slice('device-'.length);
        const html = climateReadingHtml(id);
        const current = card.querySelector('.card-climate-reading');
        if (!html) {
            current?.remove();
        } else if (!current || current.outerHTML.replace(/\s+/g, ' ') !== html.replace(/\s+/g, ' ')) {
            current?.remove();
            card.querySelector('.device-status')?.insertAdjacentHTML('beforeend', html);  // on the status line
        }
    });
}

function timerLeftText(offAt) {
    const minutes = Math.ceil((parseLocalTimestamp(offAt) - Date.now()) / 60000);
    if (minutes <= 0) return '';
    return ` · off in ${minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`}`;
}

function deviceTimerHtml(type, id) {
    const offAt = deviceTimers[`${type}:${id}`];
    if (!offAt) return '';
    return `<span class="device-timer-left" data-off-at="${escapeHtml(offAt)}">${timerLeftText(offAt)}</span>`;
}

setInterval(() => {
    document.querySelectorAll('.device-timer-left').forEach(span => {
        const text = timerLeftText(span.dataset.offAt);
        if (span.textContent !== text) span.textContent = text;
    });
    refreshTimerButtons();
}, 1000);

// The card's corner for plugs that track the energy they use and have "Show power draw on card" ticked (General
// settings; always on the Washer & Dryer card): what it draws now when over 1 W, else nothing.
// The watts come from their own check every few seconds (the device list leaves them out so cards don't redraw).
const POWER_BADGE_MS = 1000;  // plugs report every 1-5 s
const powerBadgeWatts = new Map();  // device -> watts at the last check

function energyBadge(device, always = false) {
    if (!device.measures_power || device.isGroup || (!always && Number(device.show_power) !== 1)) return '';
    // drawn in its final style straight away, so a card redrawn while it draws power doesn't flicker
    const watts = powerBadgeWatts.get(device.device);
    return `<span class="energy-badge${watts > 1 ? ' energy-badge-watts' : ''}" data-power-badge="${escapeHtml(device.device)}">${powerBadgeHtml(watts)}</span>`;
}

// Plugs in thermostat mode (heater, fan or AC, humidifier, dehumidifier) color their icon like the thermostat card:
// 'active' doing its job (on; a heater also drawing over HEATING_WATTS, so its own thermostat has it heating), 'ready'
// in Auto waiting for its sensor or on but not working, 'off' otherwise. Null for plugs without thermostat mode.
const HEATING_WATTS = 100;
const CLIMATE_ACTIVE_COLORS = { heat: '#dc2626', cool: '#2563eb', humidify: '#06b6d4', dehumidify: '#06b6d4' };
function climateIconState(id, powerState) {
    const climate = plugClimates[id];
    if (!climate) return null;
    const on = powerState === 'on';
    const working = climate.mode !== 'heat' || !powerBadgeWatts.has(id) || powerBadgeWatts.get(id) > HEATING_WATTS;
    if (on && working) return 'active';
    return on || climate.auto ? 'ready' : 'off';
}

// A device card's icon color: thermostat-mode plugs as above (their mode's color, white when ready, grey when off),
// a color light that's on the color it's showing (light_color, e.g. the TV backlights; api/govee.php goveeLightColor),
// others on or off. CSS variables so the dark theme can use brighter colors (white is the dark theme's text color).
// lightColor: the device's light_color when the caller has the full device row (else the last one known)
function deviceIconColor(id, online, powerState, lightColor) {
    if (!online) return 'var(--icon-offline)';
    const climate = climateIconState(id, powerState);
    if (climate === 'active') return CLIMATE_ACTIVE_COLORS[plugClimates[id].mode] || 'var(--icon-on)';
    if (climate === 'ready') return 'var(--d-text, #374151)';
    if (climate === 'off') return 'var(--icon-off)';
    if (powerState !== 'on') return 'var(--icon-off)';
    return vividLightColor(lightColor ?? deviceStates.get(id)?.light_color) || 'var(--icon-on)';
}

// A light's #rrggbb at full strength (its brightest channel at 255), so a dim or dark color still reads as its hue
function vividLightColor(hex) {
    const m = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex || '');
    if (!m) return null;
    const rgb = m.slice(1).map(h => parseInt(h, 16));
    const top = Math.max(...rgb);
    if (!top) return null;
    return `rgb(${rgb.map(v => Math.round(v * 255 / top)).join(', ')})`;
}

// Festive icons (styles.css): a device with the tree icon is a green tree with a glowing star and twinkling lights
// while it's on (the plain tree otherwise). Icons HomeIO draws itself (js/custom-icons.js: the floor lamp, the roof
// lights) are drawn lit while on and in the card's icon color while off.
const FESTIVE_TREE_HTML = `<span class="festive-tree" title="On">
    <i class="fa-solid fa-2x fa-tree"></i><i class="fa-solid fa-star festive-star"></i>${'<span class="festive-light"></span>'.repeat(6)}</span>`;

// The festive markup for a device's icon box, or null when it shows its ordinary icon
function festiveIconHtml(baseIcon, online, powerState, color) {
    const on = online && powerState === 'on';
    if (baseIcon === 'fa-tree' && on) return FESTIVE_TREE_HTML;
    if (isCustomIcon(baseIcon)) return customIconHtml(baseIcon, on, color);
    return null;
}

// Redraw a festive card's icon box as it goes on and off (left alone otherwise, so the twinkling doesn't restart).
// Returns false for cards without a festive icon.
function refreshFestiveIcon(card, id, online, powerState) {
    const box = card.querySelector('.device-icon');
    const base = box?.dataset.baseIcon;
    if (base !== 'fa-tree' && !isCustomIcon(base)) return false;
    const color = deviceIconColor(id, online, powerState);
    const key = online && powerState === 'on' ? 'on' : `off ${color}`;
    if (box.dataset.festive !== key) {
        box.innerHTML = festiveIconHtml(base, online, powerState, color) || `<i class="fa-solid fa-2x ${base}" style="color: ${color}"></i>`;
        box.dataset.festive = key;
    }
    return true;
}

// Thermostat-mode plugs doing their job show the thermostat card's animations (styles.css): a flickering flame for a
// heater, tiny falling snowflakes for a fan or AC. ICON_DEMO shows them whatever the state, to see what they look like
// (the flame on the thermostat card, snowfall on thermostat-mode plugs): set it back to false afterwards.
const ICON_DEMO = false;
const SNOWFALL_HTML = `<span class="thermostat-snow" title="Cooling">${'<i class="fas fa-snowflake"></i>'.repeat(6)}</span>`;
const FLAME_HTML = '<i class="fas fa-2x fa-fire-flame-curved thermostat-flame" title="Heating"></i>';
function climateAnimation(id, online, powerState) {
    const climate = plugClimates[id];
    if (!climate) return null;
    if (ICON_DEMO) return 'cool';
    if (!online || climateIconState(id, powerState) !== 'active') return null;
    return climate.mode === 'heat' || climate.mode === 'cool' ? climate.mode : null;
}

// What a thermostat-mode plug's icon box holds: its animation, or its icon (a thermometer following its state) in color
function climateIconInner(id, baseIcon, online, powerState, spins) {
    const kind = climateAnimation(id, online, powerState);
    if (kind) return `<span class="climate-anim" data-anim="${kind}">${kind === 'heat' ? FLAME_HTML : SNOWFALL_HTML}</span>`;
    // the thermostat's icons don't spin (a fan's own spin setting is for its own icon)
    return `<i class="fa-solid fa-2x ${deviceIconName(id, baseIcon, online, powerState)}" style="color: ${deviceIconColor(id, online, powerState)}"></i>`;
}

// Redraw one card's icon box for its state; a running animation is left alone so it doesn't restart
function refreshClimateIcon(card, id, online, powerState) {
    const box = card.querySelector('.device-icon');
    if (!box || !box.dataset.baseIcon) return;
    const kind = climateAnimation(id, online, powerState) || '';
    if (kind && kind === (box.querySelector('.climate-anim')?.dataset.anim || '')) return;
    box.innerHTML = climateIconInner(id, box.dataset.baseIcon, online, powerState, card.dataset.spin === '1');
}

// Redraw the icons of thermostat-mode plugs (they depend on Auto and on what the plug draws)
function refreshClimateIcons() {
    Object.keys(plugClimates).forEach(id => {
        const state = deviceStates.get(id);
        if (!state) return;
        document.querySelectorAll(`[id="device-${CSS.escape(id)}"]:not([data-group-id])`).forEach(card => {
            refreshClimateIcon(card, id, !!state.online, state.preferredPowerState);
        });
        refreshPlugThermostats(id);  // "Heating" follows the watts too
    });
}

function powerBadgeHtml(watts) {
    if (watts > 1) return `${watts < 10 ? watts.toFixed(1) : Math.round(watts)} W`;
    return '';
}

// Power readings ({watts: {device: W}}): pushed as they change by the live connection (js/api-secure.js), or
// fetched every POWER_BADGE_MS while it isn't connected
function applyPowerWatts(watts) {
    powerBadgeWatts.clear();
    Object.entries(watts || {}).forEach(([id, value]) => powerBadgeWatts.set(id, Number(value)));
    document.querySelectorAll('[data-power-badge]').forEach(badge => {
        const html = powerBadgeHtml(powerBadgeWatts.get(badge.dataset.powerBadge));
        if (badge.innerHTML !== html) badge.innerHTML = html;
        badge.classList.toggle('energy-badge-watts', powerBadgeWatts.get(badge.dataset.powerBadge) > 1);
    });
    // A heater plug's icon shows whether it's drawing heating power (climateIconState)
    if (Object.keys(plugClimates).some(id => plugClimates[id]?.mode === 'heat')) refreshClimateIcons();
    refreshFlameIcons();  // flame icons flicker while their device draws power
}

(function startPowerBadges() {
    if (typeof liveHandlers !== 'undefined') liveHandlers.power = body => applyPowerWatts(body.update?.watts);
    async function check() {
        if (typeof liveEventsOpen === 'function' && liveEventsOpen()) return;
        // Needed for badges on show, and for heater plugs (their icon shows when they draw heating power) shown or not
        const heaters = Object.keys(plugClimates).filter(id => plugClimates[id]?.mode === 'heat');
        const flames = FLAME_ICONS.some(icon => document.querySelector(`.device-icon[data-base-icon="${icon}"]`));
        if (document.hidden || (!document.querySelector('[data-power-badge]') && !heaters.length && !flames)) return;
        try {
            const response = await apiFetch('power-now');
            if (response.success) applyPowerWatts(response.watts);
        } catch (error) {
            console.error('Power badge check error:', error);
        }
    }
    setInterval(check, POWER_BADGE_MS);
    setTimeout(check, 1500);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
})();

// "45 min", "1 h 5 min"
function formatApplianceMinutes(minutes) {
    minutes = Math.max(0, Math.round(minutes));
    if (minutes < 60) return `${minutes} min`;
    return `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`;
}

// How long ago, in the unit that fits: "just now", "12 min ago", "5 h ago", "3 days ago"
function formatAgo(minutes) {
    minutes = Math.max(0, minutes);
    if (minutes < 1) return 'just now';
    if (Math.round(minutes) < 60) return `${Math.round(minutes)} min ago`;
    const hours = Math.round(minutes / 60);
    if (hours < 24) return `${hours} h ago`;
    const days = Math.round(minutes / 1440);
    return `${days} day${days === 1 ? '' : 's'} ago`;
}

// "45 s", "2 min 5 s": a sump pump run's length
function formatRunSeconds(seconds) {
    seconds = Math.max(0, Math.round(seconds));
    if (seconds < 60) return `${seconds} s`;
    const minutes = Math.floor(seconds / 60);
    return `${formatApplianceMinutes(minutes)}${seconds % 60 ? ` ${seconds % 60} s` : ''}`;
}

// A sump pump's status: pumping (for how long), or when it last ran and for how long
function pumpStatus(appliance, online) {
    if (!online) return { state: 'offline', text: 'Offline', detail: '' };
    const sinceSeconds = value => (Date.now() - parseLocalTimestamp(value).getTime()) / 1000;
    if (appliance.state === 'running' && appliance.since) {
        return { state: 'running', text: 'Pumping', detail: formatRunSeconds(sinceSeconds(appliance.since)) };
    }
    const last = appliance.last_cycle;
    if (!last) return { state: 'idle', text: 'Idle', detail: 'no runs yet' };
    const ago = sinceSeconds(last.ended_at) / 60;
    return { state: 'idle', text: 'Idle',
        detail: `last ran ${formatAgo(ago)} for ${formatRunSeconds(last.seconds ?? last.minutes * 60)}` };
}

// A dehumidifier's status: drying (the compressor on), its fan only, or standing by (nothing drawing: the room is dry
// enough, or its tank is full), with how long, or since it last dried
function dehumidifierStatus(appliance, online, plugOn) {
    if (!online) return { state: 'offline', text: 'Offline', detail: '' };
    if (!plugOn) return { state: 'off', text: 'Off', detail: '' };
    const minutesSince = value => (Date.now() - parseLocalTimestamp(value).getTime()) / 60000;
    if (appliance.drying_since) return { state: 'drying', text: 'Drying', detail: formatApplianceMinutes(minutesSince(appliance.drying_since)) };
    if (appliance.state === 'running' && appliance.since) return { state: 'fan', text: 'Fan', detail: formatApplianceMinutes(minutesSince(appliance.since)) };
    const last = appliance.last_drying;
    return { state: 'standby', text: 'Standby', detail: last ? `dried ${formatAgo(minutesSince(last.ended_at))}` : '' };
}

// The refrigerator's status: cooling (its compressor), heating (the pad that keeps the drinks from freezing), or idle, with
// how long, or which it did last and when (shared/power.php updateFridgeState)
function fridgeStatus(appliance, online, plugOn) {
    if (!online) return { state: 'offline', text: 'Offline', detail: '' };
    if (!plugOn) return { state: 'off', text: 'Off', detail: '' };
    const minutesSince = value => (Date.now() - parseLocalTimestamp(value).getTime()) / 60000;
    if (['cooling', 'heating'].includes(appliance.state) && appliance.since) {
        return { state: appliance.state, text: appliance.state === 'cooling' ? 'Cooling' : 'Heating', detail: formatApplianceMinutes(minutesSince(appliance.since)) };
    }
    const [mode, ended] = Object.entries(appliance.last_modes || {}).sort((a, b) => b[1].localeCompare(a[1]))[0] || [];
    return { state: 'idle', text: 'Idle', detail: mode ? `${mode === 'cooling' ? 'cooled' : 'heated'} ${formatAgo(minutesSince(ended))}` : '' };
}

// Its minutes kept current on the card between dashboard updates
const fridgeCards = new Map();  // device -> what fridgeStatus takes
setInterval(() => {
    fridgeCards.forEach((args, id) => {
        const status = fridgeStatus(...args);
        const text = status.detail ? `${status.text} · ${status.detail}` : status.text;
        document.querySelectorAll(`[id="device-${CSS.escape(id)}"] .device-status`).forEach(el => {
            const node = [...el.childNodes].find(n => n.nodeType === Node.TEXT_NODE && n.textContent.trim());
            if (node && node.textContent.trim() !== text) node.textContent = text;
        });
    });
}, 5000);

// The last 24 hours on a sump pump's or dehumidifier's card (shared/power.php applianceDayStats), or '' for others:
// each figure its own item, spread across the row
function applianceDayStatsHtml(appliance) {
    const stats = appliance?.day_stats;
    if (!stats) return '';
    const item = (value, label) => `<span class="day-stat"><strong>${value}</strong> ${label}</span>`;
    if (appliance.type === 'fridge') {
        return `<span class="day-stats-span">${stats.hours < 24 ? stats.hours : 24} h</span>`
            + item(formatApplianceMinutes(stats.cooling), 'cooling') + item(formatApplianceMinutes(stats.heating), 'heating');
    }
    if (appliance.type === 'dehumidifier') {
        const span = `<span class="day-stats-span">${stats.hours < 24 ? stats.hours : 24} h</span>`;
        return span + item(formatApplianceMinutes(stats.drying_minutes), 'drying')
            + item(Math.round(stats.drying_minutes / stats.hours), 'min/h');
    }
    // A sump pump: its runs in the last hour, then average runs per 24 hours over the last 24 hours, 7 and 30 days; each
    // with an arrow for how it compares with the period before (up: running more often; down: less; level: about the same)
    const rate = value => Number(value) >= 10 ? Math.round(value) : Number(value).toFixed(1);
    const perDay = key => stats.per_day?.[key] ?? (stats.per_hour?.[key] ?? 0) * 24;  // per_hour: before per_day
    const arrow = key => {
        const trend = stats.trend?.[key];
        if (!trend) return '';
        const [icon, title] = { up: ['fa-arrow-trend-up', 'More often than the period before'],
                                down: ['fa-arrow-trend-down', 'Less often than the period before'],
                                steady: ['fa-arrow-right', 'About the same as the period before'] }[trend];
        return ` <i class="fas ${icon} pump-trend ${trend}" title="${title}"></i>`;
    };
    const lastHour = stats.last_hour ?? Math.round((stats.per_hour?.['1'] ?? 0));
    return `<span class="day-stats-span">runs</span>`
        + item(`${lastHour}${arrow('1')}`, '<small>last h</small>')
        + [['24', '/day 24 h'], ['168', '/day 7 d'], ['720', '/day 30 d']]
            .map(([key, label]) => item(`${rate(perDay(key))}${arrow(key)}`, `<small>${label}</small>`)).join('');
}

// { state: 'running' | 'door' | 'done' | 'idle' | 'plug-off' | 'offline', text, detail, left }: a word and a short second
// line, to fit half a card, and while running about how long is left (a third line, or '')
function applianceCardStatus(appliance, online, plugOn) {
    if (appliance.type === 'pump') return pumpStatus(appliance, online);
    if (!online) return { state: 'offline', text: 'Offline', detail: '' };
    if (!plugOn) return { state: 'plug-off', text: 'Plug off', detail: 'Tap to turn on' };
    const minutesSinceTime = value => (Date.now() - parseLocalTimestamp(value).getTime()) / 60000;
    // Door open: only its light draws power (sensed on the server)
    if (appliance.door_since) {
        return { state: 'door', text: 'Door open',
            detail: appliance.state === 'running' ? 'Load paused' : formatApplianceMinutes(minutesSinceTime(appliance.door_since)) };
    }
    if (appliance.state === 'running' && appliance.since) {
        // With a typical load length from past loads: about how long is left (once past it, just how long so far)
        const ran = minutesSinceTime(appliance.since);
        const left = appliance.typical_minutes ? Math.round(appliance.typical_minutes - ran) : null;
        return { state: 'running', text: 'Running', detail: formatApplianceMinutes(ran),
            left: left !== null && left >= 1 ? `~${formatApplianceMinutes(left)} left` : '' };
    }
    const last = appliance.last_cycle;
    if (last) {
        const ago = minutesSinceTime(last.ended_at);
        // "Done" while the clothes are presumably still in it; once unloaded (the dryer started, the door opened), idle
        const doneHours = appliance.senses_unload ? APPLIANCE_DONE_SENSED_HOURS : APPLIANCE_DONE_HOURS;
        if (ago < doneHours * 60 && !appliance.unloaded) {
            return { state: 'done', text: 'Done', detail: ago < 1 ? 'Just now' : formatAgo(ago) };
        }
        return { state: 'idle', text: 'Idle', detail: `Last ran\n${formatAgo(ago)}` };  // two lines: the half is too narrow on phones
    }
    return { state: 'idle', text: 'Idle', detail: '' };
}

// Keep "Running · 32 min" and "Done · 5 min ago" current between dashboard updates
function refreshApplianceCards() {
    document.querySelectorAll('.laundry-half[data-appliance]').forEach(half => {
        let appliance;
        try { appliance = JSON.parse(half.dataset.appliance); } catch (e) { return; }
        const status = applianceCardStatus(appliance, half.dataset.online === '1', half.dataset.plugOn === '1');
        half.querySelector('.laundry-state').textContent = status.text;
        half.querySelector('.laundry-detail').textContent = status.detail;
        const left = half.querySelector('.laundry-left');
        left.textContent = status.left || '';
        left.hidden = !status.left;
        half.className = half.className.replace(/\bappliance-(running|door|done|idle|plug-off|offline)\b/, `appliance-${status.state}`);
    });
}
setInterval(refreshApplianceCards, 1000);

// A washer's or dryer's plug card animates its icon by the machine's state, like the Washer & Dryer card
// (styles.css appliance-running / done / door)
function applianceIconClass(device, online, powerState) {
    const appliance = device.appliance;
    if (!device.isGroup && appliance?.type === 'pump') {
        return online && appliance.state === 'running' ? ' appliance-pumping' : '';
    }
    if (!device.isGroup && appliance?.type === 'dehumidifier') {
        const state = dehumidifierStatus(appliance, online, powerState === 'on').state;
        return state === 'drying' || state === 'fan' ? ` appliance-${state}` : '';
    }
    if (!device.isGroup && appliance?.type === 'fridge') {
        const state = fridgeStatus(appliance, online, powerState === 'on').state;
        return state === 'cooling' || state === 'heating' ? ` appliance-${state}` : '';
    }
    if (device.isGroup || !appliance || !['washer', 'dryer'].includes(appliance.type)) return '';
    return ` appliance-${applianceCardStatus(appliance, online, powerState === 'on').state}`;
}

function offlineText(device) {
    return device?.waiting ? 'Offline · change saved' : 'Offline';
}

function createDeviceCard(device, roomName = null) {
    const isOnline = device.online ?? false;
    const deviceClass = isOnline ? 'device-online' : 'device-offline';
    const preferredPowerState = device.preferredPowerState || 'off';
    const preferredBrightness = device.preferredBrightness;
    const icon = getDeviceIcon(device, isOnline && preferredPowerState === 'on');
    const supportedCmds = JSON.parse(device.supportCmds || '[]') || [];
    
    const displayName = getDisplayName(
        device.isGroup ? device.device_name : (device.preferredName || device.device_name),
        roomName
    );
                    
    // A plug in thermostat mode: a card like the Sensi thermostat's (js/plug-thermostat.js)
    const plugThermostat = !device.isGroup && !device.power_lock && Boolean(plugClimates[device.device]);
    let controlButtons = '';
    if (plugThermostat) {
        controlButtons = `
            <div class="device-controls device-controls-power plug-thermostat-controls">${plugThermostatControlsHtml(device.device, Boolean(isOnline), preferredPowerState)}</div>`;
    } else if (device.power_lock === 'lock_off' && !device.isGroup) {
        // Locked off (shared/device_commands.php): nothing can switch it on; unlocking asks for a code or passkey
        controlButtons = `
            <div class="device-controls device-controls-locked">
                <span class="locked-note locked-off-note"><i class="fas fa-lock"></i> Locked off</span>
                <button data-onclick="unlockDevice('${device.device}', this)" class="btn"><i class="fas fa-lock-open"></i>&nbsp;Unlock</button>
            </div>`;
    } else if (device.power_lock && !device.isGroup) {
        // Set to stay on: no Off button. A light can still change brightness; one found off can be switched on.
        const note = device.power_lock === 'keep_on' ? 'Kept on' : 'Locked on';
        if (preferredPowerState === 'off') {
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    <button data-onclick="sendCommand('device', '${device.device}', 'turn', 'on')" class="btn" data-power="on">
                        <i class="fas fa-lock"></i>&nbsp;Turn on</button>
                </div>`;
        } else if (supportedCmds.includes('brightness')) {
            const activePreset = nearestPreset(preferredBrightness, [device.low, device.medium, device.high].map(Number));
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    ${[['low', 'Low'], ['medium', 'Medium'], ['high', 'High']].map(([level, label]) => `
                    <button data-onclick="sendCommand('device', '${device.device}', 'brightness', ${device[level]})"
                            class="btn ${activePreset === Number(device[level]) ? 'active' : ''}"
                            data-brightness="${device[level]}" data-level="${level}">${label}</button>`).join('')}
                </div>`;
        } else if (isOnline && applianceDayStatsHtml(device.appliance)) {
            // A sump pump, dehumidifier or refrigerator kept on: its last 24 hours instead of "Kept on"
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    <span class="locked-note appliance-day-stats" title="${note}: the last 24 hours">${applianceDayStatsHtml(device.appliance)}</span>
                </div>`;
        } else {
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    <span class="locked-note"><i class="fas fa-lock"></i> ${note}</span>
                </div>`;
        }
    } else {  // offline too: a device that's back but not seen yet still gets the command (offlineCommandCheck)
        if (supportedCmds.includes('brightness')) {
            const activePreset = preferredPowerState === 'on'
                ? nearestPreset(preferredBrightness, [device.low, device.medium, device.high].map(Number))
                : null;
            controlButtons = `
                <div class="device-controls">
                    <button data-onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'off')" 
                            class="btn ${preferredPowerState === 'off' ? 'active' : ''}"
                            data-power="off">Off</button>
                    <button data-onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'brightness', ${device.low})" 
                            class="btn ${activePreset === Number(device.low) ? 'active' : ''}"
                            data-brightness="${device.low}" data-level="low">Low</button>
                    <button data-onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'brightness', ${device.medium})" 
                            class="btn ${activePreset === Number(device.medium) ? 'active' : ''}"
                            data-brightness="${device.medium}" data-level="medium">Medium</button>
                    <button data-onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'brightness', ${device.high})" 
                            class="btn ${activePreset === Number(device.high) ? 'active' : ''}"
                            data-brightness="${device.high}" data-level="high">High</button>
                </div>`;
        } else {
            controlButtons = `
                <div class="device-controls device-controls-power">
                    <button data-onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'off')"
                            class="btn ${preferredPowerState === 'off' ? 'active' : ''}"
                            data-power="off">Off</button>
                    <button data-onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'on')"
                            class="btn ${preferredPowerState === 'on' ? 'active' : ''}"
                            data-power="on">On</button>
                </div>`;
        }
    }

    if (device.ac && !device.isGroup) controlButtons = acControlsHtml(device);  // an air conditioner (LG)

    let statusText = '';
    if (device.ac && !device.isGroup) {
        statusText = isOnline ? acStatusText(device) : offlineText(device);
    } else if (device.appliance?.type === 'pump' && !device.isGroup) {
        // A sump pump plug says what the pump is doing, not just that the plug is on
        const status = pumpStatus(device.appliance, isOnline);
        statusText = status.detail ? `${status.text} · ${status.detail}` : status.text;
    } else if (device.appliance?.type === 'fridge' && !device.isGroup) {
        const status = fridgeStatus(device.appliance, isOnline, preferredPowerState === 'on');
        fridgeCards.set(String(device.device), [device.appliance, isOnline, preferredPowerState === 'on']);
        statusText = status.detail ? `${status.text} · ${status.detail}` : status.text;
    } else if (device.appliance?.type === 'dehumidifier' && !device.isGroup) {
        // What the dehumidifier is doing: drying, fan only, or standing by
        const status = dehumidifierStatus(device.appliance, isOnline, preferredPowerState === 'on');
        statusText = status.detail ? `${status.text} · ${status.detail}` : status.text;
    } else if (!isOnline) {
        statusText = offlineText(device);
    } else if (preferredPowerState === 'off') {
        statusText = 'Off';
    } else if (supportedCmds.includes('brightness') && preferredBrightness) {
        statusText = `Brightness: ${preferredBrightness}%`;
    } else if (preferredPowerState === 'on') {
        statusText = 'On';
    }

    const iconColor = device.isGroup
        ? (isOnline ? (preferredPowerState === 'on' ? 'var(--icon-on)' : 'var(--icon-off)') : 'var(--icon-offline)')
        : deviceIconColor(device.device, isOnline, preferredPowerState, device.light_color);

    const deviceId = device.device;
    return `
        <div id="device-${deviceId}" 
            class="device-card ${deviceClass}${device.ac && !device.isGroup ? ' device-card-ac' : ''}${plugThermostat ? ' thermostat-card' : ''}" 
            data-supported-cmds='${device.supportCmds}'
            data-spin="${iconSpinsWhenOn(device) ? 1 : 0}"
            data-model="${device.model}"
            data-full-device-name="${device.device_name}"
            ${device.isGroup ? `data-group-id="${device.device}"` : ''}
            data-full-group-name="${device.isGroup ? device.device_name : ''}">
            ${energyBadge(device)}
            <div class="device-info">
                <div class="device-icon${applianceIconClass(device, isOnline, preferredPowerState)}${!device.isGroup && chargingIcon(device.device, deviceBaseIcon(device), isOnline, preferredPowerState) ? ' icon-charging' : ''}" data-base-icon="${escapeHtml(deviceBaseIcon(device))}">
                    ${!device.isGroup && plugClimates[device.device]
                        ? climateIconInner(device.device, deviceBaseIcon(device), isOnline, preferredPowerState, iconSpinsWhenOn(device))
                        : festiveIconHtml(deviceBaseIcon(device), isOnline, preferredPowerState, iconColor)
                        ? festiveIconHtml(deviceBaseIcon(device), isOnline, preferredPowerState, iconColor)
                        : `<i class="${icon}" style="color: ${iconColor}"></i>`}
                </div>
                <div class="device-details">
                    <h3>${displayName}</h3>
                    <p class="device-status">
                        ${plugThermostat ? `<span class="plug-status">${plugThermostatStatus(device.device, Boolean(isOnline), preferredPowerState)}</span>`
                            : statusText + (preferredPowerState !== 'off' && isOnline ? deviceTimerHtml(device.isGroup ? 'group' : 'device', device.device) : '')}${device.isGroup ? '' : (device.ac ? acReadingHtml(device) : climateReadingHtml(device.device))}
                    </p>
                </div>
                <button data-onclick="showConfigMenu('${deviceId}')" class="config-btn">
                    <i class="fas fa-xl fa-cog"></i>
                </button>
            </div>
            ${controlButtons}
        </div>
    `;
}

// ---- Air conditioners (LG ThinQ, shared/lg.php; Midea, shared/midea.php): mode buttons (Off, Cool), then the temperature it
// cools to and the fan speed (Low, Med, High, and Auto where the unit has it). Changes go to the unit through the command queue ('ac'); the card shows them at once.
const AC_MODES = [['COOL', 'Cool']];
const AC_MODE_NAMES = { ENERGY_SAVING: 'Eco', AIR_DRY: 'Dry', AUTO: 'Auto', FAN: 'Fan' };  // modes set elsewhere (an app, the remote) still read right on the card
const AC_FANS = [['LOW', 'Low'], ['MID', 'Med'], ['HIGH', 'High'], ['AUTO', 'Auto']];  // LG's window unit has no Auto fan
const acPending = {};   // device -> {target, timer}: + and − presses gathered before sending

function acStatusText(device) {
    const ac = device.ac;
    if ((device.preferredPowerState || device.powerState) !== 'on') return 'Off';
    const mode = AC_MODES.find(([key]) => key === ac.mode)?.[1] || AC_MODE_NAMES[ac.mode] || 'On';
    const fan = AC_FANS.find(([key]) => key === ac.fan)?.[1]?.toLowerCase();
    return `${mode}${ac.mode !== 'FAN' && ac.target_f ? ` to ${tempText(ac.target_f)}` : ''}${fan ? ` · fan ${fan}` : ''}`;
}

// The room temperature the unit measures, on the right like a heater's sensor reading
function acReadingHtml(device) {
    const t = device.ac?.current_f;
    if (t === null || t === undefined || !device.online) return '';
    const name = `${device.preferredName || device.device_name || 'Air conditioner'}`;
    return `<button type="button" class="card-climate-reading" data-mac="${escapeHtml(device.ac.sensor || '')}" data-name="${escapeHtml(name)}"
                title="Room temperature at the unit: history" data-onclick="event.stopPropagation(); showRoomReadingHistory(this.dataset.mac, this.dataset.name)"><span${comfortColorStyle(t)}>${tempText(t)}</span></button>`;
}

function acControlsHtml(device) {
    const id = escapeHtml(device.device);
    const on = (device.preferredPowerState || device.powerState) === 'on';
    const ac = device.ac;
    const target = acPending[device.device]?.target ?? ac.target_f;
    return `
        <div class="device-controls ac-modes">
            <button data-onclick="sendCommand('device', '${id}', 'turn', 'off')" class="btn ${on ? '' : 'active'}" data-power="off">Off</button>
            ${AC_MODES.map(([key, label]) => `
            <button data-onclick="sendAcCommand('${id}', { mode: '${key}' })" class="btn ${on && ac.mode === key ? 'active' : ''}">${label}</button>`).join('')}
        </div>
        <div class="device-controls ac-settings${on ? '' : ' ac-off'}">
            <button data-onclick="stepAcTarget('${id}', -1)" class="btn" ${on && ac.mode !== 'FAN' ? '' : 'disabled'} aria-label="Cooler">−</button>
            <span class="ac-target" data-ac-target="${id}">${target ? tempText(target) : '—'}</span>
            <button data-onclick="stepAcTarget('${id}', 1)" class="btn" ${on && ac.mode !== 'FAN' ? '' : 'disabled'} aria-label="Warmer">+</button>
            ${AC_FANS.filter(([key]) => !(key === 'AUTO' && device.brand === 'lg')).map(([key, label]) => `
            <button data-onclick="sendAcCommand('${id}', { fan: '${key}' })" class="btn ${on && ac.fan === key ? 'active' : ''}" ${on ? '' : 'disabled'}>${label}</button>`).join('')}
        </div>`;
}

async function sendAcCommand(id, change) {
    const device = deviceStates.get(id);
    const check = offlineCommandCheck(id);
    try {
        const response = await apiFetch('queue-command', { method: 'POST', body: JSON.stringify({ type: 'device', id, command: 'ac', value: change }) });
        if (!response.success) throw new Error(response.error || 'Not sent');
        check();
        // Shown straight away; the unit's own report follows within a couple of seconds
        document.querySelectorAll(`#device-${CSS.escape(id)}`).forEach(card => {
            if (change.mode) {
                card.querySelectorAll('.ac-modes .btn').forEach(b => b.classList.toggle('active', b.getAttribute('data-onclick')?.includes(`'${change.mode}'`)));
                card.querySelectorAll('.ac-settings .btn').forEach(b => { b.disabled = false; });
            }
            if (change.fan) card.querySelectorAll('.ac-settings .btn').forEach(b => {
                if (b.getAttribute('data-onclick')?.includes('fan:')) b.classList.toggle('active', b.getAttribute('data-onclick').includes(`'${change.fan}'`));
            });
        });
        if (device && change.mode) deviceStates.set(id, { ...device, preferredPowerState: 'on' });
    } catch (error) {
        showError('Air conditioner: ' + error.message);
    }
}

// − and + change the shown temperature at once; the new temperature is sent once the presses stop
function stepAcTarget(id, step) {
    const span = document.querySelector(`[data-ac-target="${CSS.escape(id)}"]`);
    const now = acPending[id]?.target ?? parseInt(span?.textContent, 10);
    if (!Number.isFinite(now)) return;
    const target = Math.max(60, Math.min(86, now + step));
    clearTimeout(acPending[id]?.timer);
    acPending[id] = { target, timer: setTimeout(() => {
        sendAcCommand(id, { target });
        setTimeout(() => { if (acPending[id]?.target === target) delete acPending[id]; }, 8000);  // until the unit reports it
    }, 700) };
    document.querySelectorAll(`[data-ac-target="${CSS.escape(id)}"]`).forEach(el => { el.textContent = tempText(target); });
}

function updateDeviceUI(deviceId, state, targetElement = null) {
    // Use the provided targetElement if given, otherwise find it by ID
    const deviceElement = targetElement || document.getElementById(`device-${deviceId}`);
    if (!deviceElement) return;

    const device = {...deviceStates.get(deviceId), ...state};
    const supportedCmds = JSON.parse(deviceElement.dataset.supportedCmds || '[]') || [];  // 'null' when the DB value is NULL
    
    const iconElement = deviceElement.querySelector('.device-icon i');
    if (plugClimates[deviceId] && !deviceElement.dataset.groupId) {
        refreshClimateIcon(deviceElement, deviceId, !!device.online, device.preferredPowerState);  // icon or animation
        if (deviceElement.querySelector('.plug-thermostat-controls')) {
            refreshPlugThermostat(deviceElement, deviceId, !!device.online, device.preferredPowerState);  // the rest of its card
            return;
        }
    } else if (refreshFestiveIcon(deviceElement, deviceId, !!device.online, device.preferredPowerState)) {
        // a tree: festive while on
    } else if (iconElement) {
        const iconColor = deviceIconColor(deviceId, !!device.online, device.preferredPowerState, device.light_color);
        iconElement.style.color = iconColor;
        // Icons set to spin (fans by default) spin only while online and on
        iconElement.classList.toggle('fa-spin',
            deviceElement.dataset.spin === '1' && !!device.online && device.preferredPowerState === 'on');
        iconElement.classList.toggle('thermostat-flame',  // a flame icon: flickering while it draws power
            flameIconBurning(deviceId, deviceElement.querySelector('.device-icon')?.dataset.baseIcon, device.online, device.preferredPowerState));
    }

    const statusElement = deviceElement.querySelector('.device-status');
    if (statusElement) {
        let statusText = '';
        if (!device.online) {
            statusText = offlineText(device);
        } else if (device.preferredPowerState === 'off') {
            statusText = 'Off';
        } else if (supportedCmds.includes('brightness') && device.preferredBrightness) {
            statusText = `Brightness: ${device.preferredBrightness}%`;
        } else if (device.preferredPowerState === 'on') {
            statusText = 'On';
        }
        statusElement.textContent = statusText;
        if (device.online && device.preferredPowerState !== 'off') {
            statusElement.insertAdjacentHTML('beforeend',
                deviceTimerHtml(deviceElement.dataset.groupId ? 'group' : 'device', deviceElement.dataset.groupId || deviceId));
        }
        if (!deviceElement.dataset.groupId) statusElement.insertAdjacentHTML('beforeend', climateReadingHtml(deviceId));
    }

    const buttons = deviceElement.querySelectorAll('.device-controls .btn');
    const presets = [...buttons].filter(b => b.dataset.brightness).map(b => parseInt(b.dataset.brightness));
    const activePreset = device.preferredPowerState === 'on' && presets.length
        ? nearestPreset(device.preferredBrightness, presets)
        : null;
    buttons.forEach(button => {
        if (supportedCmds.includes('brightness')) {
            if (button.textContent === 'Off') {
                button.classList.toggle('active', device.preferredPowerState === 'off');
            } else {
                const brightnessValue = parseInt(button.dataset.brightness);
                button.classList.toggle('active', brightnessValue === activePreset);
            }
        } else if (button.dataset.power) {
            button.classList.toggle('active', button.dataset.power === (device.preferredPowerState || 'off'));
        }
    });
}

// Tapping a device, group or thermostat card opens its settings (what its gear button does; phones hide the gear).
// Taps on the card's own controls (its buttons, a Washer & Dryer half, anything interactive) do their own thing;
// camera cards open full screen instead (they have no settings button).
(function setupTapToConfig() {
    const interactive = 'button, a, input, select, textarea, label, [role="button"], .device-controls';
    document.addEventListener('click', event => {
        const card = event.target.closest('.device-card');
        if (!card || event.target.closest(interactive)) return;
        const configButton = card.querySelector('.config-btn');
        if (configButton) configButton.click();
    });
})();

// Press and hold on a card whose halves take the tap themselves (Washer & Dryer, Refrigerator) opens its settings on a
// touch screen, where its gear is hidden. Scrolling cancels it, and the tap that ends it doesn't also open anything.
(function setupHoldToConfig() {
    const HOLD_MS = 500;
    const heldCard = event => event.target.closest?.('.laundry-card');
    let hold = null;
    let skipClick = false;
    const cancel = () => {
        clearTimeout(hold?.timer);
        hold = null;
    };
    document.addEventListener('pointerdown', event => {
        cancel();
        skipClick = false;  // a new press: nothing left over from the last hold
        const card = heldCard(event);
        if (!card || event.pointerType === 'mouse' || !event.isPrimary) return;
        const id = card.id;
        hold = { x: event.clientX, y: event.clientY, timer: setTimeout(() => {
            hold = null;
            skipClick = true;
            navigator.vibrate?.(30);
            document.querySelector(`#${id} .config-btn`)?.click();  // (the card may have been redrawn meanwhile)
        }, HOLD_MS) };
    });
    document.addEventListener('pointermove', event => {
        if (hold && Math.hypot(event.clientX - hold.x, event.clientY - hold.y) > 10) cancel();
    });
    ['pointerup', 'pointercancel'].forEach(type => document.addEventListener(type, () => {
        cancel();
        if (skipClick) setTimeout(() => { skipClick = false; }, 400);  // that tap may never come
    }));
    // A phone's own menu for a hold
    document.addEventListener('contextmenu', event => {
        if ((hold || skipClick) && event.pointerType !== 'mouse') event.preventDefault();
    });
    window.addEventListener('click', event => {
        if (!skipClick || !event.isTrusted) return;  // (the gear's own click above isn't a person's)
        skipClick = false;
        event.stopPropagation();
        event.preventDefault();
    }, true);
})();

// A device locked off (Unlock on its card): back to Normal. The server wants a code or passkey proven just now
// (api-proxy.php), so this asks "Confirm it's you" (js/reauth.js via apiFetch) and then unlocks.
async function unlockDevice(deviceId, button) {
    if (button) button.disabled = true;
    try {
        const response = await apiFetch('update-device-config', { method: 'POST', body: JSON.stringify({ device: deviceId, power_lock: '' }) });
        if (!response?.success) throw new Error(response?.error || 'Not unlocked');
        if (typeof checkForUpdates === 'function') await checkForUpdates();
    } catch (error) {
        showError(error.message);
        if (button) button.disabled = false;
    }
}

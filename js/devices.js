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

// A thermometer icon on a heater or fan/AC plug in thermostat mode follows the thermostat card: an up arrow while
// heating, a down arrow while cooling, a plain thermometer otherwise. Any other icon stays as it is.
function deviceIconName(id, baseIcon, online, powerState) {
    const climate = typeof plugClimates !== 'undefined' ? plugClimates[id] : null;
    if (!climate || !/^fa-temperature-/.test(baseIcon) || (climate.mode !== 'heat' && climate.mode !== 'cool')) return baseIcon;
    return online && climateIconState(id, powerState) === 'active'
        ? (climate.mode === 'heat' ? 'fa-temperature-arrow-up' : 'fa-temperature-arrow-down') : 'fa-temperature-half';
}

function getDeviceIcon(device, isOn = false) {
    const icon = deviceIconName(device.device, deviceBaseIcon(device), device.online, device.preferredPowerState);
    return `fa-solid fa-2x ${icon}${isOn && iconSpinsWhenOn(device) ? ' fa-spin' : ''}`;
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
                preferredPowerState: device.preferredPowerState || 'off',
                preferredBrightness: device.preferredBrightness,
                brand: device.brand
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
    
            deviceStates.set(group.id, {
                online: groupDevice.online,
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
        supportCmds: primary.supportCmds,
        preferredPowerState: primary.preferredPowerState || 'off',
        preferredBrightness: primary.preferredBrightness,
        low: primary.low,
        medium: primary.medium,
        high: primary.high,
        brand: primary.brand,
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
const APPLIANCE_DONE_HOURS = 3;  // "Done 12 min ago" this long after a cycle, then plain "Idle"

// Timers running (shared/timers.php), "device:<id>" / "group:<id>" -> off time, from the dashboard data: a card that's
// on shows "· off in 42 min" after its state, counted down here
let deviceTimers = {};
let plugClimates = {};  // plugs in thermostat mode (shared/climate.php): device -> {mode, measure, low, high, value}

function setDeviceTimers(timers, climates) {
    deviceTimers = timers || {};
    plugClimates = climates || {};
    refreshClimateReadings();
    refreshClimateIcons();
    refreshTimerButtons();
}

function refreshTimerButtons() {
    document.querySelectorAll('.device-controls .btn[data-timer]').forEach(button => {
        const id = button.closest('.device-card').id.slice('device-'.length);
        const html = timerButtonText(id);
        if (button.innerHTML !== html) button.innerHTML = html;
        button.classList.toggle('active', Boolean(deviceTimers[`device:${id}`]));
    });
}

// A plug with thermostat mode shows its sensor's reading on the right of its card, the one it switches on large and
// the other (humidity beside a temperature, or the reverse) smaller next to it; a temperature takes its comfort zone's
// color and humidity its distance from ideal (js/comfort-zones.js); tapping it opens that sensor's history
// (the same popup as a room's reading)
function climateReadingHtml(id) {
    const climate = plugClimates[id];
    if (!climate?.sensor || climate.value === null || climate.value === undefined) return '';
    const unit = climate.measure === 'humidity' ? '%' : '°';
    const name = climate.sensor_name || 'Sensor';
    const otherValue = climate.measure === 'humidity' ? climate.temp : climate.humidity;
    const other = otherValue === null || otherValue === undefined ? ''
        : `<small class="card-climate-other"${climate.measure === 'humidity' ? comfortColorStyle(otherValue) : humidityColorStyle(otherValue)}>${Math.round(otherValue)}${climate.measure === 'humidity' ? '°' : '%'}</small>`;
    return `<button type="button" class="card-climate-reading${climate.stale ? ' stale' : ''}" data-mac="${escapeHtml(climate.sensor)}"
                data-name="${escapeHtml(name)}" title="${escapeHtml(climate.stale ? `${name} isn't updating: Auto keeps it off` : `${name} history`)}"
                onclick="showRoomReadingHistory(this.dataset.mac, this.dataset.name)"><span${climate.measure === 'humidity' ? humidityColorStyle(climate.value) : comfortColorStyle(climate.value)}>${climate.stale ? '<i class="fas fa-triangle-exclamation"></i>' : ''}${Math.round(climate.value)}${unit}</span>${other}</button>`;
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

// "· Auto 68–70°" after a plug's state while it's in Auto (thermostat mode)
function deviceClimateHtml(id) {
    const climate = plugClimates[id];
    if (!climate?.auto) return '';
    const unit = climate.measure === 'humidity' ? '%' : '°';
    return `<span class="device-climate"> · Auto ${climate.low}–${climate.high}${unit}${climate.stale ? ' · sensor not updating' : ''}</span>`;
}

function timerLeftText(offAt) {
    const minutes = Math.ceil((parseLocalTimestamp(offAt) - Date.now()) / 60000);
    if (minutes <= 0) return '';
    return ` · off in ${minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`}`;
}

// A thermostat plug's Timer button: "Timer", or the time left while one runs (js/timer-popup.js)
function timerButtonText(id) {
    const offAt = deviceTimers[`device:${id}`];
    const left = offAt ? timerLeftText(offAt).replace(' · off in ', '') : '';
    return left ? `<i class="fas fa-hourglass-half"></i> ${left}` : '<i class="fas fa-hourglass-half"></i> Timer';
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
}, 15000);

// The card's corner for plugs that track the energy they use and have "Show power draw on card" ticked (General
// settings; always on the Washer & Dryer card): what it draws now when over 1 W, else nothing.
// The watts come from their own check every few seconds (the device list leaves them out so cards don't redraw).
const POWER_BADGE_MS = 5000;
const powerBadgeWatts = new Map();  // device -> watts at the last check

function energyBadge(device, always = false) {
    if (!device.measures_power || device.isGroup || (!always && Number(device.show_power) !== 1)) return '';
    return `<span class="energy-badge" data-power-badge="${escapeHtml(device.device)}">${powerBadgeHtml(powerBadgeWatts.get(device.device))}</span>`;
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
// others on or off. CSS variables so the dark theme can use brighter colors (white is the dark theme's text color).
function deviceIconColor(id, online, powerState) {
    if (!online) return 'var(--icon-offline)';
    const climate = climateIconState(id, powerState);
    if (climate === 'active') return CLIMATE_ACTIVE_COLORS[plugClimates[id].mode] || 'var(--icon-on)';
    if (climate === 'ready') return 'var(--d-text, #374151)';
    if (climate === 'off') return 'var(--icon-off)';
    return powerState === 'on' ? 'var(--icon-on)' : 'var(--icon-off)';
}

// Festive icons (styles.css): a device with the tree icon is a green tree with a glowing star and twinkling lights
// while it's on (the plain tree otherwise); ROOF_LIGHTS_ICON is a house with a string of coloured bulbs along its
// roofline, lit and twinkling while it's on and grey when it's off. ROOF_LIGHTS_ICON is Font Awesome Pro's name for
// holiday lights, which the free set lacks, so it's drawn here instead (set as the device's icon).
const ROOF_LIGHTS_ICON = 'fa-lights-holiday';
const FESTIVE_TREE_HTML = `<span class="festive-tree" title="On">
    <i class="fa-solid fa-2x fa-tree"></i><i class="fa-solid fa-star festive-star"></i>${'<span class="festive-light"></span>'.repeat(6)}</span>`;
// The house as a low ranch: a long roof with a front gable over the porch in the middle and the chimney beside it.
// Bulbs hang along both long eaves and up and over the gable: [x, y] in the 44 x 30 drawing.
const ROOF_BULBS = [[4, 19], [8, 19], [12, 19], [16.3, 15.3], [19.2, 12.2], [22, 10], [24.8, 12.2], [27.7, 15.3], [32, 19], [36, 19], [40, 19]];
function roofLightsHtml(on, color) {
    return `<svg class="roof-lights${on ? ' on' : ''}" viewBox="0 0 44 30" style="color: ${on ? 'var(--d-text, #6b7280)' : color}"
                 role="img" aria-label="Lights along the roof">
        <path class="roof-house" d="M4 17 V27 H40 V17 M15.5 17 V27 M28.5 17 V27 M21 27 V22.5 H23 V27 M7 20 V24 M10 20 V24 M33 20 H37 V23 H33 Z" />
        <path class="roof-chimney" d="M16 11.5 V5.5 H19 V9.5" />
        <path class="roof-line" d="M2 17 L9 12 H35 L42 17 Z M14 17 L22 8 L30 17" />
        ${ROOF_BULBS.map(([x, y]) => `<ellipse class="roof-bulb" cx="${x}" cy="${y}" rx="1.6" ry="2.1" />`).join('')}
    </svg>`;
}

// The festive markup for a device's icon box, or null when it shows its ordinary icon
function festiveIconHtml(baseIcon, online, powerState, color) {
    const on = online && powerState === 'on';
    if (baseIcon === 'fa-tree' && on) return FESTIVE_TREE_HTML;
    if (baseIcon === ROOF_LIGHTS_ICON) return roofLightsHtml(on, color);
    return null;
}

// Redraw a festive card's icon box as it goes on and off (left alone otherwise, so the twinkling doesn't restart).
// Returns false for cards without a festive icon.
function refreshFestiveIcon(card, id, online, powerState) {
    const box = card.querySelector('.device-icon');
    const base = box?.dataset.baseIcon;
    if (base !== 'fa-tree' && base !== ROOF_LIGHTS_ICON) return false;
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
    const spin = spins && online && powerState === 'on' ? ' fa-spin' : '';
    return `<i class="fa-solid fa-2x ${deviceIconName(id, baseIcon, online, powerState)}${spin}" style="color: ${deviceIconColor(id, online, powerState)}"></i>`;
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
    });
}

function powerBadgeHtml(watts) {
    if (watts > 1) return `${watts < 10 ? watts.toFixed(1) : Math.round(watts)} W`;
    return '';
}

(function startPowerBadges() {
    async function check() {
        // Needed for badges on show, and for heater plugs (their icon shows when they draw heating power) shown or not
        const heaters = Object.keys(plugClimates).filter(id => plugClimates[id]?.mode === 'heat');
        if (document.hidden || (!document.querySelector('[data-power-badge]') && !heaters.length)) return;
        try {
            const response = await apiFetch('power-now');
            if (!response.success) return;
            powerBadgeWatts.clear();
            Object.entries(response.watts || {}).forEach(([id, watts]) => powerBadgeWatts.set(id, Number(watts)));
            document.querySelectorAll('[data-power-badge]').forEach(badge => {
                const html = powerBadgeHtml(powerBadgeWatts.get(badge.dataset.powerBadge));
                if (badge.innerHTML !== html) badge.innerHTML = html;
                badge.classList.toggle('energy-badge-watts', powerBadgeWatts.get(badge.dataset.powerBadge) > 1);
            });
            // A heater plug's icon shows whether it's drawing heating power (climateIconState)
            if (heaters.length) refreshClimateIcons();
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
        detail: `last ran ${ago < 1 ? 'just now' : `${formatApplianceMinutes(ago)} ago`} for ${formatRunSeconds(last.seconds ?? last.minutes * 60)}` };
}

// { state: 'running' | 'door' | 'done' | 'idle' | 'plug-off' | 'offline', text, detail }: a word and a short second line,
// to fit half a card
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
        return { state: 'running', text: 'Running',
            detail: left !== null && left >= 1 ? `${formatApplianceMinutes(ran)} · ~${formatApplianceMinutes(left)} left` : formatApplianceMinutes(ran) };
    }
    const last = appliance.last_cycle;
    if (last) {
        const ago = minutesSinceTime(last.ended_at);
        // "Done" while the clothes are presumably still in it; once unloaded (the dryer started, the door opened), idle
        if (ago < APPLIANCE_DONE_HOURS * 60 && !appliance.unloaded) {
            return { state: 'done', text: 'Done', detail: ago < 1 ? 'Just now' : `${formatApplianceMinutes(ago)} ago` };
        }
        const ended = parseLocalTimestamp(last.ended_at);
        const when = ago < 24 * 60 && ended.getDate() === new Date().getDate()
            ? ended.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
            : ended.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
        return { state: 'idle', text: 'Idle', detail: `Last ran ${when}` };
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
        half.className = half.className.replace(/\bappliance-(running|door|done|idle|plug-off|offline)\b/, `appliance-${status.state}`);
    });
}
setInterval(refreshApplianceCards, 30000);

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
                    
    let controlButtons = '';
    if (device.power_lock && !device.isGroup) {
        // Set to stay on: no Off button. A light can still change brightness; one found off can be switched on.
        const note = device.power_lock === 'keep_on' ? 'Kept on' : 'Locked on';
        if (isOnline && preferredPowerState === 'off') {
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    <button onclick="sendCommand('device', '${device.device}', 'turn', 'on')" class="btn" data-power="on">
                        <i class="fas fa-lock"></i>&nbsp;Turn on</button>
                </div>`;
        } else if (isOnline && supportedCmds.includes('brightness')) {
            const activePreset = nearestPreset(preferredBrightness, [device.low, device.medium, device.high].map(Number));
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    ${[['low', 'Low'], ['medium', 'Medium'], ['high', 'High']].map(([level, label]) => `
                    <button onclick="sendCommand('device', '${device.device}', 'brightness', ${device[level]})"
                            class="btn ${activePreset === Number(device[level]) ? 'active' : ''}"
                            data-brightness="${device[level]}" data-level="${level}">${label}</button>`).join('')}
                </div>`;
        } else {
            controlButtons = `
                <div class="device-controls device-controls-locked">
                    <span class="locked-note"><i class="fas fa-lock"></i> ${note}</span>
                </div>`;
        }
    } else if (isOnline) {
        // A plug with thermostat mode set up gets a third button, Auto (shared/climate.php)
        const canAuto = !device.isGroup && Boolean(plugClimates[device.device]);
        const inAuto = canAuto && Boolean(plugClimates[device.device].auto);
        if (supportedCmds.includes('brightness')) {
            const activePreset = preferredPowerState === 'on'
                ? nearestPreset(preferredBrightness, [device.low, device.medium, device.high].map(Number))
                : null;
            controlButtons = `
                <div class="device-controls">
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'off')" 
                            class="btn ${preferredPowerState === 'off' ? 'active' : ''}"
                            data-power="off">Off</button>
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'brightness', ${device.low})" 
                            class="btn ${activePreset === Number(device.low) ? 'active' : ''}"
                            data-brightness="${device.low}" data-level="low">Low</button>
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'brightness', ${device.medium})" 
                            class="btn ${activePreset === Number(device.medium) ? 'active' : ''}"
                            data-brightness="${device.medium}" data-level="medium">Medium</button>
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'brightness', ${device.high})" 
                            class="btn ${activePreset === Number(device.high) ? 'active' : ''}"
                            data-brightness="${device.high}" data-level="high">High</button>
                </div>`;
        } else {
            controlButtons = `
                <div class="device-controls device-controls-power">
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'off')"
                            class="btn ${preferredPowerState === 'off' && !inAuto ? 'active' : ''}"
                            data-power="off">Off</button>
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'on')"
                            class="btn ${preferredPowerState === 'on' && !inAuto ? 'active' : ''}"
                            data-power="on">On</button>
                    ${canAuto ? `<button onclick="sendCommand('device', '${device.device}', 'auto', 'on')"
                            class="btn ${inAuto ? 'active' : ''}" data-auto="1">Auto</button>
                    <button onclick="showTimerPopup('device', '${device.device}', ${escapeHtml(JSON.stringify(displayName))})"
                            class="btn ${deviceTimers[`device:${device.device}`] ? 'active' : ''}" data-timer="1">${timerButtonText(device.device)}</button>` : ''}
                </div>`;
        }
    }

    if (!isOnline && !controlButtons) {
        // No buttons to show: say why instead of leaving an empty strip
        controlButtons = `
            <div class="device-controls device-controls-offline">
                <span class="locked-note"><i class="fas fa-plug-circle-xmark"></i> Not responding</span>
            </div>`;
    }

    let statusText = '';
    if (device.appliance?.type === 'pump' && !device.isGroup) {
        // A sump pump plug says what the pump is doing, not just that the plug is on
        const status = pumpStatus(device.appliance, isOnline);
        statusText = status.detail ? `${status.text} · ${status.detail}` : status.text;
    } else if (!isOnline) {
        statusText = 'Offline';
    } else if (preferredPowerState === 'off') {
        statusText = 'Off';
    } else if (supportedCmds.includes('brightness') && preferredBrightness) {
        statusText = `Brightness: ${preferredBrightness}%`;
    } else if (preferredPowerState === 'on') {
        statusText = 'On';
    }

    const iconColor = device.isGroup
        ? (isOnline ? (preferredPowerState === 'on' ? 'var(--icon-on)' : 'var(--icon-off)') : 'var(--icon-offline)')
        : deviceIconColor(device.device, isOnline, preferredPowerState);

    const deviceId = device.device;
    return `
        <div id="device-${deviceId}" 
            class="device-card ${deviceClass}" 
            data-supported-cmds='${device.supportCmds}'
            data-spin="${iconSpinsWhenOn(device) ? 1 : 0}"
            data-model="${device.model}"
            data-full-device-name="${device.device_name}"
            ${device.isGroup ? `data-group-id="${device.device}"` : ''}
            data-full-group-name="${device.isGroup ? device.device_name : ''}">
            ${energyBadge(device)}
            <div class="device-info">
                <div class="device-icon" data-base-icon="${device.isGroup ? '' : escapeHtml(deviceBaseIcon(device))}">
                    ${!device.isGroup && plugClimates[device.device]
                        ? climateIconInner(device.device, deviceBaseIcon(device), isOnline, preferredPowerState, iconSpinsWhenOn(device))
                        : !device.isGroup && festiveIconHtml(deviceBaseIcon(device), isOnline, preferredPowerState, iconColor)
                        ? festiveIconHtml(deviceBaseIcon(device), isOnline, preferredPowerState, iconColor)
                        : `<i class="${icon}" style="color: ${iconColor}"></i>`}
                </div>
                <div class="device-details">
                    <h3>${displayName}</h3>
                    <p class="device-status">
                        ${statusText}${preferredPowerState !== 'off' && isOnline ? deviceTimerHtml(device.isGroup ? 'group' : 'device', device.device) : ''}${device.isGroup ? '' : deviceClimateHtml(device.device) + climateReadingHtml(device.device)}
                    </p>
                </div>
                <button onclick="showConfigMenu('${deviceId}')" class="config-btn">
                    <i class="fas fa-xl fa-cog"></i>
                </button>
            </div>
            ${controlButtons}
        </div>
    `;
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
    } else if (!deviceElement.dataset.groupId && refreshFestiveIcon(deviceElement, deviceId, !!device.online, device.preferredPowerState)) {
        // a tree: festive while on
    } else if (iconElement) {
        const iconColor = deviceIconColor(deviceId, !!device.online, device.preferredPowerState);
        iconElement.style.color = iconColor;
        // Icons set to spin (fans by default) spin only while online and on
        iconElement.classList.toggle('fa-spin',
            deviceElement.dataset.spin === '1' && !!device.online && device.preferredPowerState === 'on');
    }

    const statusElement = deviceElement.querySelector('.device-status');
    if (statusElement) {
        let statusText = '';
        if (!device.online) {
            statusText = 'Offline';
        } else if (device.preferredPowerState === 'off') {
            statusText = 'Off';
        } else if (supportedCmds.includes('brightness') && device.preferredBrightness) {
            statusText = `Brightness: ${device.preferredBrightness}%`;
        } else if (device.preferredPowerState === 'on') {
            statusText = 'On';
        }
        statusElement.textContent = statusText;
        if (!deviceElement.dataset.groupId) statusElement.insertAdjacentHTML('beforeend', deviceClimateHtml(deviceId));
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
        button.disabled = !device.online;
        
        if (supportedCmds.includes('brightness')) {
            if (button.textContent === 'Off') {
                button.classList.toggle('active', device.preferredPowerState === 'off');
            } else {
                const brightnessValue = parseInt(button.dataset.brightness);
                button.classList.toggle('active', brightnessValue === activePreset);
            }
        } else if (button.dataset.auto) {
            button.classList.toggle('active', Boolean(plugClimates[deviceId]?.auto));
        } else if (button.dataset.power) {
            button.classList.toggle('active', !plugClimates[deviceId]?.auto && button.dataset.power === (device.preferredPowerState || 'off'));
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

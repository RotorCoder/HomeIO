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

function getDeviceIcon(device, isOn = false) {
    const icon = device.icon || getDefaultDeviceIcon(device.device_name);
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

// A tiny bolt in the card's corner for plugs that track the energy they use
function energyBadge(device) {
    return device.measures_power && !device.isGroup
        ? '<i class="fas fa-bolt energy-badge" title="Tracks energy use" aria-label="Tracks energy use"></i>' : '';
}

// "45 min", "1 h 5 min"
function formatApplianceMinutes(minutes) {
    minutes = Math.max(0, Math.round(minutes));
    if (minutes < 60) return `${minutes} min`;
    return `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`;
}

// { state: 'running' | 'door' | 'done' | 'idle' | 'plug-off' | 'offline', text, detail }: a word and a short second line,
// to fit half a card
function applianceCardStatus(appliance, online, plugOn) {
    if (!online) return { state: 'offline', text: 'Offline', detail: '' };
    if (!plugOn) return { state: 'plug-off', text: 'Plug off', detail: 'Tap to turn on' };
    const minutesSinceTime = value => (Date.now() - parseLocalTimestamp(value).getTime()) / 60000;
    // Door open: only its light draws power (sensed on the server)
    if (appliance.door_since) {
        return { state: 'door', text: 'Door open',
            detail: appliance.state === 'running' ? 'Load paused' : formatApplianceMinutes(minutesSinceTime(appliance.door_since)) };
    }
    if (appliance.state === 'running' && appliance.since) {
        return { state: 'running', text: 'Running', detail: formatApplianceMinutes(minutesSinceTime(appliance.since)) };
    }
    const last = appliance.last_cycle;
    if (last) {
        const ago = minutesSinceTime(last.ended_at);
        if (ago < APPLIANCE_DONE_HOURS * 60) {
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
                            class="btn ${preferredPowerState === 'off' ? 'active' : ''}"
                            data-power="off">Off</button>
                    <button onclick="sendCommand('${device.isGroup ? 'group' : 'device'}', '${device.device}', 'turn', 'on')"
                            class="btn ${preferredPowerState === 'on' ? 'active' : ''}"
                            data-power="on">On</button>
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
    if (!isOnline) {
        statusText = 'Offline';
    } else if (preferredPowerState === 'off') {
        statusText = 'Off';
    } else if (supportedCmds.includes('brightness') && preferredBrightness) {
        statusText = `Brightness: ${preferredBrightness}%`;
    } else if (preferredPowerState === 'on') {
        statusText = 'On';
    }

    // CSS variables so the dark theme can use brighter icon colors
    let iconColor = 'var(--icon-offline)';
    if (isOnline) {
        iconColor = preferredPowerState === 'on' ? 'var(--icon-on)' : 'var(--icon-off)';
    }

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
                <div class="device-icon">
                    <i class="${icon}" style="color: ${iconColor}"></i>
                </div>
                <div class="device-details">
                    <h3>${displayName}</h3>
                    <p class="device-status">
                        ${statusText}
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
    if (iconElement) {
        const iconColor = device.online ? 
            (device.preferredPowerState === 'on' ? 'var(--icon-on)' : 'var(--icon-off)') : 
            'var(--icon-offline)';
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
        } else if (button.dataset.power) {
            button.classList.toggle('active', button.dataset.power === (device.preferredPowerState || 'off'));
        }
    });
}

// Mobile view only: tap and hold a device or group card to open its config menu
// (the gear button is hidden there; desktop keeps the gear and has no long press)
(function setupLongPressConfig() {
    const HOLD_MS = 500;
    const MOVE_TOLERANCE = 10;
    let timer = null;
    let startX = 0;
    let startY = 0;
    let suppressClick = false;
    const mobileView = window.matchMedia('(max-width: 1023px)');

    function cancel() {
        clearTimeout(timer);
        timer = null;
    }

    document.addEventListener('pointerdown', event => {
        suppressClick = false;
        const card = event.target.closest('.device-card');
        if (!mobileView.matches || !card || event.button !== 0) return;
        startX = event.clientX;
        startY = event.clientY;
        cancel();
        timer = setTimeout(() => {
            timer = null;
            if (navigator.vibrate) navigator.vibrate(30);
            const configButton = card.querySelector('.config-btn');
            if (configButton) configButton.click();
            suppressClick = true;  // releasing on a button must not also send a command
        }, HOLD_MS);
    });

    document.addEventListener('pointermove', event => {
        if (timer && Math.hypot(event.clientX - startX, event.clientY - startY) > MOVE_TOLERANCE) cancel();
    });
    ['pointerup', 'pointercancel', 'scroll'].forEach(type => document.addEventListener(type, cancel, true));
    // Some browsers send no click after a long press; don't let the flag eat a later tap
    document.addEventListener('pointerup', () => {
        if (suppressClick) setTimeout(() => { suppressClick = false; }, 400);
    }, true);

    document.addEventListener('click', event => {
        if (suppressClick) {
            suppressClick = false;
            event.stopPropagation();
            event.preventDefault();
        }
    }, true);

    // Stop the phone's own long-press menu on cards
    document.addEventListener('contextmenu', event => {
        if (mobileView.matches && event.target.closest('.device-card')) event.preventDefault();
    });
})();

// js/rooms.js

let currentRoomDevices = new Set();
let currentRoomGroups = new Set();
let roomPickerGroups = []; // group rows as loaded, so saving only touches the ones that changed
let currentRoomId = null;
let deviceRoomIds = new Map(); // device id -> room ids it belongs to

function showRoomManagement() {
    const popup = document.getElementById('room-popup');
    if (!popup) {
        console.error('Room popup template not found');
        return;
    }
    popup.classList.remove('one-room');
    popup.style.display = 'block';
    loadRoomList();
}

function hideRoomPopup() {
    document.getElementById('room-popup').style.display = 'none';
}

// One popup for everything shown in a room: groups, devices and thermostats
function showRoomDevicePicker(roomId, roomName) {
    currentRoomId = roomId;
    document.getElementById('device-picker-room-name').textContent = roomName;
    document.getElementById('room-device-picker-list').innerHTML = '';
    document.getElementById('room-device-picker-popup').style.display = 'block';
    loadRoomDeviceList(roomId);
}

function hideRoomDevicePicker() {
    document.getElementById('room-device-picker-popup').style.display = 'none';
    currentRoomId = null;
    currentRoomDevices.clear();
    currentRoomGroups.clear();
}

// Saves a room's name and icon as soon as either changes, keeping its card open
async function saveRoom(roomId) {
    const roomCard = document.querySelector(`div[data-room-id="${roomId}"]`);
    if (!roomCard) return;
    const nameInput = roomCard.querySelector('.room-name');
    const roomName = nameInput.value.trim();
    const icon = roomCard.querySelector('.room-icon').value;
    if (!roomName) {
        nameInput.value = nameInput.dataset.saved;  // a room needs a name
        return;
    }

    try {
        const response = await apiFetch('update-room', {
            method: 'POST',
            body: JSON.stringify({
                id: roomId,
                room_name: roomName,
                icon: icon,
                tab_order: parseInt(roomCard.dataset.tabOrder || '0')
            })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to update room');
        }

        nameInput.value = nameInput.dataset.saved = roomName;
        roomCard.querySelector('.room-card-header-content').innerHTML =
            `<i class="fa-solid ${escapeHtml(icon)}"></i><span>${escapeHtml(roomName)}</span>`;
        roomCard.querySelectorAll('[data-name]').forEach(button => { button.dataset.name = roomName; });
        const saved = roomCard.querySelector('.room-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);

        await fetchRooms();  // redraws the tabs with the new name and icon
        await loadInitialData();
    } catch (error) {
        console.error('Error saving room:', error);
        showError('Failed to save room: ' + error.message);
    }
}

// Redraw everything after rooms change, in order: the rooms (which start empty), then their devices, then
// Room Management, whose "In this room" lists are read from the rooms on the dashboard
async function reloadRooms() {
    await fetchRooms();
    await loadInitialData();
    await loadRoomList();
}

async function deleteRoom(roomId) {
    const roomName = rooms.find(r => String(r.id) === String(roomId))?.room_name || 'this room';
    if (!confirm(`Delete the room "${roomName}"? Its devices and groups stay in their other rooms and in Devices. This cannot be undone.`)) {
        return;
    }

    try {
        const response = await apiFetch('delete-room', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                id: roomId
            })
        });
        
        if (!response.success) {
            throw new Error(response.error || 'Failed to delete room');
        }

        // Reload room list and main UI
        await reloadRooms();

    } catch (error) {
        console.error('Error deleting room:', error);
        showError('Failed to delete room: ' + error.message);
    }
}

function toggleRoomCard(roomId) {
    window.event?.stopPropagation();
    
    // First remove expanded class from all room cards (not the new-room form, which is also a .room-card)
    document.querySelectorAll('.room-card[data-room-id]').forEach(card => {
        if (card.dataset.roomId !== roomId.toString()) {
            card.classList.remove('expanded');
            // Reset any expanded content
            const content = card.querySelector('.room-card-content');
            if (content) {
                content.style.display = 'none';
            }
        }
    });
    
    // Toggle the clicked card
    const clickedCard = document.querySelector(`div[data-room-id="${roomId}"]`);
    if (clickedCard) {
        clickedCard.classList.toggle('expanded');
        const content = clickedCard.querySelector('.room-card-content');
        if (content) {
            content.style.display = clickedCard.classList.contains('expanded') ? 'block' : 'none';
        }
        if (clickedCard.classList.contains('expanded')) {
            renderRoomContents(roomId);
        }
    }
}
let movingRoom = false;
async function moveRoom(roomId, direction) {
    event.stopPropagation();
    if (movingRoom) return;  // one move at a time: the next one needs the new order

    const currentCard = document.querySelector(`div[data-room-id="${roomId}"]`);
    if (!currentCard) return;

    const allCards = Array.from(document.querySelectorAll('#room-list .room-card[data-room-id]:not(.system-default)'))
        .sort((a, b) => parseInt(a.dataset.tabOrder) - parseInt(b.dataset.tabOrder));
    
    const currentIndex = allCards.indexOf(currentCard);
    const targetIndex = direction === 'up' ? currentIndex - 1 : currentIndex + 1;

    if (targetIndex < 0 || targetIndex >= allCards.length) return;

    const targetCard = allCards[targetIndex];
    const targetId = targetCard.dataset.roomId;

    movingRoom = true;
    try {
        // Your own tab order (my-rooms.php; the shared order stays as it is for everyone else)
        const order = allCards.map(card => Number(card.dataset.roomId));
        [order[currentIndex], order[targetIndex]] = [order[targetIndex], order[currentIndex]];
        const response = await fetch('my-rooms.php', { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ order }) });
        const result = await response.json();
        if (!result.success) throw new Error(result.error || 'Failed to save the order');

        // Reload room list and main UI
        await reloadRooms();

    } catch (error) {
        console.error('Error moving room:', error);
        showError('Failed to move room: ' + error.message);
    } finally {
        movingRoom = false;
    }
}

// The picker section a device belongs in, from what it can do rather than its name (room and group pickers)
function devicePickerCategory(device) {
    let cmds = [];
    try { cmds = JSON.parse(device.supportCmds || '[]'); } catch (e) { cmds = []; }
    const icon = device.icon || '';
    const dimmable = ['brightness', 'color', 'colorTem'].some(cmd => cmds.includes(cmd));
    if (/fan/.test(icon) || Number(device.spin_when_on) === 1 || (!dimmable && /\bfan\b/i.test(device.device_name))) {
        return 'Fans';
    }
    if (dimmable || /lightbulb|lamp/.test(icon)) {
        return 'Lights';
    }
    if (device.brand === 'vesync' && /^(LUH|LV-|LAP|Core|Classic|Dual)/i.test(device.model || '')) {
        return 'Appliances';  // VeSync humidifiers and purifiers
    }
    return 'Plugs & switches';
}

// The name a device goes by in HomeIO (its preferred name), else its own. Shared by the room and group pickers.
function devicePickerName(device) {
    return device.preferredName || device.device_name;
}

async function loadRoomDeviceList(roomId) {
    try {
        const response = await apiFetch('all-devices');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load devices');
        }
        if (currentRoomId !== roomId) return;  // closed, or another room's opened meanwhile

        currentRoomDevices.clear();
        currentRoomGroups.clear();
        deviceRoomIds.clear();
        roomPickerGroups = response.groups || [];
        const devices = response.devices || [];
        const deviceNames = new Map(devices.map(d => [d.device, devicePickerName(d)]));
        const roomNames = new Map((response.rooms || rooms || []).map(r => [Number(r.id), r.room_name]));
        const here = Number(roomId);

        // One row: checkbox, name, then the other rooms it's in and any extra detail
        const item = (kind, value, name, roomIds, detail = '', alsoFind = '') => {
            const ids = roomIds.map(Number);
            const others = ids.filter(id => id !== here && id !== 1 && roomNames.has(id)).map(id => roomNames.get(id));
            return `
                <div class="device-picker-item" data-search="${escapeHtml([name, alsoFind, ...others].join(' ').toLowerCase())}"
                     data-elsewhere="${others.length ? 1 : 0}">
                    <label>
                        <input type="checkbox" data-kind="${kind}" value="${escapeHtml(String(value))}" ${ids.includes(here) ? 'checked' : ''}>
                        <span class="picker-text">
                            <span>${escapeHtml(name)}</span>
                            ${detail ? `<small class="picker-sub">${escapeHtml(detail)}</small>` : ''}
                            ${others.length ? `<small class="picker-sub picker-rooms"><i class="fas fa-door-open"></i> ${escapeHtml(others.join(', '))}</small>` : ''}
                        </span>
                    </label>
                </div>`;
        };
        const section = (title, items) => items.length ? `
            <div class="device-picker-group">
                <h4>${title} (${items.length})</h4>
                ${items.join('')}
            </div>` : '';

        // Groups first, with the devices each contains
        const groupItems = roomPickerGroups.map(group => {
            const groupRooms = JSON.parse(group.rooms || '[]').map(Number);
            if (groupRooms.includes(here)) {
                currentRoomGroups.add(String(group.id));
            }
            const members = JSON.parse(group.devices || '[]')
                .map(id => deviceNames.get(id))
                .filter(name => name)
                .join(', ');
            return item('group', group.id, group.name, groupRooms, members);
        });

        const categories = { 'Lights': [], 'Fans': [], 'Plugs & switches': [], 'Appliances': [] };
        devices
            .slice()
            .sort((a, b) => devicePickerName(a).localeCompare(devicePickerName(b)))
            .forEach(device => {
                const roomIds = device.room_ids ? device.room_ids.split(',').map(Number) : [];
                deviceRoomIds.set(device.device, roomIds);
                if (roomIds.includes(here)) {
                    currentRoomDevices.add(device.device);
                }
                categories[devicePickerCategory(device)].push(item('device', device.device, devicePickerName(device), roomIds, '', device.device_name));
            });

        const thermostats = window.thermostats || [];
        document.getElementById('room-picker-search').value = '';
        document.getElementById('room-picker-unplaced').checked = false;
        document.getElementById('room-device-picker-list').innerHTML =
            section('Groups', groupItems) +
            Object.entries(categories).map(([title, items]) => section(title, items)).join('') +
            section('Thermostats', thermostats.map(t => item('thermostat', t.id, t.name, t.rooms || []))) +
            section('Cards', [item('laundry', 'laundry-card', 'Washer & Dryer', laundryCardData.rooms || [],
                'Shows when each is running or done'),
                item('fridge', 'fridge-card', 'Refrigerator', fridgeCardData.rooms || [], 'The refrigerator and freezer temperatures'),
                ...sceneCardData.map(card => item('scene-card', card.id, card.name, card.rooms, `Scenes: ${card.scenes.map(s => s.name).join(', ') || 'none yet'}`))]) +
            cameraPickerSection(cameraList.map(c => item('camera', c.id, c.name, c.rooms || []).replace('device-picker-item"', `device-picker-item" data-camera-id="${escapeHtml(c.id)}"`)), here);
        filterRoomPicker();

    } catch (error) {
        console.error('Error loading devices:', error);
        showError('Failed to load devices: ' + error.message);
    }
}

// The Cameras section, with a button per camera that adds another card of it to this room right away (to show
// the same camera twice, zoomed on different spots)
function cameraPickerSection(items, roomId) {
    const cameras = cameraList.filter(c => !c.view);
    if (!cameras.length) return '';
    return `
        <div class="device-picker-group" id="room-picker-cameras">
            <h4>Cameras (${items.length})</h4>
            ${items.join('')}
            <div class="camera-view-adds">
                ${cameras.map(c => `
                <button type="button" class="config-icon-reset" data-camera="${escapeHtml(c.id)}" data-onclick="addCameraView(this.dataset.camera, ${Number(roomId)})">
                    <i class="fas fa-plus"></i> Another ${escapeHtml(c.name)} card
                </button>`).join('')}
            </div>
        </div>`;
}

async function addCameraView(cameraId, roomId) {
    try {
        const response = await apiFetch('camera-view', { method: 'POST', body: JSON.stringify({ camera: cameraId, room: roomId }) });
        if (!response.success) throw new Error(response.error || 'Failed to add the card');
        const camera = cameraList.find(c => c.id === cameraId);
        cameraList.push({ ...camera, id: response.id, name: response.name, view: true, rooms: [roomId], zoom: null });
        // Its row, ticked (it's already in this room), after the other cameras
        const section = document.getElementById('room-picker-cameras');
        section.querySelector('.camera-view-adds').insertAdjacentHTML('beforebegin', `
            <div class="device-picker-item" data-search="${escapeHtml(response.name.toLowerCase())}" data-elsewhere="0" data-camera-id="${escapeHtml(response.id)}">
                <label>
                    <input type="checkbox" data-kind="camera" value="${escapeHtml(response.id)}" checked>
                    <span class="picker-text"><span>${escapeHtml(response.name)}</span>
                        <small class="picker-sub">Added to this room · zoom it in full screen</small></span>
                </label>
            </div>`);
        section.querySelector('h4').textContent = `Cameras (${section.querySelectorAll('.device-picker-item').length})`;
        checkForUpdates();  // the new card shows in the room behind
    } catch (error) {
        showError('Failed to add the camera card: ' + error.message);
    }
}

// Search box and "Not in other rooms": hide rows (and then empty sections) that don't match
function filterRoomPicker() {
    filterDevicePicker(
        document.getElementById('room-device-picker-list'),
        document.getElementById('room-picker-search').value,
        document.getElementById('room-picker-unplaced').checked
    );
}

// Shared by the room and group pickers: rows carry data-search text and data-elsewhere="1"
// when they already belong somewhere else
function filterDevicePicker(list, query, unplacedOnly) {
    const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
    list.querySelectorAll('.device-picker-item').forEach(row => {
        const matches = words.every(word => row.dataset.search.includes(word));
        row.hidden = !matches || (unplacedOnly && row.dataset.elsewhere === '1');
    });
    let anyShown = false;
    list.querySelectorAll('.device-picker-group').forEach(group => {
        const shown = group.querySelector('.device-picker-item:not([hidden])') !== null;
        group.hidden = !shown;
        anyShown = anyShown || shown;
    });
    list.querySelector('.room-picker-empty')?.remove();
    if (!anyShown) {
        list.insertAdjacentHTML('beforeend', '<p class="room-picker-empty">Nothing matches.</p>');
    }
}

let roomPickerSaving = false;

// Saved as it closes, and only what changed: each device, group or thermostat keeps its other rooms
async function saveRoomDeviceSelection() {
    if (roomPickerSaving) return;
    if (!devicePickerChanged('room-device-picker-list')) {
        hideRoomDevicePicker();
        return;
    }
    roomPickerSaving = true;
    const roomId = Number(currentRoomId);
    const checkboxes = Array.from(document.querySelectorAll('#room-device-picker-list input[type="checkbox"]'));
    const toggleRoom = (ids, checked) => {
        const rooms = new Set(ids.map(Number));
        if (checked) {
            rooms.add(roomId);
        } else {
            rooms.delete(roomId);
        }
        return [...rooms];
    };

    try {
        const requests = [];
        for (const cb of checkboxes) {
            if (cb.dataset.kind === 'device' && cb.checked !== currentRoomDevices.has(cb.value)) {
                requests.push(apiFetch('update-device-config', {
                    method: 'POST',
                    body: JSON.stringify({
                        device: cb.value,
                        rooms: toggleRoom(deviceRoomIds.get(cb.value) || [], cb.checked)
                    })
                }));
            } else if (cb.dataset.kind === 'group' && cb.checked !== currentRoomGroups.has(cb.value)) {
                const group = roomPickerGroups.find(g => String(g.id) === cb.value);
                if (!group) continue;
                let devices = [];
                try {
                    devices = JSON.parse(group.devices || '[]');
                    if (!Array.isArray(devices)) devices = [];
                } catch (e) {
                    devices = [];
                }
                requests.push(apiFetch('update-device-group', {
                    method: 'POST',
                    body: JSON.stringify({
                        id: group.id,
                        name: group.name || '',
                        model: group.model || '',
                        devices: devices,
                        rooms: toggleRoom(JSON.parse(group.rooms || '[]'), cb.checked)
                    })
                }));
            } else if (cb.dataset.kind === 'thermostat') {
                const t = (window.thermostats || []).find(t => t.id === cb.value);
                if (!t || cb.checked === (t.rooms || []).map(Number).includes(roomId)) continue;
                const rooms = toggleRoom(t.rooms || [], cb.checked);
                requests.push(apiFetch('thermostat-settings', {
                    method: 'POST',
                    body: JSON.stringify({ id: t.id, rooms })
                }).then(r => {
                    if (r.success) t.rooms = rooms;
                    return r;
                }));
            } else if (cb.dataset.kind === 'laundry') {
                const current = (laundryCardData.rooms || []).map(Number);
                if (cb.checked === current.includes(roomId)) continue;
                requests.push(await saveLaundryCard({ rooms: toggleRoom(current, cb.checked) }));
            } else if (cb.dataset.kind === 'fridge') {
                const current = (fridgeCardData.rooms || []).map(Number);
                if (cb.checked === current.includes(roomId)) continue;
                requests.push(await saveFridgeCard({ rooms: toggleRoom(current, cb.checked) }));
            } else if (cb.dataset.kind === 'scene-card') {
                const card = sceneCardData.find(c => c.id === Number(cb.value));
                if (!card || cb.checked === card.rooms.includes(roomId)) continue;
                requests.push(await saveSceneCardRooms(card.id, toggleRoom(card.rooms, cb.checked)));
            } else if (cb.dataset.kind === 'camera') {
                const camera = cameraList.find(c => c.id === cb.value);
                if (!camera || cb.checked === (camera.rooms || []).map(Number).includes(roomId)) continue;
                // One after another: they share one saved setting
                const result = await apiFetch('camera-rooms', {
                    method: 'POST',
                    body: JSON.stringify({ id: camera.id, rooms: toggleRoom(camera.rooms || [], cb.checked) })
                });
                if (result.success) camera.rooms = result.rooms;
                requests.push(result);
            }
        }

        const failed = (await Promise.all(requests)).filter(r => !r.success);
        if (failed.length) {
            throw new Error(failed[0].error || 'Some changes were not saved');
        }

        hideRoomDevicePicker();
        await loadRoomList();
        await loadInitialData();
        toggleRoomCard(roomId);

    } catch (error) {
        console.error('Error saving room selection:', error);
        if (closeUnsaved(error.message)) hideRoomDevicePicker();
    } finally {
        roomPickerSaving = false;
    }
}

async function loadRoomList() {
    try {
        const response = await apiFetch('rooms');
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load rooms');
        }

        const roomList = document.getElementById('room-list');
        if (!roomList) {
            console.error('Room list element not found');
            return;
        }

        // Get device counts for each room; the sensors for each room's Sensors list
        const [deviceResponse, sensorResponse] = await Promise.all([apiFetch('all-devices'), apiFetch('thermometer-list')]);
        setRoomSensors(sensorResponse, deviceResponse.thermostats);
        const deviceCounts = {};
        
        if (deviceResponse.success) {
            deviceResponse.devices.forEach(device => {
                if (device.room_ids) {
                    const roomIds = device.room_ids.split(',');
                    roomIds.forEach(roomId => {
                        deviceCounts[roomId] = (deviceCounts[roomId] || 0) + 1;
                    });
                }
            });
        }

        const sortedRooms = data.rooms
            .sort((a, b) => a.tab_order - b.tab_order);

        const roomCardsHtml = sortedRooms.map((room, index) => {
            const isFirst = index === 0;
            const isLast = index === sortedRooms.length - 1;
            // Everything the room shows: devices, groups and thermostats
            const deviceCount = (deviceCounts[room.id] || 0)
                + cameraList.filter(c => (c.rooms || []).map(Number).includes(Number(room.id))).length
                + (deviceResponse.groups || []).filter(g => JSON.parse(g.rooms || '[]').map(Number).includes(Number(room.id))).length
                + (window.thermostats || []).filter(t => (t.rooms || []).map(Number).includes(Number(room.id))).length;

            if (room.id === 1) {
                return `
                    <div class="room-card system-default">
                        <div class="room-card-header">
                            <div class="room-card-header-content">
                                <i class="fa-solid ${room.icon}"></i>
                                <span>${room.room_name}</span>
                                <span class="system-default-badge">System Default</span>
                            </div>
                        </div>
                    </div>
                `;
            }
            
            return `
                <div class="room-card${document.getElementById('room-popup').dataset.oneRoom === String(room.id) ? ' one-room-card' : ''}" data-room-id="${room.id}" data-tab-order="${room.tab_order}">
                    <div class="room-card-header" data-onclick="toggleRoomCard(${room.id})">
                        <div class="room-card-header-content">
                            <i class="fa-solid ${room.icon}"></i>
                            <span>${room.room_name}</span>
                            <i class="fas fa-eye-slash room-my-hidden" title="Not in your tabs" style="${roomHiddenForMe(room.id) ? '' : 'display: none'}"></i>
                        </div>
                        <div class="room-order-buttons">
                            <button data-onclick="moveRoom(${room.id}, 'up')" class="order-btn" ${isFirst ? 'disabled' : ''}>
                                <i class="fas fa-arrow-up"></i>
                            </button>
                            <button data-onclick="moveRoom(${room.id}, 'down')" class="order-btn" ${isLast ? 'disabled' : ''}>
                                <i class="fas fa-arrow-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="room-card-content">
                        <div class="room-input-group">
                            <button type="button" class="icon-preview" title="Change icon" data-onclick="openIconPicker(this.nextElementSibling)">
                                <i class="fa-solid ${escapeHtml(room.icon)}"></i>
                            </button>
                            <input type="hidden" class="room-icon" value="${escapeHtml(room.icon)}">
                            <input type="text" class="room-input room-name" value="${escapeHtml(room.room_name)}"
                                   data-saved="${escapeHtml(room.room_name)}" placeholder="Room Name" data-onkeydown="if (event.key === 'Enter') this.blur()">
                            <span class="room-saved" aria-live="polite"></span>
                        </div>
                        ${roomTabSettingHtml(room)}
                        ${window.homeioUser?.viewing_as_by ? '' : `<label class="checkbox-item room-my-tabs">
                            <input type="checkbox" ${roomHiddenForMe(room.id) ? '' : 'checked'} data-onchange="setRoomInMyTabs(${room.id}, this)">
                            Show in my tabs <small>(only for you: everyone else's tabs stay the same)</small>
                        </label>`}
                        <div class="room-buttons">
                            <button data-name="${escapeHtml(room.room_name)}" data-onclick="showRoomDevicePicker(${room.id}, this.dataset.name)" class="devices-btn">
                                <i class="fas fa-lightbulb"></i> Devices &amp; Groups
                                <span class="device-count">${deviceCount}</span>
                            </button>
                        </div>
                        <details class="room-sensors" id="room-sensors-box-${room.id}">
                            <summary><span class="room-sensors-label">Sensors</span> <span class="room-sensors-summary"></span></summary>
                            <small class="room-sensors-hint">Their readings show in the room's header.</small>
                            <div class="room-sensor-list" id="room-sensors-${room.id}"></div>
                        </details>
                        <div class="room-contents-title">In this room</div>
                        <div class="room-order-list" id="room-contents-${room.id}"></div>
                        <div class="room-actions">
                            <button data-onclick="deleteRoom(${room.id})" class="room-delete-btn">
                                <i class="fas fa-trash"></i> Delete room
                            </button>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        // Replace the cards, keeping an open new-room form at the top
        roomList.querySelectorAll('.room-card:not(#new-room-form)').forEach(card => card.remove());
        roomList.insertAdjacentHTML('beforeend', roomCardsHtml);

        // Fill every room's "In this room" list: desktop shows all the cards open
        sortedRooms.forEach(room => {
            if (room.id !== 1) renderRoomContents(room.id);
        });
        renderAllRoomSensors();

    } catch (error) {
        console.error('Error loading room list:', error);
        showError('Failed to load room list: ' + error.message);
    }
}

// Each room's Sensors list: every thermometer (not hidden) and thermostat, ticked when its reading shows in that
// room's header. A sensor can read in several rooms: ticking adds this one, unticking takes just this one away.
let roomSensors = [];   // [{id, name, kind: 'sensor' | 'thermostat', rooms: [room ids]}]

function setRoomSensors(sensorResponse, thermostats) {
    roomSensors = [
        ...((sensorResponse?.success && sensorResponse.thermometers) || [])
            .filter(t => !t.hidden)
            .map(t => ({ id: t.mac, name: t.display_name || t.name, kind: 'sensor', rooms: (t.rooms || []).map(Number) })),
        ...(thermostats || window.thermostats || [])
            .map(t => ({ id: String(t.id), name: t.name || 'Thermostat', kind: 'thermostat', rooms: (t.sensor_rooms || []).map(Number) }))
    ].sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
}

function renderAllRoomSensors() {
    document.querySelectorAll('.room-sensor-list[id^="room-sensors-"]').forEach(list => {
        renderRoomSensors(Number(list.id.slice('room-sensors-'.length)));
    });
}

function renderRoomSensors(roomId) {
    const list = document.getElementById(`room-sensors-${roomId}`);
    if (!list) return;
    // Closed, the dropdown's line names this room's sensors
    const mine = roomSensors.filter(sensor => sensor.rooms.includes(Number(roomId))).map(sensor => sensor.name);
    const summary = document.querySelector(`#room-sensors-box-${roomId} .room-sensors-summary`);
    if (summary) summary.textContent = mine.length ? mine.join(', ') : 'None';
    if (!roomSensors.length) {
        list.innerHTML = '<div class="schedule-empty">No sensors</div>';
        return;
    }
    list.innerHTML = roomSensors.map((sensor, index) => {
        const here = sensor.rooms.includes(Number(roomId));
        const others = sensor.rooms.filter(id => id !== Number(roomId)).map(getRoomName).filter(Boolean);
        return `
            <label class="room-sensor-item">
                <input type="checkbox" ${here ? 'checked' : ''} data-onchange="setRoomSensor(${index}, ${Number(roomId)}, this.checked)">
                <i class="fas ${sensor.kind === 'thermostat' ? 'fa-temperature-arrow-up' : 'fa-temperature-half'}"></i>
                <span>${escapeHtml(sensor.name)}</span>
                ${others.length ? `<small class="picker-sub">${here ? 'also' : ''} in ${escapeHtml(others.join(', '))}</small>` : ''}
            </label>`;
    }).join('');
}

async function setRoomSensor(index, roomId, checked) {
    const sensor = roomSensors[index];
    if (!sensor) return;
    const rooms = checked ? [...new Set([...sensor.rooms, roomId])] : sensor.rooms.filter(id => id !== roomId);
    try {
        const response = sensor.kind === 'thermostat'
            ? await apiFetch('thermostat-settings', { method: 'POST', body: JSON.stringify({ id: sensor.id, sensor_rooms: rooms }) })
            : await apiFetch('update-thermometer', { method: 'POST', body: JSON.stringify({ mac: sensor.id, rooms }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        sensor.rooms = rooms;
        if (sensor.kind === 'thermostat') {
            const thermostat = (window.thermostats || []).find(t => String(t.id) === sensor.id);
            if (thermostat) thermostat.sensor_rooms = rooms;
        }
        renderAllRoomSensors();  // the other rooms' "also in" notes change too
        if (typeof autoUpdate === 'function') autoUpdate();  // the room headers pick it up now
    } catch (error) {
        showError(`Failed to move ${sensor.name}: ${error.message}`);
        renderRoomSensors(roomId);
    }
}

function showNewRoomCard() {
    // Get references to the elements
    const addButton = document.querySelector('button[onclick="showNewRoomCard()"]');
    const roomList = document.getElementById('room-list');
    
    if (addButton) {
        addButton.style.setProperty('display', 'none', 'important');
    }

    // Check if form already exists
    let newRoomForm = document.getElementById('new-room-form');
    
    // If form doesn't exist, create it
    if (!newRoomForm) {
        newRoomForm = document.createElement('div');
        newRoomForm.id = 'new-room-form';
        newRoomForm.className = 'room-card';
        newRoomForm.innerHTML = `
            <div class="room-card-content">
                <div class="room-input-group">
                    <button type="button" class="icon-preview" title="Choose icon" data-onclick="openIconPicker(this.nextElementSibling)">
                        <i class="fa-solid fa-house"></i>
                    </button>
                    <input type="hidden" id="new-room-icon" value="fa-house">
                    <input type="text" id="new-room-name" placeholder="Room Name" class="room-input"
                           data-onkeydown="if (event.key === 'Enter') saveNewRoom()">
                </div>
                <div class="room-actions">
                    <button data-onclick="cancelNewRoom()" class="room-delete-btn">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button data-onclick="saveNewRoom()" class="room-save-btn">
                        <i class="fas fa-plus"></i> Create
                    </button>
                </div>
            </div>
        `;
    }

    // Reset form fields
    const nameInput = newRoomForm.querySelector('#new-room-name');
    const iconInput = newRoomForm.querySelector('#new-room-icon');
    if (nameInput) nameInput.value = '';
    if (iconInput) iconInput.value = 'fa-house';
    const newIconPreview = newRoomForm.querySelector('.icon-preview i');
    if (newIconPreview) newIconPreview.className = 'fa-solid fa-house';

    // Show the form, clearing any inline display:none left on its content by an older version of toggleRoomCard
    newRoomForm.style.display = 'block';
    newRoomForm.classList.add('expanded');
    const formContent = newRoomForm.querySelector('.room-card-content');
    if (formContent) formContent.style.display = '';

    // Add form to room list
    if (roomList) {
        roomList.prepend(newRoomForm);
    } else {
        console.error('Room list container not found');
    }

    // Ensure the form is visible
    newRoomForm.scrollIntoView({ behavior: 'smooth' });
    if (nameInput) nameInput.focus();
    
    // Hide the add button
    if (addButton) {
        addButton.style.display = 'none';
    }
}

function cancelNewRoom() {
    // Hide and reset the form
    const form = document.getElementById('new-room-form');
    if (form) {
        form.style.display = 'none';
        form.classList.remove('expanded');
        
        // Reset form fields
        const nameInput = document.getElementById('new-room-name');
        const iconInput = document.getElementById('new-room-icon');
        if (nameInput) nameInput.value = '';
        if (iconInput) iconInput.value = 'fa-house';
        
        // Reset icon preview
        const iconPreview = form.querySelector('.icon-preview i');
        if (iconPreview) {
            iconPreview.className = 'fa-solid fa-house';
        }
    }
    
    // Show the add button
    const addButton = document.querySelector('button[onclick="showNewRoomCard()"]');
    if (addButton) {
        addButton.style.removeProperty('display');
    }
}

async function saveNewRoom() {
    const roomName = document.getElementById('new-room-name').value.trim();
    const icon = document.getElementById('new-room-icon').value || 'fa-house';

    if (!roomName) {
        showError('Please enter a room name');
        return;
    }

    try {
        // Get the current max tab order
        const response = await apiFetch('rooms');
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to get rooms');
        }

        // Calculate the new tab order by finding the highest current order and adding 1
        const maxTabOrder = data.rooms
            .reduce((max, room) => Math.max(max, parseInt(room.tab_order) || 0), 0);
        
        const newTabOrder = maxTabOrder + 1;

        // Send request to add the new room
        const addResponse = await apiFetch('add-room', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                room_name: roomName,
                icon: icon,
                tab_order: newTabOrder
            })
        });
        
        if (!addResponse.success) {
            throw new Error(addResponse.error || 'Failed to add room');
        }

        // Reset and hide the form
        const newRoomForm = document.getElementById('new-room-form');
        if (newRoomForm) {
            newRoomForm.style.display = 'none';
            newRoomForm.classList.remove('expanded');
        }
        
        // Show the add button
        const addButton = document.querySelector('button[onclick="showNewRoomCard()"]');
        if (addButton) {
            addButton.style.removeProperty('display');
        }

        // Reload everything, then open the new room so its devices and groups can be picked straight away
        await fetchRooms();
        await loadInitialData();
        await loadRoomList();
        const newRoomId = Number(addResponse.room_id);
        if (newRoomId) {
            toggleRoomCard(newRoomId);
            document.querySelector(`div[data-room-id="${newRoomId}"]`)?.scrollIntoView({ block: 'nearest' });
            showRoomDevicePicker(newRoomId, roomName);
        }

    } catch (error) {
        console.error('Error adding room:', error);
        showError('Failed to add room: ' + error.message);
    }
}

// Add event listeners for icon preview updates
document.addEventListener('DOMContentLoaded', () => {
    // Event listener for the new room icon input
    document.getElementById('new-room-icon')?.addEventListener('input', function(e) {
        const iconPreview = document.querySelector('#new-room-form .icon-preview i');
        if (iconPreview) {
            iconPreview.className = `fa-solid ${e.target.value}`;
        }
    });

    // Existing rooms save as soon as an icon is picked or the name is changed
    document.getElementById('room-list')?.addEventListener('input', function(e) {
        if (e.target.classList.contains('room-icon')) {
            const roomCard = e.target.closest('.room-card');
            if (roomCard) {
                const iconPreview = roomCard.querySelector('.icon-preview i');
                if (iconPreview) {
                    iconPreview.className = `fa-solid ${e.target.value}`;
                }
                if (roomCard.dataset.roomId) saveRoom(roomCard.dataset.roomId);
            }
        }
    });
    document.getElementById('room-list')?.addEventListener('change', function(e) {
        const roomCard = e.target.closest('.room-card[data-room-id]');
        if (roomCard && e.target.classList.contains('room-name') && e.target.value.trim() !== e.target.dataset.saved) {
            saveRoom(roomCard.dataset.roomId);
        }
    });
    
    document.getElementById('room-list')?.addEventListener('click', function(e) {
        if (e.target.closest('.order-btn')) {
            e.stopPropagation();
        }
    });
});
// The devices and groups shown in a room, listed in its expanded card with arrows to reorder them.
// Each move is saved straight away.
let roomContentsState = {};

function renderRoomContents(roomId) {
    const list = document.getElementById(`room-contents-${roomId}`);
    if (!list) return;
    const grid = document.getElementById(`room-${roomId}-devices`);
    const items = grid ? [...grid.querySelectorAll(':scope > .device-card')].map(card => ({
        key: roomCardKey(card),
        name: (card.querySelector('.device-details h3')?.textContent || '').trim(),
        icon: (card.querySelector('.device-icon i')?.className || 'fas fa-plug').replace(/\bfa-(spin|xs|sm|lg|xl|2xl|[1-9]0?x)\b/g, '').replace(/\s+/g, ' ').trim()
    })) : [];
    roomContentsState[roomId] = items;
    drawRoomContents(roomId);
}

function drawRoomContents(roomId) {
    const list = document.getElementById(`room-contents-${roomId}`);
    const items = roomContentsState[roomId] || [];
    if (!list) return;
    if (!items.length) {
        list.innerHTML = '<div class="room-order-empty">No devices or groups are shown in this room.</div>';
        return;
    }
    list.innerHTML = items.map((item, i) => `
        <div class="room-order-item">
            <i class="${escapeHtml(item.icon)} room-order-icon"></i>
            <span class="room-order-name">${escapeHtml(item.name)}</span>
            <button class="order-btn" data-onclick="moveRoomContentsItem(${roomId}, ${i}, -1)" ${i === 0 ? 'disabled' : ''} title="Move up">
                <i class="fas fa-arrow-up"></i>
            </button>
            <button class="order-btn" data-onclick="moveRoomContentsItem(${roomId}, ${i}, 1)" ${i === items.length - 1 ? 'disabled' : ''} title="Move down">
                <i class="fas fa-arrow-down"></i>
            </button>
            <button class="order-btn remove-from-room-btn" data-onclick="removeFromRoom(${roomId}, ${i})" title="Remove from this room">
                <i class="fas fa-times"></i>
            </button>
        </div>
    `).join('');
}

async function moveRoomContentsItem(roomId, index, step) {
    const items = roomContentsState[roomId] || [];
    const target = index + step;
    if (target < 0 || target >= items.length) return;
    [items[index], items[target]] = [items[target], items[index]];
    drawRoomContents(roomId);

    const order = items.map(item => item.key);
    try {
        const response = await apiFetch('update-room-order', {
            method: 'POST',
            body: JSON.stringify({ id: roomId, order })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to save order');
        }
        const room = rooms.find(r => String(r.id) === String(roomId));
        if (room) room.card_order = JSON.stringify(order);
        applyRoomCardOrder(roomId);
    } catch (error) {
        console.error('Error saving room order:', error);
        showError('Failed to save order: ' + error.message);
        renderRoomContents(roomId);  // back to the order actually shown
    }
}

// Take one device, group or thermostat out of a room; it stays in its other rooms
async function removeFromRoom(roomId, index) {
    const items = roomContentsState[roomId] || [];
    const item = items[index];
    if (!item) return;
    items.splice(index, 1);
    drawRoomContents(roomId);

    const without = list => (list || []).map(Number).filter(id => id !== Number(roomId));
    try {
        let response;
        if (item.key.startsWith('d:thermostat-')) {
            const t = (window.thermostats || []).find(t => t.id === item.key.slice('d:thermostat-'.length));
            if (!t) throw new Error('Thermostat not found');
            const rooms = without(t.rooms);
            response = await apiFetch('thermostat-settings', { method: 'POST', body: JSON.stringify({ id: t.id, rooms }) });
            if (response.success) t.rooms = rooms;
        } else if (item.key === 'd:laundry-card') {
            response = await saveLaundryCard({ rooms: without(laundryCardData.rooms) });
        } else if (item.key === 'd:fridge-card') {
            response = await saveFridgeCard({ rooms: without(fridgeCardData.rooms) });
        } else if (item.key.startsWith('d:scene-card-')) {
            const card = sceneCardData.find(c => c.id === Number(item.key.slice('d:scene-card-'.length)));
            if (!card) throw new Error('Card not found');
            response = await saveSceneCardRooms(card.id, without(card.rooms));
        } else if (item.key.startsWith('d:camera-')) {
            const camera = cameraList.find(c => c.id === item.key.slice('d:camera-'.length));
            if (!camera) throw new Error('Camera not found');
            response = await apiFetch('camera-rooms', { method: 'POST', body: JSON.stringify({ id: camera.id, rooms: without(camera.rooms) }) });
            if (response.success) camera.rooms = response.rooms;
        } else {
            const data = await apiFetch('all-devices');
            if (!data.success) throw new Error(data.error || 'Failed to load devices');
            if (item.key.startsWith('g:')) {
                const group = (data.groups || []).find(g => String(g.id) === item.key.slice(2));
                if (!group) throw new Error('Group not found');
                response = await apiFetch('update-device-group', {
                    method: 'POST',
                    body: JSON.stringify({
                        id: group.id,
                        name: group.name || '',
                        model: group.model || '',
                        devices: JSON.parse(group.devices || '[]'),
                        rooms: without(JSON.parse(group.rooms || '[]'))
                    })
                });
            } else {
                const device = (data.devices || []).find(d => d.device === item.key.slice(2));
                if (!device) throw new Error('Device not found');
                response = await apiFetch('update-device-config', {
                    method: 'POST',
                    body: JSON.stringify({
                        device: device.device,
                        rooms: without(device.room_ids ? device.room_ids.split(',') : [])
                    })
                });
            }
        }
        if (!response.success) throw new Error(response.error || 'Failed to remove');

        const count = document.querySelector(`div[data-room-id="${roomId}"] .device-count`);
        if (count) count.textContent = Math.max(0, Number(count.textContent) - 1);
        await loadInitialData();
    } catch (error) {
        console.error('Error removing from room:', error);
        showError(`Failed to remove ${item.name}: ` + error.message);
    }
    renderRoomContents(roomId);  // from what the room actually shows now
}

// Open Room Management with one room's card already expanded (tapping a room's name at the top of its tab)
let roomSettingsOpenedAt = 0;
async function openRoomSettings(roomId) {
    if (Date.now() - roomSettingsOpenedAt < 1000) return;  // a double tap opens it once
    roomSettingsOpenedAt = Date.now();
    showRoomManagement();
    const popup = document.getElementById('room-popup');
    popup.dataset.oneRoom = roomId;
    popup.classList.add('one-room');  // a desktop shows this room alone, in a window (desktop.css)
    await loadRoomList();
    toggleRoomCard(Number(roomId));
    document.querySelector(`div[data-room-id="${roomId}"]`)?.scrollIntoView({ block: 'nearest' });
}

// Rooms > Show in my tabs (my-rooms.php): leave a room off your own tab bar, e.g. one set up for someone else
function roomHiddenForMe(roomId) {
    return (window.homeioUser?.hidden_rooms || []).map(Number).includes(Number(roomId));
}

async function setRoomInMyTabs(roomId, box) {
    try {
        const response = await fetch('my-rooms.php', { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ room: roomId, show: box.checked }) });
        const data = await response.json();
        if (!data.success) throw new Error(data.error || 'Failed to save');
        window.homeioUser.hidden_rooms = data.hidden_rooms;
        const card = box.closest('.room-card');
        card.querySelector('.room-my-hidden').style.display = box.checked ? 'none' : '';
        await fetchRooms();  // redraws the tabs
        await loadInitialData();
    } catch (error) {
        box.checked = !box.checked;
        showError(error.message);
    }
}

// A room's Tab setting: its own tab, or shown as the second half of another room's tab (rooms.tab_with). Only one
// level: a room that has another shown on its tab keeps its own, and rooms already on another's tab aren't offered.
function roomTabSettingHtml(room) {
    const guests = rooms.filter(other => Number(other.tab_with) === Number(room.id));
    if (guests.length) {
        return `<div class="room-tab-setting"><label>Tab</label>
            <span class="room-tab-note">${escapeHtml(guests.map(g => g.room_name).join(', '))} ${guests.length === 1 ? 'is' : 'are'} shown on this room's tab</span></div>`;
    }
    const hosts = rooms.filter(other => other.id !== 1 && Number(other.id) !== Number(room.id) && !other.tab_with);
    return `<div class="room-tab-setting">
            <label for="room-tab-${room.id}">Tab</label>
            <select id="room-tab-${room.id}" data-onchange="saveRoomTab(${room.id}, this)">
                <option value="">Its own tab</option>
                ${hosts.map(host => `<option value="${host.id}" ${Number(room.tab_with) === Number(host.id) ? 'selected' : ''}>
                    Second half of ${escapeHtml(host.room_name)}</option>`).join('')}
            </select>
            <span class="room-saved" aria-live="polite"></span>
            ${room.tab_with ? `<label class="checkbox-item room-tab-icon">
                <input type="checkbox" ${Number(room.tab_icon ?? 1) !== 0 ? 'checked' : ''} data-onchange="saveRoomTabIcon(${room.id}, this)">
                Show its icon on the tab button</label>` : ''}
        </div>`;
}

// A room on another room's tab: whether its icon is stacked on the tab button too (its room page keeps it either way)
async function saveRoomTabIcon(roomId, box) {
    try {
        const response = await apiFetch('room-tab', { method: 'POST', body: JSON.stringify({ id: roomId, tab_icon: box.checked }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const saved = box.closest('.room-tab-setting').querySelector('.room-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        await fetchRooms();  // redraws the tabs
        await loadInitialData();
    } catch (error) {
        box.checked = !box.checked;
        showError(error.message);
    }
}

async function saveRoomTab(roomId, select) {
    try {
        const response = await apiFetch('room-tab', {
            method: 'POST',
            body: JSON.stringify({ id: roomId, tab_with: select.value || null })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        const saved = select.parentElement.querySelector('.room-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        await fetchRooms();  // redraws the tabs
        await loadInitialData();
    } catch (error) {
        showError(error.message);
    }
}

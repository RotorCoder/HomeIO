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

async function deleteRoom(roomId) {
    if (!confirm('Are you sure you want to delete this room? This cannot be undone.')) {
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
        await Promise.all([
            loadRoomList(),
            fetchRooms(),
            createTabs()
        ]);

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
async function moveRoom(roomId, direction) {
    event.stopPropagation();
    
    const currentCard = document.querySelector(`div[data-room-id="${roomId}"]`);
    if (!currentCard) return;

    const allCards = Array.from(document.querySelectorAll('.room-card:not(.system-default)'))
        .sort((a, b) => parseInt(a.dataset.tabOrder) - parseInt(b.dataset.tabOrder));
    
    const currentIndex = allCards.indexOf(currentCard);
    const targetIndex = direction === 'up' ? currentIndex - 1 : currentIndex + 1;

    if (targetIndex < 0 || targetIndex >= allCards.length) return;

    const targetCard = allCards[targetIndex];
    const targetId = targetCard.dataset.roomId;

    try {
        // Update both rooms' orders simultaneously
        await Promise.all([
            apiFetch('update-room', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    id: roomId,
                    room_name: currentCard.querySelector('.room-name').value,
                    icon: currentCard.querySelector('.room-icon').value,
                    tab_order: parseInt(targetCard.dataset.tabOrder)
                })
            }),
            apiFetch('update-room', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    id: targetId,
                    room_name: targetCard.querySelector('.room-name').value,
                    icon: targetCard.querySelector('.room-icon').value,
                    tab_order: parseInt(currentCard.dataset.tabOrder)
                })
            })
        ]);

        // Reload room list and main UI
        await Promise.all([
            loadRoomList(),
            fetchRooms(),
            createTabs()
        ]);

    } catch (error) {
        console.error('Error moving room:', error);
        showError('Failed to move room: ' + error.message);
    }
}

async function loadRoomDeviceList(roomId) {
    try {
        const response = await apiFetch('all-devices');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load devices');
        }

        currentRoomDevices.clear();
        currentRoomGroups.clear();
        deviceRoomIds.clear();
        roomPickerGroups = response.groups || [];
        const devices = response.devices || [];
        const deviceNames = new Map(devices.map(d => [d.device, d.device_name]));

        // Groups first, each with the devices it contains
        const groupItems = roomPickerGroups.map(group => {
            const groupRooms = JSON.parse(group.rooms || '[]').map(Number);
            if (groupRooms.includes(Number(roomId))) {
                currentRoomGroups.add(String(group.id));
            }
            const members = JSON.parse(group.devices || '[]')
                .map(id => deviceNames.get(id))
                .filter(name => name)
                .join(', ');
            return `
                <div class="group-picker-item">
                    <label>
                        <input type="checkbox" data-kind="group" value="${group.id}"
                               ${currentRoomGroups.has(String(group.id)) ? 'checked' : ''}>
                        <span>${escapeHtml(group.name)}</span>
                    </label>
                    ${members ? `<div class="group-details">${escapeHtml(members)}</div>` : ''}
                </div>`;
        });

        // Then devices by type
        const deviceGroups = {
            'Lights': [],
            'Fans': [],
            'Outlets': [],
            'Other': []
        };
        devices.forEach(device => {
            const roomIds = device.room_ids ? device.room_ids.split(',').map(Number) : [];
            deviceRoomIds.set(device.device, roomIds);
            if (roomIds.includes(Number(roomId))) {
                currentRoomDevices.add(device.device);
            }

            const deviceName = device.device_name.toLowerCase();
            if (deviceName.includes('light') || deviceName.includes('lamp')) {
                deviceGroups['Lights'].push(device);
            } else if (deviceName.includes('fan')) {
                deviceGroups['Fans'].push(device);
            } else if (deviceName.includes('outlet') || deviceName.includes('plug')) {
                deviceGroups['Outlets'].push(device);
            } else {
                deviceGroups['Other'].push(device);
            }
        });

        const deviceItem = (kind, value, name, checked) => `
            <div class="device-picker-item">
                <label>
                    <input type="checkbox" data-kind="${kind}" value="${escapeHtml(value)}" ${checked ? 'checked' : ''}>
                    <span>${escapeHtml(name)}</span>
                </label>
            </div>`;
        const section = (title, items) => items.length ? `
            <div class="device-picker-group">
                <h4>${title} (${items.length})</h4>
                ${items.join('')}
            </div>` : '';

        const thermostats = window.thermostats || [];
        document.getElementById('room-device-picker-list').innerHTML =
            section('Groups', groupItems) +
            Object.entries(deviceGroups)
                .map(([title, list]) => section(title, list.map(d =>
                    deviceItem('device', d.device, d.device_name, currentRoomDevices.has(d.device)))))
                .join('') +
            section('Thermostats', thermostats.map(t =>
                deviceItem('thermostat', t.id, t.name, (t.rooms || []).map(Number).includes(Number(roomId)))));

    } catch (error) {
        console.error('Error loading devices:', error);
        showError('Failed to load devices: ' + error.message);
    }
}

// Saves only what changed: each device, group or thermostat keeps its other rooms
async function saveRoomDeviceSelection() {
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
        showError('Failed to save: ' + error.message);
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

        // Get device counts for each room
        const deviceResponse = await apiFetch('all-devices');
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
                <div class="room-card" data-room-id="${room.id}" data-tab-order="${room.tab_order}">
                    <div class="room-card-header" onclick="toggleRoomCard(${room.id})">
                        <div class="room-card-header-content">
                            <i class="fa-solid ${room.icon}"></i>
                            <span>${room.room_name}</span>
                        </div>
                        <div class="room-order-buttons">
                            <button onclick="moveRoom(${room.id}, 'up')" class="order-btn" ${isFirst ? 'disabled' : ''}>
                                <i class="fas fa-arrow-up"></i>
                            </button>
                            <button onclick="moveRoom(${room.id}, 'down')" class="order-btn" ${isLast ? 'disabled' : ''}>
                                <i class="fas fa-arrow-down"></i>
                            </button>
                        </div>
                    </div>
                    <div class="room-card-content">
                        <div class="room-input-group">
                            <button type="button" class="icon-preview" title="Change icon" onclick="openIconPicker(this.nextElementSibling)">
                                <i class="fa-solid ${escapeHtml(room.icon)}"></i>
                            </button>
                            <input type="hidden" class="room-icon" value="${escapeHtml(room.icon)}">
                            <input type="text" class="room-input room-name" value="${escapeHtml(room.room_name)}"
                                   data-saved="${escapeHtml(room.room_name)}" placeholder="Room Name" onkeydown="if (event.key === 'Enter') this.blur()">
                            <span class="room-saved" aria-live="polite"></span>
                        </div>
                        <div class="room-buttons">
                            <button data-name="${escapeHtml(room.room_name)}" onclick="showRoomDevicePicker(${room.id}, this.dataset.name)" class="devices-btn">
                                <i class="fas fa-lightbulb"></i> Devices &amp; Groups
                                <span class="device-count">${deviceCount}</span>
                            </button>
                        </div>
                        <div class="room-contents-title">In this room</div>
                        <div class="room-order-list" id="room-contents-${room.id}"></div>
                        <div class="room-actions">
                            <button onclick="deleteRoom(${room.id})" class="room-delete-btn">
                                <i class="fas fa-trash"></i> Delete room
                            </button>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        // Insert the cards BEFORE the button - exactly like groups.js
        const addButton = roomList.querySelector('.add-room-btn');
        if (addButton) {
            // Remove existing cards while preserving the button
            const cards = roomList.querySelectorAll('.room-card');
            cards.forEach(card => card.remove());
            
            // Insert new cards before the button
            addButton.insertAdjacentHTML('beforebegin', roomCardsHtml);
        } else {
            // Fallback if button not found
            roomList.innerHTML = roomCardsHtml;
        }

    } catch (error) {
        console.error('Error loading room list:', error);
        showError('Failed to load room list: ' + error.message);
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
                    <button type="button" class="icon-preview" title="Choose icon" onclick="openIconPicker(this.nextElementSibling)">
                        <i class="fa-solid fa-house"></i>
                    </button>
                    <input type="hidden" id="new-room-icon" value="fa-house">
                    <input type="text" id="new-room-name" placeholder="Room Name" class="room-input"
                           onkeydown="if (event.key === 'Enter') saveNewRoom()">
                </div>
                <div class="room-actions">
                    <button onclick="cancelNewRoom()" class="room-delete-btn">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button onclick="saveNewRoom()" class="room-save-btn">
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
        roomList.appendChild(newRoomForm);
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
    const addButton = document.querySelector('.add-room-btn');
    if (addButton) {
        addButton.style.display = 'flex';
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
        const addButton = document.querySelector('.add-room-btn');
        if (addButton) {
            addButton.style.display = 'flex';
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
            <button class="order-btn" onclick="moveRoomContentsItem(${roomId}, ${i}, -1)" ${i === 0 ? 'disabled' : ''} title="Move up">
                <i class="fas fa-arrow-up"></i>
            </button>
            <button class="order-btn" onclick="moveRoomContentsItem(${roomId}, ${i}, 1)" ${i === items.length - 1 ? 'disabled' : ''} title="Move down">
                <i class="fas fa-arrow-down"></i>
            </button>
            <button class="order-btn remove-from-room-btn" onclick="removeFromRoom(${roomId}, ${i})" title="Remove from this room">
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

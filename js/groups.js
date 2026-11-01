// js/groups.js

let currentGroupDevices = new Set();
let currentGroupId = null;
let groupsById = new Map();      // group rows from the last load, so edits send the whole group
let groupDeviceInfo = new Map(); // device id -> { name, icon } for the member lists

function showGroupManagement() {
    const popup = document.getElementById('group-popup');
    if (!popup) {
        console.error('Group popup template not found');
        return;
    }
    popup.style.display = 'block';
    loadGroups();
}

function hideGroupPopup() {
    document.getElementById('group-popup').style.display = 'none';
}

function showGroupDevicePicker(groupId, groupName) {
    window.event?.stopPropagation();
    currentGroupId = groupId;
    document.getElementById('device-picker-group-name').textContent = groupName;
    document.getElementById('group-device-picker-list').innerHTML = '';
    document.getElementById('group-device-picker-popup').style.display = 'block';
    loadGroupDeviceList(groupId);
}

function hideGroupDevicePicker() {
    document.getElementById('group-device-picker-popup').style.display = 'none';
    currentGroupId = null;
    currentGroupDevices.clear();
}

function groupDevices(group) {
    try {
        const devices = JSON.parse(group.devices || '[]');
        return Array.isArray(devices) ? devices : [];
    } catch (e) {
        return [];
    }
}

function groupRooms(group) {
    try {
        const rooms = JSON.parse(group.rooms || '[]');
        return Array.isArray(rooms) ? rooms.map(Number) : [];
    } catch (e) {
        return [];
    }
}

function toggleGroupCard(groupId) {
    window.event?.stopPropagation();
    
    // Collapse the other group cards only (forms and other popups' cards are .room-card too)
    document.querySelectorAll('.room-card[data-groups-group-id]').forEach(card => {
        if (card.dataset.groupsGroupId !== groupId.toString()) {
            card.classList.remove('expanded');
            // Reset any expanded content
            const content = card.querySelector('.room-card-content');
            if (content) {
                content.style.display = 'none';
            }
        }
    });
    
    // Toggle the clicked card
    const clickedCard = document.querySelector(`div[data-groups-group-id="${groupId}"]`);
    if (clickedCard) {
        clickedCard.classList.toggle('expanded');
        const content = clickedCard.querySelector('.room-card-content');
        if (content) {
            content.style.display = clickedCard.classList.contains('expanded') ? 'block' : 'none';
        }
    }
}

function showNewGroupCard() {
    // Get references to the elements
    const addButton = document.querySelector('button[onclick="showNewGroupCard()"]');
    const groupList = document.getElementById('group-list');
    
    if (addButton) {
        addButton.style.setProperty('display', 'none', 'important');
    }

    // Check if form already exists
    let newGroupForm = document.getElementById('new-group-form');
    
    // If form doesn't exist, create it
    if (!newGroupForm) {
        newGroupForm = document.createElement('div');
        newGroupForm.id = 'new-group-form';
        newGroupForm.className = 'room-card';
        newGroupForm.innerHTML = `
            <div class="room-card-content">
                <div class="room-input-group">
                    <input type="text" id="new-group-name" placeholder="Group Name" class="room-input"
                           onkeydown="if (event.key === 'Enter') saveNewGroup()">
                </div>
                <div class="room-actions">
                    <button onclick="cancelNewGroup()" class="room-delete-btn">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button onclick="saveNewGroup()" class="room-save-btn">
                        <i class="fas fa-plus"></i> Create
                    </button>
                </div>
            </div>
        `;
    }

    // Reset form fields
    const nameInput = newGroupForm.querySelector('#new-group-name');
    if (nameInput) nameInput.value = '';

    // Show the form, clearing any inline display:none left on its content by an older card toggle
    newGroupForm.style.display = 'block';
    newGroupForm.classList.add('expanded');
    const formContent = newGroupForm.querySelector('.room-card-content');
    if (formContent) formContent.style.display = '';

    // Add form to group list
    if (groupList) {
        groupList.appendChild(newGroupForm);
    } else {
        console.error('Group list container not found');
    }

    // Ensure the form is visible
    newGroupForm.scrollIntoView({ behavior: 'smooth' });
    if (nameInput) nameInput.focus();
    
    // Hide the add button
    if (addButton) {
        addButton.style.display = 'none';
    }
}

function cancelNewGroup() {
    // Hide the form
    const form = document.getElementById('new-group-form');
    if (form) {
        form.style.display = 'none';
    }
    
    // Show the add button
    const addButton = document.querySelector('button[onclick="showNewGroupCard()"]');
    if (addButton) {
        addButton.style.removeProperty('display');
    }
}

// Send a group with some fields changed. The first device is the main one: the group card shows
// its state and buttons.
async function updateGroup(groupId, changes) {
    const group = groupsById.get(String(groupId));
    if (!group) throw new Error('Group not found');
    const body = {
        id: group.id,
        name: group.name || '',
        model: group.model || 'group',
        devices: groupDevices(group),
        rooms: groupRooms(group),
        ...changes
    };
    const response = await apiFetch('update-device-group', { method: 'POST', body: JSON.stringify(body) });
    if (!response.success) {
        throw new Error(response.error || 'Failed to update group');
    }
    group.name = body.name;
    group.devices = JSON.stringify(body.devices);
    group.rooms = JSON.stringify(body.rooms);
    return group;
}

function showGroupSaved(card) {
    const saved = card?.querySelector('.room-saved');
    if (!saved) return;
    saved.textContent = 'Saved';
    clearTimeout(saved.hideTimer);
    saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
}

// Name and rooms save as soon as they change, keeping the card open
async function saveGroup(groupId) {
    const card = document.querySelector(`div[data-groups-group-id="${groupId}"]`);
    if (!card) return;
    
    // The header also has a .group-name (the title text), so read the input specifically
    const nameInput = card.querySelector('input.group-name');
    const groupName = nameInput.value.trim();
    if (!groupName) {
        nameInput.value = nameInput.dataset.saved;  // a group needs a name
        return;
    }
    const selectedRooms = Array.from(card.querySelectorAll('.group-rooms input:checked')).map(cb => parseInt(cb.value));
    
    try {
        await updateGroup(groupId, { name: groupName, rooms: selectedRooms });
        nameInput.value = nameInput.dataset.saved = groupName;
        card.querySelector('.room-card-header .group-name').textContent = groupName;
        card.querySelectorAll('[data-name]').forEach(button => { button.dataset.name = groupName; });
        showGroupSaved(card);
        await loadInitialData();

    } catch (error) {
        console.error('Error saving group:', error);
        showError('Failed to save group: ' + error.message);
    }
}

// The group's devices inside its expanded card: main device first, a star to make another one
// main, and an X to take one out of the group
function groupMembersHtml(group) {
    const devices = groupDevices(group);
    if (!devices.length) {
        return '<div class="room-order-empty">No devices yet. Use Devices to add some.</div>';
    }
    return devices.map((id, i) => {
        const info = groupDeviceInfo.get(id) || { name: id, icon: 'fa-plug' };
        return `
            <div class="room-order-item ${i === 0 ? 'group-main-device' : ''}">
                <i class="fas ${escapeHtml(info.icon)} room-order-icon"></i>
                <span class="room-order-name">${escapeHtml(info.name)}${i === 0 && devices.length > 1 ? ' <small>main</small>' : ''}</span>
                ${devices.length > 1 ? `
                <button class="order-btn group-main-btn" onclick="makeGroupMain(${group.id}, '${escapeHtml(id)}')" ${i === 0 ? 'disabled' : ''}
                        title="${i === 0 ? 'Main device: the group card shows its state and buttons' : 'Make this the main device'}">
                    <i class="${i === 0 ? 'fas' : 'far'} fa-star"></i>
                </button>` : ''}
                <button class="order-btn remove-from-room-btn" onclick="removeFromGroup(${group.id}, '${escapeHtml(id)}')" title="Remove from this group">
                    <i class="fas fa-times"></i>
                </button>
            </div>`;
    }).join('');
}

function redrawGroupMembers(groupId) {
    const group = groupsById.get(String(groupId));
    const card = document.querySelector(`div[data-groups-group-id="${groupId}"]`);
    if (!group || !card) return;
    card.querySelector('.group-members-list').innerHTML = groupMembersHtml(group);
    card.querySelector('.device-count').textContent = groupDevices(group).length;
}

async function makeGroupMain(groupId, deviceId) {
    window.event?.stopPropagation();
    const group = groupsById.get(String(groupId));
    if (!group) return;
    const devices = groupDevices(group);
    try {
        await updateGroup(groupId, { devices: [deviceId, ...devices.filter(d => d !== deviceId)] });
        redrawGroupMembers(groupId);
        await loadInitialData();
    } catch (error) {
        console.error('Error setting main device:', error);
        showError('Failed to set the main device: ' + error.message);
    }
}

async function removeFromGroup(groupId, deviceId) {
    window.event?.stopPropagation();
    const group = groupsById.get(String(groupId));
    if (!group) return;
    try {
        await updateGroup(groupId, { devices: groupDevices(group).filter(d => d !== deviceId) });
        redrawGroupMembers(groupId);
        await loadInitialData();
    } catch (error) {
        console.error('Error removing from group:', error);
        showError('Failed to remove the device: ' + error.message);
    }
}

async function deleteGroup(groupId) {
    window.event?.stopPropagation();
    if (!confirm('Are you sure you want to delete this group? This cannot be undone.')) {
        return;
    }

    try {
        const response = await apiFetch('delete-device-group', {
            method: 'POST',
            body: JSON.stringify({ groupId })
        });
        
        if (!response.success) {
            throw new Error('Failed to delete group');
        }

        await loadGroups();

    } catch (error) {
        console.error('Error deleting group:', error);
        showError('Failed to delete group: ' + error.message);
    }
}

async function moveGroup(groupId, direction) {
    window.event?.stopPropagation();

    try {
        const response = await apiFetch('move-group', {
            method: 'POST',
            body: JSON.stringify({ id: groupId, direction })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to move group');
        }

        // Group order also sets the order of group cards in rooms
        await loadGroups();
        loadInitialData();

    } catch (error) {
        console.error('Error moving group:', error);
        showError('Failed to move group: ' + error.message);
    }
}

async function loadGroupDeviceList(groupId) {
    try {
        const response = await apiFetch('all-devices');
        if (!response.success) {
            throw new Error('Failed to load devices');
        }

        currentGroupDevices.clear();
        (response.groups || []).forEach(group => groupsById.set(String(group.id), group));
        const group = groupsById.get(String(groupId));
        groupDevices(group || {}).forEach(id => currentGroupDevices.add(id));

        // The other groups each device is in (a device normally belongs to one group)
        const otherGroups = new Map();
        (response.groups || []).forEach(g => {
            if (String(g.id) === String(groupId)) return;
            groupDevices(g).forEach(id => otherGroups.set(id, [...(otherGroups.get(id) || []), g.name]));
        });

        const categories = { 'Lights': [], 'Fans': [], 'Plugs & switches': [], 'Appliances': [] };
        response.devices
            .slice()
            .sort((a, b) => a.device_name.localeCompare(b.device_name))
            .forEach(device => {
                const others = otherGroups.get(device.device) || [];
                categories[devicePickerCategory(device)].push(`
                    <div class="device-picker-item" data-search="${escapeHtml((device.device_name + ' ' + others.join(' ')).toLowerCase())}"
                         data-elsewhere="${others.length ? 1 : 0}">
                        <label>
                            <input type="checkbox" value="${escapeHtml(device.device)}" ${currentGroupDevices.has(device.device) ? 'checked' : ''}>
                            <span class="picker-text">
                                <span>${escapeHtml(device.device_name)}</span>
                                ${others.length ? `<small class="picker-sub picker-rooms"><i class="fas fa-layer-group"></i> In ${escapeHtml(others.join(', '))}</small>` : ''}
                            </span>
                        </label>
                    </div>`);
            });

        document.getElementById('group-picker-search').value = '';
        document.getElementById('group-picker-ungrouped').checked = false;
        document.getElementById('group-device-picker-list').innerHTML = Object.entries(categories)
            .filter(([, items]) => items.length)
            .map(([title, items]) => `
                <div class="device-picker-group">
                    <h4>${title} (${items.length})</h4>
                    ${items.join('')}
                </div>
            `).join('');
        filterGroupPicker();

    } catch (error) {
        console.error('Error loading devices:', error);
        showError('Failed to load devices: ' + error.message);
    }
}

function filterGroupPicker() {
    filterDevicePicker(
        document.getElementById('group-device-picker-list'),
        document.getElementById('group-picker-search').value,
        document.getElementById('group-picker-ungrouped').checked
    );
}

// A device ticked here moves out of any other group it was in
async function saveGroupDeviceSelection() {
    const groupId = currentGroupId;
    try {
        const group = groupsById.get(String(groupId));
        if (!group) {
            throw new Error('Group not found');
        }

        let selectedDevices = Array.from(
            document.querySelectorAll('#group-device-picker-list input[type="checkbox"]:checked')
        ).map(cb => cb.value);

        // Keep the existing order (so the main device stays first), new devices after
        const previous = groupDevices(group);
        selectedDevices = [
            ...previous.filter(id => selectedDevices.includes(id)),
            ...selectedDevices.filter(id => !previous.includes(id))
        ];
        const added = selectedDevices.filter(id => !previous.includes(id));

        const updates = [updateGroup(groupId, { devices: selectedDevices })];
        groupsById.forEach(other => {
            if (String(other.id) === String(groupId)) return;
            const devices = groupDevices(other);
            if (devices.some(id => added.includes(id))) {
                updates.push(updateGroup(other.id, { devices: devices.filter(id => !added.includes(id)) }));
            }
        });
        await Promise.all(updates);

        hideGroupDevicePicker();
        await loadGroups();
        toggleGroupCard(groupId);
        await loadInitialData();

    } catch (error) {
        console.error('Error saving device selection:', error);
        showError('Failed to save device selection: ' + error.message);
    }
}

// Creating a group opens it with its device picker straight away
async function saveNewGroup() {
    const groupName = document.getElementById('new-group-name').value.trim();

    if (!groupName) {
        showError('Please enter a group name');
        return;
    }

    try {
        const response = await apiFetch('update-device-group', {
            method: 'POST',
            body: JSON.stringify({
                name: groupName,
                model: 'group',
                devices: []
            })
        });

        if (!response.success) {
            throw new Error('Failed to create group');
        }

        // Hide the form and show the add button
        document.getElementById('new-group-form').style.display = 'none';
        const addButton = document.querySelector('button[onclick="showNewGroupCard()"]');
        if (addButton) {
            addButton.style.removeProperty('display');
        }

        await loadGroups();
        const newGroupId = Number(response.group_id);
        if (newGroupId) {
            toggleGroupCard(newGroupId);
            document.querySelector(`div[data-groups-group-id="${newGroupId}"]`)?.scrollIntoView({ block: 'nearest' });
            showGroupDevicePicker(newGroupId, groupName);
        }

    } catch (error) {
        console.error('Error adding group:', error);
        showError('Failed to add group: ' + error.message);
    }
}

async function loadGroups() {
    try {
        const response = await apiFetch('all-devices');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load groups');
        }

        const groupList = document.getElementById('group-list');
        if (!groupList) {
            console.error('Group list element not found');
            return;
        }

        // Saved order first, name as a tie-breaker
        const sortedGroups = response.groups
            .sort((a, b) => (a.tab_order - b.tab_order) || a.name.localeCompare(b.name));
        groupsById = new Map(sortedGroups.map(group => [String(group.id), group]));
        groupDeviceInfo = new Map(response.devices.map(d => [d.device, {
            name: d.preferredName || d.device_name,
            icon: d.icon || ({ 'Lights': 'fa-lightbulb', 'Fans': 'fa-fan' }[devicePickerCategory(d)] || 'fa-plug')
        }]));

        // Room 1 is the hidden default room, so it isn't offered
        const roomChoices = response.rooms.filter(room => Number(room.id) !== 1);
        const roomCheckboxes = group => {
            const rooms = groupRooms(group);
            return roomChoices.map(room => `
                <label class="checkbox-item">
                    <input type="checkbox" value="${room.id}" ${rooms.includes(Number(room.id)) ? 'checked' : ''}>
                    ${escapeHtml(room.room_name)}
                </label>`).join('');
        };

        // Build the group cards HTML
        const groupCardsHtml = sortedGroups.map((group, index) => `
            <div class="room-card" data-groups-group-id="${group.id}">
                <div class="room-card-header" onclick="toggleGroupCard(${group.id})">
                    <div class="room-card-header-content">
                        <i class="fas fa-layer-group"></i>
                        <span class="group-name">${escapeHtml(group.name)}</span>
                    </div>
                    <div class="room-order-buttons">
                        <button onclick="moveGroup(${group.id}, 'up')" class="order-btn" ${index === 0 ? 'disabled' : ''}>
                            <i class="fas fa-arrow-up"></i>
                        </button>
                        <button onclick="moveGroup(${group.id}, 'down')" class="order-btn" ${index === sortedGroups.length - 1 ? 'disabled' : ''}>
                            <i class="fas fa-arrow-down"></i>
                        </button>
                    </div>
                </div>
                <div class="room-card-content">  
                    <div class="room-input-group">
                        <input type="text" class="room-input group-name" value="${escapeHtml(group.name)}" data-saved="${escapeHtml(group.name)}"
                               placeholder="Group Name" onkeydown="if (event.key === 'Enter') this.blur()">
                        <span class="room-saved" aria-live="polite"></span>
                    </div>
                    <div class="group-rooms-field">
                        <label>Rooms</label>
                        <div class="checkbox-list group-rooms">${roomCheckboxes(group)}</div>
                    </div>
                    <div class="room-buttons">
                        <button data-name="${escapeHtml(group.name)}" onclick="showGroupDevicePicker(${group.id}, this.dataset.name)" class="devices-btn">
                            <i class="fas fa-lightbulb"></i> Devices
                            <span class="device-count">${groupDevices(group).length}</span>
                        </button>
                    </div>
                    <div class="room-contents-title">In this group</div>
                    <div class="room-order-list group-members-list">${groupMembersHtml(group)}</div>
                    <div class="room-actions">
                        <button onclick="deleteGroup(${group.id})" class="room-delete-btn">
                            <i class="fas fa-trash"></i> Delete group
                        </button>
                    </div>
                </div>
            </div>
        `).join('');

        // Insert the cards BEFORE the button
        const addButton = groupList.querySelector('.add-room-btn');
        if (addButton) {
            // Remove existing cards while preserving the button
            const cards = groupList.querySelectorAll('.room-card[data-groups-group-id]');
            cards.forEach(card => card.remove());
            
            // Insert new cards before the button
            addButton.insertAdjacentHTML('beforebegin', groupCardsHtml);
        } else {
            // Fallback if button not found
            groupList.innerHTML = groupCardsHtml;
        }

    } catch (error) {
        console.error('Error loading groups:', error);
        showError('Failed to load groups: ' + error.message);
    }
}

// Initialize event listeners
document.addEventListener('DOMContentLoaded', () => {
    const groupList = document.getElementById('group-list');
    groupList?.addEventListener('click', function(e) {
        if (e.target.closest('button')) {
            e.stopPropagation();
        }
    });

    // A name change (on Enter or leaving the field) or a room tick saves the group
    groupList?.addEventListener('change', function(e) {
        const card = e.target.closest('.room-card[data-groups-group-id]');
        if (!card) return;
        const isName = e.target.matches('input.group-name') && e.target.value.trim() !== e.target.dataset.saved;
        if (isName || e.target.closest('.group-rooms')) {
            saveGroup(card.dataset.groupsGroupId);
        }
    });
});

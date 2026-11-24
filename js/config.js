// js/config.js

// Configuration popup functions
function hideConfigMenu() {
    const popup = document.getElementById('config-popup');
    if (popup) {
        popup.style.display = 'none';
    }
}

async function showConfigMenu(deviceId) {
    const deviceElement = document.getElementById(`device-${deviceId}`);
    const popup = document.getElementById('config-popup');
    
    if (!deviceElement || !popup) {
        console.error('Required elements not found');
        return;
    }

    try {
        // Load device config first
        const configResponse = await apiFetch(`device-config?device=${deviceId}`);
        if (!configResponse.success) {
            throw new Error(configResponse.error || 'Failed to load device configuration');
        }
        const configData = configResponse;

        // Set form title and basic info
        document.getElementById('config-device-title').textContent = deviceElement.dataset.fullGroupName || deviceElement.dataset.fullDeviceName;
        document.getElementById('config-device-id').value = deviceId;
        document.getElementById('config-device-name').value = deviceElement.dataset.fullGroupName || deviceElement.dataset.fullDeviceName;
        document.getElementById('config-brand').value = deviceStates.get(deviceId)?.brand || 'Unknown';
        document.getElementById('config-model').value = deviceElement.dataset.model || '';

        // Safely set all form values with null checks
        const setInputValue = (elementId, value) => {
            const element = document.getElementById(elementId);
            if (element) {
                element.value = value || '';
            }
        };

        // Set preferred name
        setInputValue('config-preferred-name', configData.preferredName);

        // Icon override and spin setting apply to devices only; groups keep their default icon
        const isGroup = Boolean(deviceElement.dataset.groupId);
        popup.querySelector('.device-icon-setting').style.display = isGroup ? 'none' : '';
        popup.querySelector('.device-refresh-setting').style.display = isGroup ? 'none' : '';
        document.getElementById('config-refresh-status').textContent = '';
        if (!isGroup) {
            const deviceName = deviceElement.dataset.fullDeviceName;
            popup.dataset.defaultIcon = getDefaultDeviceIcon(deviceName);
            const iconInput = document.getElementById('config-icon');
            iconInput.value = configData.icon || '';
            iconInput.placeholder = `Default (${popup.dataset.defaultIcon})`;
            document.getElementById('config-spin').checked =
                iconSpinsWhenOn({ spin_when_on: configData.spin_when_on, device_name: deviceName });
            updateConfigIconPreview();
        }

        // Only show settings the device supports (groups take their commands from their first member)
        const supportedCmds = JSON.parse(deviceElement.dataset.supportedCmds || '[]') || [];
        popup.querySelectorAll('.brightness-setting').forEach(field => {
            field.style.display = supportedCmds.includes('brightness') ? '' : 'none';
        });
        popup.querySelectorAll('.color-temp-setting').forEach(field => {
            field.style.display = supportedCmds.includes('colorTem') ? '' : 'none';
        });

        // Set brightness values
        setInputValue('config-low', configData.low);
        setInputValue('config-medium', configData.medium);
        setInputValue('config-high', configData.high);
        // Values outside the presets (from the old number field) show as "Leave as is"
        const colorTemp = document.getElementById('config-color-temp');
        colorTemp.value = String(configData.preferredColorTem ?? '');
        if (colorTemp.selectedIndex === -1) colorTemp.value = '';

        const roomsList = document.getElementById('config-rooms');
        if (roomsList) {
            roomsList.innerHTML = rooms.map(room => 
                `<div class="checkbox-item">
                    <input type="checkbox" id="room-${room.id}" value="${room.id}" 
                        ${configData.rooms && configData.rooms.includes(parseInt(room.id)) ? 'checked' : ''}>
                    <label for="room-${room.id}">${room.room_name}</label>
                </div>`
            ).join('');
        }
        
        const groupsList = document.getElementById('config-groups');
        if (groupsList && window.apiResponse && window.apiResponse.groups) {
            groupsList.innerHTML = window.apiResponse.groups
                .map(group => 
                    `<div class="checkbox-item">
                        <input type="checkbox" id="group-${group.id}" value="${group.id}" 
                            ${configData.groups && configData.groups.includes(parseInt(group.id)) ? 'checked' : ''}>
                        <label for="group-${group.id}">${group.name}</label>
                    </div>`
                ).join('');
        }
        
                // Finally show the popup
                popup.style.display = 'block';
        
            } catch (error) {
                console.error('Configuration error:', error);
                showError('Failed to load device configuration: ' + error.message);
            }
        }

// Refresh button: re-read the device's state from its app now instead of waiting for the next update
async function refreshConfigDevice() {
    const deviceId = document.getElementById('config-device-id').value;
    const button = document.getElementById('config-refresh-btn');
    const status = document.getElementById('config-refresh-status');
    const icon = button.querySelector('i');

    button.disabled = true;
    icon.classList.add('fa-spin');
    status.textContent = '';
    try {
        const response = await apiFetch('refresh-device', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ device: deviceId })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to refresh device');
        }
        await loadInitialData();
        status.textContent = 'Updated';
        clearTimeout(status.hideTimer);
        status.hideTimer = setTimeout(() => { status.textContent = ''; }, 1500);
    } catch (error) {
        showError('Failed to refresh device: ' + error.message);
        console.error('Refresh error:', error);
    } finally {
        button.disabled = false;
        icon.classList.remove('fa-spin');
    }
}

// Every setting saves as soon as it changes (text and number fields on Enter or leaving the field)
async function saveDeviceConfig() {
    const deviceId = document.getElementById('config-device-id').value;
    const deviceElement = document.getElementById(`device-${deviceId}`);
    const model = document.getElementById('config-model').value;
    const groupId = deviceElement?.dataset.groupId;
    
    try {
        // Groups and devices share the same brightness/color fields
        const formContainer = document.getElementById('regular-config-elements');
            
        // Get selected rooms
        const selectedRooms = Array.from(
            document.querySelectorAll('#config-rooms input[type="checkbox"]:checked')
        ).map(cb => parseInt(cb.value));
        
        // Get selected groups
        const selectedGroups = Array.from(
            document.querySelectorAll('#config-groups input[type="checkbox"]:checked')
        ).map(cb => parseInt(cb.value));

        const config = {
            device: deviceId,
            isGroup: Boolean(groupId),
            rooms: selectedRooms,
            groups: selectedGroups,
            preferredName: document.getElementById('config-preferred-name').value.trim(),
            low: parseInt(formContainer.querySelector('input[id$="config-low"]').value) || 0,
            medium: parseInt(formContainer.querySelector('input[id$="config-medium"]').value) || 0,
            high: parseInt(formContainer.querySelector('input[id$="config-high"]').value) || 0,
            preferredColorTem: document.getElementById('config-color-temp').value,
        };

        if (!groupId) {
            const icon = normalizeIconName(document.getElementById('config-icon').value);
            if (icon && !/^fa-[a-z0-9-]+$/.test(icon)) {
                throw new Error(`"${icon}" is not a Font Awesome icon name`);
            }
            config.icon = icon;
            config.spin_when_on = document.getElementById('config-spin').checked ? 1 : 0;
        }

        const configResponse = await apiFetch('update-device-config', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(config)
        });
        
        if (!configResponse.success) {
            throw new Error(configResponse.error || 'Failed to update device configuration');
        }
        
        const saved = document.getElementById('config-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        loadInitialData();
        
    } catch (error) {
        showError('Failed to update configuration: ' + error.message);
        console.error('Configuration error:', error);
    }
}

// Accept "house", "fa-house" or "fa-solid fa-house"
function normalizeIconName(value) {
    const name = (value || '').trim().toLowerCase().split(/\s+/).pop();
    if (!name) return '';
    return name.startsWith('fa-') ? name : `fa-${name}`;
}

function updateConfigIconPreview() {
    const popup = document.getElementById('config-popup');
    const icon = normalizeIconName(document.getElementById('config-icon').value) || popup.dataset.defaultIcon || 'fa-plug';
    document.getElementById('config-icon-preview').className = `fa-solid ${icon}`;
}

function resetConfigIcon() {
    document.getElementById('config-icon').value = '';
    updateConfigIconPreview();
    saveDeviceConfig();
}

let configSaveTimer = null;
function queueDeviceConfigSave() {
    clearTimeout(configSaveTimer);
    configSaveTimer = setTimeout(saveDeviceConfig, 300);  // ticking several boxes quickly sends one save
}

document.addEventListener('DOMContentLoaded', () => {
    // The icon picker sets the hidden field and fires "input"
    document.getElementById('config-icon')?.addEventListener('input', () => {
        updateConfigIconPreview();
        queueDeviceConfigSave();
    });
    document.getElementById('device-config-form')?.addEventListener('change', e => {
        if (!e.target.readOnly) queueDeviceConfigSave();
    });
    document.getElementById('device-config-form')?.addEventListener('submit', e => e.preventDefault());
});

function handleGroupActionChange() {
    const action = document.getElementById('config-group-action').value;
    const groupNameContainer = document.getElementById('group-name-container');
    const existingGroupsContainer = document.getElementById('existing-groups-container');
    
    window.groupAction = action;
    
    groupNameContainer.style.display = action === 'create' ? 'block' : 'none';
    existingGroupsContainer.style.display = action === 'join' ? 'block' : 'none';
}

async function loadAvailableGroups(model) {
    try {
        const response = await apiFetch(`api/available-groups?model=${model}`);
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error);
        }
        
        const groupSelect = document.getElementById('config-existing-groups');
        groupSelect.innerHTML = data.groups.map(group => 
            `<option value="${group.id}">${group.name}</option>`
        ).join('');
        
    } catch (error) {
        showError('Failed to load available groups: ' + error.message);
    }
}

async function deleteDeviceGroup(groupId) {
    if (!confirm('Delete this group? Its devices stay, just no longer grouped. This cannot be undone.')) {
        return;
    }
    
    try {
        const response = await apiFetch('api/delete-device-group', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({ groupId: groupId })
        });
        
        const data = await response;
        if (!data.success) {
            throw new Error(data.error || 'Failed to delete group');
        }
        
        hideConfigMenu();
        loadInitialData();
        
    } catch (error) {
        showError('Failed to delete group: ' + error.message);
    }
}

function showConfigError(message) {
    const errorElement = document.getElementById('config-error-message');
    if (errorElement) {
        errorElement.textContent = message;
        errorElement.style.display = 'block';
    }
}

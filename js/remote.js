// js/remote.js

let currentRemoteName = null;
let currentButtonNumber = null;

function showRemoteManagement() {
    const popup = document.getElementById('remote-popup');
    if (!popup) {
        console.error('Remote popup template not found');
        return;
    }
    popup.style.display = 'block';
    loadRemoteButtonMappings();
}

function hideRemotePopup() {
    document.getElementById('remote-popup').style.display = 'none';
}

function hideButtonTargetPicker() {
    document.getElementById('button-target-popup').style.display = 'none';
    currentRemoteName = null;
    currentButtonNumber = null;
}

async function loadRemoteButtonMappings() {
    try {
        // Get remote button mappings from the database
        const response = await apiFetch('remote-mappings');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load remote mappings');
        }

        // Names for mapped devices and groups
        remoteTargetNames = new Map();
        const targets = await apiFetch('all-devices');
        if (targets.success) {
            remoteTargetData = { devices: targets.devices || [], groups: targets.groups || [] };
            (targets.devices || []).forEach(d => remoteTargetNames.set('device:' + d.device, d.preferredName || d.device_name));
            (targets.groups || []).forEach(g => remoteTargetNames.set('group:' + g.id, g.name));
        }

        remoteDisplayNames = response.names || {};
        remoteHidden = new Set(response.hidden || []);

        // What the Hue app makes Hue remote buttons do; the screen still works if the bridge can't be reached
        hueRemoteActions = {};
        hueRemoteDevices = {};
        remoteStats = response.stats || {};
        try {
            const hue = await apiFetch('hue-remote-config');
            if (hue.success) {
                hueRemoteActions = hue.remotes || {};
                hueRemoteDevices = hue.devices || {};
            }
        } catch (e) {
            console.warn('Could not read Hue remote setup:', e);
        }

        // Group mappings by remote name
        const remoteGroups = {};
        response.mappings.forEach(mapping => {
            if (!remoteGroups[mapping.remote_name]) {
                remoteGroups[mapping.remote_name] = [];
            }
            remoteGroups[mapping.remote_name].push(mapping);
        });

        // List every Hue remote on the bridge, and every button the Hue app uses,
        // even ones not pressed since HomeIO started listening
        // Hue remotes list every button and its hold, so ones the Hue app doesn't use can get an action
        // before they're ever pressed
        Object.entries(hueRemoteDevices).forEach(([remoteName, device]) => {
            const list = remoteGroups[remoteName] || (remoteGroups[remoteName] = []);
            for (let button = 1; button <= (device.buttons || 0); button++) {
                [button, button + HOLD_OFFSET].forEach(number => {
                    if (!list.some(m => m.button_number == number)) {
                        list.push({ remote_name: remoteName, button_number: number, mapped: 0 });
                    }
                });
            }
        });
        Object.entries(hueRemoteActions).forEach(([remoteName, buttons]) => {
            const list = remoteGroups[remoteName] || (remoteGroups[remoteName] = []);
            Object.keys(buttons).forEach(number => {
                if (!list.some(m => m.button_number == number)) {
                    list.push({ remote_name: remoteName, button_number: Number(number), mapped: 0 });
                }
            });
        });

        // Hidden remotes are left out unless "Show hidden" is on
        const hiddenCount = Object.keys(remoteGroups).filter(name => remoteHidden.has(name)).length;
        const toggle = document.getElementById('remote-hidden-toggle');
        if (toggle) {
            toggle.hidden = hiddenCount === 0;
            toggle.innerHTML = showHiddenRemotes
                ? '<i class="fas fa-eye-slash"></i> <span>Hide hidden</span>'
                : `<i class="fas fa-eye"></i> <span>Show hidden (${hiddenCount})</span>`;
        }

        // Generate HTML for each remote
        const remoteList = document.getElementById('remote-list');
        remoteList.innerHTML = Object.entries(remoteGroups)
            .filter(([remoteName]) => showHiddenRemotes || !remoteHidden.has(remoteName))
            .map(([remoteName, mappings]) => `
                <div class="room-card ${remoteHidden.has(remoteName) ? 'remote-is-hidden' : ''}" data-remote="${escapeHtml(remoteName)}">
                    <div class="room-card-header" onclick="toggleRemoteCard(this.parentElement.dataset.remote)">
                        <div class="room-card-header-content">
                            <i class="fas fa-gamepad"></i>
                            <span class="remote-title">${escapeHtml(remoteDisplayNames[remoteName] || remoteName)}</span>
                        </div>
                    </div>
                    <div class="room-card-content">
                        <div class="remote-details">${remoteHidden.has(remoteName) ? 'Hidden · ' : ''}${escapeHtml(remoteDetails(remoteName, mappings))}</div>
                        <div class="group-rooms-field">
                            <label>Name</label>
                            <div class="remote-rename room-input-group">
                                <input type="text" class="room-input remote-name-input" maxlength="50"
                                       placeholder="Preferred name (e.g. Bedroom Remote)"
                                       value="${escapeHtml(remoteDisplayNames[remoteName] || '')}"
                                       data-saved="${escapeHtml(remoteDisplayNames[remoteName] || '')}"
                                       data-remote="${escapeHtml(remoteName)}"
                                       onkeydown="if (event.key === 'Enter') this.blur()"
                                       onchange="if (this.value.trim() !== this.dataset.saved) saveRemoteName(this.dataset.remote, this.value)">
                                <span class="room-saved" aria-live="polite"></span>
                            </div>
                        </div>
                        <div class="remote-card-buttons">
                            <button class="remote-history-btn" data-remote="${escapeHtml(remoteName)}" onclick="showRemoteHistory(this.dataset.remote)">
                                <i class="fas fa-clock-rotate-left"></i> Press History
                            </button>
                            <button class="remote-hide-btn" data-remote="${escapeHtml(remoteName)}"
                                    onclick="setRemoteHidden(this.dataset.remote, ${remoteHidden.has(remoteName) ? 'false' : 'true'})"
                                    title="${remoteHidden.has(remoteName) ? 'Show this remote in the list again' : 'Leave this remote out of the list; its buttons keep working'}">
                                <i class="fas ${remoteHidden.has(remoteName) ? 'fa-eye' : 'fa-eye-slash'}"></i> ${remoteHidden.has(remoteName) ? 'Unhide' : 'Hide'}
                            </button>
                        </div>
                        <div class="button-mappings">
                            ${mappings.sort((a, b) => a.button_number - b.button_number)
                                     .map(mapping => createButtonMappingHtml(mapping))
                                     .join('')}
                        </div>
                    </div>
                </div>
            `).join('');

    } catch (error) {
        console.error('Error loading remote mappings:', error);
        showError('Failed to load remote mappings: ' + error.message);
    }
}

let remoteTargetNames = new Map();

// Hue remotes report a hold of button N as button N + 10
const HOLD_OFFSET = 10;

function buttonBadge(number) {
    return number > HOLD_OFFSET ? number - HOLD_OFFSET : number;
}

function buttonLabel(number) {
    return number > HOLD_OFFSET ? `Hold button ${number - HOLD_OFFSET}` : `Button ${number}`;
}

function holdTag(number) {
    return number > HOLD_OFFSET ? '<span class="button-hold-tag">Hold</span>' : '';
}

// Plain-English summary of what a button does, e.g. "Cycles Off → On" or "Turns off"
function describeButtonCommand(mapping) {
    const cap = s => s.charAt(0).toUpperCase() + s.slice(1);
    if (mapping.command_name === 'toggle') {
        let states = [];
        try { states = JSON.parse(mapping.toggle_states || '[]') || []; } catch (e) { /* show no states */ }
        if (!states.length) return 'Toggles';
        return states.length === 1 ? `Sets ${cap(states[0])}` : `Cycles ${states.map(cap).join(' → ')}`;
    }
    if (mapping.command_name === 'turn') return `Turns ${mapping.command_value || 'on/off'}`;
    if (mapping.command_name === 'brightness') {
        const level = mapping.command_value;
        if (BRIGHTNESS_PRESETS.includes(level)) {
            const percent = targetPresets(mapping.target_type, mapping.target_id)[level];
            return `Sets ${cap(level)} (${percent}%)`;
        }
        return `Brightness ${level}%`;
    }
    return mapping.command_name || '';
}

// Devices and groups from all-devices, for names and brightness presets
let remoteTargetData = { devices: [], groups: [] };
const BRIGHTNESS_PRESETS = ['low', 'medium', 'high'];

// A target's current Low/Medium/High; a group shows its first light's, like its card
function targetPresets(type, id) {
    let deviceId = id;
    if (type === 'group') {
        const group = remoteTargetData.groups.find(g => String(g.id) === String(id));
        let members = [];
        try { members = JSON.parse(group?.devices || '[]') || []; } catch (e) { /* no members */ }
        deviceId = members[0];
    }
    const device = remoteTargetData.devices.find(d => d.device === deviceId) || {};
    return {
        low: Number(device.low ?? 25),
        medium: Number(device.medium ?? 50),
        high: Number(device.high ?? 100)
    };
}

// Show the selected target's percentages next to Low/Medium/High in the button picker
function updateBrightnessLabels() {
    const type = document.getElementById('button-target-type').value;
    const id = document.getElementById('button-target-id').value;
    const presets = targetPresets(type, id);
    const levelSelect = document.getElementById('button-brightness-level');
    BRIGHTNESS_PRESETS.forEach(level => {
        levelSelect.querySelector(`option[value="${level}"]`).textContent =
            `${level.charAt(0).toUpperCase() + level.slice(1)} (${presets[level]}% now)`;
    });
    document.getElementById('button-brightness-hint').textContent = type === 'group'
        ? 'Low, Medium and High use each light\'s own setting when pressed.'
        : 'Low, Medium and High follow this device\'s setting when pressed.';
}

function handleBrightnessLevelChange() {
    const custom = document.getElementById('button-brightness-level').value === 'custom';
    document.getElementById('button-command-value').style.display = custom ? '' : 'none';
    document.getElementById('button-brightness-hint').style.display = custom ? 'none' : '';
}

let hueRemoteActions = {};
let hueRemoteDevices = {};
let remoteStats = {};

// Govee remote models, from the number in names like "GV5125615A"
const GOVEE_REMOTE_BUTTONS = { '5122': 1, '5125': 6, '5126': 2 };

// "GV5125615A · Govee H5125 · 6 buttons · Last press 5 days ago"
function remoteDetails(remoteName, mappings) {
    const parts = [];
    if (remoteDisplayNames[remoteName]) parts.push(remoteName);

    const hue = hueRemoteDevices[remoteName];
    const govee = /^GV(\d{4})/.exec(remoteName);
    const physical = new Set(mappings.map(m => m.button_number > HOLD_OFFSET ? m.button_number - HOLD_OFFSET : m.button_number));
    if (hue) {
        parts.push(hue.product.startsWith('Hue') ? hue.product : `Hue ${hue.product}`);
        parts.push(`${hue.buttons} buttons`);
    } else if (govee) {
        parts.push(`Govee H${govee[1]}`);
        const count = GOVEE_REMOTE_BUTTONS[govee[1]] || Math.max(0, ...physical);
        parts.push(`${count} button${count === 1 ? '' : 's'}`);
    } else if (remoteStats[remoteName]?.is_hue) {
        parts.push('Hue');
    }

    // Latest of HomeIO's own record and, for Hue remotes, the bridge's
    const lastSeen = [remoteStats[remoteName]?.last_seen, hue?.last_press].filter(Boolean).sort().pop();
    parts.push(lastSeen ? `Last press ${timeAgo(lastSeen) || formatUserDate(lastSeen)}` : 'No presses yet');
    return parts.join(' · ');
}

// The Hue app's action for this button, if it has one
function hueAction(mapping) {
    return (hueRemoteActions[mapping.remote_name] || {})[mapping.button_number] || null;
}

function createButtonMappingHtml(mapping) {
    const mapped = mapping.mapped == 1 && mapping.target_id;
    const hue = hueAction(mapping);

    // Set up in the Hue app: show what it does instead of HomeIO setup
    if (hue && !mapped) {
        return `
            <div class="button-mapping button-hue">
                <div class="button-number">${buttonBadge(mapping.button_number)}</div>
                <div class="button-target">
                    <div class="button-target-name">
                        ${holdTag(mapping.button_number)}<span class="button-hue-tag">Hue app</span>
                    </div>
                    <div class="button-target-action">${escapeHtml(hue)}</div>
                </div>
            </div>
        `;
    }

    const targetName = mapped
        ? (remoteTargetNames.get(`${mapping.target_type}:${mapping.target_id}`) || `Unknown ${mapping.target_type}`)
        : '';

    return `
        <div class="button-mapping ${mapped ? '' : 'button-unmapped'}">
            <div class="button-number">${buttonBadge(mapping.button_number)}</div>
            <div class="button-target">
                ${mapped ? `
                    <div class="button-target-name">
                        ${holdTag(mapping.button_number)}
                        <i class="fas ${mapping.target_type === 'group' ? 'fa-object-group' : 'fa-plug'}"></i>
                        ${escapeHtml(targetName)}
                    </div>
                    <div class="button-target-action">${escapeHtml(describeButtonCommand(mapping))}</div>
                    ${hue ? `<div class="button-hue-conflict"><i class="fas fa-triangle-exclamation"></i> Hue app also does: ${escapeHtml(hue)}</div>` : ''}
                ` : `<div class="button-target-name">${holdTag(mapping.button_number)}Not set</div>`}
            </div>
            <button class="config-btn" data-remote="${escapeHtml(mapping.remote_name)}"
                    onclick="showButtonTargetPicker(this.dataset.remote, ${mapping.button_number})" title="Configure ${buttonLabel(mapping.button_number).toLowerCase()}">
                <i class="fas fa-lg fa-cog"></i>
            </button>
        </div>
    `;
}

function toggleRemoteCard(remoteName) {
    // Collapse the other remote cards only (forms and other popups' cards are .room-card too)
    document.querySelectorAll('.room-card[data-remote]').forEach(card => {
        if (card.dataset.remote !== remoteName) {
            card.classList.remove('expanded');
            const content = card.querySelector('.room-card-content');
            if (content) {
                content.style.display = 'none';
            }
        }
    });
    
    // Toggle the clicked card
    const clickedCard = document.querySelector(`div[data-remote="${CSS.escape(remoteName)}"]`);
    if (clickedCard) {
        clickedCard.classList.toggle('expanded');
        const content = clickedCard.querySelector('.room-card-content');
        if (content) {
            content.style.display = clickedCard.classList.contains('expanded') ? 'block' : 'none';
        }
    }
}

async function showButtonTargetPicker(remoteName, buttonNumber) {
    currentRemoteName = remoteName;
    currentButtonNumber = buttonNumber;

    // Update popup header
    document.getElementById('button-target-remote-name').textContent = remoteName;
    document.getElementById('button-target-number').textContent = buttonLabel(buttonNumber);

    try {
        // Get current mapping if it exists
        // Hue remote names have spaces ("Hue dimmer switch 4"), which break the URL unencoded
        const response = await apiFetch(`remote-mapping?remote=${encodeURIComponent(remoteName)}&button=${buttonNumber}`);
        if (!response.success) {
            throw new Error(response.error || 'Failed to load button mapping');
        }

        const mapping = response.mapping;

        // Set current values
        document.getElementById('button-target-type').value = mapping?.target_type || 'device';
        document.getElementById('button-command-type').value = mapping?.command_name || 'toggle';

        // Load targets based on type
        await loadTargets(mapping?.target_type || 'device', mapping?.target_id);

        // Set command options (cleared first, so another button's settings don't carry over)
        let states = [];
        if (mapping?.command_name === 'toggle' && mapping?.toggle_states) {
            try { states = JSON.parse(mapping.toggle_states) || []; } catch (e) { /* none */ }
        }
        document.querySelectorAll('.toggle-states-options input').forEach(cb => {
            cb.checked = states.includes(cb.value);
        });
        document.getElementById('button-turn-value').value =
            mapping?.command_name === 'turn' && mapping.command_value === 'off' ? 'off' : 'on';
        const level = mapping?.command_name === 'brightness' ? mapping.command_value : null;
        document.getElementById('button-brightness-level').value =
            !level ? 'medium' : BRIGHTNESS_PRESETS.includes(level) ? level : 'custom';
        document.getElementById('button-command-value').value =
            level && !BRIGHTNESS_PRESETS.includes(level) ? level : '';

        // Show appropriate command options
        document.getElementById('button-target-id').onchange = updateBrightnessLabels;
        updateBrightnessLabels();
        handleBrightnessLevelChange();
        handleCommandTypeChange();

        // Show the popup
        document.getElementById('button-target-popup').style.display = 'block';

    } catch (error) {
        console.error('Error loading button mapping:', error);
        showError('Failed to load button mapping: ' + error.message);
    }
}

async function loadTargets(type, selectedId = null) {
    try {
        const response = await apiFetch('all-devices');
        if (!response.success) {
            throw new Error('Failed to load targets');
        }

        remoteTargetData = { devices: response.devices || [], groups: response.groups || [] };
        const targetSelect = document.getElementById('button-target-id');
        targetSelect.innerHTML = '';

        if (type === 'device') {
            // The name HomeIO shows, plus brand and offline state: the app name alone can match another
            // device's HomeIO name (a Hue plug renamed "Bedroom - Fan" next to an old VeSync "Bedroom - Fan")
            const displayName = d => d.preferredName || d.device_name;
            const brandName = { hue: 'Hue', govee: 'Govee', vesync: 'VeSync' };
            response.devices
                .sort((a, b) => displayName(a).localeCompare(displayName(b)))
                .forEach(device => {
                    const option = document.createElement('option');
                    option.value = device.device;
                    const details = [brandName[device.brand] || device.brand];
                    if (device.online == 0) details.push('offline');
                    option.textContent = `${displayName(device)} (${details.join(', ')})`;
                    option.selected = device.device === selectedId;
                    targetSelect.appendChild(option);
                });
        } else {
            response.groups
                .sort((a, b) => a.name.localeCompare(b.name))
                .forEach(group => {
                    const option = document.createElement('option');
                    option.value = group.id;
                    option.textContent = group.name;
                    option.selected = String(group.id) === String(selectedId);  // saved ids are strings
                    targetSelect.appendChild(option);
                });
        }

    } catch (error) {
        console.error('Error loading targets:', error);
        showError('Failed to load targets: ' + error.message);
    }
}

function handleTargetTypeChange() {
    const type = document.getElementById('button-target-type').value;
    loadTargets(type).then(updateBrightnessLabels);
}

function handleCommandTypeChange() {
    const commandType = document.getElementById('button-command-type').value;
    const toggleStatesContainer = document.getElementById('toggle-states-container');

    toggleStatesContainer.style.display = commandType === 'toggle' ? 'block' : 'none';
    document.getElementById('turn-value-container').style.display = commandType === 'turn' ? 'block' : 'none';
    document.getElementById('brightness-value-container').style.display = commandType === 'brightness' ? 'block' : 'none';
}

async function saveButtonMapping() {
    try {
        const targetType = document.getElementById('button-target-type').value;
        const targetId = document.getElementById('button-target-id').value;
        const commandType = document.getElementById('button-command-type').value;

        let commandValue = null;
        let toggleStates = null;

        if (commandType === 'toggle') {
            toggleStates = Array.from(document.querySelectorAll('.toggle-states-options input:checked'))
                .map(cb => cb.value);
            if (toggleStates.length === 0) {
                throw new Error('Please select at least one toggle state');
            }
        } else if (commandType === 'turn') {
            commandValue = document.getElementById('button-turn-value').value;
        } else if (commandType === 'brightness') {
            // A preset name is stored as is and looked up in the device's settings at each press
            commandValue = document.getElementById('button-brightness-level').value;
            if (commandValue === 'custom') {
                commandValue = document.getElementById('button-command-value').value.trim();
                const percent = Number(commandValue);
                if (!Number.isInteger(percent) || percent < 1 || percent > 100) {
                    throw new Error('Enter a brightness from 1 to 100%');
                }
            }
        }

        const response = await apiFetch('update-remote-mapping', {
            method: 'POST',
            body: JSON.stringify({
                remote_name: currentRemoteName,
                button_number: currentButtonNumber,
                target_type: targetType,
                target_id: targetId,
                command_name: commandType,
                command_value: commandValue,
                toggle_states: toggleStates
            })
        });

        if (!response.success) {
            throw new Error(response.error || 'Failed to update button mapping');
        }

        hideButtonTargetPicker();
        await loadRemoteButtonMappings();

    } catch (error) {
        console.error('Error saving button mapping:', error);
        showError('Failed to save button mapping: ' + error.message);
    }
}

// Add event listener to handle the Remotes button click
document.addEventListener('DOMContentLoaded', () => {
    const remotesButton = document.querySelector('button.config-button i.fa-gamepad')?.closest('button');
    if (remotesButton) {
        remotesButton.onclick = showRemoteManagement;
    }
});
// Press history for one remote: when each button was pressed and what it did
function describeSentCommand(command) {
    if (!command) return null;
    let cmd;
    try { cmd = typeof command === 'string' ? JSON.parse(command) : command; } catch (e) { return null; }
    if (!cmd || !cmd.name) return null;
    if (cmd.name === 'turn') return cmd.value === 'off' ? 'Turned off' : 'Turned on';
    if (cmd.name === 'brightness') return `Brightness ${cmd.value}%`;
    return cmd.name + (cmd.value !== undefined ? ` ${cmd.value}` : '');
}

async function showRemoteHistory(remoteName) {
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'remote-history-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-clock-rotate-left"></i> ${escapeHtml(remoteDisplayNames[remoteName] || remoteName)} History</h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="remote-history" id="remote-history-list">
                    <div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading history...</div>
                </div>
            </div>
        </div>
    `;
    document.body.appendChild(popup);

    const list = document.getElementById('remote-history-list');
    try {
        const response = await apiFetch(`remote-history?remote=${encodeURIComponent(remoteName)}&limit=200`);
        if (!response.success) {
            throw new Error(response.error || 'Failed to load history');
        }
        const presses = response.presses || [];
        if (!presses.length) {
            list.innerHTML = '<div class="remote-history-empty">No button presses recorded for this remote.</div>';
            return;
        }

        list.innerHTML = presses.map(press => {
            const when = new Date(String(press.timestamp).replace(' ', 'T'));
            const target = press.target_id
                ? (remoteTargetNames.get(`${press.target_type}:${press.target_id}`) || `Unknown ${press.target_type}`)
                : null;
            const action = describeSentCommand(press.command);
            let detail;
            if (target) {
                detail = `<span class="remote-history-target"><i class="fas ${press.target_type === 'group' ? 'fa-object-group' : 'fa-plug'}"></i> ${escapeHtml(target)}</span>
                          <span class="remote-history-action">${escapeHtml(action || 'No change')}</span>`;
            } else if (press.status !== 'executed') {
                detail = `<span class="remote-history-action">${escapeHtml(press.status)}</span>`;
            } else if (hueAction({ remote_name: remoteName, button_number: press.button_number })) {
                detail = `<span class="remote-history-target"><span class="button-hue-tag">Hue app</span></span>
                          <span class="remote-history-action">${escapeHtml(hueAction({ remote_name: remoteName, button_number: press.button_number }))}</span>`;
            } else if (press.target_type === 'none') {
                detail = '<span class="remote-history-none">Not set up, nothing happened</span>';
            } else {
                detail = '<span class="remote-history-none">Action not recorded</span>';
            }
            return `
                <div class="remote-history-item">
                    <div class="button-number">${buttonBadge(press.button_number)}</div>
                    <div class="remote-history-detail">${holdTag(press.button_number)}${detail}</div>
                    <div class="remote-history-time" title="${escapeHtml(press.timestamp)}">
                        ${isNaN(when) ? escapeHtml(press.timestamp) : when.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}
                    </div>
                </div>
            `;
        }).join('') + (presses.length === 200 ? '<div class="remote-history-empty">Showing the latest 200 presses.</div>' : '');
    } catch (error) {
        console.error('Error loading remote history:', error);
        list.innerHTML = `<div class="error-message" style="display:block"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// Preferred names for remotes, keyed by the remote's hardware/Hue name
let remoteDisplayNames = {};
let remoteHidden = new Set();     // remotes left out of the list
let showHiddenRemotes = false;    // "Show hidden" in the popup header

function toggleShowHiddenRemotes() {
    showHiddenRemotes = !showHiddenRemotes;
    loadRemoteButtonMappings();
}

// Hide or unhide a remote; only the list is affected, its buttons keep working
async function setRemoteHidden(remoteName, hidden) {
    try {
        const response = await apiFetch('hide-remote', {
            method: 'POST',
            body: JSON.stringify({ remote: remoteName, hidden })
        });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        await loadRemoteButtonMappings();
    } catch (error) {
        showError('Failed to change the remote: ' + error.message);
    }
}

// Saves when the name field changes (Enter or leaving it); a blank name goes back to the remote's own name
async function saveRemoteName(remoteName, displayName) {
    const name = displayName.trim();
    const card = [...document.querySelectorAll('.room-card[data-remote]')].find(c => c.dataset.remote === remoteName);
    try {
        const response = await apiFetch('rename-remote', {
            method: 'POST',
            body: JSON.stringify({ remote: remoteName, display_name: name })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to save name');
        }
        if (name) {
            remoteDisplayNames[remoteName] = name;
        } else {
            delete remoteDisplayNames[remoteName];
        }
        if (card) {
            const input = card.querySelector('.remote-name-input');
            input.value = input.dataset.saved = name;
            const title = card.querySelector('.remote-title');
            if (title) title.textContent = name || remoteName;
            const saved = card.querySelector('.room-saved');
            saved.textContent = 'Saved';
            clearTimeout(saved.hideTimer);
            saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
        }
    } catch (error) {
        console.error('Error saving remote name:', error);
        showError('Failed to save name: ' + error.message);
    }
}

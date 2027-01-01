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

        // Names for mapped devices, groups and scenes
        remoteTargetNames = new Map();
        remoteScenes = response.scenes || [];
        remoteScenes.forEach(s => remoteTargetNames.set('scene:' + s.id, s.name));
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
        hueOnBridge = {};
        remoteStats = response.stats || {};
        try {
            const hue = await apiFetch('hue-remote-config');
            if (hue.success) {
                hueRemoteActions = hue.remotes || {};
                hueRemoteDevices = hue.devices || {};
                hueOnBridge = hue.on_bridge || {};
            }
        } catch (e) {
            console.warn('Could not read Hue remote setup:', e);
        }

        // Group mappings by remote name, one entry per button with all its actions in order
        const remoteGroups = {};
        response.mappings
            .sort((a, b) => (a.position || 0) - (b.position || 0))
            .forEach(mapping => {
                const list = remoteGroups[mapping.remote_name] || (remoteGroups[mapping.remote_name] = []);
                let entry = list.find(m => m.button_number == mapping.button_number);
                if (!entry) {
                    entry = { ...mapping, actions: [] };
                    list.push(entry);
                }
                if (mapping.mapped == 1 && mapping.target_id) {
                    entry.actions.push(mapping);
                }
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
            .sort(([a], [b]) => compareRemotes(a, b))
            .filter(([remoteName]) => showHiddenRemotes || !remoteHidden.has(remoteName))
            .map(([remoteName, mappings]) => `
                <div class="room-card ${remoteHidden.has(remoteName) ? 'remote-is-hidden' : ''}" data-remote="${escapeHtml(remoteName)}">
                    <div class="room-card-header" data-onclick="toggleRemoteCard(this.parentElement.dataset.remote)">
                        <div class="room-card-header-content">
                            ${remoteIconHtml(remoteName, mappings)}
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
                                       data-onkeydown="if (event.key === 'Enter') this.blur()"
                                       data-onchange="if (this.value.trim() !== this.dataset.saved) saveRemoteName(this.dataset.remote, this.value)">
                                <span class="room-saved" aria-live="polite"></span>
                            </div>
                        </div>
                        <div class="remote-card-buttons">
                            <button class="remote-history-btn" data-remote="${escapeHtml(remoteName)}" data-onclick="showRemoteHistory(this.dataset.remote)">
                                <i class="fas fa-clock-rotate-left"></i> Press History
                            </button>
                            <button class="remote-hide-btn" data-remote="${escapeHtml(remoteName)}"
                                    data-onclick="setRemoteHidden(this.dataset.remote, ${remoteHidden.has(remoteName) ? 'false' : 'true'})"
                                    title="${remoteHidden.has(remoteName) ? 'Show this remote in the list again' : 'Leave this remote out of the list; its buttons keep working'}">
                                <i class="fas ${remoteHidden.has(remoteName) ? 'fa-eye' : 'fa-eye-slash'}"></i> ${remoteHidden.has(remoteName) ? 'Unhide' : 'Hide'}
                            </button>
                        </div>
                        ${copyFromHtml(remoteName, remoteGroups)}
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
let remoteScenes = [];  // scenes a button can start: [{id, name, icon}] (js/scenes.js makes them)

function remoteTargetIcon(type) {
    return { group: 'fa-object-group', scene: SCENE_ICON }[type] || 'fa-plug';
}

// List order: remotes with a name you gave them first, by that name (numbers by value, so "Room 2" before
// "Room 10"), then the rest by their hardware name
function compareRemotes(a, b) {
    const nameA = remoteDisplayNames[a];
    const nameB = remoteDisplayNames[b];
    if (!nameA !== !nameB) return nameA ? -1 : 1;
    return (nameA || a).localeCompare(nameB || b, undefined, { numeric: true, sensitivity: 'base' });
}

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
    if (mapping.command_name === 'scene') return 'Starts the scene';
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

let brightnessCommandOption = null;  // the Brightness command choice, while it's out of the list

// Whether a target dims, from its supported commands; a group goes by its first light, like its card
function targetDims(type, id) {
    let deviceId = id;
    if (type === 'group') {
        const group = remoteTargetData.groups.find(g => String(g.id) === String(id));
        let members = [];
        try { members = JSON.parse(group?.devices || '[]') || []; } catch (e) { /* no members */ }
        deviceId = members[0];
    }
    const device = remoteTargetData.devices.find(d => d.device === deviceId);
    let commands = [];
    try { commands = JSON.parse(device?.supportCmds || '[]') || []; } catch (e) { /* none */ }
    return commands.includes('brightness');
}

// Offer brightness and Low/Medium/High only for targets that dim; runs when the target changes
function updateTargetCommandOptions() {
    const type = document.getElementById('button-target-type').value;
    const id = document.getElementById('button-target-id').value;
    document.getElementById('button-command-row').style.display = type === 'scene' ? 'none' : '';
    if (type === 'scene') {  // pressing it starts the scene: nothing else to choose
        handleCommandTypeChange();
        return;
    }
    const command = document.getElementById('button-command-type');
    if (!command.value) command.value = 'toggle';  // it was a scene
    const dims = targetDims(type, id);

    // Removed from the list rather than hidden: Safari on iPhone ignores hidden <option>s
    const commandSelect = document.getElementById('button-command-type');
    if (!brightnessCommandOption) {
        brightnessCommandOption = commandSelect.querySelector('option[value="brightness"]');
    }
    if (!dims && commandSelect.value === 'brightness') {
        commandSelect.value = 'turn';
    }
    if (dims && !brightnessCommandOption.parentNode) {
        commandSelect.appendChild(brightnessCommandOption);
    } else if (!dims && brightnessCommandOption.parentNode) {
        brightnessCommandOption.remove();
    }

    // Toggle steps: an on/off target can only go Off/On, so brightness steps become On
    let hadBrightnessStep = false;
    document.querySelectorAll('.toggle-states-options input').forEach(cb => {
        if (BRIGHTNESS_PRESETS.includes(cb.value)) {
            cb.closest('label').style.display = dims ? '' : 'none';
            if (!dims && cb.checked) {
                cb.checked = false;
                hadBrightnessStep = true;
            }
        }
    });
    const toggles = [...document.querySelectorAll('.toggle-states-options input')];
    if (!dims && (hadBrightnessStep || !toggles.some(cb => cb.checked))) {
        toggles.forEach(cb => { if (cb.value === 'on' || (!hadBrightnessStep && cb.value === 'off')) cb.checked = true; });
    }

    updateBrightnessLabels();
    handleCommandTypeChange();
}

function handleBrightnessLevelChange() {
    const custom = document.getElementById('button-brightness-level').value === 'custom';
    document.getElementById('button-command-value').style.display = custom ? '' : 'none';
    document.getElementById('button-brightness-hint').style.display = custom ? 'none' : '';
}

let hueRemoteActions = {};
let hueOnBridge = {};  // presses HomeIO has programmed on the Hue Bridge: remote => {button: true}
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

// Remotes whose buttons line up: Govee remotes of one model (name starts GV + model), Hue remotes of
// one product. Null for anything else, which can't copy.
function remoteKind(remoteName) {
    const govee = /^GV(\d{4})/.exec(remoteName);
    if (govee) return `govee:${govee[1]}`;
    const hue = hueRemoteDevices[remoteName];
    return hue ? `hue:${hue.product}` : null;
}

// "Copy settings from…" for a remote: other remotes of the same kind that have actions
function copyFromHtml(remoteName, remoteGroups) {
    const kind = remoteKind(remoteName);
    if (!kind) return '';
    const sources = Object.entries(remoteGroups)
        .filter(([name, buttons]) => name !== remoteName && remoteKind(name) === kind
            && buttons.some(button => (button.actions || []).length))
        .map(([name, buttons]) => ({
            name,
            label: remoteDisplayNames[name] || name,
            actions: buttons.reduce((sum, button) => sum + (button.actions || []).length, 0)
        }))
        .sort((a, b) => a.label.localeCompare(b.label));
    if (!sources.length) return '';
    return `
        <div class="group-rooms-field remote-copy-field">
            <label>Copy settings</label>
            <select class="room-input" data-remote="${escapeHtml(remoteName)}" data-onchange="copyRemoteSettings(this)">
                <option value="">Copy all button actions from…</option>
                ${sources.map(source => `<option value="${escapeHtml(source.name)}">${escapeHtml(source.label)} (${source.actions} action${source.actions === 1 ? '' : 's'})</option>`).join('')}
            </select>
        </div>`;
}

async function copyRemoteSettings(select) {
    const from = select.value;
    const to = select.dataset.remote;
    select.value = '';
    if (!from) return;
    const fromLabel = remoteDisplayNames[from] || from;
    const toLabel = remoteDisplayNames[to] || to;
    if (!confirm(`Replace every button action on ${toLabel} with a copy of ${fromLabel}'s?\n\nActions ${toLabel} has now are removed.`)) {
        return;
    }
    try {
        const response = await apiFetch('copy-remote-mappings', {
            method: 'POST',
            body: JSON.stringify({ from, to })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to copy settings');
        }
        await reloadKeepingRemoteOpen(to);  // the remote that was copied to stays open
    } catch (error) {
        console.error('Error copying remote settings:', error);
        showError('Failed to copy settings: ' + error.message);
    }
}

// The Hue app's action for this button, if it has one
function hueAction(mapping) {
    return (hueRemoteActions[mapping.remote_name] || {})[mapping.button_number] || null;
}

function createButtonMappingHtml(mapping) {
    // The button's actions (the remotes list collects them; a Hue button not in the database has none)
    const actions = mapping.actions || (mapping.mapped == 1 && mapping.target_id ? [mapping] : []);
    const mapped = actions.length > 0;
    // Programmed on the Hue Bridge from this setup (shared/hue_sync.php): the bridge's action is this one
    const onBridge = mapped && Boolean((hueOnBridge[mapping.remote_name] || {})[mapping.button_number]);
    const hue = onBridge ? null : hueAction(mapping);
    const gear = `
            <button class="config-btn" data-remote="${escapeHtml(mapping.remote_name)}"
                    data-onclick="showButtonTargetPicker(this.dataset.remote, ${mapping.button_number})" title="Configure ${buttonLabel(mapping.button_number).toLowerCase()}">
                <i class="fas fa-lg fa-cog"></i>
            </button>`;

    // Set up in the Hue app: show what it does; the gear sets a HomeIO action in its place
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
                ${gear}
            </div>
        `;
    }

    const actionHtml = actions.map((action, index) => {
        const targetName = remoteTargetNames.get(`${action.target_type}:${action.target_id}`) || `Unknown ${action.target_type}`;
        return `
            <div class="button-target-name">
                ${index === 0 ? holdTag(mapping.button_number) : ''}
                <i class="fas ${remoteTargetIcon(action.target_type)}"></i>
                ${escapeHtml(targetName)}
            </div>
            <div class="button-target-action">${escapeHtml(describeButtonCommand(action))}</div>`;
    }).join('');

    return `
        <div class="button-mapping ${mapped ? '' : 'button-unmapped'}">
            <div class="button-number">${buttonBadge(mapping.button_number)}</div>
            <div class="button-target">
                ${mapped ? `
                    ${actionHtml}
                    ${onBridge ? '<div class="button-bridge-note"><i class="fas fa-bolt"></i> Runs on the Hue Bridge</div>' : ''}
                    ${hue ? `<div class="button-hue-conflict"><i class="fas fa-triangle-exclamation"></i> Hue app also does: ${escapeHtml(hue)}</div>` : ''}
                ` : `<div class="button-target-name">${holdTag(mapping.button_number)}Not set</div>`}
            </div>
            ${gear}
        </div>
    `;
}

// A drawing of the remote by model (outline, in the text color), so each card shows which remote it is:
//   Hue dimmer switches (RWL020 / RWL021 / RWL022): four even buttons in a column
//   Govee Bluetooth remotes (GV5122 / GV5125 / GV5126): a pad with their buttons
// Any other remote falls back to a generic one.
function remoteIconHtml(remoteName, mappings = []) {
    const model = (hueRemoteDevices[remoteName] || {}).model || (remoteName.match(/^GV\d{4}/) || [''])[0];
    const svg = body => `<svg class="remote-model-icon" viewBox="0 0 16 24" aria-hidden="true" fill="none" stroke="currentColor"
        stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round">${body}</svg>`;
    const title = model ? `${model}` : 'Remote';
    let body;
    if (model === 'RWL022' || model === 'RWL020' || model === 'RWL021') {
        // Four even buttons in a column: power, brighten, dim, and the bottom button
        body = `<rect x="2" y="1" width="12" height="22" rx="2.5"/>
            ${[3, 8, 13, 18].map(y => `<rect x="4" y="${y}" width="8" height="3.6" rx="1"/>`).join('')}`;
    } else if (model.startsWith('GV')) {
        // Its buttons, from the highest one HomeIO has seen pressed or set (1, 2 or 6)
        const count = Math.max(1, ...mappings.map(m => Number(m.button_number) || 1).filter(n => n < 10));
        const spots = count === 1 ? [[8, 12, 4]] : count <= 2 ? [[8, 8, 3], [8, 16, 3]]
            : Array.from({ length: Math.min(count, 6) }, (_, i) => [5.2 + (i % 2) * 5.6, 5.5 + Math.floor(i / 2) * 6.5, 2.2]);
        body = `<rect x="1.5" y="1.5" width="13" height="21" rx="4"/>${spots.map(([x, y, r]) => `<circle cx="${x}" cy="${y}" r="${r}"/>`).join('')}`;
    } else {
        return '<i class="fas fa-gamepad"></i>';
    }
    return `<span class="remote-model" title="${escapeHtml(title)}">${svg(body)}</span>`;
}

// Redraw the remotes after a change, keeping the one being worked on open and the page where it was
async function reloadKeepingRemoteOpen(remoteName) {
    const list = document.querySelector('#remote-popup .popup-content') || document.scrollingElement;
    const scroll = list ? list.scrollTop : 0;
    await loadRemoteButtonMappings();
    const card = document.querySelector(`div[data-remote="${CSS.escape(remoteName)}"]`);
    if (card && !card.classList.contains('expanded')) toggleRemoteCard(remoteName);
    if (list) list.scrollTop = scroll;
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

// The button picker edits a list of actions, run in order on each press; the form below the list shows one
let pickerActions = [];
let pickerEditing = 0;
let pickerSaved = null;  // the actions as saved (pickerState), or null for a button with none yet

// The actions with the form's own as it stands
function pickerState() {
    return JSON.stringify(pickerActions.map((action, index) => index === pickerEditing ? readActionForm().action : action));
}

function defaultRemoteAction(previous) {
    if (previous?.target_type === 'scene') previous = null;
    return {
        target_type: previous?.target_type || 'device',
        target_id: previous?.target_id || null,
        command_name: 'toggle',
        command_value: null,
        toggle_states: []
    };
}

// A saved mapping row as a picker action
function rowToRemoteAction(row) {
    let states = [];
    try { states = JSON.parse(row.toggle_states || '[]') || []; } catch (e) { /* none */ }
    return {
        target_type: row.target_type || 'device',
        target_id: row.target_id,
        command_name: row.command_name || 'toggle',
        command_value: row.command_value,
        toggle_states: Array.isArray(states) ? states : []
    };
}

async function showButtonTargetPicker(remoteName, buttonNumber) {
    currentRemoteName = remoteName;
    currentButtonNumber = buttonNumber;

    // Update popup header
    document.getElementById('button-target-remote-name').textContent = remoteName;
    document.getElementById('button-target-number').textContent = buttonLabel(buttonNumber);

    try {
        // The button's current actions
        // Hue remote names have spaces ("Hue dimmer switch 4"), which break the URL unencoded
        const response = await apiFetch(`remote-mapping?remote=${encodeURIComponent(remoteName)}&button=${buttonNumber}`);
        if (!response.success) {
            throw new Error(response.error || 'Failed to load button mapping');
        }
        const rows = response.mappings || (response.mapping ? [response.mapping] : []);
        pickerActions = rows.filter(row => row.target_id).map(rowToRemoteAction);
        if (!pickerActions.length) {
            pickerActions = [defaultRemoteAction()];
        }
        pickerEditing = 0;

        await ensureRemoteTargetData();
        await writeActionForm(pickerActions[0]);
        renderPickerActions();

        // One with actions saves as it closes; a button's first ones are added with the button at the bottom
        const mapped = rows.some(row => row.target_id);
        pickerSaved = mapped ? pickerState() : null;
        document.getElementById('button-clear-btn').style.display = mapped ? '' : 'none';
        document.getElementById('button-cancel-btn').style.display = mapped ? 'none' : '';
        document.getElementById('button-save-btn').textContent = mapped ? 'Done' : 'Add';

        // Show the popup
        document.getElementById('button-target-popup').style.display = 'block';

    } catch (error) {
        console.error('Error loading button mapping:', error);
        showError('Failed to load button mapping: ' + error.message);
    }
}

// Fill the form with one action
async function writeActionForm(action) {
    // Every command choice back in the list; the target then trims it
    if (brightnessCommandOption && !brightnessCommandOption.parentNode) {
        document.getElementById('button-command-type').appendChild(brightnessCommandOption);
    }
    document.getElementById('button-target-type').value = action.target_type;
    document.getElementById('button-command-type').value = action.command_name;
    await loadTargets(action.target_type, action.target_id);

    const states = action.command_name === 'toggle' ? action.toggle_states : [];
    document.querySelectorAll('.toggle-states-options input').forEach(cb => {
        cb.checked = states.includes(cb.value);
    });
    document.getElementById('button-turn-value').value =
        action.command_name === 'turn' && action.command_value === 'off' ? 'off' : 'on';
    const level = action.command_name === 'brightness' ? action.command_value : null;
    document.getElementById('button-brightness-level').value =
        !level ? 'medium' : BRIGHTNESS_PRESETS.includes(level) ? level : 'custom';
    document.getElementById('button-command-value').value =
        level && !BRIGHTNESS_PRESETS.includes(level) ? level : '';

    document.getElementById('button-target-id').onchange = () => {
        updateTargetCommandOptions();
        commitActionForm();
        renderPickerActions();
    };
    handleBrightnessLevelChange();
    updateTargetCommandOptions();
}

// The form as an action; error is set when it can't be saved yet
function readActionForm() {
    const action = {
        target_type: document.getElementById('button-target-type').value,
        target_id: document.getElementById('button-target-id').value || null,
        command_name: document.getElementById('button-command-type').value,
        command_value: null,
        toggle_states: []
    };
    let error = null;
    if (!action.target_id) {
        error = 'Pick a target';
    }
    if (action.target_type === 'scene') {
        action.command_name = 'scene';
        return { action, error };
    }
    if (action.command_name === 'toggle') {
        action.toggle_states = [...document.querySelectorAll('.toggle-states-options input:checked')].map(cb => cb.value);
        if (!action.toggle_states.length) error = error || 'Select at least one toggle state';
    } else if (action.command_name === 'turn') {
        action.command_value = document.getElementById('button-turn-value').value;
    } else if (action.command_name === 'brightness') {
        // A preset name is stored as is and looked up in the device's settings at each press
        action.command_value = document.getElementById('button-brightness-level').value;
        if (action.command_value === 'custom') {
            action.command_value = document.getElementById('button-command-value').value.trim();
            const percent = Number(action.command_value);
            if (!Number.isInteger(percent) || percent < 1 || percent > 100) {
                error = error || 'Enter a brightness from 1 to 100%';
            }
        }
    }
    return { action, error };
}

// Why a stored action can't be saved yet, or null
function remoteActionError(action) {
    if (!action.target_id) return 'Pick a target';
    if (action.command_name === 'toggle' && !(action.toggle_states || []).length) {
        return 'Select at least one toggle state';
    }
    if (action.command_name === 'brightness' && !BRIGHTNESS_PRESETS.includes(action.command_value)) {
        const percent = Number(action.command_value);
        if (!Number.isInteger(percent) || percent < 1 || percent > 100) return 'Enter a brightness from 1 to 100%';
    }
    return null;
}

function commitActionForm() {
    if (pickerActions[pickerEditing]) {
        pickerActions[pickerEditing] = readActionForm().action;
    }
}

// Picker action as the mapping shape describeButtonCommand reads
function describePickerAction(action) {
    return describeButtonCommand({
        ...action,
        toggle_states: JSON.stringify(action.toggle_states || [])
    });
}

function renderPickerActions() {
    const list = document.getElementById('button-actions-list');
    list.innerHTML = pickerActions.map((action, index) => {
        const target = action.target_id
            ? (remoteTargetNames.get(`${action.target_type}:${action.target_id}`) || `Unknown ${action.target_type}`)
            : 'No target yet';
        return `
            <div class="button-action-item ${index === pickerEditing ? 'editing' : ''}">
                <button type="button" class="button-action-text" data-onclick="editPickerAction(${index})" title="Edit">
                    <span class="button-action-number">${index + 1}</span>
                    <span class="button-action-target">
                        <i class="fas ${remoteTargetIcon(action.target_type)}"></i> ${escapeHtml(target)}
                    </span>
                    <span class="button-action-command">${escapeHtml(describePickerAction(action))}</span>
                </button>
                ${pickerActions.length > 1 ? `
                    <button type="button" class="schedule-delete" title="Remove this action" data-onclick="removePickerAction(${index})">
                        <i class="fas fa-trash-alt"></i>
                    </button>` : ''}
            </div>`;
    }).join('');
    document.getElementById('button-action-editing').textContent = pickerActions.length > 1
        ? `Action ${pickerEditing + 1} of ${pickerActions.length}`
        : 'Action';
    document.getElementById('button-add-action-btn').style.display = pickerActions.length >= 10 ? 'none' : '';
}

async function editPickerAction(index) {
    if (index === pickerEditing) return;
    commitActionForm();
    pickerEditing = index;
    await writeActionForm(pickerActions[index]);
    renderPickerActions();
}

async function addPickerAction() {
    commitActionForm();
    pickerActions.push(defaultRemoteAction(pickerActions[pickerActions.length - 1]));
    pickerEditing = pickerActions.length - 1;
    await writeActionForm(pickerActions[pickerEditing]);
    renderPickerActions();
}

async function removePickerAction(index) {
    commitActionForm();
    pickerActions.splice(index, 1);
    if (pickerEditing >= pickerActions.length || pickerEditing === index) {
        pickerEditing = Math.max(0, Math.min(index, pickerActions.length - 1));
    } else if (pickerEditing > index) {
        pickerEditing--;
    }
    await writeActionForm(pickerActions[pickerEditing]);
    renderPickerActions();
}

// all-devices for names, presets and the target lists; loaded once per remotes screen
async function ensureRemoteTargetData() {
    if (remoteTargetData.devices.length || remoteTargetData.groups.length) return;
    const response = await apiFetch('all-devices');
    if (!response.success) {
        throw new Error('Failed to load targets');
    }
    remoteTargetData = { devices: response.devices || [], groups: response.groups || [] };
}

async function loadTargets(type, selectedId = null) {
    try {
        await ensureRemoteTargetData();
        const targetSelect = document.getElementById('button-target-id');
        targetSelect.innerHTML = '';

        if (type === 'device') {
            // The name HomeIO shows, plus brand and offline state: the app name alone can match another
            // device's HomeIO name (a Hue plug renamed "Bedroom - Fan" next to an old VeSync "Bedroom - Fan")
            const displayName = d => d.preferredName || d.device_name;
            const brandName = { hue: 'Hue', govee: 'Govee', vesync: 'VeSync' };
            [...remoteTargetData.devices]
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
        } else if (type === 'scene') {
            remoteScenes.forEach(scene => targetSelect.add(new Option(scene.name, scene.id, false, String(scene.id) === String(selectedId))));
            if (!remoteScenes.length) targetSelect.add(new Option('No scenes yet: add them in Configuration > Scenes', ''));
        } else {
            [...remoteTargetData.groups]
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
    loadTargets(type).then(() => {
        updateTargetCommandOptions();
        commitActionForm();
        renderPickerActions();
    });
}

function handleCommandTypeChange() {
    const commandType = document.getElementById('button-target-type').value === 'scene' ? 'scene' : document.getElementById('button-command-type').value;
    const toggleStatesContainer = document.getElementById('toggle-states-container');

    toggleStatesContainer.style.display = commandType === 'toggle' ? 'block' : 'none';
    document.getElementById('turn-value-container').style.display = commandType === 'turn' ? 'block' : 'none';
    document.getElementById('brightness-value-container').style.display = commandType === 'brightness' ? 'block' : 'none';
}

// Saved when it closes rather than at each change: a half-edited button must never act, and each save goes to the Hue Bridge
async function closeButtonTargetPicker() {
    if (pickerSaved === null || pickerState() === pickerSaved) {
        hideButtonTargetPicker();
        return;
    }
    const problem = await saveButtonMapping();
    if (problem && closeUnsaved(problem)) hideButtonTargetPicker();
}

// The button at the bottom: Done, or Add for a button's first actions
async function finishButtonTargetPicker() {
    if (pickerSaved !== null) return closeButtonTargetPicker();
    const problem = await saveButtonMapping();
    if (problem) showPageNote(problem);
}

// Saves and closes. Returns what went wrong (the picker stays open), or null.
async function saveButtonMapping() {
    const button = document.getElementById('button-save-btn');
    if (button.disabled) return null;  // already on its way
    const remoteName = currentRemoteName;
    button.disabled = true;
    try {
        commitActionForm();
        // Check every action, and open the first one that isn't ready
        for (let index = 0; index < pickerActions.length; index++) {
            const error = remoteActionError(pickerActions[index]);
            if (error) {
                await editPickerAction(index);
                throw new Error(pickerActions.length > 1 ? `Action ${index + 1}: ${error}` : error);
            }
        }

        const response = await apiFetch('update-remote-mapping', {
            method: 'POST',
            body: JSON.stringify({
                remote_name: remoteName,
                button_number: currentButtonNumber,
                actions: pickerActions
            })
        });

        if (!response.success) {
            throw new Error(response.error || 'Failed to update button mapping');
        }

        hideButtonTargetPicker();
        await reloadKeepingRemoteOpen(remoteName);
        if (response.hue_sync_error) showError('Saved, but the Hue Bridge couldn\'t be updated: ' + response.hue_sync_error);
        return null;

    } catch (error) {
        console.error('Error saving button mapping:', error);
        return error.message;
    } finally {
        button.disabled = false;
    }
}

// Clear the button: it does nothing until set up again
async function clearButtonMapping() {
    if (!confirm(`Remove all actions from ${buttonLabel(currentButtonNumber).toLowerCase()}?`)) return;
    const remoteName = currentRemoteName;
    try {
        const response = await apiFetch('delete-remote-mapping', {
            method: 'POST',
            body: JSON.stringify({ remote_name: remoteName, button_number: currentButtonNumber })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to clear the button');
        }
        hideButtonTargetPicker();
        await reloadKeepingRemoteOpen(remoteName);
    } catch (error) {
        showError('Failed to clear the button: ' + error.message);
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
    if (cmd.name === 'scene') return 'Started';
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
                <button data-onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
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
                // The first action, then any others the press ran
                let extras = [];
                try { extras = JSON.parse(press.extra_actions || '[]') || []; } catch (e) { /* none */ }
                detail = [{ target_type: press.target_type, target_name: target, command: press.command }, ...extras.map(extra => ({
                    target_type: extra.target_type,
                    target_name: remoteTargetNames.get(`${extra.target_type}:${extra.target_id}`) || `Unknown ${extra.target_type}`,
                    command: extra.command
                }))].map(item => `
                    <span class="remote-history-target"><i class="fas ${remoteTargetIcon(item.target_type)}"></i> ${escapeHtml(item.target_name)}</span>
                    <span class="remote-history-action">${escapeHtml(describeSentCommand(item.command) || 'No change')}</span>`).join('<br>');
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
                        ${isNaN(when) ? escapeHtml(press.timestamp) : `${when.toLocaleDateString([], { month: 'short', day: 'numeric' })}<br>${activityTime(when)}`}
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

// js/config.js

// Configuration popup functions
function hideConfigMenu() {
    if (powerView && document.getElementById('config-power-view')?.contains(powerView.root)) unmountPowerView();
    if (typeof activityBox !== 'undefined' && activityBox === document.getElementById('config-activity-view')) unmountActivityView();
    const popup = document.getElementById('config-popup');
    if (popup) {
        popup.style.display = 'none';
    }
    const schedulePopup = document.getElementById('schedule-popup');
    if (schedulePopup) schedulePopup.style.display = 'none';
}

// The Connection row: Wi-Fi (its access point and band, signal in dBm), wired, or Zigbee (link quality, how well it
// and the dongle hear each other and its best route), with a verdict (api/index.php device-connection)
async function loadConfigConnection(deviceId) {
    const box = document.getElementById('config-connection');
    box.innerHTML = '<span class="config-connection-loading"><i class="fas fa-spinner fa-spin"></i></span>';
    try {
        const response = await apiFetch(`device-connection?device=${encodeURIComponent(deviceId)}`);
        if (document.getElementById('config-device-id').value !== deviceId) return;  // another device opened meanwhile
        const c = response.connection;
        if (!response.success || !c) throw new Error(response.error || 'Unknown');
        const icon = c.type.startsWith('Zigbee') ? 'fa-circle-nodes' : c.type === 'Wired' ? 'fa-ethernet' : 'fa-wifi';
        const verdict = { good: 'Good', fair: 'Fair', weak: 'Weak' }[c.level] || '';
        const signal = c.signal === null || c.signal === undefined ? ''
            : `<span class="zigbee-lqi ${c.level || ''}">${c.signal}${c.unit === 'dBm' ? ' dBm' : ''}</span>${verdict ? ` <span class="zigbee-verdict ${c.level}">${verdict}</span>` : ''}`;
        const lines = [];
        if (c.offline) lines.push(`<strong>Offline</strong>${c.signal_at ? ` · this is from when it was last heard, ${parseLocalTimestamp(c.signal_at).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })}` : ''}`);
        if (c.map) {
            lines.push(`Dongle hears it ${c.map.dongle_hears ?? '–'} · it hears the dongle ${c.map.hears_dongle ?? '–'}${c.map.best_route
                ? ` · best route through ${escapeHtml(c.map.best_route.via)} (${c.map.best_route.lqi})` : ''} <span class="config-connection-dim">(Zigbee Map, ${new Date(c.map.scanned * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })})</span>`);
        }
        if (c.ip) lines.push(`${escapeHtml(c.ip)}${c.experience !== null && c.experience !== undefined ? ` · Wi-Fi experience ${c.experience}%` : ''}${c.online === false ? ' · offline' : ''}`);
        if (c.note) lines.push(escapeHtml(c.note));
        box.innerHTML = `<div><i class="fas ${icon}"></i> <strong>${escapeHtml(c.type)}</strong>${c.via ? ` · ${escapeHtml(c.via)}` : ''}${signal ? ` · ${signal}` : ''}</div>
            ${lines.map(l => `<small>${l}</small>`).join('')}
            ${c.signal_kind ? `<button type="button" class="data-table-btn" data-onclick="showConfigSignal()"><i class="fas fa-signal"></i> Signal graph</button>` : ''}`;
    } catch (error) {
        box.innerHTML = `<small>Couldn't check: ${escapeHtml(error.message)}</small>`;
    }
}

// Its signal over time (js/signal-history.js)
function showConfigSignal() {
    showSignalHistory(document.getElementById('config-device-id').value, document.getElementById('config-device-title').textContent.trim());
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
        // The name it goes by in HomeIO (its preferred name), else its own
        document.getElementById('config-device-title').textContent = configData.preferredName || deviceElement.dataset.fullGroupName || deviceElement.dataset.fullDeviceName;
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

        // Icon override for devices and groups; the spin setting is for devices only
        const isGroup = Boolean(deviceElement.dataset.groupId);
        popup.querySelector('.device-icon-setting').style.display = '';
        document.getElementById('config-spin').closest('label').style.display = isGroup ? 'none' : '';
        popup.querySelector('.device-refresh-setting').style.display = isGroup ? 'none' : '';
        popup.querySelector('.device-make-setting').style.display = isGroup ? 'none' : 'flex';  // a group has no brand
        popup.querySelector('.device-connection-setting').style.display = isGroup ? 'none' : '';
        if (!isGroup) loadConfigConnection(deviceId);
        // The Power tab: plugs that measure what they draw; its settings start folded away
        popup.dataset.measuresPower = !isGroup && configData.measures_power ? '1' : '';
        toggleConfigPowerSettings(false);
        popup.querySelector('.power-lock-setting').style.display = isGroup ? 'none' : '';
        // Plugs that measure power can show their draw on the card (off until ticked)
        popup.querySelector('.show-power-setting').style.display = !isGroup && configData.measures_power ? '' : 'none';
        document.getElementById('config-show-power').checked = Number(configData.show_power) === 1;
        // Fuel tracking (js/fuel.js): plugs that measure power can track what the device burns; asked before the tabs
        popup.querySelector('.fuel-setting').style.display = !isGroup && configData.measures_power ? '' : 'none';
        popup.dataset.fuel = '';
        document.getElementById('config-track-fuel').checked = false;
        if (!isGroup && configData.measures_power) {
            const fuel = await apiFetch(`fuel?device=${encodeURIComponent(deviceId)}`);
            popup.dataset.fuel = fuel.success && fuel.enabled ? '1' : '';
            document.getElementById('config-track-fuel').checked = popup.dataset.fuel === '1';
        }
        document.getElementById('config-power-lock').value = configData.power_lock || '';
        // A sensor's humidity on the card (display only)
        popup.querySelector('.card-sensor-setting').style.display = isGroup ? 'none' : '';
        document.getElementById('config-card-sensor').innerHTML = '<option value="">No sensor</option>'
            + (configData.sensors || []).map(s => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.name)}</option>`).join('');
        document.getElementById('config-card-sensor').value = configData.card_sensor || '';
        // A plug on the Washer & Dryer card can fine-tune when its machine counts as running and done
        const applianceType = !isGroup && configData.measures_power ? configData.appliance_type : null;
        const applianceDefaults = (configData.appliance_types || {})[applianceType] || {};
        popup.querySelector('.appliance-setting').style.display = applianceType ? '' : 'none';
        popup.dataset.applianceType = applianceType || '';
        // The gear's settings are a washer, dryer or sump pump plug's, or for any other plug but a heater the watts that count as in use
        const plainPlug = !isGroup && Boolean(configData.measures_power) && !applianceType && !plugClimates[deviceId];
        popup.dataset.plainPlug = plainPlug ? '1' : '';
        popup.querySelector('.in-use-setting').style.display = plainPlug ? '' : 'none';
        document.getElementById('config-in-use-watts').value = configData.in_use_watts ?? '';
        document.getElementById('config-in-use-watts').placeholder = configData.in_use_default ?? '';
        document.getElementById('config-power-gear').hidden = !applianceType && !plainPlug;
        document.getElementById('config-appliance-label').textContent = applianceDefaults.label || '';
        document.getElementById('config-appliance-watts').value = configData.appliance_watts ?? '';
        document.getElementById('config-appliance-watts').placeholder = applianceDefaults.watts ?? '';
        document.getElementById('config-appliance-idle').value = configData.appliance_idle_minutes ?? '';
        document.getElementById('config-appliance-idle').placeholder = applianceDefaults.idle_minutes ?? '';
        document.getElementById('config-appliance-door').value = configData.appliance_door_watts ?? '';
        document.getElementById('config-appliance-off').value = configData.appliance_off_watts ?? '';
        // A dehumidifier has a second level (drying) and no door or pause to sense
        const dehumidifier = applianceType === 'dehumidifier';
        // (the refrigerator too: heating above one, cooling above the other)
        const fridge = applianceType === 'fridge';
        popup.querySelectorAll('.appliance-drying-field').forEach(el => { el.hidden = !dehumidifier && !fridge; });
        popup.querySelectorAll('.appliance-door-field, .appliance-off-field').forEach(el => { el.hidden = dehumidifier || fridge; });
        popup.querySelector('.appliance-idle-field').hidden = fridge;
        popup.querySelector('.appliance-watts-label').textContent = fridge ? 'Heating above' : 'Running above';
        popup.querySelector('.appliance-drying-label').textContent = fridge ? 'Cooling above' : 'Drying above';
        document.getElementById('config-appliance-drying').value = configData.appliance_drying_watts ?? '';
        document.getElementById('config-appliance-drying').placeholder = applianceDefaults.drying_watts ?? applianceDefaults.cool_watts ?? '';
        document.getElementById('config-door-status').textContent = '';
        document.getElementById('config-refresh-status').textContent = '';
        {
            const deviceName = isGroup ? deviceElement.dataset.fullGroupName : deviceElement.dataset.fullDeviceName;
            popup.dataset.defaultIcon = getDefaultDeviceIcon(deviceName || '');
            const iconInput = document.getElementById('config-icon');
            iconInput.value = configData.icon || '';
            iconInput.placeholder = `Default (${popup.dataset.defaultIcon})`;
            if (!isGroup) {
                document.getElementById('config-spin').checked =
                    iconSpinsWhenOn({ spin_when_on: configData.spin_when_on, device_name: deviceName });
            }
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

        setupConfigTimer(isGroup ? 'group' : 'device', deviceId, !isGroup && Boolean(configData.power_lock));
        // Thermostat mode: plugs (on/off devices, not lights) that aren't set to stay on
        setupConfigClimate(deviceId, !isGroup && !supportedCmds.includes('brightness') && !configData.power_lock);
        setupConfigSchedules(isGroup ? 'group' : 'device', deviceId, supportedCmds.includes('brightness'),
            { low: configData.low, medium: configData.medium, high: configData.high });

        // Set brightness values
        setInputValue('config-low', configData.low);
        setInputValue('config-medium', configData.medium);
        setInputValue('config-high', configData.high);
        // Values outside the presets (from the old number field) show as "Leave as is"
        const colorTemp = document.getElementById('config-color-temp');
        colorTemp.value = String(configData.preferredColorTem ?? '');
        if (colorTemp.selectedIndex === -1) colorTemp.value = '';

        const groups = (window.apiResponse?.groups || []).map(group => ({ id: group.id, name: group.name }));
        document.getElementById('config-choices').innerHTML = choiceButtonHtml({ label: 'Rooms', items: roomChoices(rooms), selected: configData.rooms, id: 'config-rooms' })
            + (groups.length ? choiceButtonHtml({ label: 'Groups', icon: 'fa-layer-group', items: groups, selected: configData.groups, id: 'config-groups' }) : '');
        
                // Finally show the popup, on the tab last used if this one has it
                prepareConfigTabs(isGroup, supportedCmds);
                popup.style.display = 'block';
        
            } catch (error) {
                console.error('Configuration error:', error);
                showError('Failed to load device configuration: ' + error.message);
            }
        }

// Schedules: what the open settings popup is showing
const scheduleState = { type: null, id: null, dimmable: false, presets: {}, schedules: [], sun: null, editingId: null, motionSensors: [] };

// The motion sensors an automation can use (from the schedules responses), in the editor's Sensor list
// "Only if" conditions on the automation being edited (shared/schedules.php automationConditionsMet), and the sensors
// a condition can read
let scheduleConditions = [];
let conditionSensors = [];

const CONDITION_TIMES = Array.from({ length: 96 }, (_, i) =>
    `${String(Math.floor(i / 4)).padStart(2, '0')}:${String(i % 4 * 15).padStart(2, '0')}`);

function conditionTargets() {
    const devices = (window.apiResponse?.devices || []).map(d => ({ key: `device:${d.device}`, name: d.preferredName || d.device_name }));
    const groups = (window.apiResponse?.groups || []).map(g => ({ key: `group:${g.id}`, name: `${g.name} (group)` }));
    return [...devices, ...groups].sort((a, b) => a.name.localeCompare(b.name));
}

function conditionDefaults(type) {
    const first = (conditionTargets()[0]?.key || 'device:').split(':');
    return {
        time: { type, from: '21:00', until: '06:00' },
        sun: { type, when: 'dark' },
        device: { type, target_type: first[0], target_id: first.slice(1).join(':'), state: 'off' },
        sensor: { type, sensor: conditionSensors[0]?.id || '', reading: 'temp', op: 'below', value: 68 },
        // Temperature, Humidity and Light level are sensor conditions on that reading, from a sensor that has it
        temp: { type: 'sensor', sensor: conditionSensors[0]?.id || '', reading: 'temp', op: 'below', value: 68 },
        humidity: { type: 'sensor', sensor: (conditionSensors.find(x => x.humidity) || {}).id || '', reading: 'humidity', op: 'above', value: 60 },
        light: { type: 'sensor', sensor: (conditionSensors.find(x => x.light) || {}).id || '', reading: 'light', op: 'below', value: 10 },
        motion: { type, sensor: scheduleState.motionSensors[0]?.id || '', seen: false, minutes: 10 }
    }[type];
}

// Conditions form a tree: the automation's own list (its AND / OR in #schedule-condition-match), and groups inside
// it ({type: 'group', match, conditions}) up to CONDITION_MAX_DEPTH deep. A row is addressed by its path, e.g. "1.0"
// is the first condition in the second item's group.
const CONDITION_MAX_DEPTH = 3;

function conditionList(path) {
    if (path === '') return scheduleConditions;
    return conditionAt(path)?.conditions || [];
}

function conditionAt(path) {
    let list = scheduleConditions;
    let node = null;
    for (const i of path.split('.').map(Number)) {
        node = list[i];
        list = node?.conditions || [];
    }
    return node;
}

function addScheduleCondition(path = '') {
    collectScheduleConditions();
    conditionList(path).push(conditionDefaults('sun'));
    renderScheduleConditions();
}

function addConditionGroup(path = '') {
    collectScheduleConditions();
    conditionList(path).push({ type: 'group', match: 'any', conditions: [conditionDefaults('sun')] });
    renderScheduleConditions();
}

function removeScheduleCondition(path) {
    collectScheduleConditions();
    const parts = path.split('.');
    const index = Number(parts.pop());
    conditionList(parts.join('.')).splice(index, 1);
    renderScheduleConditions();
}

function changeConditionType(path, type) {
    collectScheduleConditions();
    const parts = path.split('.');
    const index = Number(parts.pop());
    conditionList(parts.join('.'))[index] = conditionDefaults(type);
    renderScheduleConditions();
}

// A list of conditions at a path: each row, with AND / OR between them, then the add buttons
function conditionListHtml(list, path, match, depth) {
    const join = match === 'any' ? 'OR' : 'AND';
    const rows = list.map((c, i) => {
        const childPath = path === '' ? String(i) : `${path}.${i}`;
        return (i ? `<span class="condition-join">${join}</span>` : '') +
            (c.type === 'group' ? conditionGroupHtml(c, childPath, depth) : conditionRowHtml(c, childPath));
    }).join('');
    return `${rows}
        <div class="condition-add">
            <button type="button" class="config-icon-reset" data-onclick="addScheduleCondition('${path}')"><i class="fas fa-plus"></i> Add condition</button>
            ${depth < CONDITION_MAX_DEPTH ? `<button type="button" class="config-icon-reset" data-onclick="addConditionGroup('${path}')"><i class="fas fa-layer-group"></i> Add group</button>` : ''}
        </div>`;
}

// A nested group: its own AND / OR, its conditions (and groups), and a remove button
function conditionGroupHtml(group, path, depth) {
    return `
        <div class="condition-group" data-path="${path}">
            <div class="condition-group-head">
                <span>Group:</span>
                <select data-f="match" data-onchange="collectScheduleConditions(); renderScheduleConditions()">
                    <option value="all" ${group.match !== 'any' ? 'selected' : ''}>all of these (AND)</option>
                    <option value="any" ${group.match === 'any' ? 'selected' : ''}>any of these (OR)</option>
                </select>
                <button type="button" class="condition-remove" data-onclick="removeScheduleCondition('${path}')" aria-label="Remove group"><i class="fas fa-times"></i></button>
            </div>
            ${conditionListHtml(group.conditions || [], path, group.match, depth + 1)}
        </div>`;
}

// One condition's fields: its kind, then what that kind needs
function conditionRowHtml(c, path) {
    const opt = (value, label, current) => `<option value="${escapeHtml(String(value))}" ${String(value) === String(current) ? 'selected' : ''}>${escapeHtml(label)}</option>`;
    const times = current => CONDITION_TIMES.map(t => opt(t, formatScheduleTime(t), current)).join('');
    const redraw = 'onchange="collectScheduleConditions(); renderScheduleConditions()"';
    let fields = '';
    if (c.type === 'time') {
        fields = `<select data-f="from">${times(c.from)}</select><span>to</span><select data-f="until">${times(c.until)}</select>`;
    } else if (c.type === 'sun') {
        fields = `<select data-f="when">${opt('dark', "it's dark (after sunset, before sunrise)", c.when)}${opt('light', "it's light (after sunrise, before sunset)", c.when)}</select>`;
    } else if (c.type === 'device') {
        fields = `<select data-f="target">${conditionTargets().map(t => opt(t.key, t.name, `${c.target_type}:${c.target_id}`)).join('')}</select>
            <select data-f="state">${opt('on', 'is on', c.state)}${opt('off', 'is off', c.state)}</select>`;
    } else if (c.type === 'sensor') {
        // the sensors that have this reading
        const sensors = conditionSensors.filter(x => c.reading === 'temp' || (c.reading === 'humidity' ? x.humidity : x.light));
        fields = `<select data-f="sensor">${sensors.map(x => opt(x.id, x.name, c.sensor)).join('')}</select>
            <input type="hidden" data-f="reading" value="${escapeHtml(c.reading)}">
            <select data-f="op">${opt('above', 'is above', c.op)}${opt('below', 'is below', c.op)}</select>
            <input type="number" data-f="value" value="${escapeHtml(String(c.value))}" step="1" aria-label="Value">
            <span class="condition-unit">${c.reading === 'humidity' ? '%' : c.reading === 'light' ? 'lux' : '°F'}</span>`;
    } else if (c.type === 'motion') {
        fields = `<select data-f="sensor">${scheduleState.motionSensors.map(x => opt(x.id, x.name, c.sensor)).join('')}</select>
            <select data-f="seen">${opt('1', 'has seen motion', c.seen ? '1' : '0')}${opt('0', 'has seen no motion', c.seen ? '1' : '0')}</select>
            <span>in the last</span>
            <select data-f="minutes">${[1, 2, 5, 10, 15, 30, 60, 120].map(m => opt(m, m < 60 ? `${m} min` : `${m / 60} h`, c.minutes)).join('')}</select>`;
    }
    const kinds = [['time', 'Time'], ['sun', 'Sun'], ['device', 'Device'], ['temp', 'Temperature'], ['humidity', 'Humidity'],
                   ['light', 'Light level'], ['motion', 'Motion']]
        .filter(([kind]) => kind !== 'motion' || scheduleState.motionSensors.length)
        .filter(([kind]) => kind !== 'temp' || conditionSensors.length)
        .filter(([kind]) => kind !== 'humidity' || conditionSensors.some(x => x.humidity))
        .filter(([kind]) => kind !== 'light' || conditionSensors.some(x => x.light));
    const kind = c.type === 'sensor' ? c.reading : c.type;  // a sensor condition shows as its reading
    return `
        <div class="condition-fields" data-path="${path}">
            <select data-f="type" data-onchange="changeConditionType('${path}', this.value)">${kinds.map(([k, label]) => opt(k, label, kind)).join('')}</select>
            ${fields}
            <button type="button" class="condition-remove" data-onclick="removeScheduleCondition('${path}')" aria-label="Remove condition"><i class="fas fa-times"></i></button>
        </div>`;
}

function renderScheduleConditions() {
    const match = document.getElementById('schedule-condition-match');
    match.hidden = !scheduleConditions.length;  // AND / OR for the conditions, once there are some
    document.getElementById('schedule-if-none').hidden = scheduleConditions.length > 0;
    if (!match.dataset.wired) {
        match.dataset.wired = '1';
        match.addEventListener('change', () => { collectScheduleConditions(); renderScheduleConditions(); });
    }
    document.getElementById('schedule-condition-list').innerHTML = conditionListHtml(scheduleConditions, '', match.value, 1);
}

// Read every row back into the tree (plain fields; the list is redrawn only when its shape changes)
function collectScheduleConditions() {
    document.querySelectorAll('#schedule-condition-list [data-path]').forEach(row => {
        const c = conditionAt(row.dataset.path);
        if (!c) return;
        row.querySelectorAll(':scope > [data-f], :scope > .condition-group-head > [data-f]').forEach(field => {
            const f = field.dataset.f;
            if (f === 'type') return;
            if (f === 'target') {
                const [type, ...id] = field.value.split(':');
                c.target_type = type;
                c.target_id = id.join(':');
            } else if (f === 'seen') {
                c.seen = field.value === '1';
            } else if (f === 'value' || f === 'minutes') {
                c[f] = Number(field.value);
            } else {
                c[f] = field.value;
            }
        });
    });
    return scheduleConditions;
}

// " · if it's dark AND (TV Backlight off OR Small Fan off)", for the automation lists
function describeConditions(schedule) {
    const conditions = schedule.conditions || [];
    if (!conditions.length) return '';
    const targets = new Map(conditionTargets().map(t => [t.key, t.name.replace(' (group)', '')]));
    const sensorName = id => (conditionSensors.find(x => x.id === id) || scheduleState.motionSensors.find(x => x.id === id) || {}).name || 'sensor';
    const text = c => {
        switch (c.type) {
            case 'group': return `(${list(c.conditions || [], c.match)})`;
            case 'time': return `${formatScheduleTime(c.from)}–${formatScheduleTime(c.until)}`;
            case 'sun': return c.when === 'dark' ? "it's dark" : "it's light";
            case 'device': return `${targets.get(`${c.target_type}:${c.target_id}`) || c.target_type} ${c.state}`;
            case 'sensor': return `${sensorName(c.sensor)} ${c.reading === 'temp' ? 'temperature' : c.reading === 'light' ? 'light' : 'humidity'} ${c.op} ${c.value}${c.reading === 'humidity' ? '%' : c.reading === 'light' ? ' lux' : '°F'}`;
            case 'motion': return `${c.seen ? 'motion' : 'no motion'} on ${sensorName(c.sensor)} in ${c.minutes < 60 ? `${c.minutes} min` : `${c.minutes / 60} h`}`;
            default: return c.type;
        }
    };
    const list = (items, match) => items.map(text).join(match === 'any' ? ' OR ' : ' AND ');
    return ' · if ' + list(conditions, schedule.condition_match);
}

// ---- Then: the automation's steps in order (shared/schedules.php runAutomationSteps): set an action, or wait.
// #schedule-action holds the action choices for this target (and is the first action, for older code).
let scheduleSteps = [];
let scheduleScenes = [];  // the scenes an automation can start: [{id, name, icon}] (js/scenes.js makes them)
const STEP_WAITS = [1, 2, 5, 10, 15, 20, 30, 45, 60, 90, 120, 180, 240, 360, 480, 720, 1440];

function formatStepWait(minutes) {
    if (minutes < 60) return `${minutes} min`;
    return `${minutes / 60} h`.replace('.5 h', '½ h');
}

// Lights that can change slowly (Hue, and Govee on the LAN: shared/light_fade.php), and the times offered, in seconds
let fadingLights = [];
const FADE_TIMES = [1, 2, 5, 10, 30, 60, 120, 300, 600, 900, 1200, 1800, 2700, 3600];

function fadeText(seconds) {
    return seconds < 60 ? `${seconds} sec` : formatStepWait(seconds / 60);
}

// A Fade choice: the select's options
function fadeOptions(current) {
    const times = current && !FADE_TIMES.includes(current) ? [...FADE_TIMES, current].sort((a, b) => a - b) : FADE_TIMES;
    return `<option value="0">No fade</option>${times.map(s => `<option value="${s}" ${s === current ? 'selected' : ''}>Fade over ${fadeText(s)}</option>`).join('')}`;
}

// Whether the automation's target has a light that fades (a scene's own fades are in its settings: here, only turning it off)
function scheduleTargetFades() {
    const { type, id } = scheduleState;
    if (type === 'scene') return fadingLights.length > 0;
    if (type !== 'group') return fadingLights.includes(id);
    const group = (window.apiResponse?.groups || []).find(g => String(g.id) === id);
    let members = [];
    try { members = JSON.parse(group?.devices || '[]') || []; } catch (e) { /* none */ }
    return members.some(member => fadingLights.includes(String(member)));
}

// A step's Fade choice shows for what can fade: off or a brightness
function showStepFade(actionSelect) {
    const fade = actionSelect.parentElement.querySelector('[data-f="fade"]');
    if (fade) fade.hidden = ['run', 'on', 'auto'].includes(actionSelect.value);
}

function renderScheduleSteps() {
    const keep = document.getElementById('schedule-trigger').value === 'keep';
    if (keep) scheduleSteps = scheduleSteps.filter(step => step.type === 'set').slice(0, 1);  // keep holds one state
    if (!scheduleSteps.length) scheduleSteps = [{ type: 'set', action: document.getElementById('schedule-action').value }];
    const choices = document.getElementById('schedule-action').innerHTML;
    const fades = !keep && scheduleTargetFades();
    document.getElementById('schedule-steps').innerHTML = scheduleSteps.map((step, i) => `
        ${i ? '<span class="step-arrow"><i class="fas fa-arrow-down"></i></span>' : ''}
        <div class="condition-fields schedule-step" data-i="${i}">
            ${step.type === 'wait'
                ? `<span>Wait</span><select data-f="minutes">${STEP_WAITS.map(m => `<option value="${m}" ${m === Number(step.minutes) ? 'selected' : ''}>${formatStepWait(m)}</option>`).join('')}</select>`
                : `<select data-f="action" data-onchange="showStepFade(this)">${choices}</select>${fades ? `<select data-f="fade" aria-label="Fade">${fadeOptions(Number(step.fade) || 0)}</select>` : ''}`}
            ${scheduleSteps.length > 1 ? `<button type="button" class="condition-remove" data-onclick="removeScheduleStep(${i})" aria-label="Remove step"><i class="fas fa-times"></i></button>` : ''}
        </div>`).join('');
    document.querySelectorAll('#schedule-steps [data-f="action"]').forEach((select, i) => {
        const step = scheduleSteps.filter(s => s.type === 'set')[i];
        select.value = step.action;
        if (select.selectedIndex === -1) select.selectedIndex = 0;
        showStepFade(select);
    });
    document.getElementById('schedule-step-add').hidden = keep;
}

function collectScheduleSteps() {
    document.querySelectorAll('#schedule-steps .schedule-step').forEach(row => {
        const step = scheduleSteps[Number(row.dataset.i)];
        if (!step) return;
        delete step.fade;
        row.querySelectorAll('[data-f]').forEach(field => {
            if (field.dataset.f !== 'fade') step[field.dataset.f] = field.dataset.f === 'minutes' ? Number(field.value) : field.value;
            else if (!field.hidden && Number(field.value)) step.fade = Number(field.value);
        });
    });
    return scheduleSteps;
}

function addScheduleStep(type) {
    collectScheduleSteps();
    scheduleSteps.push(type === 'wait' ? { type: 'wait', minutes: 5 } : { type: 'set', action: 'off' });
    renderScheduleSteps();
}

function removeScheduleStep(index) {
    collectScheduleSteps();
    scheduleSteps.splice(index, 1);
    renderScheduleSteps();
}

// "High (100%) → wait 15 min → Turn off", for the lists
function describeSteps(schedule, label = action => scheduleActionLabel(action, schedule.trigger === 'keep')) {
    const steps = schedule.steps || [{ type: 'set', action: schedule.action }];
    return steps.map(step => step.type === 'wait' ? `wait ${formatStepWait(step.minutes)}` : label(step.action) + (step.fade ? ` over ${fadeText(step.fade)}` : '')).join(' → ');
}

// The reading trigger's sensor list: those with the chosen reading; and its unit
function renderReadingSensors() {
    const reading = document.getElementById('schedule-reading').value;
    const select = document.getElementById('schedule-reading-sensor');
    const current = select.value || select.dataset.want || '';
    const sensors = conditionSensors.filter(x => reading === 'temp' || (reading === 'humidity' ? x.humidity : x.light));
    select.innerHTML = sensors.map(x => `<option value="${escapeHtml(x.id)}">${escapeHtml(x.name)}</option>`).join('');
    if (sensors.some(x => x.id === current)) select.value = current;
    delete select.dataset.want;
    document.getElementById('schedule-reading-unit').textContent = { temp: '°F', humidity: '%', light: 'lux' }[reading];
}

function setMotionSensors(sensors) {
    scheduleState.motionSensors = sensors || [];
    const select = document.getElementById('schedule-sensor');
    const current = select.value;
    select.innerHTML = scheduleState.motionSensors.map(sensor =>
        `<option value="${escapeHtml(sensor.id)}">${escapeHtml(sensor.name)}</option>`).join('');
    if (current) select.value = current;
    document.querySelector('#schedule-trigger option[value="motion"]').hidden = !scheduleState.motionSensors.length;
}
const SCHEDULE_DAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

// keep: worded for a "Keep during" schedule ("Keep off", "Keep at Low (25%)")
function scheduleActionLabel(action, keep = false) {
    const presets = scheduleState.presets;
    if (scheduleState.type === 'scene') return { run: 'Start the scene', off: 'Turn off what it turns on' }[action] || action;
    const level = name => `${name} (${presets[name.toLowerCase()] ?? { Low: 25, Medium: 50, High: 100 }[name]}%)`;
    switch (action) {
        case 'on': return keep ? 'Keep on' : 'Turn on';
        case 'off': return keep ? 'Keep off' : 'Turn off';
        case 'low': return keep ? `Keep at ${level('Low')}` : level('Low');
        case 'medium': return keep ? `Keep at ${level('Medium')}` : level('Medium');
        case 'high': return keep ? `Keep at ${level('High')}` : level('High');
        case 'auto': return keep ? 'Keep on Auto' : 'Auto (thermostat)';
        default: return action;
    }
}

// "18:05" -> "6:05 PM"
function formatScheduleTime(time) {
    const [hours, minutes] = time.split(':').map(Number);
    return `${hours % 12 || 12}:${String(minutes).padStart(2, '0')} ${hours < 12 ? 'AM' : 'PM'}`;
}

// -30 -> "30 min before", 90 -> "1½ hours after"
function formatScheduleOffset(offset) {
    const minutes = Math.abs(offset);
    const amount = minutes % 60 === 0
        ? `${minutes / 60} hour${minutes === 60 ? '' : 's'}`
        : minutes === 90 ? '1½ hours' : `${minutes} min`;
    return `${amount} ${offset < 0 ? 'before' : 'after'}`;
}

// When a schedule runs: "6:05 PM", "Sunset", "30 min before sunrise"
function formatScheduleWhen(schedule) {
    if (schedule.trigger === 'sunrise' || schedule.trigger === 'sunset') {
        const name = schedule.trigger === 'sunrise' ? 'sunrise' : 'sunset';
        return schedule.offset
            ? `${formatScheduleOffset(schedule.offset)} ${name}`
            : name.charAt(0).toUpperCase() + name.slice(1);
    }
    if (schedule.trigger === 'keep') {
        return `${formatScheduleTime(schedule.time)} – ${formatScheduleTime(schedule.end_time || '00:00')}`;
    }
    if (schedule.trigger === 'motion') {
        return `Motion: ${schedule.sensor_name || 'sensor'}`;  // light, times and the rest are its "only if" conditions
    }
    if (schedule.trigger === 'reading') {
        // "Basement temperature drops below 50°F"
        const name = { temp: 'temperature', humidity: 'humidity', light: 'light level' }[schedule.reading] || schedule.reading;
        const unit = { temp: '°F', humidity: '%', light: ' lux' }[schedule.reading] || '';
        return `${schedule.sensor_name || 'Sensor'} ${name} ${schedule.reading_op === 'above' ? 'rises above' : 'drops below'} ${schedule.reading_value}${unit}`;
    }
    return formatScheduleTime(schedule.time);
}

// Sunrise/sunset choices show today's time, e.g. "At sunset (5:13 PM today)"
function updateScheduleSunLabels() {
    const trigger = document.getElementById('schedule-trigger');
    ['sunrise', 'sunset'].forEach(name => {
        const option = trigger.querySelector(`option[value="${name}"]`);
        const time = scheduleState.sun?.[name];
        option.textContent = `At ${name}` + (time ? ` (${formatScheduleTime(time)} today)` : '');
        option.disabled = !scheduleState.sun;
    });
}

// The time picker: hour (1-12), minute and AM/PM, kept in sync with the hidden 24-hour "HH:MM" value
// A time picker (hour 1-12, minute, AM/PM) kept in sync with its hidden 24-hour "HH:MM" value. prefix picks
// which one: 'schedule' (the time, or a keep window's start) or 'schedule-end' (a keep window's end).
function setScheduleTime(time, prefix = 'schedule') {
    const [hours, minutes] = time.split(':').map(Number);
    document.getElementById(`${prefix}-hour`).value = String(hours % 12 || 12);
    document.getElementById(`${prefix}-minute`).value = String(minutes);
    setScheduleHalf(hours < 12 ? 'AM' : 'PM', prefix);
}

function setScheduleHalf(half, prefix = 'schedule') {
    document.querySelectorAll(`#${prefix}-time-picker .schedule-ampm button`).forEach(button => {
        const on = button.dataset.half === half;
        button.classList.toggle('selected', on);
        button.setAttribute('aria-pressed', String(on));
    });
    updateScheduleTime(prefix);
}

function updateScheduleTime(prefix = 'schedule') {
    const hour12 = Number(document.getElementById(`${prefix}-hour`).value);
    const minutes = Number(document.getElementById(`${prefix}-minute`).value);
    const pm = document.querySelector(`#${prefix}-time-picker .schedule-ampm button.selected`)?.dataset.half === 'PM';
    const hours = (hour12 % 12) + (pm ? 12 : 0);
    document.getElementById(`${prefix}-time`).value = `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

// Show the fields the chosen kind needs: a time, a sun offset, or a keep window's start and end
// Picking "When motion is seen" on a new automation starts it on turning the light on, not off
function scheduleTriggerChanged() {
    const action = document.getElementById('schedule-action');
    collectScheduleSteps();
    const motion = document.getElementById('schedule-trigger').value === 'motion' && !scheduleState.editingId && scheduleSteps.length === 1;
    if (motion && scheduleSteps[0].action === 'run') {
        scheduleSteps.push({ type: 'wait', minutes: 5 }, { type: 'set', action: 'off' });
    } else if (motion && scheduleSteps[0].action === 'off' && action.options.length > 1 && scheduleState.type !== 'scene') {
        // a new motion automation starts as: light it, wait 5 minutes, off
        scheduleSteps = [{ type: 'set', action: action.options[1].value }, { type: 'wait', minutes: 5 }, { type: 'set', action: 'off' }];
    }
    updateScheduleTriggerFields();
}

function updateScheduleTriggerFields() {
    const trigger = document.getElementById('schedule-trigger').value;
    const motion = trigger === 'motion';
    const reading = trigger === 'reading';
    const keep = trigger === 'keep';
    const scene = scheduleState.type === 'scene';
    const sun = trigger === 'sunrise' || trigger === 'sunset';
    document.getElementById('schedule-time-picker').style.display = sun || motion || reading ? 'none' : '';
    document.getElementById('schedule-reading-fields').style.display = reading ? '' : 'none';
    if (reading) renderReadingSensors();
    document.getElementById('schedule-end-time-picker').style.display = keep ? '' : 'none';
    document.getElementById('schedule-offset').style.display = sun ? '' : 'none';
    document.getElementById('schedule-motion-fields').style.display = motion ? '' : 'none';  // When: its sensor
    renderScheduleSteps();
    document.querySelectorAll('#schedule-popup .schedule-keep-only').forEach(el => { el.style.display = keep ? '' : 'none'; });
    document.querySelectorAll('#schedule-action option').forEach(option => {
        option.textContent = scheduleActionLabel(option.value, keep);
    });
    document.getElementById('schedule-hint').textContent = reading
        ? 'Works on the highlighted days. Acts as the reading crosses the value, then again only once it has come back.'
        : motion
        ? (scene ? 'Works on the highlighted days. Left alone when everything the scene turns on is already on.'
            : 'Works on the highlighted days. Only changes it if it\'s off, and only turns off what it turned on.')
        : keep
        ? 'Keeps it that way during the window on the highlighted days: if it\'s changed, it\'s put back within about a minute.'
        : 'Repeats on the highlighted days. Tap a day to skip it; with none highlighted it runs once.';
}

function formatScheduleDays(schedule) {
    const days = schedule.days;
    if (days.length === 0) {
        if (!schedule.enabled) return 'Once';
        const runDate = new Date(`${schedule.run_date}T00:00:00`);
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const diff = Math.round((runDate - today) / 86400000);
        if (diff === 0) return 'Once, today';
        if (diff === 1) return 'Once, tomorrow';
        return 'Once, ' + runDate.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    }
    const key = days.join(',');
    if (key === '0,1,2,3,4,5,6') return 'Every day';
    if (key === '1,2,3,4,5') return 'Weekdays';
    if (key === '0,6') return 'Weekends';
    return days.map(day => SCHEDULE_DAY_NAMES[day]).join(', ');
}

// Which device or group the add/edit popup works on, and the actions it offers
function setScheduleTarget(type, id, dimmable, presets) {
    Object.assign(scheduleState, { type, id: String(id), dimmable, presets });

    // Same choices as the device's card: Off/Low/Medium/High when it dims, otherwise Off/On
    const actions = type === 'scene' ? ['run', 'off'] : dimmable ? ['off', 'low', 'medium', 'high'] : ['off', 'on'];
    const keepOption = document.querySelector('#schedule-trigger option[value="keep"]');  // holds one device's state: not for a scene
    if (keepOption) keepOption.hidden = keepOption.disabled = type === 'scene';
    if (type === 'device' && plugClimates[String(id)]) actions.push('auto');  // thermostat mode set up
    const keep = document.getElementById('schedule-trigger')?.value === 'keep';
    document.getElementById('schedule-action').innerHTML = actions
        .map(action => `<option value="${action}">${scheduleActionLabel(action, keep)}</option>`).join('');
    if (document.getElementById('schedule-steps')) {  // the steps' action choices follow the target
        collectScheduleSteps();
        renderScheduleSteps();
    }

    const daysBox = document.getElementById('schedule-days');
    if (!daysBox.dataset.ready) {
        daysBox.addEventListener('click', event => {
            const button = event.target.closest('button[data-day]');
            if (button) button.classList.toggle('selected');
        });
        daysBox.dataset.ready = '1';
    }
}

// The device settings popup's Schedules section
function setupConfigSchedules(type, id, dimmable, presets) {
    setScheduleTarget(type, id, dimmable, presets);
    scheduleState.schedules = [];
    resetScheduleForm();
    document.getElementById('config-schedules').innerHTML = '';
    loadConfigSchedules();
}

// After a schedule is saved, switched or deleted: refresh whichever lists are open
async function afterScheduleChange() {
    if (document.getElementById('config-popup')?.style.display === 'block') await loadConfigSchedules();
    if (document.getElementById('schedule-manager')) await loadScheduleManager();
}

async function loadConfigSchedules() {
    const { type, id } = scheduleState;
    try {
        const response = await apiFetch(`device-schedules?type=${type}&id=${encodeURIComponent(id)}`);
        if (!response.success) {
            throw new Error(response.error || 'Failed to load automations');
        }
        if (scheduleState.type !== type || scheduleState.id !== id) return;  // another device was opened meanwhile
        scheduleState.schedules = response.schedules;
        fadingLights = response.fades || [];
        scheduleState.sun = response.sun;
        setMotionSensors(response.motion_sensors);
        conditionSensors = response.condition_sensors || [];
        updateScheduleSunLabels();
        renderConfigSchedules();
    } catch (error) {
        showError('Failed to load automations: ' + error.message);
        console.error('Schedule error:', error);
    }
}

// Lists go by time of day, the day starting at 5 AM (so 12 AM and 2 AM come last, as part of that night).
// Sunrise and sunset schedules sit at today's sun times plus their offset.
const SCHEDULE_DAY_START = 5 * 60;

function scheduleMinuteOfDay(schedule) {
    if (schedule.trigger === 'motion' || schedule.trigger === 'reading') return 1440;  // after the timed ones
    let minutes;
    if (schedule.trigger === 'sunrise' || schedule.trigger === 'sunset') {
        const sun = scheduleState.sun?.[schedule.trigger] || (schedule.trigger === 'sunrise' ? '06:30' : '18:00');
        const [h, m] = sun.split(':').map(Number);
        minutes = h * 60 + m + (schedule.offset || 0);
    } else {  // a set time, or a keep window's start
        const [h, m] = String(schedule.time || '00:00').split(':').map(Number);
        minutes = h * 60 + m;
    }
    return ((minutes - SCHEDULE_DAY_START) % 1440 + 1440) % 1440;
}

function sortSchedulesByTime(schedules) {
    return [...schedules].sort((a, b) => scheduleMinuteOfDay(a) - scheduleMinuteOfDay(b) || a.id - b.id);
}

function renderConfigSchedules() {
    const list = document.getElementById('config-schedules');
    if (!list) return;
    if (scheduleState.schedules.length === 0) {
        list.innerHTML = '<div class="schedule-empty">No automations</div>';
        return;
    }
    list.innerHTML = sortSchedulesByTime(scheduleState.schedules).map(schedule => `
        <div class="schedule-item ${schedule.enabled ? '' : 'disabled'} ${schedule.id === scheduleState.editingId ? 'editing' : ''}">
            <button type="button" class="schedule-item-text" title="Edit" data-onclick="openScheduleEditor(${schedule.id})">
                <span class="schedule-item-time">${formatScheduleWhen(schedule)}</span>
                <span class="schedule-item-action">${scheduleItemAction(schedule)}</span>
                <span class="schedule-item-days">${formatScheduleDays(schedule)}${escapeHtml(describeConditions(schedule))}${scheduleLockedTag(schedule)}</span>
            </button>
            ${scheduleSwitchHtml(schedule)}
        </div>`).join('');
}

// The on/off switch on a schedule row; held off (and not switchable) for a device set to stay on
function scheduleSwitchHtml(schedule) {
    const title = schedule.locked ? 'Off: this device is set to stay on'
        : schedule.enabled ? 'Enabled (click to disable)' : 'Disabled (click to enable)';
    return `
        <label class="schedule-switch ${schedule.locked ? 'schedule-switch-locked' : ''}" title="${title}">
            <input type="checkbox" ${schedule.enabled && !schedule.locked ? 'checked' : ''} ${schedule.locked ? 'disabled' : ''}
                   data-onchange="toggleConfigSchedule(${schedule.id}, this.checked)">
            <span class="schedule-switch-track" aria-hidden="true"></span>
            <span class="schedule-switch-text"></span>
        </label>`;
}

// What a schedule does, as its list row says it; a motion automation adds when it turns off again
function scheduleItemAction(schedule, label = null) {
    return describeSteps(schedule, label || (action => scheduleActionLabel(action, schedule.trigger === 'keep')));
}

function scheduleLockedTag(schedule) {
    return schedule.locked ? ' <span class="schedule-locked-tag"><i class="fas fa-lock"></i> kept on</span>' : '';
}

// Whether the schedule popup's device is set to stay on (Lock on / Keep on): then its schedules can't be on
function scheduleTargetLocked() {
    if (scheduleState.type !== 'device') return false;
    const device = (window.apiResponse?.devices || []).find(d => d.device === scheduleState.id);
    return Boolean(device?.power_lock);
}

function applyScheduleLock() {
    const locked = scheduleTargetLocked();
    const enabled = document.getElementById('schedule-enabled');
    if (locked && !enabled.disabled) {
        enabled.dataset.wasChecked = enabled.checked ? '1' : '';
        enabled.checked = false;
    } else if (!locked && enabled.disabled) {
        enabled.checked = enabled.dataset.wasChecked === '1';  // another target picked: back to what it was
    }
    enabled.disabled = locked;
    enabled.closest('.schedule-switch').classList.toggle('schedule-switch-locked', locked);
    document.getElementById('schedule-locked-note').style.display = locked ? '' : 'none';
}

function resetScheduleForm() {
    scheduleState.editingId = null;
    document.getElementById('schedule-trigger').value = 'time';
    document.getElementById('schedule-offset').value = '0';
    setScheduleTime('18:00');
    setScheduleTime('10:00', 'schedule-end');
    document.getElementById('schedule-enabled').checked = true;
    document.getElementById('schedule-action').selectedIndex = 0;
    scheduleSteps = [];
    scheduleConditions = [];
    document.getElementById('schedule-condition-match').value = 'all';
    renderScheduleConditions();
    // A new schedule starts on every day of the week; untick days to skip them, or all of them to run once
    document.querySelectorAll('#schedule-days button').forEach(button => button.classList.add('selected'));
    updateScheduleTriggerFields();
    renderConfigSchedules();
}

// The add/edit popup: a new schedule, or (with an id) the one tapped in the list
function openScheduleEditor(scheduleId = null, pickTarget = false) {
    // From the Schedules screen a new schedule first needs its device or group
    document.getElementById('schedule-target-row').style.display = pickTarget ? '' : 'none';
    if (scheduleId) {
        editConfigSchedule(scheduleId);
    } else {
        resetScheduleForm();
    }
    document.getElementById('schedule-popup-title').textContent = scheduleId ? 'Edit automation' : 'New automation';
    document.getElementById('schedule-editor-tabs').hidden = !scheduleId;  // a new one has no history yet
    setScheduleEditorTab('settings');
    document.getElementById('schedule-delete-btn').style.display = scheduleId ? '' : 'none';
    applyScheduleLock();
    // One that exists saves as it closes; a new one is added with its button
    document.getElementById('schedule-cancel-btn').style.display = scheduleId ? 'none' : '';
    document.getElementById('schedule-save-btn').textContent = scheduleId ? 'Done' : 'Add';
    scheduleState.savedForm = scheduleId ? JSON.stringify(scheduleFormBody()) : null;
    document.getElementById('schedule-popup').style.display = 'block';
}

// The editor's tabs: Settings, or Activity (this automation's own history: what set it off, each step, what it skipped)
function setScheduleEditorTab(tab) {
    document.querySelectorAll('#schedule-editor-tabs button').forEach(button => {
        const on = button.dataset.tab === tab;
        button.classList.toggle('active', on);
        button.setAttribute('aria-selected', String(on));
    });
    document.getElementById('schedule-editor-form').hidden = tab !== 'settings';
    document.getElementById('schedule-editor-activity').hidden = tab !== 'activity';
    document.querySelector('#schedule-popup .device-picker-buttons').hidden = tab !== 'settings';
    if (tab === 'activity') loadScheduleEditorActivity();
}

const AUTOMATION_LOG_ICONS = { trigger: 'fa-bolt', step: 'fa-arrow-right', wait: 'fa-hourglass-half', skipped: 'fa-ban', failed: 'fa-triangle-exclamation' };

async function loadScheduleEditorActivity() {
    const box = document.getElementById('schedule-editor-activity');
    box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    try {
        const response = await apiFetch(`automation-activity?id=${encodeURIComponent(scheduleState.editingId)}`);
        if (!response.success) throw new Error(response.error || 'Failed to load its activity');
        if (!response.entries.length) {
            box.innerHTML = '<div class="schedule-empty">Nothing yet. Each time it runs (or is skipped), it shows here.</div>';
            return;
        }
        let day = '';
        box.innerHTML = response.entries.map(entry => {
            const at = parseLocalTimestamp(entry.at);
            const label = activityDayLabel(at);
            const head = label !== day ? `<h4 class="activity-day">${escapeHtml(label)}</h4>` : '';
            day = label;
            return `${head}
                <div class="automation-log-row automation-log-${escapeHtml(entry.kind)}">
                    <span class="automation-log-time">${at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</span>
                    <i class="fas ${AUTOMATION_LOG_ICONS[entry.kind] || 'fa-circle'}"></i>
                    <span>${escapeHtml(entry.text)}</span>
                </div>`;
        }).join('');
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// Saved when it closes rather than at each change: a half-edited automation must never run
async function closeScheduleEditor() {
    if (!scheduleState.editingId || JSON.stringify(scheduleFormBody()) === scheduleState.savedForm) {
        hideScheduleEditor();
        return;
    }
    const problem = await storeSchedule();
    if (problem && closeUnsaved(problem)) hideScheduleEditor();
}

function hideScheduleEditor() {
    document.getElementById('schedule-popup').style.display = 'none';
    resetScheduleForm();
}

async function deleteEditedSchedule() {
    if (!scheduleState.editingId) return;
    await deleteConfigSchedule(scheduleState.editingId);
}

function editConfigSchedule(scheduleId) {
    const schedule = scheduleState.schedules.find(item => item.id === scheduleId);
    if (!schedule) return;
    scheduleState.editingId = scheduleId;
    document.getElementById('schedule-trigger').value = schedule.trigger;
    const offsetSelect = document.getElementById('schedule-offset');
    offsetSelect.value = String(schedule.offset);
    if (offsetSelect.selectedIndex === -1) {
        // an offset that isn't one of the choices (set through the API)
        offsetSelect.insertAdjacentHTML('beforeend', `<option value="${schedule.offset}">${formatScheduleOffset(schedule.offset)}</option>`);
        offsetSelect.value = String(schedule.offset);
    }
    setScheduleTime(schedule.trigger === 'time' || schedule.trigger === 'keep' ? schedule.time : '18:00');
    setScheduleTime(schedule.trigger === 'keep' && schedule.end_time ? schedule.end_time : '10:00', 'schedule-end');
    if (schedule.trigger === 'motion') {
        document.getElementById('schedule-sensor').value = schedule.sensor || '';
    }
    if (schedule.trigger === 'reading') {
        document.getElementById('schedule-reading').value = schedule.reading || 'temp';
        document.getElementById('schedule-reading-sensor').dataset.want = schedule.sensor || '';
        document.getElementById('schedule-reading-sensor').value = '';
        document.getElementById('schedule-reading-op').value = schedule.reading_op || 'below';
        document.getElementById('schedule-reading-value').value = schedule.reading_value ?? 50;
    }
    document.getElementById('schedule-enabled').checked = schedule.enabled;
    const actionSelect = document.getElementById('schedule-action');
    actionSelect.value = schedule.action;
    if (actionSelect.selectedIndex === -1) {
        // e.g. a brightness schedule on a device that no longer dims
        actionSelect.insertAdjacentHTML('beforeend', `<option value="${schedule.action}">${scheduleActionLabel(schedule.action)}</option>`);
        actionSelect.value = schedule.action;
    }
    document.querySelectorAll('#schedule-days button').forEach(button => {
        button.classList.toggle('selected', schedule.days.includes(Number(button.dataset.day)));
    });
    scheduleSteps = JSON.parse(JSON.stringify(schedule.steps || [{ type: 'set', action: schedule.action }]));
    scheduleConditions = JSON.parse(JSON.stringify(schedule.conditions || []));
    document.getElementById('schedule-condition-match').value = schedule.condition_match === 'any' ? 'any' : 'all';
    renderScheduleConditions();
    updateScheduleTriggerFields();
    renderConfigSchedules();
}

async function postSchedule(endpoint, body) {
    const response = await apiFetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
    });
    if (!response.success) {
        throw new Error(response.error || 'Request failed');
    }
    return response;
}

// The button at the bottom: Done, or Add for a new one
async function finishScheduleEditor() {
    if (scheduleState.editingId) return closeScheduleEditor();
    const problem = await storeSchedule();
    if (problem) showPageNote(problem);
}

// The form as save-device-schedule takes it
function scheduleFormBody() {
    const trigger = document.getElementById('schedule-trigger').value;
    const time = document.getElementById('schedule-time').value;
    const endTime = document.getElementById('schedule-end-time').value;
    const days = [...document.querySelectorAll('#schedule-days button.selected')].map(button => Number(button.dataset.day));
    const body = {
        trigger,
        time: trigger === 'time' || trigger === 'keep' ? time : undefined,
        end_time: trigger === 'keep' ? endTime : undefined,
        sensor: trigger === 'motion' ? document.getElementById('schedule-sensor').value
            : trigger === 'reading' ? document.getElementById('schedule-reading-sensor').value : undefined,
        reading: trigger === 'reading' ? document.getElementById('schedule-reading').value : undefined,
        reading_op: trigger === 'reading' ? document.getElementById('schedule-reading-op').value : undefined,
        reading_value: trigger === 'reading' ? document.getElementById('schedule-reading-value').value : undefined,
        steps: collectScheduleSteps(),
        conditions: collectScheduleConditions(),
        condition_match: document.getElementById('schedule-condition-match').value,
        offset: trigger === 'time' || trigger === 'keep' ? 0 : Number(document.getElementById('schedule-offset').value),
        action: document.getElementById('schedule-action').value,
        days,
        enabled: document.getElementById('schedule-enabled').checked
    };
    if (scheduleState.editingId) {
        body.id = scheduleState.editingId;
    } else {
        Object.assign(body, { type: scheduleState.type, target: scheduleState.id });
    }
    return body;
}

// Why the form can't be saved yet, or null
function scheduleFormProblem(body) {
    const timed = body.trigger === 'time' || body.trigger === 'keep';
    if (!body.id && !body.target) return 'Pick the device, group or scene for this automation';
    if (timed && !body.time) return 'Pick a time for the automation';
    if (body.trigger === 'keep' && body.time === body.end_time) return 'The start and end times must differ';
    if (['keep', 'motion', 'reading'].includes(body.trigger) && !body.days.length) {
        return body.trigger === 'keep' ? 'Pick the days to keep it' : 'Pick the days it works on';
    }
    return null;
}

// Saves the form and closes the editor. Returns what went wrong (the editor stays open), or null.
async function storeSchedule() {
    const button = document.getElementById('schedule-save-btn');
    if (button.disabled) return null;  // already on its way
    const body = scheduleFormBody();
    const problem = scheduleFormProblem(body);
    if (problem) return problem;
    button.disabled = true;
    try {
        await postSchedule('save-device-schedule', body);
        hideScheduleEditor();
        await afterScheduleChange();
        const status = document.getElementById('schedule-status');
        status.textContent = 'Saved';
        clearTimeout(status.hideTimer);
        status.hideTimer = setTimeout(() => { status.textContent = ''; }, 1500);
        return null;
    } catch (error) {
        console.error('Schedule error:', error);
        return error.message;
    } finally {
        button.disabled = false;
    }
}

async function toggleConfigSchedule(scheduleId, enabled) {
    try {
        await postSchedule('save-device-schedule', { id: scheduleId, enabled });
    } catch (error) {
        showError('Failed to update automation: ' + error.message);
        console.error('Schedule error:', error);
    }
    await afterScheduleChange();
}

async function deleteConfigSchedule(scheduleId) {
    const schedule = scheduleState.schedules.find(item => item.id === scheduleId);
    if (schedule && !confirm(`Delete the "${formatScheduleWhen(schedule)}" automation (${scheduleActionLabel(schedule.action)})?`)) {
        return;
    }
    try {
        await postSchedule('delete-device-schedule', { id: scheduleId });
        if (scheduleState.editingId === scheduleId) hideScheduleEditor();
    } catch (error) {
        showError('Failed to delete automation: ' + error.message);
        console.error('Schedule error:', error);
    }
    await afterScheduleChange();
}

// Tabs: General (with every control setting, and its rooms) / Schedules / Activity / Power. Power is hidden for a plug
// that doesn't measure it, or a group. Settings open on Power (its history) where there is one, else Activity.

function prepareConfigTabs(isGroup, supportedCmds) {
    const popup = document.getElementById('config-popup');
    const hasPower = popup.dataset.measuresPower === '1';
    // Devices set to always stay on (Lock on / Keep on) have no schedules (they can't run), and open on Power: what
    // they draw matters more than on/off actions they don't have. A sump pump or dehumidifier opens on Activity
    // instead, like the washer and dryer: its runs (or drying) over time with their stats, then each start and stop.
    const alwaysOn = !isGroup && Boolean(document.getElementById('config-power-lock').value);
    const pump = popup.dataset.applianceType === 'pump';
    const fuel = popup.dataset.fuel === '1';  // tracking its fuel: the Fuel tab, opened first
    const show = { general: true, schedules: !alwaysOn, activity: true, power: hasPower, alerts: pump, fuel };
    if (pump) setupPumpAlerts(scheduleState.id);
    document.querySelectorAll('#config-tabs button').forEach(button => {
        button.hidden = !show[button.dataset.tab];
    });
    const activityFirst = pump || ['dehumidifier', 'fridge'].includes(popup.dataset.applianceType);
    setConfigTab(fuel ? 'fuel' : alwaysOn && hasPower && !activityFirst ? 'power' : 'activity');
}

function setConfigTab(tab) {
    document.querySelectorAll('#config-tabs button').forEach(button => {
        const on = button.dataset.tab === tab;
        button.classList.toggle('active', on);
        button.setAttribute('aria-selected', String(on));
    });
    document.querySelectorAll('#device-config-form .config-tab-panel').forEach(panel => {
        panel.hidden = panel.dataset.tab !== tab;
    });
    if (tab === 'fuel') loadFuelTab(document.getElementById('config-device-id').value);
    // Only the tab showing draws its history (and checks for updates)
    if (tab === 'power') {
        showConfigPowerTab();
    } else if (powerView && document.getElementById('config-power-view').contains(powerView.root)) {
        unmountPowerView();
    }
    if (tab === 'activity') {
        const applianceType = document.getElementById('config-popup').dataset.applianceType;
        mountActivityView(document.getElementById('config-activity-view'), {
            type: scheduleState.type, id: scheduleState.id,
            name: document.getElementById('config-device-title').textContent.trim() || 'Device',
            // a sump pump's runs / a dehumidifier's drying summed up above its chart; a washer's or dryer's loads
            runs: ['pump', 'dehumidifier', 'fridge'].includes(applianceType) ? applianceType : null,
            loads: ['washer', 'dryer'].includes(applianceType),
            power: document.getElementById('config-popup').dataset.plainPlug === '1'  // when it was on and when in use
        });
    } else if (activityBox === document.getElementById('config-activity-view')) {
        unmountActivityView();
    }
}

// The Power tab: the plug's power history (js/power.js), with its power settings behind the gear
function showConfigPowerTab() {
    const deviceId = document.getElementById('config-device-id').value;
    mountPowerView(document.getElementById('config-power-view'), deviceId, powerView?.hours ?? POWER_DEFAULT_HOURS);
}

function toggleConfigPowerSettings(open) {
    const panel = document.getElementById('config-power-settings');
    const show = open ?? panel.hidden;
    panel.hidden = !show;
    document.getElementById('config-power-gear').setAttribute('aria-expanded', String(show));
    document.getElementById('config-power-gear').classList.toggle('active', show);
}

// Measure now: with the machine stopped and its door open, the plug's draw is the door light's; save that
async function measureDoorLight() {
    const deviceId = document.getElementById('config-device-id').value;
    const button = document.getElementById('config-door-measure');
    const status = document.getElementById('config-door-status');
    const running = Number(document.getElementById('config-appliance-watts').value
        || document.getElementById('config-appliance-watts').placeholder);
    button.disabled = true;
    status.textContent = 'Reading...';
    try {
        const response = await apiFetch('refresh-device', { method: 'POST', body: JSON.stringify({ device: deviceId }) });
        if (!response.success) throw new Error(response.error || 'Could not read the plug');
        const watts = Number(response.power);
        if (!(watts >= 0.5)) throw new Error('The plug reads almost nothing. Is the door open and the plug on?');
        if (running && watts >= running) throw new Error(`It reads ${formatWatts(watts)}, as much as running. Wait until it has stopped.`);
        const input = document.getElementById('config-appliance-door');
        input.value = Math.round(watts * 10) / 10;
        input.dispatchEvent(new Event('change', { bubbles: true }));  // saves like any other field
        status.textContent = `Saved ${formatWatts(watts)}`;
    } catch (error) {
        status.textContent = '';
        showError(error.message);
    } finally {
        button.disabled = false;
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
        // A plug that measures power shows what it's drawing now, and an open power graph catches up
        const hasPower = typeof response.power === 'number';
        status.textContent = hasPower ? `Updated · ${formatWatts(response.power)}` : 'Updated';
        if (hasPower && powerView) loadPowerHistory(powerView.hours);
        clearTimeout(status.hideTimer);
        status.hideTimer = setTimeout(() => { status.textContent = ''; }, hasPower ? 4000 : 1500);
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

        // Devices and groups both have an icon
        const icon = normalizeIconName(document.getElementById('config-icon').value);
        if (icon && !/^fa-[a-z0-9-]+$/.test(icon)) {
            throw new Error(`"${icon}" is not a Font Awesome icon name`);
        }
        config.icon = icon;
        if (!groupId) {
            config.spin_when_on = document.getElementById('config-spin').checked ? 1 : 0;
            config.power_lock = document.getElementById('config-power-lock').value;
            config.card_sensor = document.getElementById('config-card-sensor').value;
            if (document.querySelector('#config-popup .show-power-setting').style.display !== 'none') {
                config.show_power = document.getElementById('config-show-power').checked ? 1 : 0;
            }
            if (document.querySelector('#config-popup .in-use-setting').style.display !== 'none') {
                config.in_use_watts = document.getElementById('config-in-use-watts').value.trim();
            }
            if (document.querySelector('#config-popup .appliance-setting').style.display !== 'none') {
                config.appliance_watts = document.getElementById('config-appliance-watts').value.trim();
                config.appliance_idle_minutes = document.getElementById('config-appliance-idle').value.trim();
                config.appliance_door_watts = document.getElementById('config-appliance-door').value.trim();
                config.appliance_off_watts = document.getElementById('config-appliance-off').value.trim();
                if (['dehumidifier', 'fridge'].includes(document.getElementById('config-popup').dataset.applianceType)) {
                    config.appliance_drying_watts = document.getElementById('config-appliance-drying').value.trim();
                }
            }
        }

        const configResponse = await apiFetch('update-device-config', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(config)
        });
        
        if (!configResponse.success) {
            throw new Error(configResponse.error || 'Failed to update device configuration');
        }
        
        // A device just set to stay on has its schedules switched off: show that
        if (!groupId) loadConfigSchedules();
        choiceSaved();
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
    setIconPreview(document.getElementById('config-icon-preview'), icon);  // a Font Awesome or drawn icon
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
        // Schedules save through their own buttons
        if (!e.target.readOnly && !e.target.closest('.schedule-setting')) queueDeviceConfigSave();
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

// Schedules screen (menu): every schedule, grouped by what it controls; tap one to edit (or delete) it in the
// same popup the device settings use, or add one for any device or group
let scheduleManagerList = [];

// A device's or group's name, whether it dims, and its Low/Medium/High (a group goes by its first light)
function scheduleTargetInfo(type, id) {
    const devices = window.apiResponse?.devices || [];
    const groups = window.apiResponse?.groups || [];
    if (type === 'scene') return { name: scheduleScenes.find(s => String(s.id) === String(id))?.name ?? null, dimmable: false, presets: {} };
    let name = null;
    let device = null;
    if (type === 'group') {
        const group = groups.find(g => String(g.id) === String(id));
        name = group?.name ?? null;
        let members = [];
        try { members = JSON.parse(group?.devices || '[]') || []; } catch (e) { /* none */ }
        device = devices.find(d => d.device === members[0]);
    } else {
        device = devices.find(d => d.device === id);
        name = device ? (device.preferredName || device.device_name) : null;
    }
    let commands = [];
    try { commands = JSON.parse(device?.supportCmds || '[]') || []; } catch (e) { /* none */ }
    return {
        name,
        dimmable: commands.includes('brightness'),
        presets: { low: device?.low, medium: device?.medium, high: device?.high }
    };
}

// A scene's or the target's icon, drawn
function scheduleTargetIconHtml(type, id, fallbackName) {
    if (type === 'scene') return sceneIconHtml(scheduleScenes.find(s => String(s.id) === String(id))?.icon);
    return sceneIconHtml(scheduleTargetIcon(type, id, fallbackName));  // a Font Awesome or a custom icon
}

// The icon the target's card shows: its own icon setting, else the one its name suggests (a group by its name,
// as its card does)
function scheduleTargetIcon(type, id, fallbackName) {
    if (type === 'group') {
        const group = (window.apiResponse?.groups || []).find(g => String(g.id) === String(id));
        return getDefaultDeviceIcon(group?.name || fallbackName);
    }
    const device = (window.apiResponse?.devices || []).find(d => d.device === id);
    return device ? (device.icon || getDefaultDeviceIcon(device.device_name)) : 'fa-plug';
}

function showScheduleManager() {
    document.getElementById('schedule-manager')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'schedule-manager';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-clock"></i> Automations</h3>
                <button data-onclick="hideScheduleManager()" class="close-popup-btn"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="schedule-manager">
                    <div class="schedule-add-row">
                        <button type="button" class="config-icon-reset" data-onclick="addScheduleFromManager()">
                            <i class="fas fa-plus"></i> Add automation
                        </button>
                    </div>
                    <div id="schedule-manager-list" class="schedule-manager-list">
                        <div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading automations...</div>
                    </div>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadScheduleManager();
}

function hideScheduleManager() {
    document.getElementById('schedule-manager')?.remove();
}

async function loadScheduleManager() {
    try {
        const response = await apiFetch('all-schedules');
        if (!response.success) throw new Error(response.error || 'Failed to load automations');
        scheduleManagerList = response.schedules || [];
        scheduleScenes = response.scenes || [];
        fadingLights = response.fades || [];
        scheduleState.sun = response.sun;
        setMotionSensors(response.motion_sensors);
        conditionSensors = response.condition_sensors || [];
        renderScheduleManager();
    } catch (error) {
        showError('Failed to load automations: ' + error.message);
    }
}

function renderScheduleManager() {
    const list = document.getElementById('schedule-manager-list');
    if (!list) return;
    if (!scheduleManagerList.length) {
        list.innerHTML = '<div class="schedule-empty">No automations yet. Add one here, or from a device\'s settings.</div>';
        return;
    }
    // One section per device, group or scene, sorted by name
    const sections = new Map();
    scheduleManagerList.forEach(schedule => {
        const key = `${schedule.target_type}:${schedule.target_id}`;
        if (!sections.has(key)) sections.set(key, { schedule, items: [] });
        sections.get(key).items.push(schedule);
    });
    const name = s => s.target_name || `Removed ${s.target_type}`;
    list.innerHTML = [...sections.values()]
        .sort((a, b) => name(a.schedule).localeCompare(name(b.schedule)))
        .map(({ schedule: first, items }) => {
            const presets = scheduleTargetInfo(first.target_type, first.target_id).presets;
            return `
            <section class="schedule-manager-section">
                <h4>${scheduleTargetIconHtml(first.target_type, first.target_id, first.target_name)} ${escapeHtml(name(first))}</h4>
                <div class="schedule-list">
                    ${sortSchedulesByTime(items).map(schedule => `
                    <div class="schedule-item ${schedule.enabled ? '' : 'disabled'}">
                        <button type="button" class="schedule-item-text" title="Edit" data-onclick="editScheduleFromManager(${schedule.id})">
                            <span class="schedule-item-time">${formatScheduleWhen(schedule)}</span>
                            <span class="schedule-item-action">${escapeHtml(scheduleItemAction(schedule, action => scheduleManagerActionLabel(action, presets, schedule.trigger === 'keep', schedule.target_type)))}</span>
                            <span class="schedule-item-days">${formatScheduleDays(schedule)}${escapeHtml(describeConditions(schedule))}${scheduleLockedTag(schedule)}</span>
                        </button>
                        ${scheduleSwitchHtml(schedule)}
                    </div>`).join('')}
                </div>
            </section>`;
        }).join('');
}

// The action label with this target's own preset percentages
function scheduleManagerActionLabel(action, presets, keep = false, type = null) {
    const saved = { presets: scheduleState.presets, type: scheduleState.type };
    Object.assign(scheduleState, { presets, type });
    const label = scheduleActionLabel(action, keep);
    Object.assign(scheduleState, saved);
    return label;
}

function useScheduleTarget(type, id) {
    const info = scheduleTargetInfo(type, id);
    setScheduleTarget(type, id, info.dimmable, info.presets);
    updateScheduleSunLabels();
    applyScheduleLock();
}

function editScheduleFromManager(scheduleId) {
    const schedule = scheduleManagerList.find(s => s.id === scheduleId);
    if (!schedule) return;
    useScheduleTarget(schedule.target_type, schedule.target_id);
    scheduleState.schedules = scheduleManagerList.filter(s =>
        s.target_type === schedule.target_type && String(s.target_id) === String(schedule.target_id));
    openScheduleEditor(scheduleId);
}


// New schedule: the popup opens with a "For" list of scenes, groups and devices, the first picked
function addScheduleFromManager() {
    const devices = (window.apiResponse?.devices || []).filter(d => Number(d.controllable ?? 1) === 1);
    const groups = window.apiResponse?.groups || [];
    const options = [
        ...scheduleScenes.map(s => ({ value: `scene:${s.id}`, label: s.name, kind: 'Scenes' })),
        ...groups.map(g => ({ value: `group:${g.id}`, label: g.name, kind: 'Groups' })),
        ...devices.map(d => ({ value: `device:${d.device}`, label: d.preferredName || d.device_name, kind: 'Devices' }))
    ];
    const select = document.getElementById('schedule-target');
    select.innerHTML = ['Scenes', 'Groups', 'Devices'].map(kind => {
        const items = options.filter(o => o.kind === kind).sort((a, b) => a.label.localeCompare(b.label));
        return items.length ? `<optgroup label="${kind}">${items.map(o =>
            `<option value="${escapeHtml(o.value)}">${escapeHtml(o.label)}</option>`).join('')}</optgroup>` : '';
    }).join('');
    if (!select.options.length) {
        showError('There are no devices or groups to automate');
        return;
    }
    select.selectedIndex = 0;
    pickScheduleTarget();
    resetScheduleForm();
    openScheduleEditor(null, true);
}

function pickScheduleTarget() {
    const [type, ...rest] = document.getElementById('schedule-target').value.split(':');
    const action = document.getElementById('schedule-action').value;
    const fresh = (type === 'scene') !== (scheduleState.type === 'scene');  // a scene's actions and a device's aren't the same: start over
    useScheduleTarget(type, rest.join(':'));
    if (fresh) scheduleSteps = [];
    // Keep the chosen action when the new target offers it
    const select = document.getElementById('schedule-action');
    select.value = fresh ? '' : action;
    if (select.selectedIndex === -1) select.selectedIndex = 0;
    const trigger = document.getElementById('schedule-trigger');
    if (type === 'scene' && trigger.value === 'keep') trigger.value = 'time';
    updateScheduleTriggerFields();
}

// Timer (top of the Schedules tab): turn it on now and off after a preset or chosen length; while one runs, the time left and
// Cancel. Devices set to stay on (Lock on / Keep on) have none: nothing may switch them off.
let configTimer = { type: null, id: null, offAt: null, ticker: null, runAs: 'on' };

// A plug with thermostat mode can run its timer as Auto: Auto for that long, then off
function setTimerRunAs(runAs) {
    configTimer.runAs = runAs;
    document.querySelectorAll('#config-timer-run-as button').forEach(button =>
        button.classList.toggle('active', button.dataset.runAs === runAs));
    document.getElementById('config-timer-hint').textContent = runAs === 'auto'
        ? 'Auto now (thermostat mode keeps it in range) and off when the time is up.'
        : 'Turns it on now and off again when the time is up.';
}

function updateTimerRunAs() {
    const canAuto = configTimer.type === 'device' && Boolean(plugClimates[configTimer.id]);
    document.getElementById('config-timer-run-as').hidden = !canAuto;
    if (!canAuto && configTimer.runAs === 'auto') setTimerRunAs('on');
}

function formatTimerMinutes(minutes) {
    if (minutes < 60) return `${minutes} min`;
    return `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`;
}

function setupConfigTimer(type, id, locked) {
    const setting = document.querySelector('#config-popup .timer-setting');
    const lockSelect = document.getElementById('config-power-lock');
    if (!lockSelect.dataset.timerWatch) {  // set to stay on: no timer
        lockSelect.dataset.timerWatch = '1';
        lockSelect.addEventListener('change', () => {
            if (configTimer.type === 'device') setting.style.display = lockSelect.value ? 'none' : '';
        });
    }
    configTimer.type = type;
    configTimer.id = id;
    configTimer.offAt = null;
    setTimerRunAs('on');
    updateTimerRunAs();
    setting.style.display = locked ? 'none' : '';
    document.getElementById('config-timer-status').textContent = '';
    // Any other length: hours (0-12) and minutes (in fives)
    const hours = document.getElementById('config-timer-hours');
    const minutes = document.getElementById('config-timer-minutes');
    if (!hours.options.length) {
        hours.innerHTML = Array.from({ length: 13 }, (_, h) => `<option value="${h}">${h} h</option>`).join('');
        minutes.innerHTML = Array.from({ length: 12 }, (_, i) => `<option value="${i * 5}">${i * 5} min</option>`).join('');
    }
    hours.value = '1';
    minutes.value = '0';
    showConfigTimer();
    if (locked) return;
    apiFetch(`timer?type=${encodeURIComponent(type)}&id=${encodeURIComponent(id)}`).then(response => {
        if (response.success && configTimer.id === id) {
            configTimer.offAt = response.timer ? parseLocalTimestamp(response.timer.off_at) : null;
            configTimer.runAsActive = response.timer?.run_as || 'on';
            showConfigTimer();
        }
    }).catch(error => console.error('Timer load error:', error));
}

// The time left, updated while the settings are open
function showConfigTimer() {
    clearInterval(configTimer.ticker);
    const active = document.getElementById('config-timer-active');
    const update = () => {
        const left = configTimer.offAt ? configTimer.offAt - Date.now() : 0;
        const popup = document.getElementById('config-popup');
        if (left <= 0 || !popup || getComputedStyle(popup).display === 'none') {
            active.hidden = true;
            clearInterval(configTimer.ticker);
            return;
        }
        active.hidden = false;
        const minutes = Math.ceil(left / 60000);
        document.getElementById('config-timer-left').textContent =
            `${configTimer.runAsActive === 'auto' ? 'Auto until' : 'Off at'} ${configTimer.offAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })} · ${formatTimerMinutes(minutes)} left`;
    };
    update();
    if (configTimer.offAt) configTimer.ticker = setInterval(update, 1000);
}

function startCustomTimer() {
    const minutes = Number(document.getElementById('config-timer-hours').value) * 60
        + Number(document.getElementById('config-timer-minutes').value);
    if (minutes < 1) {
        showError('Choose how long the timer runs');
        return;
    }
    setConfigTimer(Math.min(minutes, 720));
}

async function setConfigTimer(minutes) {
    const status = document.getElementById('config-timer-status');
    status.textContent = minutes ? 'Starting…' : 'Cancelling…';
    try {
        const response = await apiFetch('timer', {
            method: 'POST',
            body: JSON.stringify({ type: configTimer.type, id: configTimer.id, minutes, run_as: configTimer.runAs })
        });
        if (!response.success) throw new Error(response.error || 'Timer failed');
        configTimer.offAt = response.timer ? parseLocalTimestamp(response.timer.off_at) : null;
        configTimer.runAsActive = response.timer?.run_as || 'on';
        showConfigTimer();
        status.textContent = minutes ? `${configTimer.runAs === 'auto' ? 'Auto' : 'On'} for ${formatTimerMinutes(minutes)}` : 'Cancelled';
        setTimeout(() => { if (status.textContent !== 'Starting…') status.textContent = ''; }, 4000);
        if (typeof checkForUpdates === 'function') checkForUpdates();
    } catch (error) {
        status.textContent = '';
        showError(error.message);
    }
}

// Thermostat mode (General tab): set up once, it adds Auto beside On and Off (the card's Auto button, a timer run as
// Auto, a schedule's Auto action). In Auto the plug switches to keep the sensor's reading in the range. Changes save
// straight away; setting it up needs a sensor and a range.
const CLIMATE_DEFAULTS = { heat: [68, 70], cool: [72, 75], humidify: [40, 45], dehumidify: [50, 55] };

// The number it works towards is set on its card; the settings have the difference that starts it again. Saved as a low and high.
// Heaters and humidifiers work up to the high, the others down to the low (js/plug-thermostat.js plugSetpoint).
function fillClimateRange(mode, low, high) {
    configClimate.set = plugSetpoint({ mode, low, high }).value;
    document.getElementById('config-climate-diff').value = Math.round((high - low) * 10) / 10;
}

function readClimateRange(mode) {
    const card = plugClimates[configClimate.device];  // changed on the card since these settings opened: that one
    const set = card?.mode === mode ? plugSetpoint(card).value : configClimate.set;
    const diff = document.getElementById('config-climate-diff').value;
    if (diff === '') return { low: '', high: '' };
    return ['heat', 'humidify'].includes(mode) ? { low: Number(set) - Number(diff), high: Number(set) }
        : { low: Number(set), high: Number(set) + Number(diff) };
}
let configClimate = { device: null, sensors: [] };

function setupConfigClimate(device, available) {
    const box = document.getElementById('config-climate');
    configClimate.device = device;
    box.style.display = available ? '' : 'none';
    document.getElementById('config-climate-status').textContent = '';
    if (!available) return;
    const fields = ['enabled', 'mode', 'sensor', 'diff', 'max-on', 'rest', 'heat-max'].map(name => document.getElementById(`config-climate-${name}`));
    if (!box.dataset.wired) {
        box.dataset.wired = '1';
        fields.forEach(field => field.addEventListener('change', () => saveConfigClimate(field)));
        document.getElementById('config-power-lock').addEventListener('change', event => {
            if (event.target.value) box.style.display = 'none';
        });
    }
    apiFetch(`plug-climate?device=${encodeURIComponent(device)}`).then(response => {
        if (!response.success || configClimate.device !== device) return;
        configClimate.sensors = response.sensors || [];
        const climate = response.climate || { enabled: false, mode: 'heat', sensor: '', low: null, high: null, heat_max: 75 };
        document.getElementById('config-climate-enabled').checked = climate.enabled;
        document.getElementById('config-climate-mode').value = climate.mode;
        document.getElementById('config-climate-sensor').innerHTML = '<option value="">Choose a sensor…</option>' +
            configClimate.sensors.map(sensor => `<option value="${escapeHtml(sensor.id)}">${escapeHtml(sensor.name)}</option>`).join('');
        document.getElementById('config-climate-sensor').value = climate.sensor || '';
        const [low, high] = CLIMATE_DEFAULTS[climate.mode];
        fillClimateRange(climate.mode, climate.low ?? low, climate.high ?? high);
        document.getElementById('config-climate-max-on').value = climate.max_on ?? '';
        document.getElementById('config-climate-rest').value = climate.rest ?? '';
        document.getElementById('config-climate-heat-max').value = climate.heat_max ?? '';
        configClimate.restingUntil = climate.resting_until || null;
        showConfigClimate();
    }).catch(error => console.error('Thermostat mode load error:', error));
}

// The sensor's reading and what the plug will do, under the fields
function showConfigClimate() {
    const mode = document.getElementById('config-climate-mode').value;
    const humidity = mode === 'humidify' || mode === 'dehumidify';
    const unit = humidity ? '%' : '°F';
    document.getElementById('config-climate-diff-unit').textContent = unit;
    document.querySelector('#config-climate .climate-fields').classList.toggle('climate-off', !document.getElementById('config-climate-enabled').checked);
    document.getElementById('config-climate-heat-limit').style.display = mode === 'heat' ? '' : 'none';  // heaters only
    const heatMax = document.getElementById('config-climate-heat-max').value;
    const sensor = configClimate.sensors.find(item => item.id === document.getElementById('config-climate-sensor').value);
    const { low, high } = readClimateRange(mode);
    const value = sensor ? sensor[humidity ? 'humidity' : 'temp'] : null;
    const rule = {
        heat: `On below ${low}${unit}, off once it reaches ${high}${unit}.`,
        cool: `On above ${high}${unit}, off once it's down to ${low}${unit}.`,
        humidify: `On below ${low}${unit}, off once it reaches ${high}${unit}.`,
        dehumidify: `On above ${high}${unit}, off once it's down to ${low}${unit}.`
    }[mode];
    const maxOn = document.getElementById('config-climate-max-on').value;
    const rest = document.getElementById('config-climate-rest').value;
    const resting = configClimate.restingUntil && new Date(configClimate.restingUntil.replace(' ', 'T')) > new Date()
        ? ` Resting now, until ${new Date(configClimate.restingUntil.replace(' ', 'T')).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}.` : '';
    const limit = maxOn && rest ? ` Runs at most ${maxOn} minutes at a stretch, then rests at least ${rest} minutes before Auto can start it again.${resting}`
        : ' Leave the run limit blank to let it run as long as it needs.';
    document.getElementById('config-climate-hint').textContent =
        `Set the ${humidity ? 'humidity' : 'temperature'} on its card. Adds Auto to the card, timer and automations. In Auto: ${rule.charAt(0).toLowerCase()}${rule.slice(1)}${limit} ` +
        `${value !== null && value !== undefined ? `${sensor.name} reads ${value}${unit} now. ` : ''}` +
        'Switches off if the sensor stops updating.' +
        (mode !== 'heat' ? '' : heatMax ? ` At ${heatMax}°F it's switched off however it was turned on, and can't be turned on until it's cooler.`
            : ' No temperature limit when turned on by hand.');
}

async function saveConfigClimate(changed) {
    const mode = document.getElementById('config-climate-mode').value;
    if (changed.id === 'config-climate-mode') {
        // A new kind of control starts from its usual range (degrees and % don't mix)
        fillClimateRange(mode, ...CLIMATE_DEFAULTS[mode]);
    }
    showConfigClimate();
    const enabled = document.getElementById('config-climate-enabled');
    const status = document.getElementById('config-climate-status');
    // The run limit needs both numbers: wait for the second before saving
    const maxOn = document.getElementById('config-climate-max-on').value;
    const rest = document.getElementById('config-climate-rest').value;
    if ((changed.id === 'config-climate-max-on' || changed.id === 'config-climate-rest') && Boolean(maxOn) !== Boolean(rest)) {
        status.textContent = maxOn ? 'Now the rest' : 'Now the run time';
        return;
    }
    try {
        const response = await apiFetch('plug-climate', {
            method: 'POST',
            body: JSON.stringify({
                device: configClimate.device,
                enabled: enabled.checked,
                mode,
                sensor: document.getElementById('config-climate-sensor').value,
                ...readClimateRange(mode),
                max_on: maxOn,
                rest,
                heat_max: document.getElementById('config-climate-heat-max').value
            })
        });
        if (!response.success) throw new Error(response.error || 'Not saved');
        status.textContent = 'Saved';
        setTimeout(() => { status.textContent = ''; }, 2000);
        // The card, timer and schedules offer Auto only while it's set up
        if (response.climate?.enabled) plugClimates[configClimate.device] = { ...(plugClimates[configClimate.device] || {}), ...response.climate };
        else delete plugClimates[configClimate.device];
        updateTimerRunAs();
        setScheduleTarget(scheduleState.type, scheduleState.id, scheduleState.dimmable, scheduleState.presets);
        if (typeof checkForUpdates === 'function') checkForUpdates();
    } catch (error) {
        if (changed === enabled && enabled.checked) enabled.checked = false;  // couldn't turn it on as set
        showConfigClimate();
        status.textContent = '';
        showError(error.message);
    }
}

// A sump pump plug's Alerts tab: plug offline, hasn't run in so many hours, a run lasting too long. Saves on change.
function setupPumpAlerts(device) {
    const box = document.getElementById('pump-alerts');
    box.dataset.device = device;
    document.getElementById('pump-alert-status').textContent = '';
    if (!box.dataset.wired) {
        box.dataset.wired = '1';
        box.addEventListener('change', savePumpAlerts);
    }
    apiFetch(`pump-alerts?device=${encodeURIComponent(device)}`).then(response => {
        if (!response.success || box.dataset.device !== device) return;
        document.getElementById('pump-alert-off').checked = response.alerts.switched_off;
        document.getElementById('pump-alert-offline').checked = response.alerts.offline;
        document.getElementById('pump-alert-idle').value = response.alerts.idle_hours;
        document.getElementById('pump-alert-long').value = response.alerts.long_seconds;
        if (!response.configured) document.getElementById('pump-alert-status').textContent = 'Phone alerts (ntfy) aren\'t set up in config.php';
    }).catch(error => console.error('Pump alerts load error:', error));
}

async function savePumpAlerts() {
    const box = document.getElementById('pump-alerts');
    const status = document.getElementById('pump-alert-status');
    try {
        const response = await apiFetch('pump-alerts', {
            method: 'POST',
            body: JSON.stringify({
                device: box.dataset.device,
                switched_off: document.getElementById('pump-alert-off').checked,
                offline: document.getElementById('pump-alert-offline').checked,
                idle_hours: Number(document.getElementById('pump-alert-idle').value) || 0,
                long_seconds: Number(document.getElementById('pump-alert-long').value) || 0
            })
        });
        if (!response.success) throw new Error(response.error || 'Not saved');
        document.getElementById('pump-alert-idle').value = response.alerts.idle_hours;
        document.getElementById('pump-alert-long').value = response.alerts.long_seconds;
        status.textContent = 'Saved';
        setTimeout(() => { status.textContent = ''; }, 2000);
    } catch (error) {
        showError(error.message);
    }
}

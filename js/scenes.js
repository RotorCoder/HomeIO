// js/scenes.js - Scenes: a button that sets several devices at once, and the scene cards those buttons sit on, in any rooms
// (shared/scenes.php). Configuration > Scenes makes both; a card's gear (or a tap beside its buttons) opens that card's settings.

const SCENE_ICON = 'fa-wand-magic-sparkles';  // one without its own
const SCENE_START_MS = 8000;                  // a scene just started shows as on while its devices follow

let sceneCardData = [];            // the dashboard's: [{id, name, rooms, scenes: [{id, name, icon, active}]}]
const scenesStarting = new Set();  // sent, not answered yet
const scenesStarted = new Map();   // id -> when

// ---- The cards

function setSceneCards(cards) {
    if (Array.isArray(cards)) sceneCardData = cards;
}

function sceneIconHtml(icon) {
    return isCustomIcon(icon) ? customIconHtml(icon, true) : `<i class="fa-solid ${escapeHtml(icon || SCENE_ICON)}"></i>`;
}

function sceneButtonHtml(scene) {
    const starting = scenesStarting.has(scene.id);
    const on = scene.active || Date.now() - (scenesStarted.get(scene.id) || 0) < SCENE_START_MS;
    return `
        <button type="button" class="scene-btn${on ? ' active' : ''}${starting ? ' starting' : ''}" data-scene="${scene.id}"
                data-onclick="startScene(${scene.id})" ${window.homeioUser?.view_only && !window.homeioUser.demo ? 'disabled' : ''}>
            ${starting ? '<i class="fas fa-spinner fa-spin"></i>' : ''}
            <span class="scene-btn-name">${escapeHtml(scene.name)}</span>
        </button>`;
}

// The hidden icon is for the room's card list
function sceneCardHtml(card) {
    return `
        <div id="scene-card-${card.id}" class="device-card scene-card${card.hide_name ? ' scene-card-unnamed' : ''}">
            <div class="device-icon" hidden><i class="fa-solid ${SCENE_ICON}"></i></div>
            <div class="device-details"><h3>${escapeHtml(card.name)}</h3></div>
            ${userRoomsLimited() ? '' : `<button data-onclick="editSceneCard(${card.id})" class="config-btn" aria-label="Scene card settings"><i class="fas fa-cog"></i></button>`}
            <div class="scene-buttons" data-columns="${Math.min(card.scenes.length, 4)}">${card.scenes.map(sceneButtonHtml).join('') || '<p class="scene-none">No scenes on this card yet.</p>'}</div>
        </div>`;
}

// Called by handleDevicesUpdate after it redraws the room grids
function renderSceneCards() {
    sceneCardData.forEach(card => card.rooms.forEach(roomId => {
        document.getElementById(`room-${roomId}-devices`)?.insertAdjacentHTML('beforeend', sceneCardHtml(card));
    }));
}

function redrawSceneButtons(id) {
    const scene = sceneCardData.flatMap(card => card.scenes).find(s => s.id === id);
    if (scene) document.querySelectorAll(`.scene-btn[data-scene="${id}"]`).forEach(button => { button.outerHTML = sceneButtonHtml(scene); });
}

async function startScene(id) {
    if (scenesStarting.has(id)) return;
    scenesStarting.add(id);
    redrawSceneButtons(id);
    try {
        const response = await apiFetch('run-scene', { method: 'POST', body: JSON.stringify({ scene: id }) });
        if (!response.success) throw new Error(response.error || 'Not started');
        if (response.done) {
            scenesStarted.set(id, Date.now());
            setTimeout(() => redrawSceneButtons(id), SCENE_START_MS + 100);  // then as its devices really are
        }
        if (response.problems.length) showPageNote(`${response.name}: ${response.problems.join('. ')}`);
        else if (document.getElementById('scenes-popup')) showPageNote(`${response.name} started`);
        checkForUpdates();
    } catch (error) {
        showError('Scene: ' + error.message);
    } finally {
        scenesStarting.delete(id);
        redrawSceneButtons(id);
    }
}

// ---- Configuration > Scenes: the scenes and the cards

let sceneData = { scenes: [], cards: [], targets: new Map() };

async function loadScenes() {
    const response = await apiFetch('scenes');
    if (!response.success) throw new Error(response.error || 'Failed to load the scenes');
    sceneData = { scenes: response.scenes, cards: response.cards, targets: new Map(response.targets.map(t => [`${t.type}:${t.id}`, t])) };
}

// A popup of its own; buttons: html for the bar at the bottom; close: what its ✕ (and Back) calls
function openScenePopup(id, icon, title, buttons = '', close = `closeScenePopup('${id}')`) {
    closeScenePopup(id);
    const popup = document.createElement('div');
    popup.className = 'popup-overlay scene-popup';
    popup.id = id;
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas ${icon}"></i> ${escapeHtml(title)}</h3>
                <span class="choice-saved" aria-live="polite"></span>
                <button data-onclick="${close}" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
            ${buttons ? `<div class="device-picker-buttons">${buttons}</div>` : ''}
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    return popup.querySelector('.popup-content');
}

function closeScenePopup(id) {
    sceneSavers.get(id)?.stop();
    sceneSavers.delete(id);
    document.getElementById(id)?.remove();
}

function sceneFailed(content, error) {
    content.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
}

async function showScenes() {
    const content = openScenePopup('scenes-popup', SCENE_ICON, 'Scenes');
    try {
        await loadScenes();
        drawScenes();
    } catch (error) {
        sceneFailed(content, error);
    }
}

function drawScenes() {
    const content = document.querySelector('#scenes-popup .popup-content');
    if (!content) return;
    const { scenes, cards } = sceneData;
    const roomName = id => rooms.find(room => Number(room.id) === id)?.room_name;
    const row = (kind, item, index, count, icon, detail) => `
        <div class="room-order-item scene-row">
            <button type="button" class="scene-row-open" data-onclick="${kind === 'card' ? 'editSceneCard' : 'editScene'}(${item.id})">
                <span class="room-order-icon">${icon}</span>
                <span class="scene-row-text"><strong>${escapeHtml(item.name)}</strong><small>${escapeHtml(detail)}</small></span>
            </button>
            ${kind === 'scene' ? `<button type="button" class="order-btn" data-onclick="startScene(${item.id})" aria-label="Start ${escapeHtml(item.name)}"><i class="fas fa-play"></i></button>` : ''}
            <button type="button" class="order-btn" data-onclick="moveSceneItem('${kind}', ${index}, -1)" ${index ? '' : 'disabled'} aria-label="Move up"><i class="fas fa-arrow-up"></i></button>
            <button type="button" class="order-btn" data-onclick="moveSceneItem('${kind}', ${index}, 1)" ${index < count - 1 ? '' : 'disabled'} aria-label="Move down"><i class="fas fa-arrow-down"></i></button>
        </div>`;
    const section = (title, add, label, list, empty) => `
        <div class="scene-section">
            <div class="scene-section-head"><h4>${title}</h4>
                <button type="button" class="popup-add-btn" data-onclick="${add}()"><i class="fas fa-plus"></i> ${label}</button></div>
            <div class="room-order-list">${list || `<div class="room-order-empty">${empty}</div>`}</div>
        </div>`;
    content.innerHTML = section('Scenes', 'editScene', 'Add scene',
        scenes.map((s, i) => row('scene', s, i, scenes.length, sceneIconHtml(s.icon), sceneSummary(s))).join(''),
        'No scenes yet. A scene sets as many devices as you like with one button.')
        + section('Scene cards', 'editSceneCard', 'Add card',
            cards.map((c, i) => row('card', c, i, cards.length, '<i class="fas fa-table-cells-large"></i>',
                `${c.scenes.length} scene${c.scenes.length === 1 ? '' : 's'} · ${c.rooms.map(roomName).filter(Boolean).join(', ') || 'Not in a room yet'}`)).join(''),
            'No cards yet. A card shows your scene buttons in the rooms you choose.');
}

function sceneSummary(scene) {
    return scene.actions.map(a => sceneData.targets.get(`${a.type}:${a.id}`)?.name).filter(Boolean).join(', ') || 'Nothing to set';
}

async function moveSceneItem(kind, index, step) {
    const list = kind === 'card' ? sceneData.cards : sceneData.scenes;
    [list[index], list[index + step]] = [list[index + step], list[index]];
    drawScenes();
    const response = await apiFetch('order-scenes', { method: 'POST', body: JSON.stringify({ kind, ids: list.map(item => item.id) }) });
    if (!response.success) showError(response.error);
}

// Save or delete, then everything that shows scenes again (quiet: the dashboard later). Returns the response, or null (said why).
async function sendSceneChange(route, body, quiet = false) {
    try {
        const response = await apiFetch(route, { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        sceneData.scenes = response.scenes;
        sceneData.cards = response.cards;
        drawScenes();
        if (!quiet) loadInitialData();
        return response;
    } catch (error) {
        showPageNote(error.message);
        return null;
    }
}

// A new one: Cancel and Add. One that exists saves as it changes: Delete and Done.
function openSceneEditor(popupId, icon, title, isNew, add, remove) {
    return openScenePopup(popupId, icon, title, isNew ? `
        <button type="button" class="cancel-btn" data-onclick="closeScenePopup('${popupId}')">Cancel</button>
        <button type="button" class="save-btn" data-onclick="${add}(this)">Add</button>` : `
        <button type="button" class="scene-delete" data-onclick="${remove}()"><i class="fas fa-trash"></i> Delete</button>
        <button type="button" class="save-btn" data-onclick="finishSceneEditor('${popupId}')">Done</button>`,
        isNew ? undefined : `finishSceneEditor('${popupId}')`);
}

const sceneSavers = new Map();  // popup id -> its saver, while one that exists is open
const SCENE_SAVE_MS = 500;      // after the last change

// Saves an open editor as it changes, one save at a time. read() gives what to send, problem(body) why it can't be yet.
function startSceneSaver(popupId, route, read, problem) {
    const popup = document.getElementById(popupId);
    const note = popup.querySelector('.choice-saved');
    let saved = JSON.stringify(read());
    let timer = null, noteTimer = null, stopped = false, queue = Promise.resolve();
    const say = text => {
        note.textContent = text;
        clearTimeout(noteTimer);
        if (text) noteTimer = setTimeout(() => { note.textContent = ''; }, 1500);
    };
    const save = async () => {
        if (stopped) return null;
        const now = JSON.stringify(read());
        if (now === saved) return null;
        const missing = problem(JSON.parse(now));
        if (missing) return missing;
        if (!await sendSceneChange(route, JSON.parse(now), true)) return 'HomeIO didn\'t take it';  // (the note says why)
        saved = now;
        saver.saved = true;
        say('Saved');
        return null;
    };
    const saver = {
        saved: false,  // whether anything was
        changed() {
            clearTimeout(timer);
            timer = setTimeout(() => saver.finish(), SCENE_SAVE_MS);
        },
        finish() {  // now; gives what's wrong, or null
            clearTimeout(timer);
            return queue = queue.then(save);
        },
        stop() {
            stopped = true;
            clearTimeout(timer);
        }
    };
    ['click', 'input', 'change'].forEach(type => popup.addEventListener(type, saver.changed));
    sceneSavers.set(popupId, saver);
}

async function finishSceneEditor(popupId) {
    const saver = sceneSavers.get(popupId);
    const problem = await saver?.finish();
    if (!document.getElementById(popupId) || sceneSavers.get(popupId) !== saver) return;  // closed meanwhile
    if (problem && !closeUnsaved(problem)) return;
    closeScenePopup(popupId);
    if (!saver?.saved) return;
    loadInitialData();
    if (popupId === 'scene-edit-popup' && document.getElementById('scene-card-list')) drawSceneCardList();  // its name and icon there
}

// ---- One scene

let sceneDraft = null;  // {id, name, icon, actions}

async function editScene(id = null) {
    const content = openSceneEditor('scene-edit-popup', SCENE_ICON, id ? 'Scene' : 'New scene', !id, 'addSceneDraft', 'deleteSceneDraft');
    try {
        await loadScenes();
        const scene = sceneData.scenes.find(s => s.id === id);
        sceneDraft = scene ? JSON.parse(JSON.stringify(scene)) : { id: null, name: '', icon: null, actions: [] };
        sceneDraft.actions = sceneDraft.actions.filter(a => sceneData.targets.has(`${a.type}:${a.id}`));  // (removed from HomeIO since)
        content.innerHTML = `
            <div class="room-input-group">
                <button type="button" class="icon-preview" title="Change icon" data-onclick="openIconPicker(this.nextElementSibling)"><i></i></button>
                <input type="hidden" id="scene-icon" value="${escapeHtml(sceneDraft.icon || SCENE_ICON)}">
                <input type="text" id="scene-name" class="room-input" maxlength="40" placeholder="Name, like Movie night" value="${escapeHtml(sceneDraft.name)}">
            </div>
            <div class="scene-section-head"><h4>Devices</h4>
                <button type="button" class="popup-add-btn" data-onclick="pickSceneDevices()"><i class="fas fa-plus"></i> Add devices</button></div>
            <div id="scene-devices"></div>`;
        setIconPreview(content.querySelector('.icon-preview i'), sceneDraft.icon || SCENE_ICON);
        drawSceneDevices();
        if (sceneDraft.id) startSceneSaver('scene-edit-popup', 'save-scene', readSceneDraft, sceneDraftProblem);
    } catch (error) {
        sceneFailed(content, error);
    }
}

function readSceneDraft() {
    return { id: sceneDraft.id, name: document.getElementById('scene-name').value.trim(),
        icon: document.getElementById('scene-icon').value, actions: sceneDraft.actions };
}

function sceneDraftProblem(body) {
    return !body.name ? 'A scene needs a name' : !body.actions.length ? 'A scene needs at least one device' : null;
}

function drawSceneDevices() {
    document.getElementById('scene-devices').innerHTML = sceneDraft.actions.length
        ? sceneDraft.actions.map(sceneDeviceHtml).join('')
            + `<button type="button" class="config-icon-reset scene-capture" data-onclick="captureScene()"><i class="fas fa-camera"></i> Set all of these to how they are now</button>`
        : '<div class="room-order-empty">Add the devices, groups or thermostat this scene sets. Each starts as it is now.</div>';
}

// How a device is now, as its action in a scene
function sceneActionNow(target) {
    const { state } = target;
    const action = { type: target.type, id: target.id, do: state.do };
    if (state.do === 'other') action.do = 'off';  // the thermostat's own Auto mode
    if (target.dimmable && state.do === 'on') Object.assign(action, { do: 'brightness', value: target.presets[2] });
    if (['brightness', 'auto', 'cool', 'heat'].includes(state.do) && state.value) action.value = state.value;
    if (state.fan && target.fans?.includes(state.fan)) action.fan = state.fan;
    if (state.color && sceneColorful(state.color)) action.color = state.color;
    if (action.do === 'cool' || action.do === 'heat') action.value = sceneTempIn(target, action.do, action.value);
    return action;
}

// A real color, not the tint a light reports for its white
function sceneColorful(hex) {
    const rgb = [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16));
    return Math.max(...rgb) - Math.min(...rgb) > Math.max(...rgb) * .45;
}

function sceneTempRange(target, mode) {
    if (target.kind === 'thermostat') return target.ranges[mode];
    return target.kind === 'ac' ? [60, 86] : target.auto?.unit === '%' ? [5, 95] : [32, 100];
}

function sceneTempIn(target, mode, value) {
    const [low, high] = sceneTempRange(target, mode);
    return Math.max(low, Math.min(high, value || Math.round((low + high) / 2)));
}

function captureScene() {
    sceneDraft.actions = sceneDraft.actions.map(a => {
        const now = sceneActionNow(sceneData.targets.get(`${a.type}:${a.id}`));
        return a.fade && ['off', 'brightness'].includes(now.do) ? { ...now, fade: a.fade } : now;  // its fade isn't a state
    });
    drawSceneDevices();
}

function sceneDeviceHtml(action, index) {
    const target = sceneData.targets.get(`${action.type}:${action.id}`);
    const button = (active, label, call, power = 'on') => `
        <button type="button" class="btn${active ? ' active' : ''}" data-power="${power}" data-onclick="${call}">${label}</button>`;
    const choose = (what, label, value = null) => button(action.do === what && (what !== 'brightness' || action.value === value), label,
        `setSceneDo(${index}, '${what}', ${value === null ? 'null' : value})`, what === 'off' ? 'off' : 'on');

    let buttons = choose('off', 'Off');
    if (target.dimmable) buttons += target.presets.map((level, i) => choose('brightness', ['Low', 'Medium', 'High'][i], level)).join('');
    else if (target.kind === 'thermostat') buttons += choose('heat', 'Heat') + choose('cool', 'Cool');
    else if (target.kind === 'ac') buttons += choose('cool', 'Cool');
    else buttons += choose('on', 'On') + (target.auto ? choose('auto', 'Auto') : '');

    let more = '';
    if (action.do === 'brightness') more += `
        <label class="scene-level"><input type="range" min="1" max="100" value="${action.value}" aria-label="Brightness"
            data-oninput="this.nextElementSibling.textContent = this.value + '%'" data-onchange="setSceneValue(${index}, this.value)"><span>${action.value}%</span></label>`;
    if (['auto', 'heat', 'cool'].includes(action.do)) more += `
        <div class="scene-temp">
            <button type="button" class="order-btn" data-onclick="stepSceneValue(${index}, -1)" aria-label="Lower"><i class="fas fa-minus"></i></button>
            <strong>${target.auto?.unit === '%' ? `${action.value}%` : tempText(action.value)}</strong>
            <button type="button" class="order-btn" data-onclick="stepSceneValue(${index}, 1)" aria-label="Higher"><i class="fas fa-plus"></i></button>
        </div>`;
    if (target.fans && action.do === 'cool') more += `
        <div class="device-controls scene-fans">${AC_FANS.filter(([key]) => target.fans.includes(key))
            .map(([key, label]) => button(action.fan === key, label, `setSceneFan(${index}, '${key}')`)).join('')}</div>`;
    if (target.color && action.do !== 'off') more += action.color ? `
        <div class="scene-color"><label><input type="color" value="${escapeHtml(action.color)}" data-onchange="setSceneColor(${index}, this.value)"> Color</label>
            <button type="button" class="config-icon-reset" data-onclick="setSceneColor(${index}, '')">Leave its color alone</button></div>` : `
        <button type="button" class="config-icon-reset" data-onclick="setSceneColor(${index}, '#ff9d3b')"><i class="fas fa-palette"></i> Set a color</button>`;
    if (target.fade && ['off', 'brightness'].includes(action.do)) more += `
        <select class="room-input scene-fade" aria-label="Fade" data-onchange="setSceneFade(${index}, this.value)">${fadeOptions(action.fade || 0)}</select>`;
    const note = target.locked === 'lock_off' ? 'Locked off in its settings: scenes can\'t turn it on'
        : target.locked ? 'Set to stay on in its settings: scenes can\'t turn it off' : target.kind === 'group' ? 'Group' : '';
    return `
        <div class="scene-device">
            <div class="scene-device-head">
                <span class="room-order-icon">${sceneIconHtml(target.icon || getDefaultDeviceIcon(target.name))}</span>
                <span class="scene-row-text"><strong>${escapeHtml(target.name)}</strong>${note ? `<small>${note}</small>` : ''}</span>
                <button type="button" class="order-btn" data-onclick="moveSceneDevice(${index}, -1)" ${index ? '' : 'disabled'} aria-label="Move ${escapeHtml(target.name)} up"><i class="fas fa-arrow-up"></i></button>
                <button type="button" class="order-btn" data-onclick="moveSceneDevice(${index}, 1)" ${index < sceneDraft.actions.length - 1 ? '' : 'disabled'} aria-label="Move ${escapeHtml(target.name)} down"><i class="fas fa-arrow-down"></i></button>
                <button type="button" class="order-btn" data-onclick="removeSceneDevice(${index})" aria-label="Remove ${escapeHtml(target.name)}"><i class="fas fa-times"></i></button>
            </div>
            <div class="device-controls">${buttons}</div>
            ${more ? `<div class="scene-more">${more}</div>` : ''}
        </div>`;
}

function setSceneDo(index, what, value) {
    const action = sceneDraft.actions[index];
    const target = sceneData.targets.get(`${action.type}:${action.id}`);
    const next = { type: action.type, id: action.id, do: what };
    if (what === 'brightness') next.value = value;
    if (what === 'auto') next.value = action.do === 'auto' ? action.value : target.auto.value;
    if (what === 'heat' || what === 'cool') next.value = sceneTempIn(target, what, action.do === what ? action.value : target.state.do === what ? target.state.value : null);
    if (what !== 'off' && action.color) next.color = action.color;
    if (what === 'cool' && action.fan) next.fan = action.fan;
    if (['off', 'brightness'].includes(what) && action.fade) next.fade = action.fade;
    sceneDraft.actions[index] = next;
    drawSceneDevices();
}

function setSceneValue(index, value) {
    sceneDraft.actions[index].value = Number(value);
    drawSceneDevices();
}

function stepSceneValue(index, step) {
    const action = sceneDraft.actions[index];
    const target = sceneData.targets.get(`${action.type}:${action.id}`);
    setSceneValue(index, sceneTempIn(target, action.do, action.value + step));
}

function setSceneFan(index, fan) {
    sceneDraft.actions[index].fan = fan;
    drawSceneDevices();
}

// Seconds the light takes (js/config.js fadeOptions); 0: at once
function setSceneFade(index, seconds) {
    if (Number(seconds)) sceneDraft.actions[index].fade = Number(seconds); else delete sceneDraft.actions[index].fade;
}

function setSceneColor(index, color) {
    if (color) sceneDraft.actions[index].color = color; else delete sceneDraft.actions[index].color;
    drawSceneDevices();
}

// They're set in this order when the scene starts
function moveSceneDevice(index, step) {
    const { actions } = sceneDraft;
    [actions[index], actions[index + step]] = [actions[index + step], actions[index]];
    drawSceneDevices();
}

function removeSceneDevice(index) {
    sceneDraft.actions.splice(index, 1);
    drawSceneDevices();
}

function pickSceneDevices() {
    const content = openScenePopup('scene-devices-popup', 'fa-list-check', 'Devices in this scene', `
        <button type="button" class="save-btn" data-onclick="savePickedSceneDevices()">Done</button>`, 'savePickedSceneDevices()');
    const chosen = new Set(sceneDraft.actions.map(a => `${a.type}:${a.id}`));
    const sections = { Groups: [], Thermostat: [], Lights: [], 'Air conditioners': [], 'Plugs & switches': [] };
    const byKind = { group: 'Groups', thermostat: 'Thermostat', light: 'Lights', ac: 'Air conditioners', switch: 'Plugs & switches' };
    sceneData.targets.forEach((target, key) => sections[byKind[target.kind]].push(`
        <div class="device-picker-item" data-search="${escapeHtml(target.name.toLowerCase())}" data-elsewhere="0">
            <label><input type="checkbox" value="${escapeHtml(key)}" ${chosen.has(key) ? 'checked' : ''}>
                <span class="picker-text"><span>${escapeHtml(target.name)}</span>${target.members
                    ? `<small class="picker-sub">${escapeHtml(target.members.map(id => sceneData.targets.get(`device:${id}`)?.name).filter(Boolean).join(', '))}</small>` : ''}</span></label>
        </div>`));
    content.innerHTML = `
        <div class="room-picker-tools"><input type="search" class="room-input" placeholder="Search devices" data-oninput="filterSceneDevices(this.value)"></div>
        <div class="device-picker-list" id="scene-picker-list">${Object.entries(sections).filter(([, items]) => items.length).map(([title, items]) => `
            <div class="device-picker-group"><h4>${title} (${items.length})</h4>${items.join('')}</div>`).join('')}</div>`;
}

function filterSceneDevices(query) {
    filterDevicePicker(document.getElementById('scene-picker-list'), query, false);
}

// Newly ticked ones start as they are now; ones already in the scene keep what they're set to
function savePickedSceneDevices() {
    const picked = [...document.querySelectorAll('#scene-picker-list input:checked')].map(input => input.value);
    const kept = sceneDraft.actions.filter(a => picked.includes(`${a.type}:${a.id}`));
    const have = new Set(kept.map(a => `${a.type}:${a.id}`));
    sceneDraft.actions = [...kept, ...picked.filter(key => !have.has(key)).map(key => sceneActionNow(sceneData.targets.get(key)))];
    closeScenePopup('scene-devices-popup');
    drawSceneDevices();
    sceneSavers.get('scene-edit-popup')?.changed();
}

async function addSceneDraft(button) {
    if (!document.getElementById('scene-name')) return;  // still loading
    button.disabled = true;
    const response = await sendSceneChange('save-scene', readSceneDraft());
    button.disabled = false;
    if (!response) return;
    closeScenePopup('scene-edit-popup');
    // Made from a card's settings: on that card
    if (sceneCardDraft && document.getElementById('scene-card-popup')) {
        if (!sceneCardDraft.list.some(item => item.id === response.id)) sceneCardDraft.list.push({ id: response.id, on: true });
        drawSceneCardList();
        sceneSavers.get('scene-card-popup')?.changed();
    }
}

async function deleteSceneDraft() {
    if (!confirm(`Delete the scene "${sceneDraft.name}"? It also leaves its cards, and its automations and remote button actions are removed.`)) return;
    if (!await sendSceneChange('delete-scene', { kind: 'scene', id: sceneDraft.id })) return;
    closeScenePopup('scene-edit-popup');
    if (sceneCardDraft && document.getElementById('scene-card-popup')) {  // opened from a card's settings: off its list
        sceneCardDraft.list = sceneCardDraft.list.filter(item => item.id !== sceneDraft.id);
        drawSceneCardList();
    }
}

// ---- One scene card

let sceneCardDraft = null;  // {id, name, list: [{id, on}], the ones on it first}

async function editSceneCard(id = null) {
    const content = openSceneEditor('scene-card-popup', 'fa-table-cells-large', id ? 'Scene card' : 'New scene card', !id, 'addSceneCardDraft', 'deleteSceneCardDraft');
    try {
        await loadScenes();
        const card = sceneData.cards.find(c => c.id === id) || { id: null, name: '', rooms: [], scenes: [] };
        sceneCardDraft = { id: card.id, name: card.name, list: [...card.scenes.map(scene => ({ id: scene, on: true })),
            ...sceneData.scenes.filter(s => !card.scenes.includes(s.id)).map(s => ({ id: s.id, on: false }))] };
        content.innerHTML = `
            <input type="text" id="scene-card-name" class="room-input" maxlength="40" placeholder="Name, like Evening" value="${escapeHtml(card.name)}" aria-label="Name">
            <label class="config-checkbox scene-hide-name"><input type="checkbox" id="scene-card-hide-name" ${card.hide_name ? 'checked' : ''}>
                <span>Hide the name on the card<small>On a phone, these settings are then only in Configuration &gt; Scenes</small></span></label>
            ${choiceButtonHtml({ label: 'Rooms', title: 'Rooms that show this card', items: roomChoices(rooms), selected: card.rooms, id: 'scene-card-rooms' })}
            <div class="scene-section-head"><h4>Scenes on this card</h4>
                <button type="button" class="popup-add-btn" data-onclick="editScene()"><i class="fas fa-plus"></i> New scene</button></div>
            <div class="room-order-list" id="scene-card-list"></div>`;
        drawSceneCardList();
        if (sceneCardDraft.id) startSceneSaver('scene-card-popup', 'save-scene-card', readSceneCardDraft, body => body.name ? null : 'A scene card needs a name');
    } catch (error) {
        sceneFailed(content, error);
    }
}

function drawSceneCardList() {
    const { list } = sceneCardDraft;
    document.getElementById('scene-card-list').innerHTML = list.map((item, i) => {
        const scene = sceneData.scenes.find(s => s.id === item.id);
        return scene ? `
            <div class="room-order-item scene-row">
                <label class="scene-row-open"><input type="checkbox" ${item.on ? 'checked' : ''} data-onchange="tickSceneOnCard(${i}, this.checked)">
                    <span class="room-order-icon">${sceneIconHtml(scene.icon)}</span><span class="scene-row-text"><strong>${escapeHtml(scene.name)}</strong></span></label>
                <button type="button" class="order-btn" data-onclick="editScene(${scene.id})" aria-label="Edit ${escapeHtml(scene.name)}"><i class="fas fa-pen"></i></button>
                <button type="button" class="order-btn" data-onclick="moveSceneOnCard(${i}, -1)" ${i ? '' : 'disabled'} aria-label="Move up"><i class="fas fa-arrow-up"></i></button>
                <button type="button" class="order-btn" data-onclick="moveSceneOnCard(${i}, 1)" ${i < list.length - 1 ? '' : 'disabled'} aria-label="Move down"><i class="fas fa-arrow-down"></i></button>
            </div>` : '';
    }).join('') || '<div class="room-order-empty">No scenes yet. Make one with New scene.</div>';
}

function tickSceneOnCard(index, on) {
    sceneCardDraft.list[index].on = on;
}

function moveSceneOnCard(index, step) {
    const { list } = sceneCardDraft;
    [list[index], list[index + step]] = [list[index + step], list[index]];
    drawSceneCardList();
}

function readSceneCardDraft() {
    return { id: sceneCardDraft.id, name: document.getElementById('scene-card-name').value.trim(),
        hide_name: document.getElementById('scene-card-hide-name').checked,
        rooms: [...document.querySelectorAll('#scene-card-rooms input:checked')].map(input => Number(input.value)),
        scenes: sceneCardDraft.list.filter(item => item.on).map(item => item.id) };
}

async function addSceneCardDraft(button) {
    if (!document.getElementById('scene-card-name')) return;  // still loading
    button.disabled = true;
    const response = await sendSceneChange('save-scene-card', readSceneCardDraft());
    button.disabled = false;
    if (response) closeScenePopup('scene-card-popup');
}

async function deleteSceneCardDraft() {
    if (!confirm(`Delete the card "${sceneCardDraft.name}"? Its scenes stay.`)) return;
    if (await sendSceneChange('delete-scene', { kind: 'card', id: sceneCardDraft.id })) closeScenePopup('scene-card-popup');
}

// The room's card picker and card list (js/rooms.js): change only the rooms a card is in
async function saveSceneCardRooms(id, roomIds) {
    const response = await apiFetch('save-scene-card', { method: 'POST', body: JSON.stringify({ id, rooms: roomIds }) });
    const card = sceneCardData.find(c => c.id === id);
    if (response.success && card) card.rooms = roomIds.map(Number);
    return response;
}

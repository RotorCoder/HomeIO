// js/fridge.js - The Refrigerator card: the freezer on the left and the refrigerator on the right, like its doors, each
// with the temperature from the sensor inside it. A tap opens that sensor's history; the gear picks the sensors and the
// rooms (shared/fridge_card.php). It shares the Washer & Dryer card's layout (styles.css .laundry-card).

let fridgeCardData = { fridge: null, freezer: null, rooms: [] };

// Each goes by its own zones (js/comfort-zones.js), the same as its history graph. (The FDA: 40 °F or below and 0 °F, but a
// freezer swings above that as it defrosts.)
const FRIDGE_HALVES = [
    { space: 'freezer', label: 'Freezer' },
    { space: 'fridge', label: 'Refrigerator' }
];

function setFridgeCard(data) {
    if (!data) return;
    fridgeCardData = data;
    if (!data.limits || JSON.stringify(data.limits) === JSON.stringify(fridgeLimits)) return;
    fridgeLimits = data.limits;
    comfortZonesChanged();  // an open graph takes them up (js/zone-settings.js)
}

// On the Settings tab of the sensor in the refrigerator or freezer: where its zones start. Saves as it's changed, once
// every limit is higher than the one before it.
function fridgeZoneSettingsHtml(mac) {
    const space = fridgeSpaceOf(mac);
    if (!space) return '';
    const readOnly = window.homeioUser?.view_only ? 'disabled' : '';
    const swatch = rgb => `<i class="zone-swatch" style="background: rgb(${rgb})"></i>`;
    const [red, orange, green] = ['239, 68, 68', '249, 115, 22', '34, 197, 94'];
    // (No inputmode: a phone's number keyboard would leave out the minus sign)
    const row = ([name, word, rgb], i) => `
        <label class="zone-row">${swatch(rgb)}<span>${name}</span><small>${word}</small>
            <input type="number" class="room-input" step="1" value="${fridgeLimits[space][i]}" aria-label="${name} ${word}"
                   data-onchange="saveFridgeZones()" ${readOnly}><small>°F</small></label>`;
    return `
        <section class="zone-card fridge-zones" id="fridge-zones" data-space="${space}">
            <h4><i class="fas fa-temperature-half"></i> Temperature ranges</h4>
            <div class="zone-row">${swatch(red)}<span>Too cold</span><small data-fridge-edge="0"></small></div>
            ${[['Cold', 'from', orange], ['Good', 'from', green], ['Good', 'up to', green], ['Warm', 'up to', orange]].map(row).join('')}
            <div class="zone-row">${swatch(red)}<span>Too warm</span><small data-fridge-edge="3"></small></div>
            <p class="zone-message" role="status"></p>
            ${readOnly ? '' : '<button type="button" class="config-icon-reset" data-onclick="resetFridgeZones()"><i class="fas fa-rotate-left"></i> Back to the defaults</button>'}
        </section>`;
}

function showFridgeZoneEdges() {
    const section = document.getElementById('fridge-zones');
    if (!section) return;
    const limits = fridgeLimits[section.dataset.space];
    section.querySelector('[data-fridge-edge="0"]').textContent = `below ${limits[0]} °F`;
    section.querySelector('[data-fridge-edge="3"]').textContent = `above ${limits[3]} °F`;
}

async function saveFridgeZones() {
    const section = document.getElementById('fridge-zones');
    const message = (text, bad = false) => {
        const el = section.querySelector('.zone-message');
        el.textContent = text;
        el.classList.toggle('bad', bad);
    };
    const inputs = [...section.querySelectorAll('input')];
    const limits = inputs.map(input => (input.value === '' ? null : Number(input.value)));
    const names = inputs.map(input => input.getAttribute('aria-label'));
    let problem = '';
    limits.forEach((value, i) => {
        const whole = Number.isInteger(value);
        const bad = !whole || (i > 0 && value <= limits[i - 1]);
        inputs[i].classList.toggle('zone-bad', bad);
        if (bad && !problem) problem = whole ? `Not saved yet: "${names[i]}" must be higher than ${limits[i - 1]}.` : `"${names[i]}" needs a whole number.`;
    });
    if (problem) return message(problem, true);
    try {
        const response = await apiFetch('fridge-card', { method: 'POST', body: JSON.stringify({ limits: { [section.dataset.space]: limits } }) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        setFridgeCard(response.fridge);
        showFridgeZoneEdges();
        message('Saved');
        setTimeout(() => { if (section.querySelector('.zone-message').textContent === 'Saved') message(''); }, 2000);
        loadInitialData();  // the cards
    } catch (error) {
        message(error.message, true);
    }
}

function resetFridgeZones() {
    const section = document.getElementById('fridge-zones');
    section.querySelectorAll('input').forEach((input, i) => { input.value = FRIDGE_LIMIT_DEFAULTS[section.dataset.space][i]; });
    saveFridgeZones();
}

function fridgeReadingStatus({ space }, sensor) {
    if (!sensor) return { state: 'unset', detail: 'No sensor yet' };
    if (sensor.temp === null || sensor.stale) return { state: 'unset', detail: 'Not updating' };
    const zone = ownZoneFor(fridgeZones(space), sensor.temp);
    return { state: zone.state, detail: zone.name };
}

function fridgeHalfHtml(half) {
    const sensor = fridgeCardData[half.space];
    const status = fridgeReadingStatus(half, sensor);
    return `
        <div class="laundry-half fridge-half fridge-${status.state}" role="button" tabindex="0" data-space="${half.space}"
             data-onclick="openFridgeHalf('${half.space}')" data-onkeydown="laundryHalfKey(event, this)" title="${half.label}">
            <span class="appliance-icon">${customIconHtml('fa-refrigerator', status.state !== 'unset')}</span>
            <span class="laundry-text">
                <strong>${half.label}</strong>
                ${sensor && sensor.temp !== null ? `<span class="fridge-temp">${tempText(sensor.temp)}</span>` : ''}
                <small class="laundry-detail">${status.detail}</small>
            </span>
        </div>`;
}

// The hidden name and icon are what the room's card list shows; the gear (or a long press on a phone) opens the settings
function fridgeCardHtml() {
    return `
        <div id="fridge-card" class="device-card laundry-card">
            <div class="laundry-hidden" aria-hidden="true">
                <div class="device-icon"><i class="fa-solid fa-temperature-low"></i></div>
                <div class="device-details"><h3>Refrigerator</h3></div>
            </div>
            <div class="laundry-halves">${FRIDGE_HALVES.map(fridgeHalfHtml).join('')}</div>
            <button data-onclick="showFridgeEditor()" class="config-btn laundry-config" aria-label="Refrigerator settings">
                <i class="fas fa-cog"></i>
            </button>
        </div>`;
}

// Called by handleDevicesUpdate after it redraws the room grids
function renderFridgeCards() {
    (fridgeCardData.rooms || []).forEach(roomId => {
        document.getElementById(`room-${roomId}-devices`)?.insertAdjacentHTML('beforeend', fridgeCardHtml());
    });
}

function openFridgeHalf(space) {
    const sensor = fridgeCardData[space];
    if (sensor) showTempHistory(sensor.mac, sensor.name); else showFridgeEditor();
}

// Settings: the two sensors and the rooms. Changes save as they're made.
async function showFridgeEditor() {
    hideFridgeEditor();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'fridge-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-temperature-low"></i> Refrigerator</h3>
                <button data-onclick="hideFridgeEditor()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) hideFridgeEditor();
    });
    popup.addEventListener('change', saveFridgeSetup);
    document.body.appendChild(popup);
    popup.style.display = 'block';

    const content = popup.querySelector('.popup-content');
    try {
        const response = await apiFetch('thermometer-list');
        if (!response.success) throw new Error(response.error || 'Failed to load the sensors');
        const name = sensor => sensor.display_name || sensor.name;
        const sensors = response.thermometers.filter(s => !/ AC$/.test(s.model || ''))
            .sort((a, b) => name(a).localeCompare(name(b), undefined, { numeric: true, sensitivity: 'base' }));
        const field = ({ space, label }, icon, saved = '') => `
            <div class="form-group">
                <label for="fridge-sensor-${space}"><i class="fas ${icon}"></i> ${label} sensor ${saved}</label>
                <select id="fridge-sensor-${space}" class="laundry-select">
                    <option value="">No sensor</option>
                    ${sensors.map(s => `<option value="${escapeHtml(s.mac)}" ${fridgeCardData[space]?.mac === s.mac ? 'selected' : ''}>${escapeHtml(name(s))}${
                        s.temp !== null ? ` (${tempText(s.temp)})` : ''}</option>`).join('')}
                </select>
            </div>`;
        content.innerHTML = `
            ${field(FRIDGE_HALVES[1], 'fa-temperature-low', '<span class="room-saved" id="fridge-saved" aria-live="polite"></span>')}
            ${field(FRIDGE_HALVES[0], 'fa-snowflake')}
            <small class="schedule-hint">Good is ${tempText(fridgeLimits.fridge[1])} to ${tempText(fridgeLimits.fridge[2])} in the refrigerator, and
                ${tempText(fridgeLimits.freezer[1])} to ${tempText(fridgeLimits.freezer[2])} in the freezer. Each sensor's Settings tab changes its ranges.</small>
            <div class="form-group laundry-rooms">
                ${choiceButtonHtml({ label: 'Rooms', title: 'Rooms that show the card', items: roomChoices(rooms), selected: fridgeCardData.rooms, id: 'fridge-rooms' })}
            </div>`;
    } catch (error) {
        content.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function hideFridgeEditor() {
    document.getElementById('fridge-popup')?.remove();
}

async function saveFridgeSetup() {
    const saved = await saveFridgeCard({
        fridge: document.getElementById('fridge-sensor-fridge').value,
        freezer: document.getElementById('fridge-sensor-freezer').value,
        rooms: [...document.querySelectorAll('#fridge-rooms input:checked')].map(input => Number(input.value))
    });
    if (!saved.success) {  // back to what's saved
        FRIDGE_HALVES.forEach(({ space }) => {
            const select = document.getElementById(`fridge-sensor-${space}`);
            if (select) select.value = fridgeCardData[space]?.mac || '';
        });
        return;
    }
    choiceSaved();
    const note = document.getElementById('fridge-saved');
    if (note) {
        note.textContent = 'Saved';
        setTimeout(() => { note.textContent = ''; }, 1500);
    }
}

// Used by the settings and the room picker; returns the API response
async function saveFridgeCard(body) {
    try {
        const response = await apiFetch('fridge-card', { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Failed to save the Refrigerator card');
        fridgeCardData = response.fridge;
        await loadInitialData();
        return response;
    } catch (error) {
        showError(error.message);
        return { success: false, error: error.message };
    }
}

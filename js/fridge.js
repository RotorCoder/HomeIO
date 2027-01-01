// js/fridge.js - The Refrigerator card: the freezer on the left and the refrigerator on the right, like its doors, each
// with the temperature from the sensor inside it. A tap opens that sensor's history; the gear picks the sensors and the
// rooms (shared/fridge_card.php). It shares the Washer & Dryer card's layout (styles.css .laundry-card).

let fridgeCardData = { fridge: null, freezer: null, rooms: [] };

// The refrigerator goes by its own zones (FRIDGE_ZONES in js/comfort-zones.js), the same as its history graph. Above "warm"
// the freezer's food isn't kept safely cold (the FDA: 0 °F, but a freezer swings above that as it defrosts)
const FRIDGE_HALVES = [
    { space: 'freezer', label: 'Freezer', warm: 10 },
    { space: 'fridge', label: 'Refrigerator', warm: 40, zones: true }
];

function setFridgeCard(data) {
    if (data) fridgeCardData = data;
}

function fridgeReadingStatus({ warm, zones }, sensor) {
    if (!sensor) return { state: 'unset', detail: 'No sensor yet' };
    if (sensor.temp === null || sensor.stale) return { state: 'unset', detail: 'Not updating' };
    if (zones) {
        const zone = fridgeZoneFor(sensor.temp);
        return { state: zone.state, detail: zone.name };
    }
    if (sensor.temp > warm) return { state: 'warm', detail: 'Too warm' };
    return { state: 'ok', detail: 'Good' };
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
            <small class="schedule-hint">Good is ${tempText(32)} to ${tempText(40)} in the refrigerator, and up to ${tempText(FRIDGE_HALVES[0].warm)} in the freezer.</small>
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

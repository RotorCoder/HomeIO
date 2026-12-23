// js/climate-limits.js - Configuration > Temperature limits (administrators): nothing cools the house below one
// temperature or heats it above another, whoever asks - cards, automations, Auto, remotes, or the units' own apps
// (shared/climate_limits.php enforces them; the pickers keep inside them, js/devices.js houseClimateLimits).
async function showClimateLimits() {
    document.getElementById('climate-limits-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'climate-limits-popup';
    const field = (id, label, icon, hint) => `
        <div class="form-group">
            <label for="${id}"><i class="fas ${icon}"></i> ${label}</label>
            <div class="room-input-group">
                <input type="number" id="${id}" class="room-input" min="50" max="90" step="1" inputmode="numeric"
                       data-onkeydown="if (event.key === 'Enter') saveClimateLimits()" data-oninput="climateLimitsChanged()">
                <span class="climate-unit">°F</span>
            </div>
            <small class="schedule-hint">${hint}</small>
        </div>`;
    popup.innerHTML = `
        <div class="popup-container climate-limits-container">
            <div class="popup-header">
                <h3><i class="fas fa-temperature-arrow-up"></i> Temperature limits</h3>
                <button data-onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                ${field('climate-limit-cool', "Don't cool below", 'fa-snowflake',
                    'Air conditioners and fans or ACs on thermostat-mode plugs. An AC set lower (its remote, its app) is put back.')}
                ${field('climate-limit-heat', "Don't heat above", 'fa-fire-flame-curved',
                    "Heaters on thermostat-mode plugs turn off at this temperature in Auto, and the thermostat can't be set higher (it's put back if set higher on the wall or in the Sensi app).")}
                <span class="room-saved" id="climate-limits-saved" aria-live="polite"></span>
            </div>
            <div class="device-picker-buttons">
                <button type="button" class="cancel-btn" data-onclick="this.closest('.popup-overlay').remove()">Close</button>
                <button type="button" class="save-btn" id="climate-limits-save" data-onclick="saveClimateLimits()" hidden>Save</button>
            </div>
        </div>`;
    popup.addEventListener('click', event => { if (event.target === popup) popup.remove(); });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    try {
        const response = await apiFetch('climate-limits');
        if (response.success) {
            document.getElementById('climate-limit-cool').value = response.limits.cool_min;
            document.getElementById('climate-limit-heat').value = response.limits.heat_max;
        }
    } catch (error) {
        showError('Temperature limits: ' + error.message);
    }
}

function climateLimitsChanged() {
    document.getElementById('climate-limits-save').hidden = false;
    document.getElementById('climate-limits-saved').textContent = '';
}

async function saveClimateLimits() {
    const body = { cool_min: Number(document.getElementById('climate-limit-cool').value),
                   heat_max: Number(document.getElementById('climate-limit-heat').value) };
    try {
        const response = await apiFetch('climate-limits', { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        setClimateLimits(response.limits);
        document.getElementById('climate-limits-save').hidden = true;
        document.getElementById('climate-limits-saved').textContent = 'Saved';
    } catch (error) {
        showError('Temperature limits: ' + error.message);
    }
}

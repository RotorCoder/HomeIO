// js/climate-limits.js - Configuration > Temperature limits (administrators): the heating limit for heaters on smart
// plugs. Any heater that's on is switched off once its temperature reaches it, whatever switched it on, and can't be
// switched on while it's there (shared/climate_limits.php). Air conditioners and the thermostat aren't limited.
async function showClimateLimits() {
    document.getElementById('climate-limits-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'climate-limits-popup';
    popup.innerHTML = `
        <div class="popup-container climate-limits-container">
            <div class="popup-header">
                <h3><i class="fas fa-temperature-arrow-up"></i> Temperature limits</h3>
                <button data-onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="form-group">
                    <label for="climate-limit-heat"><i class="fas fa-fire-flame-curved"></i> Heaters: don't heat above</label>
                    <div class="room-input-group">
                        <input type="number" id="climate-limit-heat" class="room-input" min="50" max="90" step="1" inputmode="numeric"
                               data-onkeydown="if (event.key === 'Enter') saveClimateLimits()" data-oninput="climateLimitsChanged()">
                        <span class="climate-unit">°F</span>
                        <span class="room-saved" id="climate-limits-saved" aria-live="polite"></span>
                    </div>
                    <small class="schedule-hint">For heaters on smart plugs (thermostat mode as a heater, or a flame icon). Once its
                        temperature reaches this, a heater is switched off, however it was turned on, and can't be turned on until
                        it's cooler. Its temperature: its thermostat-mode sensor, else the sensor on its card, else the warmest
                        sensor in its room.</small>
                </div>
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
        if (response.success) document.getElementById('climate-limit-heat').value = response.limits.heat_max;
    } catch (error) {
        showError('Temperature limits: ' + error.message);
    }
}

function climateLimitsChanged() {
    document.getElementById('climate-limits-save').hidden = false;
    document.getElementById('climate-limits-saved').textContent = '';
}

async function saveClimateLimits() {
    try {
        const response = await apiFetch('climate-limits', { method: 'POST',
            body: JSON.stringify({ heat_max: Number(document.getElementById('climate-limit-heat').value) }) });
        if (!response.success) throw new Error(response.error || 'Not saved');
        setClimateLimits(response.limits);
        document.getElementById('climate-limits-save').hidden = true;
        document.getElementById('climate-limits-saved').textContent = 'Saved';
    } catch (error) {
        showError('Temperature limits: ' + error.message);
    }
}

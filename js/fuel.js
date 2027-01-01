// js/fuel.js - Device settings > Fuel (shared/fuel.php): for a device that burns fuel, like the garage's kerosene heater.
// Log each refill (when, how much, the total cost, filled to full or a top-up); HomeIO measures the hours it burned
// from its plug's power and works out how much it uses and what it costs to run per hour.

let fuelDevice = null;
let fuelData = null;

const fuelMoney = v => v === null || v === undefined ? '–' : `$${Number(v).toFixed(2)}`;
const fuelAmount = (v, unit) => v === null || v === undefined ? '–' : `${Number(v) < 10 ? Number(v).toFixed(2) : Number(v).toFixed(1)} ${unit}`;
const fuelHours = v => v === null || v === undefined ? '–' : v < 1 ? `${Math.round(v * 60)} min` : `${Number(v).toFixed(1)} h`;

// General > Track fuel use
async function setFuelTracking(on) {
    const device = document.getElementById('config-device-id').value;
    const popup = document.getElementById('config-popup');
    try {
        const settings = fuelDevice === device ? (fuelData?.settings || {}) : {};  // never another device's
        const response = await apiFetch('fuel-settings', { method: 'POST', body: JSON.stringify({ device, enabled: on, ...settings }) });
        if (!response.success) throw new Error(response.error || 'Failed');
        popup.dataset.fuel = on ? '1' : '';
        const tab = document.querySelector('#config-tabs button[data-tab="fuel"]');
        if (tab) tab.hidden = !on;
    } catch (error) {
        document.getElementById('config-track-fuel').checked = !on;
        showError('Fuel tracking: ' + error.message);
    }
}

async function loadFuelTab(device) {
    fuelDevice = device;
    const view = document.getElementById('config-fuel-view');
    if (!view) return;
    view.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    try {
        const response = await apiFetch(`fuel?device=${encodeURIComponent(device)}`);
        if (!response.success) throw new Error(response.error || 'Failed');
        renderFuelTab(response);
    } catch (error) {
        view.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function fuelNowLocal() {
    const d = new Date(Date.now() - new Date().getTimezoneOffset() * 60000);
    return d.toISOString().slice(0, 16);
}

function renderFuelTab(data) {
    fuelData = data;
    const view = document.getElementById('config-fuel-view');
    if (!view || !data.enabled) {
        if (view) view.innerHTML = '<p class="camera-settings-note">Fuel tracking is off (General > Track fuel use).</p>';
        return;
    }
    const s = data.stats, set = data.settings, unit = set.unit;
    const tile = (label, value, detail = '') => `
        <div class="fuel-tile"><span class="fuel-tile-label">${label}</span><strong>${value}</strong>${detail ? `<small>${detail}</small>` : ''}</div>`;
    const fills = data.fills || [];
    const noRate = s.per_hour === null;

    view.innerHTML = `
        <div class="fuel-status ${s.burning ? 'burning' : ''}">
            <i class="fas ${s.burning ? 'fa-fire-flame-curved thermostat-flame' : 'fa-fire-flame-curved'}"></i>
            ${s.burning ? `Burning ${escapeHtml(set.fuel.toLowerCase())} now` : 'Not burning'}
        </div>
        <div class="fuel-tiles">
            ${tile('Cost to run', s.cost_per_hour !== null ? `${fuelMoney(s.cost_per_hour)}/h` : '–',
                s.cost_per_hour !== null ? `${fuelMoney(s.cost_per_hour * 8)} for 8 h` : '')}
            ${tile('Uses', s.per_hour !== null ? `${fuelAmount(s.per_hour, unit)}/h` : '–',
                s.per_hour !== null ? `over ${fuelHours(s.measured_hours)} measured` : '')}
            ${tile('Since last fill', fuelHours(s.since_hours),
                s.since_used !== null ? `≈ ${fuelAmount(s.since_used, unit)} · ${fuelMoney(s.since_cost)}` : '')}
            ${set.tank ? tile('Left in tank', s.remaining !== null ? fuelAmount(s.remaining, unit) : '–',
                s.hours_left !== null ? `≈ ${fuelHours(s.hours_left)} of burning` : 'after a full fill') : ''}
            ${tile('Price', s.last_price !== null ? `${fuelMoney(s.last_price)}/${unit}` : '–',
                s.avg_price !== null ? `average ${fuelMoney(s.avg_price)}/${unit}` : '')}
            ${tile('All time', fuelMoney(s.total_spent), `${fuelAmount(s.total_bought, unit)} · ${fuelHours(s.total_hours)} burned`)}
        </div>
        ${noRate ? `<p class="camera-settings-note">${fills.length
            ? 'Usage and cost per hour show once you\'ve filled it to full a second time: the fuel that goes in then is what it burned.'
            : 'Fill it to full and log it here. At the next full fill, HomeIO works out how much it burns per hour from the hours it ran.'}</p>` : ''}

        <div class="fuel-form">  <!-- not a <form>: it sits inside the device settings form -->
            <h4><i class="fas fa-gas-pump"></i> Add fuel</h4>
            <div class="fuel-form-row">
                <label>When<input type="datetime-local" class="room-input" id="fuel-when" value="${fuelNowLocal()}" max="${fuelNowLocal()}" required></label>
                <label>Amount (${escapeHtml(unit)})<input type="number" class="room-input" id="fuel-amount" min="0.01" step="0.01" inputmode="decimal" required
                    data-oninput="updateFuelPrice()"></label>
                <label>Total cost ($)<input type="number" class="room-input" id="fuel-cost" min="0" step="0.01" inputmode="decimal" data-oninput="updateFuelPrice()"></label>
            </div>
            <div class="fuel-form-row">
                <label class="config-checkbox"><input type="checkbox" id="fuel-full" checked> Filled to full</label>
                <span class="fuel-price" id="fuel-price"></span>
            </div>
            <div class="fuel-form-row">
                <input type="text" id="fuel-note" maxlength="100" placeholder="Note (optional)" class="room-input">
                <button type="button" class="save-btn" data-onclick="addFuelFill()"><i class="fas fa-plus"></i> Add</button>
            </div>
        </div>

        <h4 class="fuel-history-title">Fill-ups</h4>
        ${fills.length ? `<ul class="fuel-history">${fills.map(f => `
            <li>
                <div>
                    <strong>${fuelAmount(f.amount, unit)}</strong>${f.cost !== null ? ` · ${fuelMoney(f.cost)} <small>(${fuelMoney(f.cost / f.amount)}/${escapeHtml(unit)})</small>` : ''}
                    <span class="fuel-badge ${f.full ? 'full' : ''}">${f.full ? 'Full' : 'Top-up'}</span>
                    <small class="fuel-when">${escapeHtml(new Date(f.filled_at.replace(' ', 'T')).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }))}
                        ${f.run_hours !== null ? ` · burned ${fuelHours(f.run_hours)} before it` : ' · the starting point'}${f.note ? ` · ${escapeHtml(f.note)}` : ''}</small>
                </div>
                <button type="button" class="room-delete-btn" data-onclick="deleteFuelFill(${f.id})" title="Remove this fill-up" aria-label="Remove"><i class="fas fa-trash"></i></button>
            </li>`).join('')}</ul>` : '<p class="camera-settings-note">No fill-ups yet.</p>'}

        <details class="fuel-settings" id="fuel-settings">
            <summary><i class="fas fa-gear"></i> Fuel settings <span class="room-saved" id="fuel-saved" aria-live="polite"></span></summary>
            <div class="fuel-form-row">
                <label>Fuel<input type="text" class="room-input" id="fuel-name" maxlength="30" value="${escapeHtml(set.fuel)}"></label>
                <label>Unit<select class="room-input" id="fuel-unit"><option value="gal" ${unit === 'gal' ? 'selected' : ''}>gallons</option>
                    <option value="L" ${unit === 'L' ? 'selected' : ''}>liters</option></select></label>
            </div>
            <div class="fuel-form-row">
                <label>Burning above (W)<input type="number" class="room-input" id="fuel-watts" min="1" step="1" value="${set.burn_watts}"></label>
                <label>Tank size (${escapeHtml(unit)})<input type="number" class="room-input" id="fuel-tank" min="0" step="0.01" value="${set.tank ?? ''}" placeholder="optional"></label>
            </div>
            <p class="camera-settings-note">It counts as burning while its plug draws more than this (the Power tab shows what it
                draws running). The tank size gives an estimate of what's left after a full fill.</p>
        </details>`;
    const settings = document.getElementById('fuel-settings');
    settings.addEventListener('change', saveFuelSettings);
    settings.addEventListener('toggle', () => {  // closed again: the figures above with the new settings
        if (!settings.open && fuelData !== data) renderFuelTab(fuelData);
    });
}

// The price per unit, as the amount and total cost are typed
function updateFuelPrice() {
    const amount = parseFloat(document.getElementById('fuel-amount')?.value);
    const cost = parseFloat(document.getElementById('fuel-cost')?.value);
    const out = document.getElementById('fuel-price');
    if (out) out.textContent = amount > 0 && cost >= 0 ? `${fuelMoney(cost / amount)}/${fuelData?.settings?.unit || 'gal'}` : '';
}

async function addFuelFill() {
    if (!(parseFloat(document.getElementById('fuel-amount').value) > 0)) {
        showError('Enter how much fuel went in');
        return;
    }
    const body = {
        device: fuelDevice,
        filled_at: document.getElementById('fuel-when').value.replace('T', ' '),
        amount: document.getElementById('fuel-amount').value,
        cost: document.getElementById('fuel-cost').value,
        full: document.getElementById('fuel-full').checked,
        note: document.getElementById('fuel-note').value
    };
    try {
        const response = await apiFetch('fuel-fill', { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Failed');
        renderFuelTab(response);
    } catch (error) {
        showError(error.message);
    }
}

async function deleteFuelFill(id) {
    if (!confirm('Remove this fill-up? The usage is worked out again without it.')) return;
    try {
        const response = await apiFetch('fuel-fill-delete', { method: 'POST', body: JSON.stringify({ id }) });
        if (!response.success) throw new Error(response.error || 'Failed');
        renderFuelTab(response);
    } catch (error) {
        showError(error.message);
    }
}

// Saved as each one changes. The tab is redrawn once they're closed, so the next field keeps what's being typed.
async function saveFuelSettings() {
    const body = {
        device: fuelDevice, enabled: true,
        fuel: document.getElementById('fuel-name').value,
        unit: document.getElementById('fuel-unit').value,
        burn_watts: document.getElementById('fuel-watts').value,
        tank: document.getElementById('fuel-tank').value
    };
    try {
        const response = await apiFetch('fuel-settings', { method: 'POST', body: JSON.stringify(body) });
        if (!response.success) throw new Error(response.error || 'Failed');
        fuelData = response;
        const saved = document.getElementById('fuel-saved');
        if (!saved) return;
        saved.textContent = 'Saved';
        setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        showPageNote('Not saved: ' + error.message);
    }
}

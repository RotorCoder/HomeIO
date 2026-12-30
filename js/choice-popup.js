// js/choice-popup.js - Which rooms something shows in (and which groups a device is in): a button in its settings, naming the
// ones ticked, that opens a list to tick in a popup of its own. For devices and groups, the thermostat, sensors, and Washer & Dryer.
//
// The popup stays inside the settings it belongs to (it only covers them), so a tick reaches the "change" handler that saves
// them, and their code finds the ticks by the list's id or class as ever. That code calls choiceSaved() once it's saved.
//   label, icon: the button's; title: the popup's; items: [{id, name}]; selected: ids
//   id, listClass: the list's; inputClass, list (data-list): each tick's
function choiceButtonHtml({ label, icon = 'fa-door-open', title = label, items, selected, id = '', listClass = '', inputClass = '', list = '' }) {
    const chosen = (selected || []).map(Number);
    const names = items.filter(item => chosen.includes(Number(item.id))).map(item => item.name);
    return `
        <div class="choice">
            <button type="button" class="choice-btn" data-onclick="openChoice(this)" aria-haspopup="dialog">
                <i class="fas ${icon}" aria-hidden="true"></i>
                <span class="choice-label">${escapeHtml(label)}</span>
                <span class="choice-summary">${escapeHtml(choiceSummary(names))}</span>
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </button>
            <div class="popup-overlay choice-popup" role="dialog" aria-label="${escapeHtml(title)}" style="display: none;">
                <div class="popup-container">
                    <div class="popup-header">
                        <h3><i class="fas ${icon}"></i> ${escapeHtml(title)}</h3>
                        <span class="choice-saved" aria-live="polite"></span>
                        <button type="button" data-onclick="closeChoice(this)" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
                    </div>
                    <div class="popup-content">
                        <div class="choice-list ${listClass}"${id ? ` id="${id}"` : ''}>${items.length ? items.map(item => `
                            <label class="choice-item">
                                <input type="checkbox" class="${inputClass}" value="${escapeHtml(item.id)}"${list ? ` data-list="${list}"` : ''} ${chosen.includes(Number(item.id)) ? 'checked' : ''}>
                                <span>${escapeHtml(item.name)}</span>
                            </label>`).join('') : '<p class="choice-none">There are none yet.</p>'}
                        </div>
                    </div>
                </div>
            </div>
        </div>`;
}

// Rooms as the button takes them (room 1 is the hidden default room, so it isn't offered)
function roomChoices(list) {
    return (list || []).filter(room => Number(room.id) !== 1).map(room => ({ id: room.id, name: room.room_name }));
}

function choiceSummary(names) {
    return names.length ? names.join(', ') : 'None';
}

function openChoice(button) {
    button.nextElementSibling.style.display = 'block';  // (js/popups.js: Back closes it, and a phone's Close bar)
}

function closeChoice(button) {
    button.closest('.choice-popup').style.display = 'none';
}

// "Saved" in the open popup: it covers the one in the settings behind it
function choiceSaved() {
    document.querySelectorAll('.choice-popup').forEach(popup => {
        if (popup.style.display === 'none') return;
        const saved = popup.querySelector('.choice-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
    });
}

// The button names what's ticked (before the settings' own handler saves it)
document.addEventListener('change', event => {
    const choice = event.target.closest?.('.choice');
    if (!choice) return;
    const names = [...choice.querySelectorAll('.choice-item')].filter(item => item.querySelector('input').checked).map(item => item.textContent.trim());
    choice.querySelector('.choice-summary').textContent = choiceSummary(names);
}, true);

// js/phones.js - Phones: who's home, how close each paired phone is to the Bluetooth receiver, and recent
// arrivals and departures. The ble-presence service (/opt/homeio-ble/ble_presence.py) keeps the data; phones are
// added by pairing them with the server (sudo ble-pair-phone).

let phonesTimer = null;

function showPhones() {
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'phones-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-mobile-screen"></i> Phones</h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="room-cards-container" id="phones-list">
                    <div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading phones...</div>
                </div>
                <h4 class="phones-heading">Arrivals and departures</h4>
                <div id="phones-events"></div>
            </div>
        </div>
    `;
    document.body.appendChild(popup);
    loadPhones();
    clearInterval(phonesTimer);
    phonesTimer = setInterval(() => {
        if (!document.getElementById('phones-popup')) {
            clearInterval(phonesTimer);
            return;
        }
        loadPhones();
    }, 5000);
}

// Distance from signal strength is rough (walls, pockets, bodies): shown as a band, with the metres as a hint
function phoneProximity(distance) {
    if (distance === null || distance === undefined) return '';
    const m = Number(distance);
    const band = m < 2 ? 'Right by the receiver' : m < 6 ? 'Nearby' : m < 15 ? 'In the house' : 'Far from the receiver';
    return `${band} · ~${m < 10 ? m.toFixed(1) : Math.round(m)} m`;
}

function phoneAgo(when) {
    if (!when) return 'never';
    const seconds = Math.max(0, Math.round((Date.now() - new Date(when.replace(' ', 'T')).getTime()) / 1000));
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.round(seconds / 60)} min ago`;
    if (seconds < 86400) return `${Math.round(seconds / 3600)} h ago`;
    return new Date(when.replace(' ', 'T')).toLocaleDateString([], { month: 'short', day: 'numeric' });
}

function phoneTime(when) {
    const d = new Date(when.replace(' ', 'T'));
    const today = new Date().toDateString() === d.toDateString();
    return (today ? '' : d.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' }) + ' ')
        + d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
}

async function loadPhones() {
    const list = document.getElementById('phones-list');
    const events = document.getElementById('phones-events');
    if (!list) return;
    try {
        const response = await apiFetch('phones');
        if (!response.success) throw new Error(response.error || 'Failed to load phones');

        list.innerHTML = response.phones.length ? response.phones.map(phone => {
            const home = Number(phone.present) === 1;
            return `
                <div class="room-card">
                    <div class="room-card-header">
                        <div class="room-card-header-content">
                            <i class="fas fa-mobile-screen service-state-icon ${home ? 'status-active' : 'status-inactive'}"></i>
                            <span>${escapeHtml(phone.name)}</span>
                        </div>
                        <div class="service-header-right">
                            <span class="status-badge ${home ? 'status-active' : 'status-inactive'}">${home ? 'Home' : 'Away'}</span>
                        </div>
                    </div>
                    <div class="phones-detail">
                        ${home ? `<div>${escapeHtml(phoneProximity(phone.distance_m))}</div>` : ''}
                        <small class="server-summary">Last seen ${escapeHtml(phoneAgo(phone.last_seen))}${phone.rssi !== null && home ? ` · signal ${escapeHtml(String(phone.rssi))} dBm` : ''}</small>
                    </div>
                </div>`;
        }).join('') : `
            <div class="tstat-note">No phones yet. Pair a phone with the server over Bluetooth (sudo ble-pair-phone on the server)
            and it appears here within a minute.</div>`;

        if (events) {
            events.innerHTML = response.events.length ? `
                <div class="phones-events">
                    ${response.events.map(e => `
                        <div class="phones-event">
                            <i class="fas ${e.event === 'arrived' ? 'fa-right-to-bracket status-active' : 'fa-right-from-bracket status-inactive'}"></i>
                            <span>${escapeHtml(e.name)} ${e.event === 'arrived' ? 'arrived' : 'left'}</span>
                            <small class="server-summary">${escapeHtml(phoneTime(e.timestamp))}</small>
                        </div>`).join('')}
                </div>` : '<div class="tstat-note">Nothing in the last 7 days.</div>';
        }
    } catch (error) {
        console.error('Error loading phones:', error);
        list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

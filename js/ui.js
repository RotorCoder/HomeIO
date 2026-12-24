// js/ui.js

function showError(message) {
    const errorElement = document.getElementById('error-message');
    errorElement.textContent = `Error: ${message}`;
    errorElement.style.display = 'block';
}

// One clickable reading per sensor in a room header; used on load and by the auto-update. Every reading takes the
// comfort colors (js/comfort-zones.js: temperature by comfort zone, humidity by how near ideal), the temperature
// large and the humidity smaller beside it like the thermostat card.
function roomTempHtml(thermometers) {
    return thermometers.map(therm => {
        const displayName = therm.display_name || therm.name || 'Unknown Sensor';
        const hasHumidity = therm.humidity !== null && therm.humidity !== undefined;
        return `<span class="room-temp-info" 
                     data-mac="${escapeHtml(therm.mac)}" data-name="${escapeHtml(displayName)}"
                     data-onclick="showRoomReadingHistory(this.dataset.mac, this.dataset.name)"
                     title="${escapeHtml(displayName)}"
                     style="cursor: pointer; margin-left: 10px;">
            <span class="room-reading-temp"${comfortColorStyle(therm.temp)}>${tempText(therm.temp)}</span>${hasHumidity ? `<span class="room-reading-humidity"${humidityColorStyle(therm.humidity)}>${Math.round(therm.humidity)}%</span>` : ''}
        </span>`;
    }).join('');
}

// A room header reading: its temperature and humidity history, the same popup for a thermometer and the thermostat
// ("thermostat:<id>", whose readings the server takes from sensi_history)
function showRoomReadingHistory(mac, name) {
    showTempHistory(mac, name);
}

let demoTabChosen = false;  // the demo's first drawing picks Favorites; later redraws keep the visitor's tab

async function createTabs() {
    const tabsContainer = document.getElementById('tabs');
    const tabContents = document.getElementById('tab-contents');
    
    let tabsHtml = '';
    let contentsHtml = '';
    
    const savedTab = localStorage.getItem('selectedTab');

    // Every room's sensors in one request instead of one per room
    let roomTemperatures = {};
    try {
        const startReadings = typeof takePageStart === 'function' ? takePageStart('room_temperatures') : null;
        const update = startReadings ? { success: true, room_temperatures: startReadings } : await apiFetch('dashboard-update');
        if (update.success) roomTemperatures = update.room_temperatures;
    } catch (error) {
        console.error('Error fetching temperatures:', error);
    }
    
    // A room can be shown as the second half of another room's tab (its tab_with, set in Rooms): it gets no tab of
    // its own, and its section (header and devices) follows that room's on the same tab. Only one level deep.
    // Rooms this user left off their own tabs (Rooms > Show in my tabs) aren't drawn; a room shown on a hidden
    // room's tab then gets a tab of its own
    const myHidden = (window.homeioUser?.hidden_rooms || []).map(Number);
    const shown = rooms.filter(room => room.id !== 1 && !myHidden.includes(Number(room.id)));
    const hostOf = room => {
        const host = room.tab_with ? shown.find(r => Number(r.id) === Number(room.tab_with) && !r.tab_with) : null;
        return host && Number(host.id) !== Number(room.id) ? host : null;
    };
    const roomSectionHtml = (room, inner) => {
        const thermometers = roomTemperatures[room.id];
        const tempInfo = thermometers ? roomTempHtml(thermometers) : '';
        const room_icon = room.icon || 'fa-house';
        return `
                    <h2 class="room-header">
                        <button type="button" class="room-title" data-onclick="openRoomSettings(${Number(room.id)})" title="Edit ${escapeHtml(room.room_name)}">
                            ${room_icon === 'none' ? '' : `<i class="fa-solid ${room_icon}"></i> `}${room.room_name}
                        </button>
                        <span class="room-header-right">
                            <span class="room-temp-info">${tempInfo}</span>
                        </span>
                    </h2>
                    <div class="device-grid" id="room-${room.id}-devices"></div>${inner}`;
    };
    // The saved tab may be a room now shown on another's tab: open that one
    let selectedTab = savedTab;
    const savedRoom = shown.find(room => room.id.toString() === savedTab);
    if (savedRoom && hostOf(savedRoom)) selectedTab = hostOf(savedRoom).id.toString();
    if (savedTab && savedTab !== 'config' && !savedRoom) selectedTab = shown.find(room => !hostOf(room))?.id.toString() ?? null;  // hidden now
    // The public demo always opens on Favorites (else its first room) when the page loads: it shares the browser's saved
    // tab with the real site (same address), which would otherwise land a visitor on the menu or a room the demo lacks
    if (window.homeioUser?.demo && !demoTabChosen) {
        const start = shown.find(room => !hostOf(room) && room.room_name === 'Favorites') || shown.find(room => !hostOf(room));
        if (start) selectedTab = start.id.toString();
        demoTabChosen = true;
    }

    for (const room of shown) {
        if (hostOf(room)) continue;  // drawn inside its host's tab below
        const active = selectedTab && selectedTab === room.id.toString() ? 'active' : '';
        const guests = shown.filter(other => hostOf(other) && Number(hostOf(other).id) === Number(room.id));

        // A tab holding two rooms shows both rooms' icons, stacked and a little smaller. A room set to no icon
        // ('none', Rooms), or a second room whose icon is turned off for the tab (Rooms > Tab > Icon on the tab
        // button, rooms.tab_icon), adds none: with one icon left it's shown full size; with none, the house
        const tabIcons = [room, ...guests.filter(g => Number(g.tab_icon ?? 1) !== 0)]
            .map(r => r.icon || 'fa-house').filter(icon => icon !== 'none');
        const tabIcon = tabIcons.length > 1
            ? `<span class="tab-icon-stack">${tabIcons.map(icon => `<i class="fa-solid ${icon}"></i>`).join('')}</span>`
            : `<i class="fa-solid fa-xl ${tabIcons[0] || 'fa-house'}"></i>`;
        tabsHtml += `
                <button class="tab ${active}" data-room="${room.id}" title="${escapeHtml([room, ...guests].map(r => r.room_name).join(' & '))}">
                    ${tabIcon}
                </button>`;

        contentsHtml += `
                <div class="tab-content ${active}" data-room="${room.id}">${roomSectionHtml(room, guests.map(guest => `
                    <div class="room-section" data-room="${guest.id}">${roomSectionHtml(guest, '')}
                    </div>`).join(''))}
                </div>`;
    }
    
    // The House Map and Cameras, opened from the tab bar (phones; the desktop sidebar has them too), then the config tab
    tabsHtml += `
        ${userPageHidden('map') ? '' : `<button type="button" class="tab tab-action" data-page="map" data-onclick="openTabPage('map')" title="House Map" aria-label="House Map">
            <i class="fas fa-xl fa-map"></i>
        </button>`}
        ${userPageHidden('cameras') ? '' : `<button type="button" class="tab tab-action" data-page="cameras" data-onclick="openTabPage('cameras')" title="Cameras" aria-label="Cameras">
            <i class="fas fa-xl fa-video"></i>
        </button>`}`;

    // Keep the config tab for mobile view only
    tabsHtml += `
        <button class="tab ${!selectedTab ? 'active' : ''}" data-room="config">
            <i class="fas fa-xl fa-cog"></i>
        </button>`;

    contentsHtml += generateConfigContent(!selectedTab);  // no saved tab (a new browser): the config tab, shown as well as highlighted
    
    tabsContainer.innerHTML = tabsHtml;
    tabContents.innerHTML = contentsHtml;

    let sidebar = document.getElementById('desktop-sidebar');
    if (!sidebar) {
        sidebar = document.createElement('nav');
        sidebar.id = 'desktop-sidebar';
        sidebar.className = 'desktop-sidebar';
        document.body.prepend(sidebar);
    }
    sidebar.innerHTML = generateDesktopSidebar();
    
    document.querySelectorAll('.tab[data-room]').forEach(tab => {  // room and config tabs (not the House Map button)
        tab.addEventListener('click', () => {
            rememberTabPage(null);  // a room or config chosen: a reload opens that, not the House Map / Cameras
            switchTab(tab.dataset.room);
        });
    });

    if (selectedTab) {
        switchTab(selectedTab);
    }
    // Reloaded on the House Map or Cameras tab (phones, where the tab bar shows): open it again
    let savedPage = null;
    try { savedPage = localStorage.getItem('selectedPage'); } catch (e) { /* storage blocked */ }
    if (savedPage && userPageHidden(savedPage)) savedPage = null;
    requestAnimationFrame(scrollActiveTabIntoView);  // a reload on a room far along a scrolling bar
    if (savedPage && TAB_PAGES[savedPage] && getComputedStyle(tabsContainer).display !== 'none') openTabPage(savedPage);  // (fixed: offsetParent is always null)
}

// The House Map / Cameras tab page open now (null: none), kept so a reload returns to it
function rememberTabPage(kind) {
    try {
        if (kind) localStorage.setItem('selectedPage', kind);
        else localStorage.removeItem('selectedPage');
    } catch (e) { /* not remembered */ }
}

// Phones: the House Map and Cameras open from the tab bar as tabs, their page filling the room area above the bar
// (styles.css .as-tab: no Close bar or ✕) with their button highlighted. A room tab, or Back, leaves them.
const TAB_PAGES = {
    map: { popup: 'house-map-popup', open: () => showHouseMap(), close: () => hideHouseMap() },
    cameras: { popup: 'cameras-popup', open: () => showCameras(), close: () => hideCameras() }
};
let tabPage = null;

function openTabPage(kind) {
    if (tabPage === kind) return;
    closeTabPage(false);
    const page = TAB_PAGES[kind];
    const popup = document.getElementById(page.popup);
    tabPage = kind;
    popup.classList.add('as-tab');
    popup.style.setProperty('--tab-bar-height', `${document.getElementById('tabs')?.offsetHeight || 0}px`);  // ends at the bar
    page.open();
    rememberTabPage(kind);
    document.querySelectorAll('.tab').forEach(tab => tab.classList.toggle('active', tab.dataset.page === kind));
}

// Leave the tab page (restore: highlight the room tab again, when it closed on its own, e.g. by Back)
function closeTabPage(restore = true) {
    if (!tabPage) return;
    const page = TAB_PAGES[tabPage];
    const popup = document.getElementById(page.popup);
    tabPage = null;
    popup.classList.remove('as-tab');
    popup.style.removeProperty('--tab-bar-height');
    if (popup.style.display === 'block') page.close();
    if (restore) {  // closed on its own (Back): a reload opens the room again
        rememberTabPage(null);
        const room = document.querySelector('.tab-content.active')?.dataset.room;
        document.querySelectorAll('.tab').forEach(tab => tab.classList.toggle('active', !!room && tab.dataset.room === room));
    }
}

// A tab page closed some other way (Back presses its hidden ✕): leave tab mode too
document.addEventListener('DOMContentLoaded', () => {
    Object.values(TAB_PAGES).forEach(page => {
        const popup = document.getElementById(page.popup);
        if (!popup) return;
        new MutationObserver(() => {
            if (popup.classList.contains('as-tab') && popup.style.display !== 'block') closeTabPage();
        }).observe(popup, { attributes: true, attributeFilter: ['style'] });
    });
});

// A scrolling room bar (phones, many rooms): bring the open tab into view
function scrollActiveTabIntoView() {
    const tab = document.querySelector('#tabs .tab.active');
    const bar = document.getElementById('tabs');
    if (!tab || !bar || bar.scrollWidth <= bar.clientWidth) return;
    const left = tab.offsetLeft - (bar.clientWidth - tab.offsetWidth) / 2;
    bar.scrollTo({ left: Math.max(0, left), behavior: 'smooth' });
}

function switchTab(roomId) {
    closeTabPage(false);  // a room or config tab replaces the House Map / Cameras tab page
    // Remembered for a reload, the config tab too (phones; desktop shows every room and the sidebar either way)
    try { localStorage.setItem('selectedTab', roomId); } catch (e) { /* not remembered */ }
    
    document.querySelectorAll('.tab').forEach(tab => {
        tab.classList.toggle('active', tab.dataset.room === roomId);
    });
    document.querySelectorAll('.tab-content').forEach(content => {
        content.classList.toggle('active', content.dataset.room === roomId);
    });
    scrollActiveTabIntoView();
}

// Configuration > Devices: every device, as cards (the controls, as in the rooms) or as a table with more of each
// device's details (room, brand and model, state, power now, connection). The choice is remembered.
let devicesView = 'cards';
try { devicesView = localStorage.getItem('devicesView') === 'table' ? 'table' : 'cards'; } catch (e) { /* storage blocked */ }
let devicesShown = [];       // the device list last drawn, so switching view needs no reload
let deviceDetails = {};      // device-details: {device: {connection, watts}}
let deviceDetailsTimer = null;
let devicesSort = { key: 'name', dir: 1 };

function showDefaultRoomDevices() {
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'all-devices-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-list"></i> Devices</h3>
                <div class="popup-header-actions">
                    <div class="devices-view-toggle" role="group" aria-label="View">
                        <button type="button" data-view="cards" data-onclick="setDevicesView('cards')" title="Cards"><i class="fas fa-grip"></i> <span>Cards</span></button>
                        <button type="button" data-view="table" data-onclick="setDevicesView('table')" title="Table"><i class="fas fa-table-list"></i> <span>Table</span></button>
                    </div>
                    <button data-onclick="hideAllDevices()" class="close-popup-btn">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>
            <div class="popup-content">
                <div class="device-grid" id="all-devices-list">
                    <!-- Device cards will be inserted here -->
                </div>
                <div id="all-devices-table" class="devices-table-wrap" hidden></div>
            </div>
        </div>
    `;
    document.body.appendChild(popup);
    setDevicesView(devicesView, false);
    loadAllDevices();
    clearInterval(deviceDetailsTimer);
    deviceDetailsTimer = setInterval(() => {  // connection and power now, while the table shows
        if (!document.getElementById('all-devices-table')) return clearInterval(deviceDetailsTimer);
        if (devicesView === 'table' && !document.hidden) loadDeviceDetails();
    }, 30000);
}

function hideAllDevices() {
    clearInterval(deviceDetailsTimer);
    document.getElementById('all-devices-popup')?.remove();
}

function setDevicesView(view, redraw = true) {
    devicesView = view;
    try { localStorage.setItem('devicesView', view); } catch (e) { /* not remembered */ }
    document.querySelectorAll('.devices-view-toggle button').forEach(b => b.classList.toggle('active', b.dataset.view === view));
    const grid = document.getElementById('all-devices-list');
    const table = document.getElementById('all-devices-table');
    if (!grid || !table) return;
    grid.hidden = view !== 'cards';
    table.hidden = view !== 'table';
    if (view === 'table') {
        renderDevicesTable();
        loadDeviceDetails();
    } else if (redraw && devicesShown.length) {
        renderAllDevices(devicesShown);
    }
}

async function loadDeviceDetails() {
    try {
        const response = await apiFetch('device-details');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        deviceDetails = response.devices || {};
        renderDevicesTable();
    } catch (error) {
        console.error('Device details:', error);
    }
}

function sortDevicesTable(key) {
    devicesSort = devicesSort.key === key ? { key, dir: -devicesSort.dir } : { key, dir: 1 };
    renderDevicesTable();
}

const DEVICE_BRAND_NAMES = { govee: 'Govee', hue: 'Philips Hue', kasa: 'Kasa', vesync: 'VeSync', zigbee: 'Zigbee', lg: 'LG', midea: 'Midea (Arctic King)' };

function deviceStateText(device) {
    if (!device.online) return { text: 'Offline', cls: 'off' };
    const on = (device.preferredPowerState || device.powerState) === 'on';
    const cmds = JSON.parse(device.supportCmds || '[]') || [];
    let text = on ? 'On' : 'Off';
    if (on && cmds.includes('brightness') && device.preferredBrightness != null) text += ` · ${device.preferredBrightness}%`;
    if (device.power_lock) text += { keep_on: ' · kept on', lock_off: ' · locked off' }[device.power_lock] || ' · locked on';
    return { text, cls: on ? 'on' : '' };
}

function deviceConnectionCell(connection) {
    if (!connection) return { html: '<span class="devices-muted">…</span>', sort: '' };
    const signal = connection.signal != null
        ? ` <strong class="conn-${connection.level || ''}">${connection.signal}${connection.unit === 'dBm' ? ' dBm' : ''}</strong>` : '';
    const via = connection.via ? `<small>${escapeHtml(connection.via)}</small>` : '';
    return { html: `${escapeHtml(connection.type || '')}${signal}${via}`, sort: `${connection.type || ''} ${connection.signal ?? ''}` };
}

function renderDevicesTable() {
    const box = document.getElementById('all-devices-table');
    if (!box || box.hidden) return;
    if (!devicesShown.length) {
        box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
        return;
    }
    const rows = devicesShown.map(device => {
        const name = (device.preferredName || device.device_name || '').trim();
        const state = deviceStateText(device);
        const details = deviceDetails[device.device] || {};
        const connection = deviceConnectionCell(details.connection);
        const rooms = (device.room_names || '').split(',').map(r => r.trim()).filter(Boolean).join(', ');
        return {
            device, name, state, rooms, connection,
            brand: DEVICE_BRAND_NAMES[device.brand] || device.brand || '',
            model: device.model || '',
            watts: details.watts ?? null,
            ip: details.connection?.ip || '',
            added: device.added || ''
        };
    });
    const keys = {
        name: r => r.name.toLowerCase(), rooms: r => r.rooms.toLowerCase(), brand: r => `${r.brand} ${r.model}`.toLowerCase(),
        state: r => r.state.text, watts: r => r.watts ?? -1, connection: r => r.connection.sort, ip: r => r.ip.split('.').map(n => n.padStart(3, '0')).join('.'),
        added: r => r.added
    };
    const key = keys[devicesSort.key] || keys.name;
    rows.sort((a, b) => (key(a) > key(b) ? 1 : key(a) < key(b) ? -1 : 0) * devicesSort.dir);
    const head = [['name', 'Device'], ['rooms', 'Room'], ['brand', 'Brand · model'], ['state', 'State'], ['watts', 'Power'],
                  ['connection', 'Connection'], ['ip', 'Address'], ['added', 'Added']]
        .map(([k, label]) => `<th><button type="button" data-onclick="sortDevicesTable('${k}')">${label}${devicesSort.key === k
            ? ` <i class="fas fa-caret-${devicesSort.dir > 0 ? 'up' : 'down'}"></i>` : ''}</button></th>`).join('');
    box.innerHTML = `
        <table class="devices-table">
            <thead><tr>${head}</tr></thead>
            <tbody>${rows.map(r => `
                <tr tabindex="0" data-onclick="showConfigMenu('${escapeHtml(r.device.device)}')"
                    data-onkeydown="if (event.key === 'Enter') showConfigMenu('${escapeHtml(r.device.device)}')" title="Settings">
                    <td class="devices-name"><i class="${getDeviceIcon(r.device).replace('fa-2x', '')}"></i><span>${escapeHtml(r.name)}</span></td>
                    <td>${escapeHtml(r.rooms) || '<span class="devices-muted">—</span>'}</td>
                    <td>${escapeHtml(r.brand)}<small>${escapeHtml(r.model)}</small></td>
                    <td><span class="devices-state ${r.state.cls}">${escapeHtml(r.state.text)}</span></td>
                    <td>${r.watts != null ? `${r.watts} W` : '<span class="devices-muted">—</span>'}</td>
                    <td class="devices-conn">${r.connection.html}</td>
                    <td class="devices-ip">${escapeHtml(r.ip) || '<span class="devices-muted">—</span>'}</td>
                    <td>${r.added ? new Date(r.added.replace(' ', 'T')).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }) : ''}</td>
                </tr>`).join('')}
            </tbody>
        </table>`;
}

// Also called by the auto-update while the All Devices popup is open, so new devices and changes appear live
// Sorted by the name shown on the card (HomeIO name, else the app's), like the Remotes list
function renderAllDevices(devices) {
    const deviceGrid = document.getElementById('all-devices-list');
    if (!deviceGrid) return;
    devicesShown = devices;
    if (devicesView === 'table') return renderDevicesTable();
    const shownName = device => (device.preferredName || device.device_name || '').trim();
    deviceGrid.innerHTML = [...devices]
        .sort((a, b) => shownName(a).localeCompare(shownName(b), undefined, { numeric: true, sensitivity: 'base' }))
        .map(device => createDeviceCard(device)).join('')
        + window.thermostats.map(thermostatCardHtml).join('');
}

async function loadAllDevices() {
    try {
        const response = await apiFetch('all-devices');
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load devices');
        }

        renderAllDevices(data.devices);

    } catch (error) {
        console.error('Error loading devices:', error);
        showError('Failed to load devices: ' + error.message);
    }
}

function getCurrentRoomId() {
    const activeTab = document.querySelector('.tab.active');
    return activeTab ? activeTab.dataset.room : null;
}



function generateRoomTab(room, savedTab) {
    return `<button class="tab ${savedTab === room.id ? 'active' : ''}" 
            data-room="${room.id}">
            <i class="fa-solid ${room.icon}"></i> ${room.room_name}
        </button>`;
}

function generateRoomContent(room, tempInfo) {
    return `<div class="tab-content ${room.id === 1 ? '' : ''}" data-room="${room.id}">
        <div class="room-header">
            ${room.room_name}${tempInfo}
        </div>
        <div id="room-${room.id}-devices" class="device-grid"></div>
    </div>`;
}

function generateConfigTab(savedTab) {
    return `<button class="tab ${savedTab === 'config' ? 'active' : ''}" 
            data-room="config">
            <i class="fas fa-lg fa-cog"></i>
        </button>`;
}

// The Services tab of Configuration > Server (js/server.js showServerPage)
function showServicesManagement() {
    showServerPage('services');
}

function servicesPanelHtml() {
    return `
                <div class="room-cards-container services-cards">
                    <div id="admin-links" style="display: contents"></div>
                    <div class="room-cards-container" id="services-list">
                        <div class="loading-state">
                            <i class="fas fa-spinner fa-spin"></i> Loading services...
                        </div>
                    </div>
                    <!-- Govee's daily cloud request count, last (moved below the services 2026-12-18) -->
                    <div class="room-card" id="govee-usage-card" hidden>
                        <div class="room-card-header">
                            <div class="room-card-header-content">
                                <i class="fas fa-cloud"></i>
                                <span>Govee cloud</span>
                            </div>
                            <div class="service-header-right">
                                <small class="server-summary" id="govee-usage-summary"></small>
                            </div>
                        </div>
                        <div class="govee-usage" id="govee-usage"></div>
                    </div>
                </div>`;
}

// The services and their state (server stats, which also give each service's usage, refresh with the page)
async function startServicesManagement() {
    openServiceCard = null;
    loadAdminLinks();
    try {
        const response = await apiFetch('service-status');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load service status');
        }
        
        const servicesList = document.getElementById('services-list');
        updateServicesList(servicesList, response.services);
    } catch (error) {
        console.error('Error loading services:', error);
        const servicesList = document.getElementById('services-list');
        servicesList.innerHTML = `
            <div class="error-message">
                <i class="fas fa-exclamation-circle"></i> ${error.message}
            </div>
        `;
    }
}

// Links to other management pages on this server (admins only: the API refuses everyone else, as they can carry a login)
async function loadAdminLinks() {
    const box = document.getElementById('admin-links');
    if (!box || !(window.homeioUser && window.homeioUser.is_admin)) return;
    try {
        const response = await apiFetch('admin-links');
        if (!response.success || !response.links || !response.links.length) return;
        box.innerHTML = response.links.map(link => `
            <div class="room-card">
                <div class="room-card-header">
                    <div class="room-card-header-content">
                        <i class="fas ${escapeHtml(link.icon)}"></i>
                        <span>${escapeHtml(link.title)}</span>
                    </div>
                    <div class="service-header-right">
                        <a class="popup-add-btn popup-secondary-btn" href="${escapeHtml(link.url)}" target="_blank" rel="noopener noreferrer" style="text-decoration: none">
                            <i class="fas fa-up-right-from-square"></i> <span>Open</span>
                        </a>
                    </div>
                </div>
                <div class="room-card-content"><small class="server-summary">${escapeHtml(link.note || '')}</small></div>
            </div>`).join('');
    } catch (error) {
        console.error('Error loading admin links:', error);
    }
}

async function showServiceLogs(serviceName) {
    try {
        // Create popup to display logs
        const popup = document.createElement('div');
        popup.className = 'popup-overlay';
        popup.innerHTML = `
            <div class="popup-container">
                <div class="popup-header">
                    <h3><i class="fas fa-file-alt"></i> Logs for ${serviceName}</h3>
                    <button data-onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <div class="popup-content popup-log-content">
                    <div class="logs-container">
                        
                        <pre id="service-logs" class="service-logs"></pre>
                    </div>
                    <div class="logs-actions">
                        <button data-onclick="refreshServiceLogs('${serviceName}')" class="refresh-logs-btn">
                            <i class="fas fa-sync"></i> Refresh
                        </button>
                    </div>
                </div>
            </div>
        `;
        document.body.appendChild(popup);
        
        // Load the logs
        await refreshServiceLogs(serviceName);
        
    } catch (error) {
        console.error('Error showing logs:', error);
        showError('Failed to load logs: ' + error.message);
    }
}

async function refreshServiceLogs(serviceName) {
    const logsElement = document.getElementById('service-logs');
    if (!logsElement) return;
    
    // Show loading state
    logsElement.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading logs...</div>';
    
    try {
        const response = await apiFetch(`service-logs?service=${serviceName}`);
        
        // response is already the JSON data, no need to check .ok or call .json()
        if (!response.success) {
            throw new Error(response.error || 'Failed to fetch logs');
        }
        
        // Clear the loading message completely
        logsElement.innerHTML = '';
        
        // Display logs
        if (response.logs && response.logs.length > 0) {
            // Add a divider between each log entry
            logsElement.innerHTML = response.logs.map(log => 
                `<div class="log-entry">${log}</div>`
            ).join('');
        } else {
            logsElement.innerHTML = '<div class="empty-logs">No logs available.</div>';
        }
        
    } catch (error) {
        console.error('Error fetching logs:', error);
        logsElement.innerHTML = `<div class="error-message">Error: ${error.message}</div>`;
    }
}

// Result of the last Start/Stop/Restart per service, shown on its card: { text, ok, at }
const serviceFeedback = {};
const SERVICE_FEEDBACK_MS = 60000;
const SERVICE_ACTION_WORDS = {
    start: ['Starting…', 'Started'],
    stop: ['Stopping…', 'Stopped'],
    restart: ['Restarting…', 'Restarted']
};

// Start, stop or restart a service. The card shows a spinner while it runs, then whether it worked,
// checked a couple of seconds later so a service that dies straight away shows as failed.
async function controlService(serviceName, action) {
    const [doing, done] = SERVICE_ACTION_WORDS[action];
    const card = document.querySelector(`.room-card[data-service-card="${CSS.escape(serviceName)}"]`);
    card?.querySelectorAll('.service-btn').forEach(button => { button.disabled = true; });
    const clicked = card?.querySelector(`.service-btn[onclick*="'${action}'"]`);
    if (clicked) clicked.innerHTML = `<i class="fas fa-spinner fa-spin"></i> ${doing}`;
    serviceFeedback[serviceName] = { working: true, text: doing, at: Date.now() };  // survives a list redraw
    const feedback = card?.querySelector('.service-feedback');
    if (feedback) {
        feedback.className = 'service-feedback working';
        feedback.innerHTML = `<i class="fas fa-spinner fa-spin"></i> ${doing}`;
    }

    try {
        const response = await apiFetch('control-service', {
            method: 'POST',
            body: JSON.stringify({ service: serviceName, action })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to control service');
        }

        await new Promise(resolve => setTimeout(resolve, 2000));
        const updatedResponse = await apiFetch('service-status');
        if (!updatedResponse.success) {
            throw new Error(updatedResponse.error || 'Failed to load service status');
        }
        const service = updatedResponse.services.find(s => s.name === serviceName);
        const expected = action === 'stop' ? 'inactive' : 'active';
        const time = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
        serviceFeedback[serviceName] = service && service.status === expected
            ? { ok: true, text: `${done} at ${time}`, at: Date.now() }
            : { ok: false, text: `${done.replace(/ed$/, '')} didn't take: the service is ${service ? service.status : 'unknown'}. Check Logs.`, at: Date.now() };

        const servicesList = document.getElementById('services-list');
        if (servicesList) updateServicesList(servicesList, updatedResponse.services);
    } catch (error) {
        console.error('Error:', error);
        serviceFeedback[serviceName] = { ok: false, text: error.message, at: Date.now() };
        const servicesList = document.getElementById('services-list');
        const status = await apiFetch('service-status');
        if (servicesList && status.success) updateServicesList(servicesList, status.services);
    }
}

// Restart every HomeIO service at once; each card shows its own result and the button sums them up
async function restartAllServices() {
    const names = [...document.querySelectorAll('.room-card[data-service-card]')]
        .map(card => card.dataset.serviceCard)
        .filter(name => name !== 'server');
    if (!names.length || !confirm(`Restart all ${names.length} HomeIO services? Devices may not respond for a few seconds.`)) return;

    const button = document.getElementById('restart-all-services');
    button.disabled = true;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> <span>Restarting all…</span>';
    await Promise.all(names.map(name => controlService(name, 'restart')));

    const failed = names.filter(name => serviceFeedback[name] && !serviceFeedback[name].ok).length;
    button.innerHTML = failed
        ? `<i class="fas fa-circle-exclamation"></i> <span>${failed} failed</span>`
        : '<i class="fas fa-circle-check"></i> <span>All restarted</span>';
    setTimeout(() => {
        button.disabled = false;
        button.innerHTML = '<i class="fas fa-redo"></i> <span>Restart all</span>';
    }, 5000);
}

function serviceFeedbackClass(name) {
    const feedback = serviceFeedback[name];
    if (!feedback) return '';
    return feedback.working ? 'working' : feedback.ok ? 'ok' : 'failed';
}

function serviceFeedbackHtml(name) {
    const feedback = serviceFeedback[name];
    if (!feedback || Date.now() - feedback.at > SERVICE_FEEDBACK_MS) return '';
    if (feedback.working) return `<i class="fas fa-spinner fa-spin"></i> ${escapeHtml(feedback.text)}`;
    return `<i class="fas ${feedback.ok ? 'fa-circle-check' : 'fa-circle-exclamation'}"></i> ${escapeHtml(feedback.text)}`;
}

// "Running since 12:21 PM (3 min)" or "Running since Oct 30"
function serviceSinceText(since) {
    if (!since) return '';
    const start = new Date(since * 1000);
    const minutes = Math.floor((Date.now() - start) / 60000);
    const when = Date.now() - start < 86400000
        ? start.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
        : start.toLocaleDateString([], { month: 'short', day: 'numeric' });
    const age = minutes < 1 ? 'just now' : minutes < 60 ? `${minutes} min` : minutes < 1440 ? `${Math.floor(minutes / 60)} h` : `${Math.floor(minutes / 1440)} days`;
    return `Running since ${when} (${age})`;
}

// Services and the server are collapsible cards like Group Management: status in the header, usage
// and the buttons inside. Which card is open survives refreshes.
let openServiceCard = null;

function toggleServiceCard(key) {
    openServiceCard = openServiceCard === key ? null : key;
    applyOpenServiceCard();
}

function applyOpenServiceCard() {
    document.querySelectorAll('.room-card[data-service-card]').forEach(card => {
        const open = card.dataset.serviceCard === openServiceCard;
        card.classList.toggle('expanded', open);
        const content = card.querySelector('.room-card-content');
        if (content) content.style.display = open ? 'block' : 'none';
    });
}

function updateServicesList(servicesList, services) {
    updateServicesMenuAlert(services);
    servicesList.innerHTML = services.map(service => {
        const running = service.status === 'active';
        const statusClass = running ? 'status-active' : service.status === 'inactive' ? 'status-inactive' : 'status-other';
        const name = escapeHtml(service.name);
        return `
            <div class="room-card service-room-card" data-service-card="${name}">
                <div class="room-card-header" data-onclick="toggleServiceCard('${name}')">
                    <div class="room-card-header-content">
                        <i class="fas ${running ? 'fa-circle-check' : 'fa-circle-xmark'} service-state-icon ${statusClass}"></i>
                        <span>${escapeHtml(service.title)}</span>
                    </div>
                    <div class="service-header-right">
                        <span class="status-badge ${statusClass}">${running ? 'Running' : 'Stopped'}</span>
                    </div>
                </div>
                <div class="room-card-content">
                    <div class="service-feedback ${serviceFeedbackClass(service.name)}">${serviceFeedbackHtml(service.name)}</div>
                    ${running ? `<div class="service-since">${serviceSinceText(service.since)}</div>` : ''}
                    <div class="service-usage" data-service-usage="${name}"></div>
                    <div class="service-actions">
                        <button data-onclick="controlService('${name}', 'start')" class="service-btn start-btn" ${running ? 'disabled' : ''}>
                            <i class="fas fa-play"></i> Start
                        </button>
                        <button data-onclick="controlService('${name}', 'stop')" class="service-btn stop-btn" ${running ? '' : 'disabled'}>
                            <i class="fas fa-stop"></i> Stop
                        </button>
                        <button data-onclick="controlService('${name}', 'restart')" class="service-btn restart-btn">
                            <i class="fas fa-redo"></i> Restart
                        </button>
                        <button data-onclick="showServiceLogs('${name}')" class="service-btn logs-btn">
                            <i class="fas fa-file-alt"></i> Logs
                        </button>
                    </div>
                </div>
            </div>
        `;
    }).join('');
    applyOpenServiceCard();
    renderServiceUsage();
}

// Warning on the Services menu item while any service is stopped; checked every minute
function updateServicesMenuAlert(services) {
    const stopped = services.filter(service => service.status !== 'active').map(service => service.title);
    setMenuAlert('services', stopped.length ? `Stopped: ${stopped.join(', ')}` : '');
}

async function checkServicesHealth() {
    if (userRoomsLimited() || window.homeioUser?.demo) return;  // no Server menu for them (or in the public demo)
    try {
        const response = await apiFetch('service-status');
        if (response.success) updateServicesMenuAlert(response.services);
    } catch (error) {
        console.error('Service health check error:', error);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    checkServicesHealth();
    setInterval(checkServicesHealth, 10 * 1000);
});

// The server's load and drives are on the Server page (js/server.js); Services uses the same stats for its
// per-service memory and CPU and the Govee allowance
// Latest /system-stats response and the one before it, for per-service CPU % between refreshes
let systemStats = null;
let systemStatsPrevious = null;

async function loadSystemStats() {
    try {
        const response = await apiFetch('system-stats');
        if (!response.success) throw new Error(response.error || 'Failed to load server stats');
        systemStatsPrevious = systemStats;
        systemStats = response;
        renderServerStats();
        renderServiceUsage();
        renderGoveeUsage();
        renderUps();
    } catch (error) {
        console.error('Server stats error:', error);
    }
}

// Govee's daily allowance (10,000 requests): used and left today, a meter, and when it resets
function renderGoveeUsage() {
    const card = document.getElementById('govee-usage-card');
    const usage = systemStats?.govee;
    if (!card) return;
    card.hidden = !usage;
    if (!usage) return;
    const percent = Math.min(100, Math.round(usage.used / usage.limit * 100));
    document.getElementById('govee-usage-summary').textContent = `${usage.remaining.toLocaleString()} left today`;
    document.getElementById('govee-usage').innerHTML = `
        <div class="govee-usage-meter${usage.low ? ' low' : ''}"><span style="width: ${percent}%"></span></div>
        <small>${usage.used.toLocaleString()} of ${usage.limit.toLocaleString()} requests used${usage.reset
            ? ` · resets ${new Date(usage.reset * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}` : ''}${usage.low
            ? ' · <strong>running low</strong>: Govee lights wait if it runs out' : ''}</small>`;
}

// The server's UPS (shared/ups.php, NUT), on the Server page (js/server.js): on utility power or battery, charge,
// minutes left, and the last power cuts
function renderUps() {
    const card = document.getElementById('ups-card');
    const ups = systemStats?.ups;
    if (!card) return;
    const gen = systemStats?.generator;
    card.hidden = !ups && !(systemStats?.outages || []).length && !gen?.known;
    if (card.hidden) return;
    const summary = document.getElementById('ups-summary');
    const detail = document.getElementById('ups-detail');
    if (!ups) {
        summary.textContent = "Can't read the UPS";
        detail.innerHTML = '';
        return;
    }
    const when = value => new Date(value.replace(' ', 'T')).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    const length = s => s < 60 ? `${s} s` : s < 3600 ? `${Math.floor(s / 60)} min${s % 60 ? ` ${s % 60} s` : ''}` : `${Math.floor(s / 3600)} h ${Math.floor(s % 3600 / 60)} min`;
    // The battery as measured in a power cut (shared/ups.php upsWithMeasured), not the UPS's guess (it assumes a new
    // battery): time left until the server shuts down at the load now, and how the battery compares with a new one
    const measured = ups.measured;
    const left = measured ? length(measured.to_shutdown_seconds) : `${ups.runtime_minutes} min`;
    summary.textContent = ups.on_battery ? `On battery · ${ups.charge}% · ~${left} left`
        : `Power on · battery ${ups.charge}%${measured?.health !== null && measured?.health !== undefined && measured.health < 50 ? ` · worn (${measured.health}%)` : ''}`;
    const outages = (systemStats.outages || []).map(o => `<li>${when(o.started_at)}: ${o.ended_at ? length(Number(o.seconds)) : '<strong>now</strong>'}${o.lowest_charge !== null ? ` · battery to ${o.lowest_charge}%` : ''}</li>`).join('');
    // Drawn like the server's other meters (renderServerStats): the battery's charge, then the load
    const charge = Math.max(0, Math.min(100, ups.charge ?? 0));
    const level = ups.on_battery || charge < 30 ? 'high' : charge < 70 ? 'warn' : 'ok';
    detail.innerHTML = `
        <div class="server-meter">
            <div class="server-meter-label"><span>Battery${ups.on_battery ? ' (in use)' : ''}</span><strong>${charge}%</strong></div>
            <div class="server-meter-bar ${level}"><span style="width: ${charge}%"></span></div>
            <small>${escapeHtml(ups.model)} · ${measured
                ? `about ${length(measured.full_seconds)} on a full battery at this load, measured ${when(measured.at)} (the UPS guesses ${Math.round(ups.runtime_seconds * 100 / Math.max(1, ups.charge) / 60)} min)`
                : `about ${ups.runtime_minutes} min on battery at this load (the UPS's guess: not measured in a power cut yet)`}${ups.replace_battery ? ' · <strong>replace the battery</strong>' : ''}</small>
        </div>
        ${measured && measured.health !== null ? `
        <div class="server-meter">
            <div class="server-meter-label"><span>Battery health</span><strong>${measured.health}%</strong></div>
            <div class="server-meter-bar ${measured.health < 30 ? 'high' : measured.health < 60 ? 'warn' : 'ok'}"><span style="width: ${Math.min(100, measured.health)}%"></span></div>
            <small>${measured.health < 30 ? `<strong>Replace the battery</strong>: it lasts ${length(measured.full_seconds)} where a new one would last about ${length(measured.test.rated_full_seconds)} at this load. A 12 V 7 Ah sealed lead-acid (CyberPower RB1270A); the next power cut measures it again.`
                : measured.health < 60 ? 'Getting weak: plan on a new battery.' : 'Holding its charge well.'}
                ${ups.on_battery ? '' : ` Until power cuts the server off: about ${length(measured.to_shutdown_seconds)} at ${ups.charge}% now.`}</small>
        </div>` : ''}
        <div class="server-meter">
            <div class="server-meter-label"><span>Load</span><strong>${ups.load}%</strong></div>
            <div class="server-meter-bar ${ups.load >= 90 ? 'high' : ups.load >= 70 ? 'warn' : 'ok'}"><span style="width: ${Math.min(100, ups.load ?? 0)}%"></span></div>
            <small>${ups.input_voltage ? `${ups.input_voltage} V in` : ''}</small>
        </div>
        ${generatorLine(gen)}
        <small class="ups-outages">${outages ? `Recent power cuts:<ul>${outages}</ul>` : 'No power cuts recorded yet.'}</small>`;
}

// The generator's Mobile Link Wi-Fi module, from the router (shared/generator.php). Its running, exercise and alarm
// alerts come from the Mobile Link app; HomeIO alerts if the module drops off Wi-Fi.
function generatorLine(gen) {
    if (!gen?.known) return '';
    const state = !gen.fresh ? 'status unknown (the router list is out of date)'
        : gen.online ? `Wi-Fi connected${gen.signal ? ` · signal ${gen.signal} dBm` : ''}${gen.ap ? ` · ${escapeHtml(gen.ap)}` : ''}`
        : '<strong>off the network</strong>';
    return `<small class="ups-generator"><i class="fas fa-bolt"></i> Generator (Mobile Link): ${state}</small>`;
}

function formatBytes(bytes) {
    if (bytes >= 1e12) return `${(bytes / 1e12).toFixed(1)} TB`;
    if (bytes >= 1e9) return `${(bytes / 1e9).toFixed(1)} GB`;
    return `${Math.round(bytes / 1e6)} MB`;
}

function formatUptime(seconds) {
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor(seconds % 86400 / 3600);
    const minutes = Math.floor(seconds % 3600 / 60);
    if (days) return `${days} day${days === 1 ? '' : 's'} ${hours} h`;
    return hours ? `${hours} h ${minutes} min` : `${minutes} min`;
}

function renderServerStats() {
    const container = document.getElementById('server-stats');
    if (!container || !systemStats) return;
    const { cpu, memory, disk, uptime } = systemStats;

    const meter = (label, percent, detail) => {
        const level = percent >= 90 ? 'high' : percent >= 70 ? 'warn' : 'ok';
        return `
            <div class="server-meter">
                <div class="server-meter-label"><span>${label}</span><strong>${Math.round(percent)}%</strong></div>
                <div class="server-meter-bar ${level}"><span style="width: ${Math.min(100, percent)}%"></span></div>
                <small>${detail}</small>
            </div>`;
    };
    const memoryPercent = memory.total ? memory.used / memory.total * 100 : 0;
    // Every drive (system disk, camera recordings drive); an older server sends just the one
    const disks = (systemStats.disks || [{ name: 'Disk', ...disk }])
        .map(d => ({ ...d, percent: d.total ? d.used / d.total * 100 : 0 }));

    const summary = document.getElementById('server-summary');
    if (summary) {
        const diskSummary = disks.map(d => `${disks.length > 1 ? d.name.replace(/ disk$/, '') : 'Disk'} ${Math.round(d.percent)}%`).join(' · ');
        summary.textContent = `CPU ${Math.round(cpu.percent)}% · Mem ${Math.round(memoryPercent)}% · ${diskSummary} · Up ${formatUptime(uptime)}`;
    }

    container.innerHTML = `
        <div class="server-meters">
            ${meter('CPU', cpu.percent, `Load ${cpu.load.map(l => l.toFixed(2)).join(' · ')} on ${cpu.cores} core${cpu.cores === 1 ? '' : 's'}`)}
            ${meter('Memory', memoryPercent, `${formatBytes(memory.used)} of ${formatBytes(memory.total)}${memory.swap_used > 0 ? ` · swap ${formatBytes(memory.swap_used)}` : ''}`)}
            ${disks.map(d => meter(d.name, d.percent, `${formatBytes(d.used)} of ${formatBytes(d.total)} · ${formatBytes(d.total - d.used)} free`)).join('')}
        </div>`;
}

// "7 MB · 18% CPU" under each service; CPU needs two samples, so it fills in on the second refresh
function renderServiceUsage() {
    if (!systemStats) return;
    const elapsed = systemStatsPrevious ? systemStats.sampled - systemStatsPrevious.sampled : 0;
    document.querySelectorAll('[data-service-usage]').forEach(element => {
        const name = element.dataset.serviceUsage;
        const now = systemStats.services[name];
        if (!now || now.memory === null) {
            element.textContent = '';
            return;
        }
        const before = systemStatsPrevious && systemStatsPrevious.services[name];
        let cpu = 'CPU measuring…';
        if (before && elapsed > 0 && now.cpu_nsec !== null && before.cpu_nsec !== null) {
            const percent = Math.max(0, (now.cpu_nsec - before.cpu_nsec) / 1e9 / elapsed * 100);
            cpu = `${percent < 1 ? percent.toFixed(1) : Math.round(percent)}% CPU`;
            element.classList.toggle('busy', percent >= 10);
        }
        element.innerHTML = `<i class="fas fa-memory"></i> ${formatBytes(now.memory)} · <i class="fas fa-microchip"></i> ${cpu}`;
    });
}

async function rebootHost() {
    if (!confirm('Restart the Linux server? HomeIO will be unavailable for a minute or two.')) return;
    try {
        const response = await apiFetch('reboot-host', { method: 'POST' });
        if (!response.success) {
            throw new Error(response.error || 'Failed to restart server');
        }
        const status = document.getElementById('server-security') || document.getElementById('services-list');
        if (status) {
            status.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Server restarting. This page will reload when it is back...</div>';
        }
        // Wait for the host to go down, then poll until the app answers again
        setTimeout(function poll() {
            fetch(window.location.href, { cache: 'no-store' })
                .then(r => r.ok ? window.location.reload() : setTimeout(poll, 5000))
                .catch(() => setTimeout(poll, 5000));
        }, 20000);
    } catch (error) {
        console.error('Error:', error);
        showError(error.message);
    }
}

// Settings shown as the phone's settings tab and as the desktop sidebar
// Menu items in groups (a heading on the phone Configuration tab and the expanded sidebar, a divider
// when the sidebar is collapsed). admin: left out for users who aren't administrators. rooms: kept for a user who
// sees only some rooms (Users > Rooms), who gets nothing else: the rest shows the whole house. tabBar: opened from a button in
// the phone tab bar instead, so left off the phone Configuration tab (the desktop sidebar keeps it).
const SETTINGS_GROUPS = { home: 'Home', climate: 'Climate', system: 'System', account: '' };
const SETTINGS_ITEMS = [
    { group: 'home', icon: 'fa-list', label: 'Devices', action: 'showDefaultRoomDevices()' },
    { group: 'home', icon: 'fa-home', label: 'Rooms', action: 'showRoomManagement()' },
    { group: 'home', icon: 'fa-layer-group', label: 'Groups', action: 'showGroupManagement()' },
    { group: 'home', icon: 'fa-gamepad', label: 'Remotes', action: 'showRemoteManagement()' },
    { group: 'home', icon: 'fa-video', label: 'Cameras', action: 'showCameras()', tabBar: true, rooms: true, page: 'cameras' },
    { group: 'home', icon: 'fa-clock', label: 'Automations', action: 'showScheduleManager()' },
    { group: 'home', icon: 'fa-bolt', label: 'Electricity', action: 'showElectricitySettings()' },
    { group: 'climate', icon: 'fa-map', label: 'House Map', action: 'showHouseMap()', tabBar: true, page: 'map' },
    { group: 'climate', icon: 'fa-cloud-sun', label: 'Weather', action: 'showWeather()', rooms: true },
    { group: 'climate', icon: 'fa-temperature-half', label: 'Sensors', action: 'showSensors()', alert: 'sensors' },  // Sensor Data and Sensors tabs
    { group: 'system', icon: 'fa-clock-rotate-left', label: 'Activity', action: 'showActivity()' },
    { group: 'system', icon: 'fa-server', label: 'Server', action: 'showServerPage()', alert: 'services' },  // Server and Services tabs
    { group: 'system', icon: 'fa-network-wired', label: 'Network', action: 'showNetwork()', admin: true },  // Clients and Threats tabs
    { group: 'system', icon: 'fa-bell', label: 'Notifications', action: 'showNotificationLog()', admin: true },  // js/notifications.js
    { group: 'system', icon: 'fa-users', label: 'Users', action: 'showUserManagement()', admin: true },
    { group: 'account', icon: 'fa-user-shield', label: 'Account', action: 'showAccount()', rooms: true },  // two-factor (js/account.js)
    // The public demo (a made-up home, shared/demo.php), in a new tab
    { group: 'account', icon: 'fa-flask', label: 'Demo', action: 'openDemo()', rooms: true },
    { group: 'account', icon: 'fa-right-from-bracket', label: 'Logout', action: 'signOut()', rooms: true }
];

// A user who sees only some rooms (Users > a user > Rooms; the server sends only those rooms' devices)
function userRoomsLimited() {
    return Array.isArray(window.homeioUser?.rooms);
}

// A page hidden from this user (Users > a user > Pages: 'cameras', 'map'; the server refuses it too)
function userPageHidden(page) {
    if (window.homeioUser?.demo && (page === 'cameras' || page === 'map-cameras')) return true;  // the public demo has no cameras
    return (window.homeioUser?.hidden_pages || []).includes(page);
}

// Menu items the public demo leaves out (shared/demo.php): the server, the network, sign-in methods, remotes, cameras
const DEMO_HIDDEN_ITEMS = ['Server', 'Network', 'Account', 'Remotes', 'Cameras', 'Demo'];

function visibleSettingsItems() {
    const isAdmin = !!(window.homeioUser && window.homeioUser.is_admin);
    const items = SETTINGS_ITEMS.filter(item => (!item.page || !userPageHidden(item.page))
        && !(window.homeioUser?.demo && DEMO_HIDDEN_ITEMS.includes(item.label)));
    if (userRoomsLimited()) return items.filter(item => item.rooms);
    return items.filter(item => !item.admin || isAdmin);
}

// Calls render(items, groupKey, title) per group, in order, and joins the results
function settingsByGroup(render) {
    const items = visibleSettingsItems();
    return Object.entries(SETTINGS_GROUPS)
        .map(([key, title]) => [key, title, items.filter(item => item.group === key)])
        .filter(([, , list]) => list.length)
        .map(([key, title, list]) => render(list, key, title))
        .join('');
}

// Warning triangles after menu labels (e.g. Sensors when one stops reporting), by alert name: tooltip text or ''
const menuAlerts = {};

function menuAlertHtml(item) {
    if (!item.alert) return '';
    const alert = menuAlerts[item.alert] || '';
    return `<i class="fas fa-triangle-exclamation menu-alert" data-menu-alert="${item.alert}" title="${escapeHtml(alert)}" ${alert ? '' : 'hidden'}></i>`;
}

// Show or clear an alert on every copy of its menu item (sidebar and the phone Configuration tab)
function setMenuAlert(name, message) {
    menuAlerts[name] = message || '';
    document.querySelectorAll(`[data-menu-alert="${name}"]`).forEach(icon => {
        icon.hidden = !message;
        icon.title = message || '';
    });
}

function generateConfigContent(active = false) {
    return `<div class="tab-content ${active ? 'active' : ''}" data-room="config">
        <h2 class="room-header">
            <span><i class="fas fa-cog"></i> Configuration</span>
        </h2>
        <div class="config-content">
            ${settingsByGroup((items, key, title) => !items.some(item => !item.tabBar) ? '' : `
            ${title ? `<div class="config-group-title">${title}</div>` : '<div class="config-group-title config-group-gap"></div>'}
            ${items.filter(item => !item.tabBar).map(item => `
            <button class="config-button" data-onclick="${item.action}">
                <i class="fas fa-xl ${item.icon}"></i>
                <span>${item.label}${menuAlertHtml(item)}</span>
            </button>`).join('')}`)}
        </div>
    </div>`;
}

// Keep --tabbar-height equal to the phone room bar's real height, so pages end exactly above it
(function trackTabBarHeight() {
    const update = () => {
        const bar = document.getElementById('tabs');
        if (bar && bar.offsetHeight) {
            document.documentElement.style.setProperty('--tabbar-height', bar.offsetHeight + 'px');
        }
    };
    document.addEventListener('DOMContentLoaded', () => {
        update();
        const bar = document.getElementById('tabs');
        if (bar && window.ResizeObserver) new ResizeObserver(update).observe(bar);
    });
    window.addEventListener('resize', update);
})();

// Desktop sidebar shows icons only until expanded; the choice is remembered per browser
const SIDEBAR_EXPANDED_KEY = 'homeio-sidebar-expanded';
try {
    document.documentElement.classList.toggle('sidebar-expanded', localStorage.getItem(SIDEBAR_EXPANDED_KEY) === '1');
} catch (e) { /* collapsed by default */ }

function toggleDesktopSidebar() {
    const expanded = document.documentElement.classList.toggle('sidebar-expanded');
    try { localStorage.setItem(SIDEBAR_EXPANDED_KEY, expanded ? '1' : '0'); } catch (e) { /* not remembered */ }
}

function generateDesktopSidebar() {
    return `<button class="desktop-sidebar-item desktop-sidebar-toggle" data-onclick="toggleDesktopSidebar()" title="Show or hide labels">
            <i class="fas fa-bars"></i>
            <span>HomeIO</span>
        </button>
        ${settingsByGroup((items, key, title) => `
        ${key !== 'account' ? `<div class="desktop-sidebar-group">${title}</div>` : ''}
        ${items.map(item => `
        <button class="desktop-sidebar-item" data-onclick="${item.action}" title="${item.label}">
            <i class="fas ${item.icon}"></i>
            <span>${item.label}</span>${menuAlertHtml(item)}
        </button>`).join('')}`)}`;
}

// Menu actions that leave the page (data-onclick handlers can't reach window or location: js/actions.js)
function openDemo() {
    window.open('/homeio-demo/', '_blank', 'noopener');
}

function signOut() {
    window.location.href = 'logout.php';
}

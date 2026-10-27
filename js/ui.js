// js/ui.js

function showError(message) {
    const errorElement = document.getElementById('error-message');
    errorElement.textContent = `Error: ${message}`;
    errorElement.style.display = 'block';
}

// One clickable reading per sensor in a room header; used on load and by the auto-update
function roomTempHtml(thermometers) {
    return thermometers.map(therm => {
        const displayName = therm.display_name || therm.name || 'Unknown Sensor';
        return `<span class="room-temp-info" 
                     data-mac="${escapeHtml(therm.mac)}" data-name="${escapeHtml(displayName)}"
                     onclick="showTempHistory(this.dataset.mac, this.dataset.name)"
                     title="${escapeHtml(displayName)}"
                     style="cursor: pointer; margin-left: 10px;">
            ${therm.temp}°F ${therm.humidity}%
        </span>`;
    }).join('');
}

async function createTabs() {
    const tabsContainer = document.getElementById('tabs');
    const tabContents = document.getElementById('tab-contents');
    
    let tabsHtml = '';
    let contentsHtml = '';
    
    const savedTab = localStorage.getItem('selectedTab');
    
    for (const room of rooms) {
        if (room.id !== 1) {
            let tempInfo = '';
            try {
                const response = await apiFetch(`room-temperature?room=${room.id}`);
                const data = await response;
                if (data.success && data.thermometers) {
                    tempInfo = roomTempHtml(data.thermometers);
                }
            } catch (error) {
                console.error('Error fetching temperature:', error);
            }
            
            // Use icon from database with fallback
            const room_icon = room.icon || 'fa-house';

            tabsHtml += `
                <button class="tab ${savedTab && savedTab === room.id.toString() ? 'active' : ''}" data-room="${room.id}">
                    <i class="fa-solid fa-xl ${room_icon}"></i>
                </button>`;
                
            contentsHtml += `
                <div class="tab-content ${savedTab && savedTab === room.id.toString() ? 'active' : ''}" data-room="${room.id}">
                    <h2 class="room-header">
                        <span><i class="fa-solid ${room_icon}"></i> ${room.room_name}</span>
                        <span class="room-header-right">
                            ${tempInfo ? `<span class="room-temp-info">${tempInfo}</span>` : ''}
                            ${windowIndicatorHtml()}
                        </span>
                    </h2>
                    <div class="device-grid" id="room-${room.id}-devices"></div>
                </div>`;
        }
    }
    
    // Keep the config tab for mobile view only
    tabsHtml += `
        <button class="tab ${!savedTab ? 'active' : ''}" data-room="config">
            <i class="fas fa-xl fa-cog"></i>
        </button>`;

    contentsHtml += generateConfigContent();
    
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
    
    document.querySelectorAll('.tab').forEach(tab => {
        tab.addEventListener('click', () => switchTab(tab.dataset.room));
    });

    if (savedTab) {
        //console.log(`[${new Date().toLocaleTimeString()}] Loading saved tab: ${savedTab}`);
        switchTab(savedTab);
    }
}

function switchTab(roomId) {
    //console.log(`[${new Date().toLocaleTimeString()}] Saving selected tab: ${roomId}`);
    if (roomId !== 'config') {
        //console.log(`[${new Date().toLocaleTimeString()}] Saving selected tab: ${roomId}`);
        localStorage.setItem('selectedTab', roomId);
    }
    
    document.querySelectorAll('.tab').forEach(tab => {
        tab.classList.toggle('active', tab.dataset.room === roomId);
    });
    document.querySelectorAll('.tab-content').forEach(content => {
        content.classList.toggle('active', content.dataset.room === roomId);
    });

}

function showDefaultRoomDevices() {
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3>All Devices</h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="device-grid" id="all-devices-list">
                    <!-- Device cards will be inserted here -->
                </div>
            </div>
        </div>
    `;
    document.body.appendChild(popup);

    loadAllDevices();
}

async function loadAllDevices() {
    try {
        const response = await apiFetch('all-devices');
        const data = await response;
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to load devices');
        }

        const deviceGrid = document.getElementById('all-devices-list');
        deviceGrid.innerHTML = data.devices.map(device => {
            return createDeviceCard(device);
        }).join('');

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

async function showServicesManagement() {
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-server"></i> System Services</h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="services-container" id="services-list">
                    <div class="loading-state">
                        <i class="fas fa-spinner fa-spin"></i> Loading services...
                    </div>
                </div>
            </div>
        </div>
    `;
    document.body.appendChild(popup);

    // Fetch service statuses using the API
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

async function showServiceLogs(serviceName) {
    try {
        // Create popup to display logs
        const popup = document.createElement('div');
        popup.className = 'popup-overlay';
        popup.innerHTML = `
            <div class="popup-container">
                <div class="popup-header">
                    <h3><i class="fas fa-file-alt"></i> Logs for ${serviceName}</h3>
                    <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <div class="popup-content popup-log-content">
                    <div class="logs-container">
                        
                        <pre id="service-logs" class="service-logs"></pre>
                    </div>
                    <div class="logs-actions">
                        <button onclick="refreshServiceLogs('${serviceName}')" class="refresh-logs-btn">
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

async function controlService(serviceName, action) {
    try {
        const response = await apiFetch('control-service', {
            method: 'POST',
            body: JSON.stringify({ service: serviceName, action })
        });

        if (!response.success) {
            throw new Error(response.error || 'Failed to control service');
        }

        // Instead of creating a new popup, refresh the services list in the existing popup
        const servicesList = document.getElementById('services-list');
        if (servicesList) {
            servicesList.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading services...</div>';
            
            // Fetch updated service statuses
            const updatedResponse = await apiFetch('service-status');
            if (!updatedResponse.success) {
                throw new Error(updatedResponse.error || 'Failed to load service status');
            }
            
            // Update the existing services list with new data
            updateServicesList(servicesList, updatedResponse.services);
        }
    } catch (error) {
        console.error('Error:', error);
        showError(error.message);
    }
}

// Add a new helper function to update the services list
function updateServicesList(servicesList, services) {
    servicesList.innerHTML = services.map(service => {
        const statusClass = service.status === 'active' ? 'status-active' : 
                            service.status === 'inactive' ? 'status-inactive' : 'status-other';
        
        return `
            <div class="service-card">
                <div class="service-header">
                    <div class="service-title">
                        ${service.title}
                    </div>
                    <span class="status-badge ${statusClass}">
                        ${service.status === 'active' ? 
                          '<i class="fas fa-check-circle"></i> Running' : 
                          '<i class="fas fa-times-circle"></i> Stopped'}
                    </span>
                </div>
                
                <div class="service-actions">
                    <button onclick="controlService('${service.name}', 'start')" 
                            class="service-btn start-btn" 
                            ${service.status === 'active' ? 'disabled' : ''}>
                        <i class="fas fa-play"></i> Start
                    </button>
                    <button onclick="controlService('${service.name}', 'stop')" 
                            class="service-btn stop-btn" 
                            ${service.status !== 'active' ? 'disabled' : ''}>
                        <i class="fas fa-stop"></i> Stop
                    </button>
                    <button onclick="controlService('${service.name}', 'restart')" 
                            class="service-btn restart-btn">
                        <i class="fas fa-redo"></i> Restart
                    </button>
                    <button onclick="showServiceLogs('${service.name}')" 
                            class="service-btn logs-btn">
                        <i class="fas fa-file-alt"></i> Logs
                    </button>
                </div>
            </div>
        `;
    }).join('') + `
            <div class="service-card">
                <div class="service-header">
                    <div class="service-title">
                        Linux Server
                    </div>
                </div>
                <div class="service-actions">
                    <button onclick="rebootHost()" class="service-btn stop-btn">
                        <i class="fas fa-power-off"></i> Restart Server
                    </button>
                </div>
            </div>
        `;
}

async function rebootHost() {
    if (!confirm('Restart the Linux server? HomeIO will be unavailable for a minute or two.')) return;
    try {
        const response = await apiFetch('reboot-host', { method: 'POST' });
        if (!response.success) {
            throw new Error(response.error || 'Failed to restart server');
        }
        const servicesList = document.getElementById('services-list');
        if (servicesList) {
            servicesList.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Server restarting. This page will reload when it is back...</div>';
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
const SETTINGS_ITEMS = [
    { icon: 'fa-list', label: 'Devices', action: 'showDefaultRoomDevices()' },
    { icon: 'fa-object-group', label: 'Groups', action: 'showGroupManagement()' },
    { icon: 'fa-home', label: 'Rooms', action: 'showRoomManagement()' },
    { icon: 'fa-temperature-half', label: 'Temperature & Humidity', action: 'showAllTempHistory()' },
    { icon: 'fa-cloud-sun', label: 'Weather', action: 'showWeather()' },
    { icon: 'fa-temperature-half', label: 'Sensors', action: 'showThermometerManagement()' },
    { icon: 'fa-gamepad', label: 'Remotes', action: 'showRemoteManagement()' },
    { icon: 'fa-gears', label: 'Services', action: 'showServicesManagement()' },
    { icon: 'fa-user', label: 'Users', action: 'showUserManagement()' },
    { icon: 'fa-shield-halved', label: 'Login History', action: 'showLoginHistory()' },
    { icon: 'fa-right-from-bracket', label: 'Logout', action: "window.location.href='logout.php'" }
];

function generateConfigContent() {
    return `<div class="tab-content" data-room="config">
        <h2 class="room-header">
            <span><i class="fas fa-cog"></i> Configuration</span>
        </h2>
        <div class="config-content">
            ${SETTINGS_ITEMS.map(item => `
            <button class="config-button" onclick="${item.action}">
                <i class="fas fa-xl ${item.icon}"></i>
                <span>${item.label}</span>
            </button>`).join('')}
        </div>
    </div>`;
}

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
    return `<button class="desktop-sidebar-item desktop-sidebar-toggle" onclick="toggleDesktopSidebar()" title="Show or hide labels">
            <i class="fas fa-bars"></i>
            <span>HomeIO</span>
        </button>
        ${SETTINGS_ITEMS.map(item => `
        <button class="desktop-sidebar-item" onclick="${item.action}" title="${item.label}">
            <i class="fas ${item.icon}"></i>
            <span>${item.label}</span>
        </button>`).join('')}`;
}
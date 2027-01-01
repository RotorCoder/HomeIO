// js/api-secure.js

async function apiFetch(url, options = {}) {
    try {
        // Original functionality
        const defaultOptions = {
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            }
        };
        
        const mergedOptions = {
            ...defaultOptions,
            ...options,
            headers: {
                ...defaultOptions.headers,
                ...(options.headers || {})
            }
        };
        
        // Remove any API key from the headers
        if (mergedOptions.headers['X-API-Key']) {
            delete mergedOptions.headers['X-API-Key'];
        }
        
        // Construct the proxy URL
        // Relative to the page, so a copy under another path (the demo, /homeio-demo/) uses its own proxy
        const proxyUrl = new URL(`api-proxy.php?endpoint=${encodeURIComponent(url)}`, document.baseURI).href;
        
        // Execute the fetch with timeout
        const controller = new AbortController();
        // 10 seconds, or options.timeout (ms) for a request known to take longer (e.g. a Zigbee map scan)
        const timeoutId = setTimeout(() => controller.abort(), options.timeout || 10000);
        
        mergedOptions.signal = controller.signal;
        
        const response = await fetch(proxyUrl, mergedOptions);
        clearTimeout(timeoutId);
        
        // Check for non-JSON response
        const contentType = response.headers.get('content-type');
        if (!contentType || !contentType.includes('application/json')) {
            const textResponse = await response.text();
            console.error('Non-JSON response:', textResponse);
            
            throw new Error('API returned non-JSON response: ' + 
                (textResponse.length > 100 ? textResponse.substring(0, 100) + '...' : textResponse));
        }
        
        const data = await response.json();
        
        // An admin change needs a second factor proven in the last few minutes (auth.php step-up MFA): ask for it
        // (js/reauth.js), then send the same request once more
        if (response.status === 403 && (data?.reauth || data?.mfa_setup) && !options.reauthed && typeof reauthHandle === 'function') {
            if (await reauthHandle(data)) return apiFetch(url, { ...options, reauthed: true });
            throw new Error(data.mfa_setup ? data.error : 'Not done: you didn\'t confirm it\'s you');
        }

        // Check for authentication error (new code)
        if (!response.ok && (response.status === 401 || (data && data.error && data.error.includes('Authentication')))) {
            console.log('Session may have expired, attempting to refresh...');
            
            // Attempt to refresh the session
            const refreshed = await refreshSession();
            if (refreshed) {
                // Retry the original request if session refresh was successful
                return apiFetch(url, options);
            }
        }
        
        // Check for API error
        if (!response.ok) {
            throw new Error(data.error || `HTTP error ${response.status}`);
        }
        
        return data;
    } catch (error) {
        console.error('Fetch Error for URL:', url, error);
        
        // Format error message based on error type
        let errorMessage = error.message || 'Unknown error';
        
        if (error.name === 'AbortError') {
            errorMessage = 'Request timed out';
        } else if (error instanceof SyntaxError) {
            errorMessage = 'Invalid JSON response';
        }
        
        // Return a standardized error object
        return {
            success: false,
            error: errorMessage,
            url: url,
            isApiError: true
        };
    }
}

async function refreshSession() {
    // The server restores the session from the remember-me cookie if it can
    try {
        const response = await fetch('verify-session.php', {
            method: 'POST',
            credentials: 'same-origin'
        });
        const data = await response.json();
        if (data.success) {
            return true;
        }
    } catch (error) {
        console.error('Session refresh error:', error);
    }

    window.location.href = 'login.php';
    return false;
}

// Data index.php put in the page for the first view (its page-start), used once each; later calls ask the API
function takePageStart(key) {
    const value = window.homeioStart?.[key];
    if (value === undefined) return null;
    delete window.homeioStart[key];
    return value;
}

async function fetchRooms() {
    try {
        const startRooms = takePageStart('rooms');
        const data = startRooms ? { success: true, rooms: startRooms } : await apiFetch('rooms');
        
        // Check for API error response
        if (data.isApiError) {
            throw new Error(data.error || 'Failed to fetch rooms');
        }
        
        if (!data.success) {
            throw new Error(data.error || 'Failed to fetch rooms');
        }
        
        rooms = data.rooms;
        await createTabs();
    } catch (error) {
        console.error('Error fetching rooms:', error);
        showError('Failed to load rooms: ' + error.message);
        throw error;
    }
}

async function loadInitialData() {
    try {
        const response = await apiFetch('all-devices');
        
        // Check for API error response
        if (response.isApiError) {
            throw new Error(response.error || 'Failed to load devices');
        }
        
        if (!response.success) {
            throw new Error(response.error || 'Failed to load devices');
        }
        
        handleDevicesUpdate(response.devices);
        document.getElementById('error-message').style.display = 'none';
    } catch (error) {
        console.error('Initial data load error:', error);
        showError(error.message);
        throw error;
    }
}

// A change to a device shown as offline is sent all the same (it may be back without HomeIO having seen it yet) and kept
// until it's back (shared/device_resume.php). Call before sending; call what it returns once sent: if the device is
// still offline a few seconds on, that's said.
const OFFLINE_ANSWER_MS = 7000;
function offlineCommandCheck(id) {
    const state = deviceStates.get(id);
    if (!state || state.online) return () => {};  // only one known to be offline
    const name = document.getElementById(`device-${id}`)?.querySelector('h3')?.textContent.trim() || 'The device';
    return () => setTimeout(() => {
        if (deviceStates.get(id)?.online) return;
        showPageNote(`${name} is offline. Your change is saved for when it's back.`);
    }, OFFLINE_ANSWER_MS);
}

// A short note at the bottom of the screen that goes away by itself
function showPageNote(message) {
    document.getElementById('page-note')?.remove();
    const note = document.createElement('div');
    note.id = 'page-note';
    note.setAttribute('role', 'status');
    note.textContent = message;
    note.addEventListener('click', () => note.remove());
    document.body.appendChild(note);
    setTimeout(() => note.remove(), 6000);
}

async function sendCommand(type, id, command, value) {
    // Escape the id to handle special characters like colons
    const escapedId = CSS.escape(id);
    
    // Look for the device in both the main UI and the All Devices popup
    const deviceElements = document.querySelectorAll(`#device-${escapedId}`);
    if (deviceElements.length === 0) return;

    // Store previous state
    const previousState = {...deviceStates.get(id)};
    const check = offlineCommandCheck(id);
    
    // Optimistically update UI with new state. Auto (thermostat mode) leaves the power state to the plug's sensor;
    // anything else leaves Auto.
    const climate = typeof plugClimates !== 'undefined' ? plugClimates[id] : null;
    const previousAuto = climate?.auto;
    const previousResume = climate?.resume;
    if (climate) climate.auto = command === 'auto';
    if (climate && command === 'turn' && !previousState.online) climate.resume = value;
    const newState = command === 'auto' ? { ...previousState } : command === 'brightness' ?
        { ...previousState, preferredPowerState: 'on', preferredBrightness: value } :
        { ...previousState, preferredPowerState: value };
        
    if (previousState.online === false || previousState.online === 0) newState.waiting = true;

    // Update UI immediately
    deviceStates.set(id, newState);
    
    // Update all instances of this device card (both in main UI and in popup)
    deviceElements.forEach(element => {
        updateDeviceUI(id, newState, element);
    });
    
    try {
        const response = await apiFetch('queue-command', {
            method: 'POST',
            body: JSON.stringify({
                type,
                id,
                command,
                value
            })
        });

        // Check for API error response
        if (response.isApiError) {
            throw new Error(response.error || 'API communication error');
        }

        if (!response.success) {
            throw new Error(response.error || 'Failed to update device state preferences');
        }

        check();

        // Keep the successful state
        deviceStates.set(id, newState);
        
        // Update all instances again (for consistency)
        deviceElements.forEach(element => {
            updateDeviceUI(id, newState, element);
        });

    } catch (error) {
        console.error('Command error:', error);
        // Revert to previous state on error
        deviceStates.set(id, previousState);
        if (climate) Object.assign(climate, { auto: previousAuto, resume: previousResume });
        
        // Revert UI on error
        deviceElements.forEach(element => {
            updateDeviceUI(id, previousState, element);
        });
        
        showError('Failed to send command: ' + error.message);
    }
}

let updateTimer = null;
let dashboardVersion = null;
let checkingForUpdates = false;

// Changes are pushed to the page as they happen (startLiveEvents). Only while that isn't connected does the page
// check for itself, every half second; the full refresh only runs when something changed.
function startAutoUpdate() {
    if (updateTimer) {
        clearInterval(updateTimer);
    }
    updateTimer = setInterval(() => { if (!liveEventsOpen()) checkForUpdates(); }, 500);
    startLiveEvents();
}

// Live updates: a WebSocket (scripts/events_ws.py) sending what scripts/event_hub.php publishes: the dashboard
// ({topic: 'dashboard', body: {version, update}}) and power readings ('power') each time they change, and the latest
// of each on connecting. Reconnects after a drop (sooner when the page comes back into view); polling covers the gap.
let liveSocket = null;
let liveRetryMs = 1000;
let liveRetryTimer = null;
// Rooms changed (api ROOM_LAYOUT_ROUTES, my-rooms.php): redraw the room tabs. The hub repeats each topic's last
// message to a page that connects, so ones from before this page loaded are skipped.
const PAGE_LOADED_AT = window.homeioUser?.page_time || Date.now() / 1000;  // the server's clock, like the messages'
let roomsRedrawTimer = null;

function redrawRoomsSoon() {
    clearTimeout(roomsRedrawTimer);
    roomsRedrawTimer = setTimeout(async () => {
        try {
            await fetchRooms();
            await loadInitialData();
        } catch (e) { /* shown by fetchRooms */ }
    }, 300);
}

const liveHandlers = {
    rooms: body => {
        if ((body?.at || 0) > PAGE_LOADED_AT) redrawRoomsSoon();
    },
    'my-rooms': body => {
        if ((body?.at || 0) <= PAGE_LOADED_AT || body.user !== window.homeioUser?.username || window.homeioUser?.viewing_as_by) return;
        window.homeioUser.hidden_rooms = body.hidden_rooms || [];
        redrawRoomsSoon();
    },
    dashboard: body => {
        if (body.version === dashboardVersion) return;
        dashboardVersion = body.version;
        applyDashboardUpdate(body.update);
        if (typeof houseMapLiveChange === 'function') houseMapLiveChange();
    }
};

function liveEventsOpen() {
    return liveSocket?.readyState === WebSocket.OPEN;
}

function startLiveEvents() {
    if (liveSocket || typeof WebSocket === 'undefined') return;
    clearTimeout(liveRetryTimer);
    const base = location.pathname.replace(/[^/]*$/, '');
    const socket = new WebSocket(`${location.protocol === 'https:' ? 'wss' : 'ws'}://${location.host}${base}events-ws`);
    liveSocket = socket;
    socket.addEventListener('open', () => { liveRetryMs = 1000; });
    socket.addEventListener('message', event => {
        try {
            const message = JSON.parse(event.data);
            liveHandlers[message.topic]?.(message.body);
        } catch (error) {
            console.error('Live update error:', error);
        }
    });
    socket.addEventListener('close', async event => {
        if (liveSocket !== socket) return;
        liveSocket = null;
        // Not logged in: the session may only need restoring from "remember me" (verify-session.php does that)
        if (event.code === 4401) {
            try { await fetch('verify-session.php', { credentials: 'same-origin' }); } catch (e) { /* retried below */ }
        }
        if (!document.hidden) checkForUpdates();  // catch up while reconnecting
        liveRetryTimer = setTimeout(startLiveEvents, liveRetryMs);
        liveRetryMs = Math.min(liveRetryMs * 2, 30000);
    });
}

async function checkForUpdates() {
    if (document.hidden || checkingForUpdates) return;
    checkingForUpdates = true;
    try {
        const response = await apiFetch('dashboard-version');
        if (response.success && response.version !== dashboardVersion) {
            dashboardVersion = response.version;
            await autoUpdate();
        }
    } catch (error) {
        console.error('Update check error:', error);
    } finally {
        checkingForUpdates = false;
    }
}

// Catch up straight away when the tab or phone screen comes back (a phone may have dropped the live connection)
document.addEventListener('visibilitychange', () => {
    if (document.hidden) return;
    if (!liveEventsOpen()) {
        checkForUpdates();
        if (!liveSocket && updateTimer) {
            liveRetryMs = 1000;
            startLiveEvents();
        }
    }
});

async function autoUpdate() {
    try {
        // Devices, rooms and room temperatures in one request
        const update = await apiFetch('dashboard-update');
        if (update.isApiError || !update.success) {
            console.error('Auto-update error:', update.error || 'Unknown error');
            return;
        }
        applyDashboardUpdate(update);
    } catch (error) {
        console.error('Auto-update error:', error);
    }
}

// Draws a dashboard-update (fetched, or pushed by the live connection)
function applyDashboardUpdate(update) {
    try {
        if (setComfortZones(update.comfort_zones)) comfortZonesChanged();  // js/zone-settings.js
        setThermostats(update.thermostats);
        setCameras(update.cameras);
        if (typeof setLaundry === 'function') setLaundry(update.laundry);
        if (typeof setFridgeCard === 'function') setFridgeCard(update.fridge);
        if (typeof setSceneCards === 'function') setSceneCards(update.scene_cards);
        setDeviceTimers(update.timers, update.climates, update.card_sensors);
        handleDevicesUpdate(update.devices);
        renderAllDevices(update.devices);
        if (typeof houseMapDevicesChanged === 'function') houseMapDevicesChanged(update.devices);
        rooms = update.rooms;

        for (const room of rooms) {
            if (room.id === 1) continue;
            // The outer .room-temp-info in the header holds one reading per sensor; it empties when the room's
            // sensors are hidden or moved
            const thermometers = update.room_temperatures[room.id] || [];
            // Its own tab's header, or its section's on another room's tab
            const tempElement = document.querySelector(`:is(.tab-content, .room-section)[data-room="${room.id}"] > .room-header .room-temp-info`);
            if (tempElement) {
                tempElement.innerHTML = roomTempHtml(thermometers);
            }
        }
    } catch (error) {
        console.error('Auto-update error:', error);
    }
}

// Initialize auto-update when page loads, with a short delay
document.addEventListener('DOMContentLoaded', () => {
    // Start auto-update after a 3 second delay to allow initial load to complete
    setTimeout(startAutoUpdate, 3000);
});

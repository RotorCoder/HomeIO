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
        const proxyUrl = `https://${window.location.host}/homeio/api-proxy.php?endpoint=${encodeURIComponent(url)}`;
        
        // Execute the fetch with timeout
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 10000); // 10 second timeout
        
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

async function fetchRooms() {
    try {
        const data = await apiFetch('rooms');
        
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

async function sendCommand(type, id, command, value) {
    // Escape the id to handle special characters like colons
    const escapedId = CSS.escape(id);
    
    // Look for the device in both the main UI and the All Devices popup
    const deviceElements = document.querySelectorAll(`#device-${escapedId}`);
    if (deviceElements.length === 0) return;

    // Store previous state
    const previousState = {...deviceStates.get(id)};
    
    // Optimistically update UI with new state. Auto (thermostat mode) leaves the power state to the plug's sensor;
    // anything else leaves Auto.
    const climate = typeof plugClimates !== 'undefined' ? plugClimates[id] : null;
    const previousAuto = climate?.auto;
    if (climate) climate.auto = command === 'auto';
    const newState = command === 'auto' ? { ...previousState } : command === 'brightness' ?
        { ...previousState, preferredPowerState: 'on', preferredBrightness: value, online: true } :
        { ...previousState, preferredPowerState: value, online: true };
        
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
        if (climate) climate.auto = previousAuto;
        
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

// Check for changes every second while the page is visible; the full refresh only runs when something changed
function startAutoUpdate() {
    if (updateTimer) {
        clearInterval(updateTimer);
    }
    updateTimer = setInterval(checkForUpdates, 500);  // a cheap version check: changes show within half a second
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

// Catch up straight away when the tab or phone screen comes back
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) checkForUpdates();
});

async function autoUpdate() {
    try {
        // Devices, rooms and room temperatures in one request
        const update = await apiFetch('dashboard-update');
        if (update.isApiError || !update.success) {
            console.error('Auto-update error:', update.error || 'Unknown error');
            return;
        }

        setThermostats(update.thermostats);
        setCameras(update.cameras);
        if (typeof setLaundry === 'function') setLaundry(update.laundry);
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
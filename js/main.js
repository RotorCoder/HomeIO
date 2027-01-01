// js/main.js

let deviceStates = new Map();
let rooms = [];

async function loadInitialData() {
    try {
        const start = typeof takePageStart === 'function' ? takePageStart('all_devices') : null;
        const response = start ? { success: true, ...start } : await apiFetch('all-devices');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load devices');
        }
        window.apiResponse = response;  // Store the full response
        setThermostats(response.thermostats);
        setCameras(response.cameras);
        if (typeof setLaundry === 'function') setLaundry(response.laundry);
        if (typeof setFridgeCard === 'function') setFridgeCard(response.fridge);
        if (typeof setSceneCards === 'function') setSceneCards(response.scene_cards);
        setDeviceTimers(response.timers, response.climates, response.card_sensors);
        handleDevicesUpdate(response.devices);
        document.getElementById('error-message').style.display = 'none';
    } catch (error) {
        console.error('Initial data load error:', error);
        showError(error.message);
        throw error;
    }
}

async function initialize() {
    try {
        await fetchRooms();
        await loadInitialData();
        startAutoUpdate();
    } catch (error) {
        console.error('Initialization error:', error);
        showError(error.message);
    }
}

initialize();
<!-- templates/config-popup.php -->

<div id="config-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-cog"></i> <span id="config-device-title">Device Settings</span></h3>
            <button onclick="hideConfigMenu()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <div class="popup-content">
            <form id="device-config-form">
                <!-- Hidden inputs -->
                <input type="hidden" id="config-device-id">
                <input type="hidden" id="config-device-name">

                <!-- Re-read this device's state from its app now (not shown for groups) -->
                <div class="form-group device-refresh-setting">
                    <div class="room-input-group">
                        <button type="button" id="config-refresh-btn" class="config-icon-reset" onclick="refreshConfigDevice()">
                            <i class="fas fa-sync-alt"></i> Refresh
                        </button>
                        <span class="room-saved" id="config-refresh-status" aria-live="polite"></span>
                    </div>
                </div>

                <div class="form-group">
                    <label for="config-preferred-name">Name</label>
                    <div class="room-input-group">
                        <input type="text" id="config-preferred-name" class="room-input" placeholder="Name from the app"
                               onkeydown="if (event.key === 'Enter') this.blur()">
                        <span class="room-saved" id="config-saved" aria-live="polite"></span>
                    </div>
                </div>

                <!-- Device icon override (not shown for groups) -->
                <div class="form-group device-icon-setting">
                    <label>Icon</label>
                    <div class="room-input-group">
                        <button type="button" class="icon-preview" title="Change icon" onclick="openIconPicker(this.nextElementSibling)">
                            <i id="config-icon-preview" class="fa-solid fa-plug"></i>
                        </button>
                        <input type="hidden" id="config-icon">
                        <button type="button" class="config-icon-reset" onclick="resetConfigIcon()">Use default</button>
                    </div>
                    <label class="config-checkbox">
                        <input type="checkbox" id="config-spin"> Spin icon when on
                    </label>
                </div>
        
                <div class="form-group" style="display: flex; gap: 10px;">
                    <div style="flex: 1;">
                        <label>Brand</label>
                        <input type="text" id="config-brand" readonly style="width: 100%;">
                    </div>
                    <div style="flex: 1;">
                        <label>Model</label>
                        <input type="text" id="config-model" readonly style="width: 100%;">
                    </div>
                </div>

                <div id="config-error-message" class="config-error-message" style="display: none;"></div>

                <div class="form-group">
                    <label>Rooms</label>
                    <div id="config-rooms" class="checkbox-list">
                        <!-- Room checkboxes will be populated by JavaScript -->
                    </div>
                </div>

                <div class="form-group">
                    <label>Groups</label>
                    <div id="config-groups" class="checkbox-list">
                        <!-- Group checkboxes will be populated by JavaScript -->
                    </div>
                </div>

                <!-- Regular device settings -->
                <div id="regular-config-elements">
                    <div class="form-group brightness-setting">
                        <label>Low brightness (%)</label>
                        <input type="number" id="config-low" min="1" max="100">
                    </div>
                    <div class="form-group brightness-setting">
                        <label>Medium brightness (%)</label>
                        <input type="number" id="config-medium" min="1" max="100">
                    </div>
                    <div class="form-group brightness-setting">
                        <label>High brightness (%)</label>
                        <input type="number" id="config-high" min="1" max="100">
                    </div>
                    <div class="form-group color-temp-setting">
                        <label for="config-color-temp">Light color when turned on</label>
                        <select id="config-color-temp">
                            <option value="">Leave as is</option>
                            <option value="2700">Warm</option>
                            <option value="4000">Neutral</option>
                            <option value="5000">Cool</option>
                            <option value="6500">Daylight</option>
                        </select>
                    </div>
                </div>
            </form>
        </div>

    </div>
</div>

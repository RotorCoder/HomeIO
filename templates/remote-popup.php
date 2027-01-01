<!-- templates/remote-popup.php -->

<div id="remote-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-gamepad"></i> Remotes</h3>
            <div class="popup-header-actions">
                <button id="remote-hidden-toggle" class="popup-add-btn popup-secondary-btn" data-onclick="toggleShowHiddenRemotes()" hidden></button>
                <button data-onclick="hideRemotePopup()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <!-- Remote cards container -->
            <div class="room-cards-container" id="remote-list">
                <!-- Remote cards will be inserted here by JavaScript -->
            </div>
        </div>
    </div>
</div>

<!-- Button Target Picker Popup -->
<div id="button-target-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-gamepad"></i> <span id="button-target-remote-name"></span> &middot; <span id="button-target-number"></span></h3>
            <button data-onclick="closeButtonTargetPicker()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
          <div class="button-target-form">
            <!-- Everything this button does, in order; the form below edits the highlighted one -->
            <div class="form-group">
                <label>Actions (run in order):</label>
                <div id="button-actions-list" class="button-actions-list"></div>
                <button type="button" id="button-add-action-btn" class="config-icon-reset" data-onclick="addPickerAction()">
                    <i class="fas fa-plus"></i> Add another action
                </button>
            </div>
            <h4 class="button-action-editing" id="button-action-editing">Action</h4>
            <div class="form-group">
                <label>Target Type:</label>
                <select id="button-target-type" class="room-input" data-onchange="handleTargetTypeChange()">
                    <option value="device">Device</option>
                    <option value="group">Group</option>
                    <option value="scene">Scene</option>
                </select>
            </div>
            <div class="form-group">
                <label>Target:</label>
                <select id="button-target-id" class="room-input"></select>
            </div>
            <!-- Not for a scene: a button starts it -->
            <div class="form-group" id="button-command-row">
                <label>Command Type:</label>
                <select id="button-command-type" class="room-input" data-onchange="handleCommandTypeChange()">
                    <option value="toggle">Toggle</option>
                    <option value="turn">On/Off</option>
                    <option value="brightness">Brightness</option>
                </select>
            </div>
            <div id="toggle-states-container" class="form-group" style="display: none;">
                <label>Toggle States:</label>
                <div class="toggle-states-options">
                    <label><input type="checkbox" value="off"> Off</label>
                    <label><input type="checkbox" value="on"> On</label>
                    <label><input type="checkbox" value="low"> Low</label>
                    <label><input type="checkbox" value="medium"> Medium</label>
                    <label><input type="checkbox" value="high"> High</label>
                </div>
            </div>
            <div id="turn-value-container" class="form-group" style="display: none;">
                <label>Turn:</label>
                <select id="button-turn-value" class="room-input">
                    <option value="on">On</option>
                    <option value="off">Off</option>
                </select>
            </div>
            <!-- Low/Medium/High use the target's own presets when pressed, so they follow its settings -->
            <div id="brightness-value-container" class="form-group" style="display: none;">
                <label>Brightness:</label>
                <select id="button-brightness-level" class="room-input" data-onchange="handleBrightnessLevelChange()">
                    <option value="low">Low</option>
                    <option value="medium">Medium</option>
                    <option value="high">High</option>
                    <option value="custom">Custom %</option>
                </select>
                <input type="number" id="button-command-value" class="room-input" min="1" max="100"
                       placeholder="1-100" aria-label="Brightness percentage" style="display: none; margin-top: .4rem;">
                <small class="schedule-hint" id="button-brightness-hint"></small>
            </div>
          </div>
        </div>
        <div class="device-picker-buttons">
            <button id="button-clear-btn" data-onclick="clearButtonMapping()" class="cancel-btn" title="Remove every action from this button">Clear button</button>
            <button id="button-cancel-btn" data-onclick="hideButtonTargetPicker()" class="cancel-btn">Cancel</button>
            <button id="button-save-btn" data-onclick="finishButtonTargetPicker()" class="save-btn">Done</button>
        </div>
    </div>
</div>

<!-- templates/group-popup.php -->

<div id="group-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-layer-group"></i> Groups</h3>
            <div class="popup-header-actions">
                <button data-onclick="showNewGroupCard()" class="popup-add-btn" title="Add Group">
                    <i class="fas fa-plus"></i> <span>Add Group</span>
                </button>
                <button data-onclick="hideGroupPopup()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <!-- Existing groups container -->
            <div class="room-cards-container" id="group-list">
                <!-- Group cards will be inserted here by JavaScript -->
            </div>

            <!-- New Group Form (hidden by default) -->
            <div id="new-group-form" class="room-card" style="display: none;">
                <div class="room-card-content">
                    <div class="room-input-group">
                        <input type="text" id="new-group-name" placeholder="Group Name" class="room-input"
                               data-onkeydown="if (event.key === 'Enter') saveNewGroup()">
                    </div>
                    <div class="room-actions">
                        <button data-onclick="cancelNewGroup()" class="room-delete-btn">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                        <button data-onclick="saveNewGroup()" class="room-save-btn">
                            <i class="fas fa-plus"></i> Create
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Device Picker Popup -->
<div id="group-device-picker-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-list-check"></i> Devices in <span id="device-picker-group-name"></span></h3>
            <button data-onclick="hideGroupDevicePicker()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="room-picker-tools">
                <input type="search" id="group-picker-search" class="room-input" placeholder="Search devices or groups"
                       data-oninput="filterGroupPicker()">
                <label class="room-picker-toggle">
                    <input type="checkbox" id="group-picker-ungrouped" data-onchange="filterGroupPicker()"> Not in a group
                </label>
            </div>
            <div class="device-list-container">
                <div id="group-device-picker-list" class="device-picker-list">
                    <!-- Devices will be populated here -->
                </div>
            </div>
        </div>
        <div class="device-picker-buttons">
            <button data-onclick="hideGroupDevicePicker()" class="cancel-btn">Cancel</button>
            <button data-onclick="saveGroupDeviceSelection()" class="save-btn">Save Changes</button>
        </div>
    </div>
</div>

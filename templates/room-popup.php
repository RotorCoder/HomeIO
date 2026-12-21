<!-- templates/room-popup.php -->

<div id="room-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-home"></i> Rooms</h3>
            <div class="popup-header-actions">
                <button data-onclick="showNewRoomCard()" class="popup-add-btn" title="Add Room">
                    <i class="fas fa-plus"></i> <span>Add Room</span>
                </button>
                <button data-onclick="hideRoomPopup()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <!-- Existing rooms container -->
            <div class="room-cards-container" id="room-list">
                <!-- Room cards will be inserted here by JavaScript -->
            </div>
            
            <!-- New Room Form (hidden by default) -->
            <div id="new-room-form" class="room-card" style="display: none;">
                <div class="room-card-content">
                    <div class="room-input-group">
                        <button type="button" class="icon-preview" title="Choose icon" data-onclick="openIconPicker(this.nextElementSibling)">
                            <i class="fa-solid fa-house"></i>
                        </button>
                        <input type="hidden" id="new-room-icon" value="fa-house">
                        <input type="text" id="new-room-name" placeholder="Room Name" class="room-input"
                               data-onkeydown="if (event.key === 'Enter') saveNewRoom()">
                    </div>
                    <div class="room-actions">
                        <button data-onclick="cancelNewRoom()" class="room-delete-btn">
                            <i class="fas fa-times"></i> Cancel
                        </button>
                        <button data-onclick="saveNewRoom()" class="room-save-btn">
                            <i class="fas fa-plus"></i> Create
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Devices & Groups Picker Popup -->
<div id="room-device-picker-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-list-check"></i> Devices &amp; Groups in <span id="device-picker-room-name"></span></h3>
            <button data-onclick="hideRoomDevicePicker()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="room-picker-tools">
                <input type="search" id="room-picker-search" class="room-input" placeholder="Search devices, groups or rooms"
                       data-oninput="filterRoomPicker()">
                <label class="room-picker-toggle">
                    <input type="checkbox" id="room-picker-unplaced" data-onchange="filterRoomPicker()"> Not in other rooms
                </label>
            </div>
            <div class="device-list-container">
                <div id="room-device-picker-list" class="device-picker-list">
                    <!-- Devices will be populated here -->
                </div>
            </div>
        </div>
        <div class="device-picker-buttons">
                <button data-onclick="hideRoomDevicePicker()" class="cancel-btn">Cancel</button>
                <button data-onclick="saveRoomDeviceSelection()" class="save-btn">Save Changes</button>
            </div>
    </div>
</div>

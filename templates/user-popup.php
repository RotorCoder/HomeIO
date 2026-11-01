<!-- templates/user-popup.php -->

<div id="user-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-users"></i> User Management</h3>
            <button onclick="hideUserPopup()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <!-- User cards are inserted before the button by loadUserList() -->
            <div class="room-cards-container" id="user-list">
                <button onclick="showNewUserCard()" class="add-room-btn">
                    <i class="fas fa-plus"></i> Add User
                </button>
            </div>
        </div>
    </div>
</div>

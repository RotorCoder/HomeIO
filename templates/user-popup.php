<!-- templates/user-popup.php -->

<div id="user-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-users"></i> Users</h3>
            <div class="popup-header-actions">
                <button onclick="showNewUserCard()" class="popup-add-btn" title="Add User">
                    <i class="fas fa-plus"></i> <span>Add User</span>
                </button>
                <button onclick="hideUserPopup()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <!-- User cards are inserted before the button by loadUserList() -->
            <div class="room-cards-container" id="user-list">
            </div>
        </div>
    </div>
</div>

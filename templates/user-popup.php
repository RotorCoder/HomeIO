<!-- templates/user-popup.php -->

<div id="user-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-users"></i> Users <span class="room-saved" id="notify-saved" aria-live="polite"></span></h3>
            <div class="popup-header-actions">
                <button data-onclick="showNewUserCard()" class="popup-add-btn" id="user-add-btn" title="Add User">
                    <i class="fas fa-plus"></i> <span>Add User</span>
                </button>
                <button data-onclick="hideUserPopup()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <!-- Four tabs (js/users.js setUserTab): the users, every login attempt, who gets which alerts, and the demo's visitors -->
            <div class="config-tabs" id="user-tabs" role="tablist" aria-label="Users">
                <button type="button" role="tab" data-tab="users" data-onclick="setUserTab('users')"><i class="fas fa-users"></i> Users</button>
                <button type="button" role="tab" data-tab="logins" data-onclick="setUserTab('logins')"><i class="fas fa-shield-halved"></i> Login History</button>
                <button type="button" role="tab" data-tab="notify" data-onclick="setUserTab('notify')"><i class="fas fa-bell"></i> Notifications</button>
                <button type="button" role="tab" data-tab="demo" data-onclick="setUserTab('demo')"><i class="fas fa-flask"></i> Demo visitors</button>
            </div>
            <div id="user-users-panel">
                <!-- User cards are inserted before the button by loadUserList() -->
                <div class="room-cards-container" id="user-list">
                </div>
            </div>
            <div id="user-logins-panel" hidden>
                <div class="history-controls">
                    <div class="at-range" role="group" aria-label="Time range">
                        <?php foreach ([1, 7, 30, 90] as $d): ?>
                        <button type="button" class="login-range-btn" data-days="<?= $d ?>" data-onclick="loadLoginHistory(<?= $d ?>)"><?= $d === 1 ? '24 hours' : "$d days" ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div id="login-history-body"></div>
            </div>
            <div id="user-notify-panel" class="notify-panel" hidden></div>
            <!-- Who used the public demo (js/demo-visitors.js) -->
            <div id="user-demo-panel" hidden><div id="demo-visitors-body"></div></div>
        </div>
    </div>
</div>

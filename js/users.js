// js/users.js

let currentUserId = null;

function showUserManagement() {
    const popup = document.getElementById('user-popup');
    if (!popup) {
        console.error('User popup template not found');
        return;
    }
    popup.style.display = 'block';
    loadUserList();
}

function hideUserPopup() {
    document.getElementById('user-popup').style.display = 'none';
}

function showNewUserCard() {
    // Reset form
    document.getElementById('user-form-title').textContent = 'Add New User';
    document.getElementById('user-id').value = '';
    document.getElementById('username').value = '';
    document.getElementById('password').value = '';
    document.getElementById('is-admin').value = '0';
    document.getElementById('password').required = true;
    document.getElementById('password-help').style.display = 'none';
    
    // Show the form
    document.getElementById('new-user-form').style.display = 'block';
}

function hideNewUserForm() {
    document.getElementById('new-user-form').style.display = 'none';
}

function editUser(userId) {
    currentUserId = userId;
    
    // Get user data
    const userCard = document.querySelector(`div[data-user-id="${userId}"]`);
    if (!userCard) {
        console.error('User card not found');
        return;
    }
    
    const username = userCard.dataset.username;
    const isAdmin = userCard.dataset.isAdmin;
    
    // Update form
    document.getElementById('user-form-title').textContent = 'Edit User';
    document.getElementById('user-id').value = userId;
    document.getElementById('username').value = username;
    document.getElementById('is-admin').value = isAdmin;
    document.getElementById('password').required = false;
    document.getElementById('password').value = '';
    document.getElementById('password-help').style.display = 'block';
    
    // Show the form
    document.getElementById('new-user-form').style.display = 'block';
}

async function saveUser() {
    const userId = document.getElementById('user-id').value;
    const username = document.getElementById('username').value;
    const password = document.getElementById('password').value;
    const isAdmin = document.getElementById('is-admin').value;
    
    if (!username) {
        showError('Username is required');
        return;
    }
    
    if (!userId && !password) {
        showError('Password is required for new users');
        return;
    }
    
    try {
        const response = await apiFetch('update-user', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                id: userId || null,
                username: username,
                password: password || null,
                is_admin: isAdmin
            })
        });
        
        if (!response.success) {
            throw new Error(response.error || 'Failed to save user');
        }
        
        hideNewUserForm();
        await loadUserList();
        
    } catch (error) {
        console.error('Error saving user:', error);
        showError('Failed to save user: ' + error.message);
    }
}

async function deleteUser(userId) {
    if (!confirm('Are you sure you want to delete this user? This cannot be undone.')) {
        return;
    }
    
    try {
        const response = await apiFetch('delete-user', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify({
                id: userId
            })
        });
        
        if (!response.success) {
            throw new Error(response.error || 'Failed to delete user');
        }
        
        await loadUserList();
        
    } catch (error) {
        console.error('Error deleting user:', error);
        showError('Failed to delete user: ' + error.message);
    }
}

function toggleUserCard(userId) {
    event.stopPropagation();
    
    // Collapse the other user cards only (forms and other popups' cards are .room-card too)
    document.querySelectorAll('.room-card[data-user-id]').forEach(card => {
        if (card.dataset.userId !== userId.toString()) {
            card.classList.remove('expanded');
            const content = card.querySelector('.room-card-content');
            if (content) {
                content.style.display = 'none';
            }
        }
    });
    
    // Toggle the clicked card
    const clickedCard = document.querySelector(`div[data-user-id="${userId}"]`);
    if (clickedCard) {
        clickedCard.classList.toggle('expanded');
        const content = clickedCard.querySelector('.room-card-content');
        if (content) {
            content.style.display = clickedCard.classList.contains('expanded') ? 'block' : 'none';
        }
    }
}

async function loadUserList() {
    try {
        const response = await apiFetch('users');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load users');
        }
        
        const userList = document.getElementById('user-list');
        if (!userList) {
            console.error('User list element not found');
            return;
        }
        
        // Sort users by username
        const sortedUsers = response.users.sort((a, b) => a.username.localeCompare(b.username));
        
        // Create HTML for user cards
        const userCardsHtml = sortedUsers.map(user => `
            <div class="room-card" 
                 data-user-id="${user.id}" 
                 data-username="${user.username}" 
                 data-is-admin="${user.is_admin}">
                <div class="room-card-header" onclick="toggleUserCard(${user.id})">
                    <div class="room-card-header-content">
                        <i class="fas fa-user"></i>
                        <span>${user.username}</span>
                        ${user.is_admin == 1 ? '<span class="admin-badge">Admin</span>' : ''}
                    </div>
                </div>
                <div class="room-card-content">
                    <div class="user-details">
                        <div><strong>Role:</strong> ${user.is_admin == 1 ? 'Administrator' : 'Regular User'}</div>
                        <div><strong>Created:</strong> ${user.created_at || 'Unknown'}</div>
                        <div><strong>Last Login:</strong> ${user.last_login || 'Never'}</div>
                    </div>
                    <div class="room-actions">
                        <button onclick="deleteUser(${user.id})" class="room-delete-btn">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                        <button onclick="editUser(${user.id})" class="room-save-btn">
                            <i class="fas fa-edit"></i> Edit
                        </button>
                    </div>
                </div>
            </div>
        `).join('');
        
        // Add the "Add User" button after the user cards
        const addButton = userList.querySelector('.add-room-btn');
        if (addButton) {
            // Remove existing cards while preserving the button
            const cards = userList.querySelectorAll('.room-card');
            cards.forEach(card => card.remove());
            
            // Insert new cards before the button
            addButton.insertAdjacentHTML('beforebegin', userCardsHtml);
        } else {
            // Fallback if button not found
            userList.innerHTML = userCardsHtml + `
                <button onclick="showNewUserCard()" class="add-room-btn">
                    <i class="fas fa-plus"></i> Add User
                </button>
            `;
        }
        
    } catch (error) {
        console.error('Error loading users:', error);
        showError('Failed to load users: ' + error.message);
    }
}

// Login attempt history (admin only)
const LOGIN_RESULT_LABELS = {
    success: { label: 'Success', cls: 'login-result-success' },
    bad_password: { label: 'Wrong password', cls: 'login-result-failed' },
    unknown_user: { label: 'Unknown user', cls: 'login-result-unknown' },
    blocked: { label: 'Blocked', cls: 'login-result-blocked' }
};

function showLoginHistory() {
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'login-history-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-shield-halved"></i> Login History</h3>
                <button onclick="this.closest('.popup-overlay').remove()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="popup-content">
                <div class="login-history-ranges">
                    ${[1, 7, 30, 90].map(d => `
                        <button class="login-range-btn" data-days="${d}" onclick="loadLoginHistory(${d})">
                            ${d === 1 ? '24 hours' : d + ' days'}
                        </button>
                    `).join('')}
                </div>
                <div id="login-history-body"></div>
            </div>
        </div>
    `;
    document.body.appendChild(popup);
    loadLoginHistory(7);
}

function isLocalIp(ip) {
    return /^(192\.168\.|10\.|127\.|::1$)/.test(ip);
}

function shortUserAgent(ua) {
    if (!ua) return '-';
    const browser = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' :
                    /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' :
                    /curl|python|wget|go-http|bot|scan/i.test(ua) ? 'Script/bot' : 'Other';
    const os = /iPhone|iPad/.test(ua) ? 'iOS' : /Android/.test(ua) ? 'Android' :
               /Windows/.test(ua) ? 'Windows' : /Mac OS/.test(ua) ? 'Mac' :
               /Linux/.test(ua) ? 'Linux' : '';
    return os ? `${browser} on ${os}` : browser;
}

function ipLabel(ip) {
    return `${escapeHtml(ip)}${isLocalIp(ip) ? ' <span class="login-ip-lan">LAN</span>' : ''}`;
}

async function loadLoginHistory(days) {
    const body = document.getElementById('login-history-body');
    if (!body) return;
    document.querySelectorAll('.login-range-btn').forEach(btn =>
        btn.classList.toggle('active', Number(btn.dataset.days) === days));
    body.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading login history...</div>';

    try {
        const response = await apiFetch(`login-history?days=${days}`);
        if (!response.success) {
            throw new Error(response.error || 'Failed to load login history');
        }
        const s = response.summary;
        const failed = s.bad_password + s.unknown_user;

        const tiles = `
            <div class="login-summary">
                <div class="login-tile"><div class="login-tile-value">${s.success}</div><div>Successful</div></div>
                <div class="login-tile ${failed ? 'login-tile-alert' : ''}"><div class="login-tile-value">${failed}</div><div>Failed</div></div>
                <div class="login-tile ${s.blocked ? 'login-tile-alert' : ''}"><div class="login-tile-value">${s.blocked}</div><div>Blocked</div></div>
                <div class="login-tile"><div class="login-tile-value">${s.unique_ips}</div><div>IP addresses</div></div>
            </div>
        `;

        const topIps = response.top_ips.length ? `
            <h4 class="login-section-title">Failed attempts by IP address</h4>
            <div class="login-table-wrap">
                <table class="login-table">
                    <thead><tr><th>IP address</th><th>Failed</th><th>Succeeded</th><th>Usernames tried</th><th>Last attempt</th></tr></thead>
                    <tbody>
                        ${response.top_ips.map(row => `
                            <tr>
                                <td>${ipLabel(row.ip_address)}</td>
                                <td>${row.failures}</td>
                                <td>${row.successes}</td>
                                <td>${escapeHtml(row.usernames || '')}</td>
                                <td>${escapeHtml(row.last_seen)}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>
        ` : '<div class="login-all-clear"><i class="fas fa-circle-check"></i> No failed login attempts in this period.</div>';

        const attempts = response.attempts.length ? `
            <h4 class="login-section-title">All attempts${response.attempts.length === 500 ? ' (latest 500)' : ''}</h4>
            <div class="login-table-wrap">
                <table class="login-table">
                    <thead><tr><th>Time</th><th>Result</th><th>Username</th><th>IP address</th><th>Browser</th></tr></thead>
                    <tbody>
                        ${response.attempts.map(row => {
                            const result = LOGIN_RESULT_LABELS[row.result] || { label: row.result, cls: '' };
                            return `
                                <tr>
                                    <td>${escapeHtml(row.attempted_at)}</td>
                                    <td><span class="login-result ${result.cls}">${escapeHtml(result.label)}</span></td>
                                    <td>${escapeHtml(row.username)}</td>
                                    <td>${ipLabel(row.ip_address)}</td>
                                    <td title="${escapeHtml(row.user_agent || '')}">${escapeHtml(shortUserAgent(row.user_agent))}</td>
                                </tr>
                            `;
                        }).join('')}
                    </tbody>
                </table>
            </div>
        ` : '<div class="login-all-clear">No login attempts in this period.</div>';

        body.innerHTML = tiles + topIps + attempts;
    } catch (error) {
        console.error('Error loading login history:', error);
        body.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

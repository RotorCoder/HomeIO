// js/users.js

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

let usersById = new Map();  // user rows from the last load, so a change sends the whole user

function toggleUserCard(userId) {
    window.event?.stopPropagation();

    // Collapse the other user cards
    document.querySelectorAll('.room-card[data-user-id]').forEach(card => {
        if (card.dataset.userId !== userId.toString()) {
            card.classList.remove('expanded');
            const content = card.querySelector('.room-card-content');
            if (content) {
                content.style.display = 'none';
            }
        }
    });

    const clickedCard = document.querySelector(`div[data-user-id="${userId}"]`);
    if (clickedCard) {
        clickedCard.classList.toggle('expanded');
        const content = clickedCard.querySelector('.room-card-content');
        if (content) {
            content.style.display = clickedCard.classList.contains('expanded') ? 'block' : 'none';
        }
    }
}

function showNewUserCard() {
    const addButton = document.querySelector('button[onclick="showNewUserCard()"]');
    const userList = document.getElementById('user-list');
    if (addButton) {
        addButton.style.setProperty('display', 'none', 'important');
    }

    let form = document.getElementById('new-user-form');
    if (!form) {
        form = document.createElement('div');
        form.id = 'new-user-form';
        form.className = 'room-card expanded';
        form.innerHTML = `
            <div class="room-card-content" style="display: block;">
                <div class="group-rooms-field">
                    <label for="new-user-name">Username</label>
                    <input type="text" id="new-user-name" class="room-input" autocomplete="off">
                </div>
                <div class="group-rooms-field">
                    <label for="new-user-password">Password</label>
                    <input type="password" id="new-user-password" class="room-input" autocomplete="new-password"
                           onkeydown="if (event.key === 'Enter') saveNewUser()">
                </div>
                <div class="group-rooms-field">
                    <label for="new-user-admin">Role</label>
                    <select id="new-user-admin" class="room-input">
                        <option value="0">Regular user</option>
                        <option value="1">Administrator</option>
                    </select>
                </div>
                <div class="room-actions">
                    <button onclick="cancelNewUser()" class="room-delete-btn">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button onclick="saveNewUser()" class="room-save-btn">
                        <i class="fas fa-plus"></i> Create
                    </button>
                </div>
            </div>
        `;
    }

    form.querySelector('#new-user-name').value = '';
    form.querySelector('#new-user-password').value = '';
    form.querySelector('#new-user-admin').value = '0';
    form.style.display = 'block';
    userList.appendChild(form);
    form.scrollIntoView({ behavior: 'smooth' });
    form.querySelector('#new-user-name').focus();
}

function cancelNewUser() {
    const form = document.getElementById('new-user-form');
    if (form) {
        form.style.display = 'none';
    }
    const addButton = document.querySelector('button[onclick="showNewUserCard()"]');
    if (addButton) {
        addButton.style.removeProperty('display');
    }
}

async function saveNewUser() {
    const username = document.getElementById('new-user-name').value.trim();
    const password = document.getElementById('new-user-password').value;
    const isAdmin = document.getElementById('new-user-admin').value;

    if (!username) {
        showError('Username is required');
        return;
    }
    if (!password) {
        showError('Password is required for new users');
        return;
    }

    try {
        const response = await apiFetch('update-user', {
            method: 'POST',
            body: JSON.stringify({ id: null, username, password, is_admin: isAdmin })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to create user');
        }

        cancelNewUser();
        await loadUserList();
        const newUserId = Number(response.user_id);
        if (newUserId) {
            toggleUserCard(newUserId);
            document.querySelector(`div[data-user-id="${newUserId}"]`)?.scrollIntoView({ block: 'nearest' });
        }

    } catch (error) {
        console.error('Error creating user:', error);
        showError('Failed to create user: ' + error.message);
    }
}

function showUserSaved(card, text = 'Saved') {
    const saved = card?.querySelector('.room-saved');
    if (!saved) return;
    saved.textContent = text;
    clearTimeout(saved.hideTimer);
    saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
}

// Username and role save as soon as they change; a password only when "Set password" is pressed
async function saveUser(userId, { password = null } = {}) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const user = usersById.get(String(userId));
    if (!card || !user) return;

    const nameInput = card.querySelector('.user-name-input');
    const roleSelect = card.querySelector('.user-role-select');
    const username = nameInput.value.trim();
    if (!username) {
        nameInput.value = user.username;  // a user needs a name
        return;
    }
    if (roleSelect.value === '0' && Number(user.is_admin) === 1 &&
        !confirm(`Remove administrator access from ${user.username}?`)) {
        roleSelect.value = '1';
        return;
    }

    try {
        const response = await apiFetch('update-user', {
            method: 'POST',
            body: JSON.stringify({ id: user.id, username, password, is_admin: roleSelect.value })
        });
        if (!response.success) {
            throw new Error(response.error || 'Failed to save user');
        }

        user.username = username;
        user.is_admin = Number(roleSelect.value);
        card.querySelector('.room-card-header-content').innerHTML = userHeaderHtml(user);
        card.querySelector('.user-header-right .user-role').outerHTML = userRoleHtml(user);
        showUserSaved(card, password ? 'Password set' : 'Saved');
        if (password) card.querySelector('.user-password-input').value = '';

    } catch (error) {
        console.error('Error saving user:', error);
        showError('Failed to save user: ' + error.message);
        nameInput.value = user.username;
        roleSelect.value = String(Number(user.is_admin));
    }
}

function setUserPassword(userId) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const password = card?.querySelector('.user-password-input').value;
    if (!password) {
        showError('Enter a new password first');
        return;
    }
    saveUser(userId, { password });
}

async function deleteUser(userId) {
    window.event?.stopPropagation();
    const user = usersById.get(String(userId));
    if (!confirm(`Delete ${user ? user.username : 'this user'}? This cannot be undone.`)) {
        return;
    }
    
    try {
        const response = await apiFetch('delete-user', {
            method: 'POST',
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

// "Oct 24, 2026, 12:37 PM" from a MySQL DATETIME string
function formatUserDate(value) {
    if (!value) return 'Never';
    const date = new Date(value.replace(' ', 'T'));
    if (isNaN(date)) return escapeHtml(value);
    return date.toLocaleString([], { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
}

function timeAgo(value) {
    if (!value) return '';
    const seconds = (Date.now() - new Date(value.replace(' ', 'T'))) / 1000;
    if (isNaN(seconds) || seconds < 0) return '';
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return Math.floor(seconds / 60) + ' min ago';
    if (seconds < 86400) return Math.floor(seconds / 3600) + ' hr ago';
    const days = Math.floor(seconds / 86400);
    return days === 1 ? 'yesterday' : days + ' days ago';
}

function userHeaderHtml(user) {
    const isAdmin = Number(user.is_admin) === 1;
    return `<i class="fas ${isAdmin ? 'fa-user-shield' : 'fa-user'}"></i><span>${escapeHtml(user.username)}</span>`;
}

function userRoleHtml(user) {
    const isAdmin = Number(user.is_admin) === 1;
    return `<span class="user-role ${isAdmin ? 'user-role-admin' : ''}">${isAdmin ? 'Admin' : 'User'}</span>`;
}

async function loadUserList() {
    const userList = document.getElementById('user-list');
    if (!userList) {
        console.error('User list element not found');
        return;
    }

    try {
        const response = await apiFetch('users');
        if (!response.success) {
            throw new Error(response.error || 'Failed to load users');
        }

        const sortedUsers = response.users.sort((a, b) => a.username.localeCompare(b.username));
        usersById = new Map(sortedUsers.map(user => [String(user.id), user]));

        const cardsHtml = sortedUsers.map(user => {
            const ago = timeAgo(user.last_login);
            return `
                <div class="room-card" data-user-id="${user.id}">
                    <div class="room-card-header" onclick="toggleUserCard(${user.id})">
                        <div class="room-card-header-content">${userHeaderHtml(user)}</div>
                        <div class="user-header-right">
                            ${ago ? `<small class="user-last-seen" title="Last login">${ago}</small>` : ''}
                            ${userRoleHtml(user)}
                        </div>
                    </div>
                    <div class="room-card-content">
                        <div class="group-rooms-field">
                            <label>Username</label>
                            <div class="room-input-group">
                                <input type="text" class="room-input user-name-input" value="${escapeHtml(user.username)}"
                                       autocomplete="off" onkeydown="if (event.key === 'Enter') this.blur()">
                                <span class="room-saved" aria-live="polite"></span>
                            </div>
                        </div>
                        <div class="group-rooms-field">
                            <label>Role</label>
                            <select class="room-input user-role-select">
                                <option value="0" ${Number(user.is_admin) === 1 ? '' : 'selected'}>Regular user</option>
                                <option value="1" ${Number(user.is_admin) === 1 ? 'selected' : ''}>Administrator</option>
                            </select>
                        </div>
                        <div class="group-rooms-field">
                            <label>New password</label>
                            <div class="room-input-group">
                                <input type="password" class="room-input user-password-input" autocomplete="new-password"
                                       onkeydown="if (event.key === 'Enter') setUserPassword(${user.id})">
                                <button onclick="setUserPassword(${user.id})" class="devices-btn user-password-btn">
                                    <i class="fas fa-key"></i> Set
                                </button>
                            </div>
                        </div>
                        <div class="user-meta">
                            <div><span>Last login</span>${formatUserDate(user.last_login)}${ago ? ` <small>(${ago})</small>` : ''}</div>
                            <div><span>Created</span>${formatUserDate(user.created_at)}</div>
                        </div>
                        <div class="room-actions">
                            <button onclick="deleteUser(${user.id})" class="room-delete-btn">
                                <i class="fas fa-trash"></i> Delete user
                            </button>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        const addButton = userList.querySelector('.add-room-btn');
        userList.querySelectorAll('.room-card[data-user-id]').forEach(card => card.remove());
        if (addButton) {
            addButton.insertAdjacentHTML('beforebegin', cardsHtml);
        } else {
            userList.innerHTML = cardsHtml;
        }

    } catch (error) {
        console.error('Error loading users:', error);
        showError('Failed to load users: ' + error.message);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const userList = document.getElementById('user-list');
    userList?.addEventListener('click', e => {
        if (e.target.closest('button')) {
            e.stopPropagation();
        }
    });

    // Username (on Enter or leaving the field) and role save as soon as they change
    userList?.addEventListener('change', e => {
        const card = e.target.closest('.room-card[data-user-id]');
        if (!card) return;
        const user = usersById.get(card.dataset.userId);
        const nameChanged = e.target.matches('.user-name-input') && user && e.target.value.trim() !== user.username;
        if (nameChanged || e.target.matches('.user-role-select')) {
            saveUser(card.dataset.userId);
        }
    });
});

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

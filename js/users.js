// js/users.js

// Configuration > Users: three tabs, Users, Login History and Demo visitors (templates/user-popup.php). Each loads when first shown
// after opening; the last tab used opens next time.
function showUserManagement(tab) {
    const popup = document.getElementById('user-popup');
    if (!popup) {
        console.error('User popup template not found');
        return;
    }
    let saved = null;
    try { saved = localStorage.getItem('usersTab'); } catch (e) { /* storage blocked */ }
    // (the public demo itself has no Demo visitors tab)
    const demoTab = popup.querySelector('#user-tabs [data-tab="demo"]');
    if (demoTab) demoTab.hidden = Boolean(window.homeioUser?.demo);
    const tabs = window.homeioUser?.demo ? ['users', 'logins'] : ['users', 'logins', 'demo'];
    tab = tabs.includes(tab) ? tab : (tabs.includes(saved) ? saved : 'users');
    popup.querySelectorAll('[id$="-panel"]').forEach(panel => delete panel.dataset.loaded);  // fresh on each opening
    popup.style.display = 'block';
    setUserTab(tab);
}

function setUserTab(tab) {
    try { localStorage.setItem('usersTab', tab); } catch (e) { /* not remembered */ }
    document.querySelectorAll('#user-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    ['users', 'logins', 'demo'].forEach(key => { document.getElementById(`user-${key}-panel`).hidden = key !== tab; });
    document.getElementById('user-add-btn').hidden = tab !== 'users';  // Add User belongs to the Users tab
    const panel = document.getElementById(`user-${tab}-panel`);
    if (panel.dataset.loaded) return;
    panel.dataset.loaded = '1';
    if (tab === 'users') loadUserList();
    else if (tab === 'logins') {
        resetPeriod('logins');
        loadLoginHistory(7);
    }
    else loadDemoVisitors();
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
                           data-onkeydown="if (event.key === 'Enter') saveNewUser()">
                </div>
                <div class="group-rooms-field">
                    <label for="new-user-admin">Role</label>
                    <select id="new-user-admin" class="room-input">
                        <option value="0">Regular user</option>
                        <option value="1">Administrator</option>
                    </select>
                </div>
                <div class="room-actions">
                    <button data-onclick="cancelNewUser()" class="room-delete-btn">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button data-onclick="saveNewUser()" class="room-save-btn">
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
    userList.prepend(form);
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
        card.querySelector('.user-header-right .user-role-wrap').outerHTML = userRoleHtml(user);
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
    return `<span class="user-role-wrap">${user.disabled_at ? '<span class="user-role user-role-off" title="Turned off: can\'t sign in"><i class="fas fa-ban"></i> Off</span> ' : ''}`
        + `${Number(user.totp_enabled) === 1 ? '<span class="user-role user-role-2fa" title="Two-factor sign-in on"><i class="fas fa-key"></i> 2FA</span> ' : ''}`
        + `<span class="user-role ${isAdmin ? 'user-role-admin' : ''}">${isAdmin ? 'Admin' : 'User'}</span></span>`;
}

// Rooms a regular user sees (api user-rooms; the server sends them only those rooms' devices and cameras). Ticking
// "Every room" (the default) clears the limit; administrators always see every room, so it's hidden for them.
function userRoomsFieldHtml(user) {
    const limited = Array.isArray(user.rooms);
    const chosen = new Set((user.rooms || []).map(Number));
    const choices = (typeof rooms !== 'undefined' ? rooms : []).filter(room => Number(room.id) !== 1);
    return `
        <div class="group-rooms-field user-rooms-field" ${Number(user.is_admin) === 1 ? 'hidden' : ''}>
            <label>Rooms <span class="room-saved user-rooms-saved" aria-live="polite"></span></label>
            <label class="checkbox-item user-rooms-every">
                <input type="checkbox" class="user-rooms-all" ${limited ? '' : 'checked'}> Every room
            </label>
            <div class="checkbox-list group-rooms user-rooms-list" ${limited ? '' : 'hidden'}>
                ${choices.map(room => `
                <label class="checkbox-item">
                    <input type="checkbox" class="user-room-check" value="${room.id}" ${chosen.has(Number(room.id)) ? 'checked' : ''}>
                    ${escapeHtml(room.room_name)}
                </label>`).join('')}
            </div>
            <small class="user-rooms-note">${limited ? 'Sees only these rooms, their cameras and the Weather.' : 'Sees the whole house.'}</small>
        </div>`;
}

// Cameras a regular user may watch (api user-cameras). By default they follow the rooms (every camera for someone who
// sees every room); unticking that picks cameras one by one, in or out of their rooms
function userCamerasDefaultLabel(user) {
    return Array.isArray(user.rooms) ? "Their rooms' cameras" : 'Every camera';
}

function userCamerasNote(user) {
    if (!Array.isArray(user.cameras)) return Array.isArray(user.rooms) ? 'Watches the cameras in their rooms.' : 'Watches every camera.';
    return user.cameras.length ? 'Watches only these cameras (live, and their footage when they may see every camera).' : 'Watches no cameras.';
}

function userCamerasFieldHtml(user) {
    const limited = Array.isArray(user.cameras);
    const chosen = new Set(user.cameras || []);
    const choices = (typeof cameraList !== 'undefined' ? cameraList : []).filter(camera => !camera.view);
    return `
        <div class="group-rooms-field user-cameras-field" ${Number(user.is_admin) === 1 ? 'hidden' : ''}>
            <label>Cameras <span class="room-saved user-cameras-saved" aria-live="polite"></span></label>
            <label class="checkbox-item user-rooms-every">
                <input type="checkbox" class="user-cameras-all" ${limited ? '' : 'checked'}> <span class="user-cameras-default">${userCamerasDefaultLabel(user)}</span>
            </label>
            <div class="checkbox-list group-rooms user-cameras-list" ${limited ? '' : 'hidden'}>
                ${choices.map(camera => `
                <label class="checkbox-item">
                    <input type="checkbox" class="user-camera-check" value="${escapeHtml(camera.id)}" ${chosen.has(camera.id) ? 'checked' : ''}>
                    ${escapeHtml(camera.name)}
                </label>`).join('')}
            </div>
            <small class="user-rooms-note user-cameras-note">${userCamerasNote(user)}</small>
        </div>`;
}

async function saveUserCameras(userId) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const user = usersById.get(String(userId));
    if (!card || !user) return;
    const byRooms = card.querySelector('.user-cameras-all').checked;
    const chosen = [...card.querySelectorAll('.user-camera-check:checked')].map(box => box.value);
    card.querySelector('.user-cameras-list').hidden = byRooms;
    try {
        const response = await apiFetch('user-cameras', { method: 'POST',
            body: JSON.stringify({ id: user.id, cameras: byRooms ? null : chosen }) });
        if (!response.success) throw new Error(response.error || 'Failed to save cameras');
        user.cameras = response.cameras;
        card.querySelector('.user-cameras-note').textContent = userCamerasNote(user);
        const saved = card.querySelector('.user-cameras-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        console.error('Error saving cameras:', error);
        showError('Failed to save cameras: ' + error.message);
    }
}

// Pages a regular user can open (api user-pages): the Cameras page, and the House Map with each of its views (Temps,
// Cameras, Devices). Room cameras still show in their rooms. The map's Cameras and Devices views show the whole house,
// so they're always off for someone who sees only some rooms; its Temps view shows every sensor's reading.
const USER_MAP_VIEWS = [
    { page: 'map-temps', icon: 'fa-temperature-half', label: 'Temps (every sensor)' },
    { page: 'map-cameras', icon: 'fa-video', label: 'Cameras', whole: true },
    { page: 'map-devices', icon: 'fa-plug', label: 'Devices', whole: true }
];

function userPagesFieldHtml(user) {
    const saved = user.hidden_pages;
    const limited = Array.isArray(user.rooms);
    // A room-limited user whose pages were never set has no House Map (auth.php authUserHiddenPages)
    const hidden = new Set(limited && !Array.isArray(saved) ? ['map'] : (saved || []));
    const mapOn = !hidden.has('map');
    const viewHtml = view => {
        const locked = limited && view.whole;
        return `<label class="checkbox-item user-map-view ${locked ? 'user-page-locked' : ''}" ${locked ? 'title="Off for someone who sees only some rooms: it shows the whole house"' : ''}>
            <input type="checkbox" class="user-page-check" value="${view.page}" ${!locked && !hidden.has(view.page) ? 'checked' : ''} ${locked || !mapOn ? 'disabled' : ''}>
            <i class="fas ${view.icon}"></i> ${view.label}${locked ? ' <small>(off: they see only some rooms)</small>' : ''}
        </label>`;
    };
    return `
        <div class="group-rooms-field user-pages-field" ${Number(user.is_admin) === 1 ? 'hidden' : ''}>
            <label>Pages <span class="room-saved user-pages-saved" aria-live="polite"></span></label>
            <div class="checkbox-list group-rooms">
                <label class="checkbox-item">
                    <input type="checkbox" class="user-page-check" value="cameras" ${hidden.has('cameras') ? '' : 'checked'}>
                    <i class="fas fa-video"></i> Cameras page
                </label>
                <label class="checkbox-item">
                    <input type="checkbox" class="user-page-check" value="map" ${mapOn ? 'checked' : ''}>
                    <i class="fas fa-map"></i> House Map
                </label>
                ${USER_MAP_VIEWS.map(viewHtml).join('')}
            </div>
        </div>`;
}

let usersSharedRoomOrder = [];  // room ids in the shared order (api users)

// The order of a user's room tabs (api user-room-order): their own order if they have one, else the shared order.
// Only the rooms they see are listed; "Shared order" clears theirs.
function userRoomOrderList(user) {
    const all = (typeof rooms !== 'undefined' ? rooms : []).filter(room => Number(room.id) !== 1);
    const seen = Array.isArray(user.rooms) ? all.filter(room => user.rooms.includes(Number(room.id))) : all;
    const rank = new Map((user.room_order || []).map((id, i) => [Number(id), i]));
    const shared = new Map(usersSharedRoomOrder.map((id, i) => [Number(id), i]));  // the API's shared order
    return [...seen].sort((a, b) => ((rank.get(Number(a.id)) ?? 1e6) - (rank.get(Number(b.id)) ?? 1e6))
        || ((shared.get(Number(a.id)) ?? 1e6) - (shared.get(Number(b.id)) ?? 1e6)));
}

function userRoomOrderFieldHtml(user) {
    const list = userRoomOrderList(user);
    return `
        <div class="group-rooms-field user-order-field">
            <label>Room order <span class="room-saved user-order-saved" aria-live="polite"></span></label>
            <div class="room-order-list user-order-list">
                ${list.map((room, i) => `
                <div class="room-order-item" data-room-id="${room.id}">
                    <i class="fa-solid room-order-icon ${escapeHtml(room.icon || 'fa-house')}"></i>
                    <span class="room-order-name">${escapeHtml(room.room_name)}</span>
                    <button type="button" class="order-btn" data-onclick="moveUserRoom(${user.id}, ${room.id}, -1)" ${i === 0 ? 'disabled' : ''} aria-label="Up"><i class="fas fa-arrow-up"></i></button>
                    <button type="button" class="order-btn" data-onclick="moveUserRoom(${user.id}, ${room.id}, 1)" ${i === list.length - 1 ? 'disabled' : ''} aria-label="Down"><i class="fas fa-arrow-down"></i></button>
                </div>`).join('')}
            </div>
            <small class="user-rooms-note">${Array.isArray(user.room_order) ? `Their own order. <button type="button" class="link-btn" data-onclick="saveUserRoomOrder(${user.id}, null)">Use the shared order</button>`
                : 'The shared order. Moving a room gives them their own.'}</small>
        </div>`;
}

async function moveUserRoom(userId, roomId, step) {
    const user = usersById.get(String(userId));
    if (!user) return;
    const order = userRoomOrderList(user).map(room => Number(room.id));
    const i = order.indexOf(Number(roomId));
    if (i < 0 || i + step < 0 || i + step >= order.length) return;
    [order[i], order[i + step]] = [order[i + step], order[i]];
    // Rooms they don't see now keep their place after these, so a room added to their list later has one
    const rest = (user.room_order || []).filter(id => !order.includes(Number(id)));
    await saveUserRoomOrder(userId, [...order, ...rest]);
}

async function saveUserRoomOrder(userId, order) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const user = usersById.get(String(userId));
    if (!card || !user) return;
    try {
        const response = await apiFetch('user-room-order', { method: 'POST', body: JSON.stringify({ id: user.id, order }) });
        if (!response.success) throw new Error(response.error || 'Failed to save the order');
        user.room_order = response.order;
        card.querySelector('.user-order-field').outerHTML = userRoomOrderFieldHtml(user);
        const saved = card.querySelector('.user-order-saved');
        saved.textContent = 'Saved';
        setTimeout(() => { saved.textContent = ''; }, 1500);
        if (user.username === window.homeioUser?.username && typeof fetchRooms === 'function') await fetchRooms();  // your own tabs
    } catch (error) {
        showError('Failed to save the order: ' + error.message);
    }
}

// How a user's temperatures are shown (api user-temp-unit; js/units.js). Your own takes effect when the page reloads.
async function saveUserTempUnit(userId, select) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const user = usersById.get(String(userId));
    if (!card || !user) return;
    try {
        const response = await apiFetch('user-temp-unit', { method: 'POST', body: JSON.stringify({ id: user.id, unit: select.value }) });
        if (!response.success) throw new Error(response.error || 'Failed to save');
        user.temp_unit = response.unit;
        const saved = card.querySelector('.user-unit-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        select.value = user.temp_unit || 'F';
        showError('Failed to save: ' + error.message);
    }
}

async function saveUserPages(userId) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const user = usersById.get(String(userId));
    if (!card || !user) return;
    const mapOn = card.querySelector('.user-page-check[value="map"]').checked;
    card.querySelectorAll('.user-map-view input').forEach(box => {
        box.disabled = !mapOn || box.closest('.user-page-locked') !== null;
    });
    // Views keep their ticks while the whole map is off, so turning it back on restores them
    const hidden = [...card.querySelectorAll('.user-page-check')]
        .filter(box => !box.checked && !box.closest('.user-page-locked')).map(box => box.value);
    try {
        const response = await apiFetch('user-pages', { method: 'POST', body: JSON.stringify({ id: user.id, hidden }) });
        if (!response.success) throw new Error(response.error || 'Failed to save pages');
        user.hidden_pages = response.hidden_pages;
        const saved = card.querySelector('.user-pages-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        console.error('Error saving pages:', error);
        showError('Failed to save pages: ' + error.message);
    }
}

async function saveUserRooms(userId) {
    const card = document.querySelector(`div[data-user-id="${userId}"]`);
    const user = usersById.get(String(userId));
    if (!card || !user) return;
    const every = card.querySelector('.user-rooms-all').checked;
    const chosen = [...card.querySelectorAll('.user-room-check:checked')].map(box => Number(box.value));
    // Unticking "Every room" starts from nothing ticked: limit them only once a room is picked
    const roomsValue = every ? null : chosen;
    card.querySelector('.user-rooms-list').hidden = every;
    if (!every && !chosen.length) {
        card.querySelector('.user-rooms-note').textContent = 'Pick the rooms they may see.';
        return;
    }
    try {
        const response = await apiFetch('user-rooms', { method: 'POST', body: JSON.stringify({ id: user.id, rooms: roomsValue }) });
        if (!response.success) throw new Error(response.error || 'Failed to save rooms');
        user.rooms = response.rooms;
        card.querySelector('.user-pages-field').outerHTML = userPagesFieldHtml(user);  // the House Map follows the rooms
        card.querySelector('.user-order-field').outerHTML = userRoomOrderFieldHtml(user);  // and the rooms to order
        card.querySelector('.user-cameras-default').textContent = userCamerasDefaultLabel(user);
        card.querySelector('.user-cameras-note').textContent = userCamerasNote(user);
        card.querySelector('.user-rooms-note').textContent = Array.isArray(user.rooms)
            ? 'Sees only these rooms, their cameras and the Weather.' : 'Sees the whole house.';
        const saved = card.querySelector('.user-rooms-saved');
        saved.textContent = 'Saved';
        clearTimeout(saved.hideTimer);
        saved.hideTimer = setTimeout(() => { saved.textContent = ''; }, 1500);
    } catch (error) {
        console.error('Error saving rooms:', error);
        showError('Failed to save rooms: ' + error.message);
    }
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

        usersSharedRoomOrder = response.shared_room_order || [];
        const sortedUsers = response.users.sort((a, b) => a.username.localeCompare(b.username));
        usersById = new Map(sortedUsers.map(user => [String(user.id), user]));

        const cardsHtml = sortedUsers.map(user => {
            const ago = timeAgo(user.last_login);
            return `
                <div class="room-card" data-user-id="${user.id}">
                    <div class="room-card-header" data-onclick="toggleUserCard(${user.id})">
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
                                       autocomplete="off" data-onkeydown="if (event.key === 'Enter') this.blur()">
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
                            <label>Temperatures <span class="room-saved user-unit-saved" aria-live="polite"></span></label>
                            <select class="room-input user-unit-select">
                                <option value="F" ${user.temp_unit === 'C' ? '' : 'selected'}>°F (Fahrenheit)</option>
                                <option value="C" ${user.temp_unit === 'C' ? 'selected' : ''}>°C (Celsius)</option>
                            </select>
                        </div>
                        ${userRoomsFieldHtml(user)}
                        ${userCamerasFieldHtml(user)}
                        ${userPagesFieldHtml(user)}
                        ${userRoomOrderFieldHtml(user)}
                        <div class="group-rooms-field">
                            <label>New password</label>
                            <div class="room-input-group">
                                <input type="password" class="room-input user-password-input" autocomplete="new-password"
                                       data-onkeydown="if (event.key === 'Enter') setUserPassword(${user.id})">
                                <button data-onclick="setUserPassword(${user.id})" class="devices-btn user-password-btn">
                                    <i class="fas fa-key"></i> Set
                                </button>
                            </div>
                        </div>
                        <div class="group-rooms-field">
                            <label>Sessions</label>
                            <div class="user-sessions-box" data-user-id="${user.id}">
                                <button type="button" class="devices-btn" data-onclick="loadUserSessions(${user.id}, this)"><i class="fas fa-laptop"></i> Show signed-in devices</button>
                            </div>
                        </div>
                        <div class="user-meta">
                            <div><span>Last login</span>${formatUserDate(user.last_login)}${ago ? ` <small>(${ago})</small>` : ''}</div>
                            <div><span>Created</span>${formatUserDate(user.created_at)}</div>
                        </div>
                        <div class="room-actions">
                            ${Number(user.totp_enabled) === 1 ? `<button data-onclick="adminDisableTwoFactor(${user.id}, this.dataset.name)" data-name="${escapeHtml(user.username)}" class="devices-btn" title="For a lost phone: they sign in with just their password until they set it up again">
                                <i class="fas fa-key"></i> Turn off 2FA
                            </button>` : ''}
                            ${user.username !== window.homeioUser?.username ? `<button data-onclick="startViewAs(${user.id})" class="devices-btn" title="See HomeIO exactly as ${escapeHtml(user.username)} does">
                                <i class="fas fa-user-secret"></i> View as ${escapeHtml(user.username)}
                            </button>` : ''}
                            <button data-onclick="deleteUser(${user.id})" class="room-delete-btn">
                                <i class="fas fa-trash"></i> Delete user
                            </button>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        // Replace the cards, keeping an open new-user form at the top
        userList.querySelectorAll('.room-card[data-user-id]').forEach(card => card.remove());
        userList.insertAdjacentHTML('beforeend', cardsHtml);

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
        if (e.target.matches('.user-role-select')) {
            card.querySelector('.user-rooms-field').hidden = e.target.value === '1';  // admins see every room
            card.querySelector('.user-cameras-field').hidden = e.target.value === '1';  // and watch every camera
            card.querySelector('.user-pages-field').hidden = e.target.value === '1';  // and open every page
        }
        if (e.target.matches('.user-page-check')) saveUserPages(card.dataset.userId);
        if (e.target.matches('.user-unit-select')) saveUserTempUnit(card.dataset.userId, e.target);
        if (e.target.matches('.user-cameras-all, .user-camera-check')) {
            if (e.target.matches('.user-cameras-all') && !e.target.checked) {
                // Start the list from what they can watch now, so unticking changes nothing until a camera is changed
                const now = new Set((cameraList || []).filter(c => !c.view && (!Array.isArray(usersById.get(card.dataset.userId)?.rooms)
                    || (c.rooms || []).some(r => usersById.get(card.dataset.userId).rooms.includes(Number(r))))).map(c => c.id));
                card.querySelectorAll('.user-camera-check').forEach(box => { box.checked = now.has(box.value); });
            }
            saveUserCameras(card.dataset.userId);
        }
        if (e.target.matches('.user-rooms-all, .user-room-check')) {
            if (e.target.matches('.user-rooms-all') && !e.target.checked) {
                card.querySelectorAll('.user-room-check').forEach(box => { box.checked = false; });
            }
            saveUserRooms(card.dataset.userId);
        }
    });
});

// Login attempt history (admin only)
const LOGIN_RESULT_LABELS = {
    success: { label: 'Success', cls: 'login-result-success' },
    bad_password: { label: 'Wrong password', cls: 'login-result-failed' },
    unknown_user: { label: 'Unknown user', cls: 'login-result-unknown' },
    blocked: { label: 'Blocked', cls: 'login-result-blocked' },
    password_ok: { label: 'Password OK, code asked', cls: 'login-result-unknown' },
    '2fa_failed': { label: 'Wrong 2FA code', cls: 'login-result-failed' },
    '2fa_on': { label: '2FA turned on', cls: 'login-result-success' },
    '2fa_off': { label: '2FA turned off', cls: 'login-result-blocked' },
    passkey: { label: 'Success (passkey)', cls: 'login-result-success' },
    passkey_failed: { label: 'Passkey failed', cls: 'login-result-failed' },
    passkey_added: { label: 'Passkey added', cls: 'login-result-success' },
    passkey_removed: { label: 'Passkey removed', cls: 'login-result-blocked' },
    reauth: { label: 'Confirmed it\'s them', cls: 'login-result-success' },
    reauth_failed: { label: 'Confirm failed', cls: 'login-result-failed' },
    oidc: { label: 'Success (Keycloak)', cls: 'login-result-success' },
    oidc_failed: { label: 'Keycloak failed', cls: 'login-result-failed' },
    oidc_linked: { label: 'Linked to Keycloak', cls: 'login-result-success' },
    oidc_provisioned: { label: 'Account created (Keycloak)', cls: 'login-result-success' },
    oidc_no_account: { label: 'No account (Keycloak)', cls: 'login-result-unknown' },
    oidc_logout: { label: 'Signed out by Keycloak', cls: 'login-result-unknown' },
    disabled: { label: 'Refused: account off', cls: 'login-result-blocked' },
    account_disabled: { label: 'Account turned off', cls: 'login-result-blocked' },
    account_enabled: { label: 'Account turned on', cls: 'login-result-success' },
    session_ended: { label: 'Device signed out', cls: 'login-result-unknown' }
};

// The Login History tab of Configuration > Users
function showLoginHistory() {
    showUserManagement('logins');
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
    document.querySelectorAll('#user-logins-panel .login-range-btn').forEach(btn =>
        btn.classList.toggle('active', Number(btn.dataset.days) === days));
    showPeriodNav('logins', days * 24, hours => loadLoginHistory(hours / 24));
    const asked = `days=${days}${periodQuery('logins', days * 24)}`;
    body.dataset.asked = asked;
    body.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading login history...</div>';

    try {
        const response = await apiFetch(`login-history?${asked}`);
        if (body.dataset.asked !== asked) return;  // another period since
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

// View as (view-as.php): see HomeIO as this user - their rooms and menus - until "Back to ..." in the bar at the top
async function startViewAs(userId, retried) {
    try {
        const response = await fetch('view-as.php', { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ user_id: userId }) });
        const data = await response.json();
        // Acting as someone needs a fresh second factor (auth.php step-up MFA): ask (js/reauth.js), then try once more
        if (!data.success && !retried && await reauthHandle(data)) return startViewAs(userId, true);
        if (!data.success) throw new Error(data.error || 'Could not switch');
        try { localStorage.removeItem('selectedPage'); } catch (e) { /* storage blocked */ }
        window.location.href = window.location.pathname;  // the page, fresh, as them
    } catch (error) {
        showError('View as failed: ' + error.message);
    }
}

async function stopViewAs() {
    try {
        await fetch('view-as.php', { method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ stop: true }) });
    } finally {
        window.location.href = window.location.pathname;
    }
}

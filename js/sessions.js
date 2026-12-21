// js/sessions.js - Signed-in devices (account-sessions.php, shared/sessions.php).
//   Account > Signed-in devices: where you're signed in; sign a device out, or every device but this one.
//   Users > a user > Sessions (administrators): their devices; sign one or all out; turn the account off or on.
// Administrators' actions on someone else ask "Confirm it's you" first (js/reauth.js).

async function sessionsCall(params, body, retried) {
    const url = 'account-sessions.php' + (params ? `?${new URLSearchParams(params)}` : '');
    const response = await fetch(url, body ? { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { credentials: 'same-origin', cache: 'no-store' });
    const data = await response.json().catch(() => ({ success: false, error: 'No answer' }));
    if (!data.success && !retried && typeof reauthHandle === 'function' && await reauthHandle(data)) return sessionsCall(params, body, true);
    if (!data.success) throw new Error(data.error || 'Failed');
    return data;
}

function sessionsAgo(seconds) {
    const s = Math.max(0, Date.now() / 1000 - seconds);
    if (s < 120) return 'active now';
    if (s < 3600) return `${Math.round(s / 60)} min ago`;
    if (s < 86400) return `${Math.round(s / 3600)} h ago`;
    return `${Math.round(s / 86400)} days ago`;
}

// endAction(session) -> the Sign out button's data-onclick (none for this device)
function sessionsListHtml(sessions, endAction) {
    if (!sessions.length) return '<p class="twofa-status"><i class="fas fa-circle-minus"></i> Not signed in anywhere</p>';
    const icon = d => /iPhone|Android/.test(d) ? 'fa-mobile-screen' : /iPad/.test(d) ? 'fa-tablet-screen-button' : 'fa-display';
    return `<ul class="passkey-list session-list">${sessions.map(s => `
        <li>
            <i class="fas ${icon(s.device)}"></i>
            <div>
                <strong>${escapeHtml(s.device)}${s.current ? ' <span class="user-role session-here">This device</span>' : ''}</strong>
                <small>${escapeHtml(s.method)} · ${escapeHtml(s.where)}${s.ip ? ` (${escapeHtml(s.ip)})` : ''} · ${sessionsAgo(s.seen)}${s.remembered ? ' · remembered' : ''}</small>
                <small>Signed in ${new Date(s.created * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}</small>
            </div>
            ${s.current ? '' : `<button type="button" class="room-delete-btn" data-onclick="${endAction(s)}">Sign out</button>`}
        </li>`).join('')}</ul>`;
}

// ---- Account > Signed-in devices
async function loadMySessions() {
    const box = document.getElementById('sessions-box');
    if (!box) return;
    try {
        const { sessions } = await sessionsCall();
        const others = sessions.filter(s => !s.current).length;
        box.innerHTML = sessionsListHtml(sessions, s => `endMySession(${s.id}, this)`)
            + (others ? `<button type="button" class="devices-btn" data-onclick="endOtherSessions(this)"><i class="fas fa-right-from-bracket"></i> Sign out all other devices</button>` : '');
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

async function endMySession(id, button) {
    if (button) button.disabled = true;
    try {
        await sessionsCall(null, { action: 'end', id });
    } catch (error) {
        alert(error.message);
    }
    loadMySessions();
}

async function endOtherSessions(button) {
    if (!confirm('Sign out every other device? They\'ll need to sign in again.')) return;
    if (button) button.disabled = true;
    try {
        await sessionsCall(null, { action: 'end_others' });
    } catch (error) {
        alert(error.message);
    }
    loadMySessions();
}

// ---- Users > a user > Sessions (administrators)
async function loadUserSessions(userId, button) {
    const box = (button?.closest('.user-sessions-box')) || document.querySelector(`.user-sessions-box[data-user-id="${userId}"]`);
    if (!box) return;
    box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    try {
        const data = await sessionsCall({ user_id: userId });
        const self = usersById.get(String(userId))?.username === window.homeioUser?.username && !window.homeioUser?.viewing_as_by;
        box.innerHTML = `
            ${data.disabled ? `<p class="session-off"><i class="fas fa-ban"></i> Turned off${data.disabled_reason ? `: ${escapeHtml(data.disabled_reason.replace(/^(directory|admin): /, ''))}` : ''}</p>` : ''}
            ${sessionsListHtml(data.sessions, s => `endUserSession(${userId}, ${s.id}, this)`)}
            <div class="room-actions">
                ${data.sessions.length ? `<button type="button" class="devices-btn" data-onclick="endAllUserSessions(${userId}, this)"><i class="fas fa-right-from-bracket"></i> Sign out everywhere</button>` : ''}
                ${self ? '' : data.disabled
                    ? `<button type="button" class="devices-btn" data-onclick="setUserDisabled(${userId}, false, this)"><i class="fas fa-user-check"></i> Turn account on</button>`
                    : `<button type="button" class="room-delete-btn" data-onclick="setUserDisabled(${userId}, true, this)"><i class="fas fa-user-slash"></i> Turn account off</button>`}
            </div>
            ${data.keycloak ? '<small class="user-rooms-note">Signs in with Keycloak: leaving HomeIO Users in Active Directory turns this account off by itself.</small>' : ''}`;
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

async function endUserSession(userId, id, button) {
    if (button) button.disabled = true;
    try {
        await sessionsCall(null, { action: 'end', id, user_id: userId });
    } catch (error) {
        alert(error.message);
    }
    loadUserSessions(userId);
}

async function endAllUserSessions(userId, button) {
    const name = usersById.get(String(userId))?.username || 'this user';
    if (!confirm(`Sign ${name} out of every device?`)) return;
    if (button) button.disabled = true;
    try {
        await sessionsCall(null, { action: 'end_all', user_id: userId });
    } catch (error) {
        alert(error.message);
    }
    loadUserSessions(userId);
}

async function setUserDisabled(userId, off, button) {
    const name = usersById.get(String(userId))?.username || 'this user';
    if (off && !confirm(`Turn off ${name}'s account? They're signed out everywhere and can't sign in until it's turned on again.`)) return;
    if (button) button.disabled = true;
    try {
        await sessionsCall(null, { action: off ? 'disable' : 'enable', user_id: userId });
        if (typeof loadUserList === 'function') await loadUserList();
        const card = document.querySelector(`.room-card[data-user-id="${userId}"]`);
        if (card && !card.classList.contains('expanded')) toggleUserCard(userId);
        loadUserSessions(userId);
    } catch (error) {
        alert(error.message);
        if (button) button.disabled = false;
    }
}

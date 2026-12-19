// js/account.js - Account: two-factor sign-in for the signed-in user (account-2fa.php, shared/totp.php). Set up with an
// authenticator app (scan the QR code or type the key), confirm with a code, then keep the ten backup codes somewhere
// safe; later, new backup codes or turning it off (each needs a current code).

async function twoFactorCall(body) {
    const response = await fetch('account-2fa.php', body ? { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { credentials: 'same-origin' });
    const data = await response.json().catch(() => ({ success: false, error: 'No answer' }));
    if (!data.success) throw new Error(data.error || 'Failed');
    return data;
}

function showAccount() {
    document.getElementById('account-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'account-popup';
    popup.innerHTML = `
        <div class="popup-container account-container">
            <div class="popup-header">
                <h3><i class="fas fa-user-shield"></i> Account</h3>
                <button onclick="document.getElementById('account-popup').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="account-section">
                    <h4>Signed in as ${escapeHtml(window.homeioUser?.username || '')}</h4>
                </div>
                <div class="account-section">
                    <h4><i class="fas fa-key"></i> Two-factor sign-in</h4>
                    <p class="camera-settings-note">After your password, HomeIO also asks for a 6-digit code from an authenticator app on
                        your phone (Google Authenticator, Microsoft Authenticator, 1Password, Authy...). A device you tick
                        "Remember me" on stays signed in without asking again.</p>
                    <div id="twofa-box"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadTwoFactor();
}

async function loadTwoFactor() {
    const box = document.getElementById('twofa-box');
    if (!box) return;
    try {
        const status = await twoFactorCall();
        box.innerHTML = status.enabled ? `
            <p class="twofa-status on"><i class="fas fa-circle-check"></i> On · ${status.backup_left} backup code${status.backup_left === 1 ? '' : 's'} left</p>
            ${status.backup_left <= 3 ? '<p class="camera-settings-note"><strong>Few backup codes left:</strong> make new ones.</p>' : ''}
            <div class="twofa-row">
                <input type="text" id="twofa-code" class="room-input" inputmode="numeric" autocomplete="one-time-code" placeholder="Code from your app" maxlength="11">
                <button type="button" class="devices-btn" onclick="twoFactorAction('backup')"><i class="fas fa-list-ol"></i> New backup codes</button>
                <button type="button" class="room-delete-btn" onclick="twoFactorAction('disable')"><i class="fas fa-power-off"></i> Turn off</button>
            </div>
            <div id="twofa-codes"></div>`
            : `
            <p class="twofa-status"><i class="fas fa-circle-minus"></i> Off</p>
            <button type="button" class="devices-btn" onclick="startTwoFactor()"><i class="fas fa-shield-halved"></i> Set up two-factor sign-in</button>`;
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

async function startTwoFactor() {
    const box = document.getElementById('twofa-box');
    try {
        const setup = await twoFactorCall({ action: 'start' });
        box.innerHTML = `
            <ol class="twofa-steps">
                <li>In your authenticator app, add an account and scan this code:
                    <div class="twofa-qr">${setup.qr || ''}</div>
                    <small>Can't scan? Enter this key instead (time-based): <code class="twofa-secret">${escapeHtml(setup.secret)}</code></small>
                </li>
                <li>Enter the 6-digit code the app shows for HomeIO:
                    <div class="twofa-row">
                        <input type="text" id="twofa-code" class="room-input" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456"
                               onkeydown="if (event.key === 'Enter') confirmTwoFactor()">
                        <button type="button" class="save-btn" onclick="confirmTwoFactor()">Turn on</button>
                        <button type="button" class="cancel-btn" onclick="loadTwoFactor()">Cancel</button>
                    </div>
                </li>
            </ol>`;
        document.getElementById('twofa-code')?.focus();
    } catch (error) {
        showError(error.message);
    }
}

function twoFactorCodesHtml(codes, title) {
    return `
        <div class="twofa-codes">
            <p><strong>${title}</strong> Each works once, in place of a code from the app (if you lose your phone). Save them
                somewhere safe now: they aren't shown again.</p>
            <pre>${codes.map(escapeHtml).join('\n')}</pre>
            <button type="button" class="devices-btn" onclick="navigator.clipboard?.writeText(this.previousElementSibling.textContent); this.textContent = 'Copied'">
                <i class="fas fa-copy"></i> Copy</button>
            <button type="button" class="devices-btn" onclick="downloadTwoFactorCodes(this.parentElement.querySelector('pre').textContent)">
                <i class="fas fa-download"></i> Download</button>
        </div>`;
}

function downloadTwoFactorCodes(text) {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob([`HomeIO backup codes for ${window.homeioUser?.username || ''}\n\n${text}\n`], { type: 'text/plain' }));
    link.download = 'homeio-backup-codes.txt';
    link.click();
    URL.revokeObjectURL(link.href);
}

async function confirmTwoFactor() {
    const code = document.getElementById('twofa-code')?.value || '';
    try {
        const result = await twoFactorCall({ action: 'confirm', code });
        document.getElementById('twofa-box').innerHTML = `
            <p class="twofa-status on"><i class="fas fa-circle-check"></i> Two-factor sign-in is on</p>
            ${twoFactorCodesHtml(result.backup_codes, 'Your backup codes.')}
            <button type="button" class="save-btn" onclick="loadTwoFactor()">Done</button>`;
    } catch (error) {
        showError(error.message);
    }
}

async function twoFactorAction(action) {
    const code = document.getElementById('twofa-code')?.value || '';
    if (!code) {
        showError('Enter a code from your app first');
        return;
    }
    if (action === 'disable' && !confirm('Turn off two-factor sign-in? Signing in will need only your password.')) return;
    try {
        const result = await twoFactorCall({ action, code });
        if (action === 'backup') {
            await loadTwoFactor();
            document.getElementById('twofa-codes').innerHTML = twoFactorCodesHtml(result.backup_codes, 'New backup codes (the old ones no longer work).');
        } else {
            loadTwoFactor();
        }
    } catch (error) {
        showError(error.message);
    }
}

// Users > a user (admins): turn two-factor off for someone who lost their phone
async function adminDisableTwoFactor(userId, username) {
    if (!confirm(`Turn off two-factor sign-in for ${username}? They'll sign in with just their password until they set it up again.`)) return;
    try {
        await twoFactorCall({ action: 'admin_disable', user: userId });
        if (typeof loadUserList === 'function') loadUserList();
    } catch (error) {
        showError(error.message);
    }
}

// js/account.js - Account: two-factor sign-in for the signed-in user (account-2fa.php, shared/totp.php). Set up with an
// authenticator app (scan the QR code or type the key), confirm with a code, then keep the ten backup codes somewhere
// safe; later, new backup codes or turning it off (each needs a current code).

async function twoFactorCall(body, retried) {
    const response = await fetch('account-2fa.php', body ? { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { credentials: 'same-origin' });
    const data = await response.json().catch(() => ({ success: false, error: 'No answer' }));
    // Needs a fresh second factor (auth.php step-up MFA): ask (js/reauth.js), then try once more
    if (!data.success && !retried && typeof reauthHandle === 'function' && await reauthHandle(data)) return twoFactorCall(body, true);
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
                <button data-onclick="document.getElementById('account-popup').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="account-section">
                    <h4>Signed in as ${escapeHtml(window.homeioUser?.username || '')}</h4>
                </div>
                ${window.homeioUser?.keycloak_only ? `
                <div class="account-section">
                    <h4><i class="fas fa-key"></i> Password, authenticator and passkeys</h4>
                    <p class="camera-settings-note">You sign in to HomeIO through Keycloak, with your password and an authenticator
                        code, or with a passkey. Change your password, set up a new phone, or add a passkey (Face ID, fingerprint)
                        in your Keycloak account.</p>
                    <a class="devices-btn" href="/auth/realms/homeio/account/account-security/signing-in" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Open my Keycloak account</a>
                </div>` : `
                <div class="account-section">
                    <h4><i class="fas fa-key"></i> Two-factor sign-in</h4>
                    <p class="camera-settings-note">After your password, HomeIO also asks for a 6-digit code from an authenticator app on
                        your phone (Google Authenticator, Microsoft Authenticator, 1Password, Authy...). A device you tick
                        "Remember me" on stays signed in without asking again.</p>
                    <div id="twofa-box"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                </div>
                <div class="account-section">
                    <h4><i class="fas fa-fingerprint"></i> Passkeys</h4>
                    <p class="camera-settings-note">Sign in with your phone's or computer's own lock (fingerprint, face or PIN) instead
                        of your password and code. Add one on each device you use; the device keeps the key, HomeIO only the
                        matching public part. Works at https://rotorcoder.com.</p>
                    <div id="passkey-box"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                </div>`}
                <div class="account-section">
                    <h4><i class="fas fa-laptop"></i> Signed-in devices</h4>
                    <p class="camera-settings-note">Everywhere you're signed in to HomeIO right now. Sign out a device you don't
                        recognize, or one you've lost, then change your password.</p>
                    <div id="sessions-box"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                </div>
            </div>
        </div>`;
    document.body.appendChild(popup);
    popup.style.display = 'block';
    if (!window.homeioUser?.keycloak_only) {
        loadTwoFactor();
        loadPasskeys();
    }
    if (typeof loadMySessions === 'function') loadMySessions();  // js/sessions.js
}

// Account > Passkeys (passkey.php, js/webauthn.js)
async function loadPasskeys(list) {
    const box = document.getElementById('passkey-box');
    if (!box) return;
    if (typeof passkeySupported !== 'function' || !passkeySupported()) {
        box.innerHTML = '<p class="camera-settings-note">This browser can\'t use passkeys.</p>';
        return;
    }
    try {
        const passkeys = list || (await passkeyCall()).passkeys;
        const when = t => t ? new Date(t * 1000).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }) : 'never';
        box.innerHTML = `
            ${passkeys.length ? `<ul class="passkey-list">${passkeys.map(p => `
                <li>
                    <i class="fas fa-key"></i>
                    <div><strong>${escapeHtml(p.name)}</strong><small>Added ${when(p.created)} · last used ${when(p.used)}</small></div>
                    <button type="button" class="devices-btn" data-onclick="renamePasskey(${p.id}, this.dataset.name)" data-name="${escapeHtml(p.name)}">Rename</button>
                    <button type="button" class="room-delete-btn" data-onclick="removePasskey(${p.id}, this.dataset.name)" data-name="${escapeHtml(p.name)}">Remove</button>
                </li>`).join('')}</ul>` : '<p class="twofa-status"><i class="fas fa-circle-minus"></i> None yet</p>'}
            <button type="button" class="devices-btn" data-onclick="addPasskey()"><i class="fas fa-plus"></i> Add a passkey on this device</button>`;
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function passkeyDefaultName() {
    const ua = navigator.userAgent;
    const device = /iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android phone'
        : /Windows/.test(ua) ? 'Windows PC' : /Mac OS X/.test(ua) ? 'Mac' : 'This device';
    return device;
}

async function addPasskey() {
    const name = prompt('A name for this passkey (so you can tell them apart):', passkeyDefaultName());
    if (name === null) return;
    try {
        loadPasskeys(await passkeyRegister(name.trim() || passkeyDefaultName()));
    } catch (error) {
        showError(passkeyErrorText(error));
    }
}

async function renamePasskey(id, current) {
    const name = prompt('New name:', current);
    if (!name || !name.trim()) return;
    try {
        loadPasskeys((await passkeyCall({ action: 'rename', id, name: name.trim() })).passkeys);
    } catch (error) {
        showError(error.message);
    }
}

async function removePasskey(id, name) {
    if (!confirm(`Remove the passkey "${name}"? Also delete it from that device's passwords/passkeys list.`)) return;
    try {
        loadPasskeys((await passkeyCall({ action: 'delete', id })).passkeys);
    } catch (error) {
        showError(error.message);
    }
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
                <button type="button" class="devices-btn" data-onclick="twoFactorAction('backup')"><i class="fas fa-list-ol"></i> New backup codes</button>
                <button type="button" class="room-delete-btn" data-onclick="twoFactorAction('disable')"><i class="fas fa-power-off"></i> Turn off</button>
            </div>
            <div id="twofa-codes"></div>`
            : `
            <p class="twofa-status"><i class="fas fa-circle-minus"></i> Off</p>
            <button type="button" class="devices-btn" data-onclick="startTwoFactor()"><i class="fas fa-shield-halved"></i> Set up two-factor sign-in</button>`;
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
                               data-onkeydown="if (event.key === 'Enter') confirmTwoFactor()">
                        <button type="button" class="save-btn" data-onclick="confirmTwoFactor()">Turn on</button>
                        <button type="button" class="cancel-btn" data-onclick="loadTwoFactor()">Cancel</button>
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
            <button type="button" class="devices-btn" data-onclick="navigator.clipboard?.writeText(this.previousElementSibling.textContent); this.textContent = 'Copied'">
                <i class="fas fa-copy"></i> Copy</button>
            <button type="button" class="devices-btn" data-onclick="downloadTwoFactorCodes(this.parentElement.querySelector('pre').textContent)">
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
            <button type="button" class="save-btn" data-onclick="loadTwoFactor()">Done</button>`;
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

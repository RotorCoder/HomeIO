// js/reauth.js - "Confirm it's you" (auth.php step-up MFA). An admin change, View as, or a change to how you sign in
// needs a second factor proven in the last few minutes; the server refuses with 403 {reauth: true} and the caller
// (js/api-secure.js apiFetch, js/account.js, js/webauthn.js, js/users.js) asks here, then sends the request once more.
// Confirm with a passkey (passkey.php, js/webauthn.js) or a code from the authenticator app (reauth.php), or, signed in
// with Keycloak, a fresh Keycloak sign-in in a new window (oidc-login.php?stepup=1; this page waits for it to count).
// An administrator with no second factor at all gets {mfa_setup: true}: a note that sends them to Account to set one up.
// Self-contained (its own styles), so frigate-sso.php can use it on its own page too.

let reauthWaiting = null;

function reauthStyles() {
    if (document.getElementById('reauth-styles')) return;
    const style = document.createElement('style');
    style.id = 'reauth-styles';
    style.textContent = `
        .reauth-overlay { position: fixed; inset: 0; z-index: 100000; background: rgba(0, 0, 0, .6); display: flex;
            align-items: center; justify-content: center; padding: 1rem; }
        .reauth-box { background: #242424; color: #e6e6e6; border: 1px solid #3a3a3a; border-radius: 8px; width: 100%;
            max-width: 380px; padding: 1.25rem; box-shadow: 0 4px 12px rgba(0, 0, 0, .4);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        .reauth-box h3 { margin: 0 0 .5rem; font-size: 1.15rem; }
        .reauth-box p { margin: 0 0 1rem; color: #b0b0b0; font-size: .95rem; line-height: 1.4; }
        .reauth-box button { width: 100%; padding: .7rem; border-radius: 6px; font-size: 1rem; cursor: pointer;
            border: 1px solid #444; background: transparent; color: #ddd; margin-top: .5rem; }
        .reauth-box button.reauth-main { background: #d4d4d4; color: #181818; border-color: #d4d4d4; }
        .reauth-box input { width: 100%; box-sizing: border-box; padding: .7rem; border: 1px solid #3a3a3a; border-radius: 6px;
            background: #181818; color: #e6e6e6; font-size: 1.15rem; letter-spacing: .2em; text-align: center; }
        .reauth-or { text-align: center; color: #777; font-size: .85rem; margin: .75rem 0 .25rem; }
        .reauth-error { color: #fca5a5; font-size: .9rem; margin-top: .75rem; min-height: 1em; }
    `;
    document.head.appendChild(style);
}

// Ask for a second factor: true once confirmed, false if cancelled. Requests refused together share one prompt.
function reauthPrompt() {
    if (!reauthWaiting) reauthWaiting = reauthShow().finally(() => { reauthWaiting = null; });
    return reauthWaiting;
}

// For a refused reply: true when the caller should send its request again
async function reauthHandle(data) {
    if (data?.reauth) return reauthPrompt();
    if (data?.mfa_setup) reauthSetupGate();
    return false;
}

async function reauthShow() {
    let status;
    try {
        status = await (await fetch('reauth.php', { credentials: 'same-origin', cache: 'no-store' })).json();
    } catch (error) {
        return false;
    }
    if (!status?.success) return false;
    if (status.fresh) return true;  // confirmed in another tab meanwhile
    const passkeys = status.passkeys > 0 && typeof passkeySupported === 'function' && passkeySupported();
    if (!passkeys && !status.totp && !status.keycloak) {
        reauthSetupGate();
        return false;
    }

    reauthStyles();
    return new Promise(resolve => {
        const overlay = document.createElement('div');
        overlay.className = 'reauth-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.innerHTML = `
            <div class="reauth-box">
                <h3>Confirm it's you</h3>
                <p>This change needs ${[passkeys && 'your passkey', status.totp && 'a code from your authenticator app', status.keycloak && 'a fresh Keycloak sign-in'].filter(Boolean).join(' or ')}.
                   You won't be asked again for ${Math.round((status.window || 600) / 60)} minutes.</p>
                ${passkeys ? '<button type="button" class="reauth-main" data-act="passkey">Use a passkey</button>' : ''}
                ${passkeys && status.totp ? '<div class="reauth-or">or</div>' : ''}
                ${status.keycloak ? `<button type="button" class="${passkeys || status.totp ? '' : 'reauth-main'}" data-act="keycloak">Confirm with Keycloak</button>` : ''}
                ${status.keycloak && status.totp ? '<div class="reauth-or">or</div>' : ''}
                ${status.totp ? `
                    <input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="11" placeholder="Code" aria-label="Code from your app">
                    <button type="button" class="${passkeys ? '' : 'reauth-main'}" data-act="code">Confirm with code</button>` : ''}
                <button type="button" data-act="cancel">Cancel</button>
                <div class="reauth-error" aria-live="polite"></div>
            </div>`;
        const error = overlay.querySelector('.reauth-error');
        const input = overlay.querySelector('input');
        const finish = ok => {
            overlay.remove();
            resolve(ok);
        };
        const sendCode = async () => {
            error.textContent = '';
            try {
                const response = await fetch('reauth.php', { method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ code: input.value }) });
                const data = await response.json();
                if (!data.success) throw new Error(data.error || 'Failed');
                finish(true);
            } catch (e) {
                error.textContent = e.message;
                input.select();
            }
        };
        // Keycloak: its sign-in opens in a new window; this one checks every 2 s until it counts (up to 5 minutes)
        let keycloakTimer = null;
        const confirmWithKeycloak = () => {
            error.textContent = 'Finish signing in to Keycloak in the new window...';
            const path = location.pathname.replace(/[^/]*$/, '');
            window.open(`${path}oidc-login.php?stepup=1&return=${encodeURIComponent(path + 'oidc-done.php')}`, 'homeio-keycloak');
            clearInterval(keycloakTimer);
            const started = Date.now();
            keycloakTimer = setInterval(async () => {
                if (!overlay.isConnected || Date.now() - started > 300000) return clearInterval(keycloakTimer);
                try {
                    const now = await (await fetch('reauth.php', { credentials: 'same-origin', cache: 'no-store' })).json();
                    if (now?.fresh) {
                        clearInterval(keycloakTimer);
                        finish(true);
                    }
                } catch (e) { /* try again */ }
            }, 2000);
        };
        overlay.addEventListener('click', async event => {
            const act = event.target.closest('button')?.dataset.act;
            if (act === 'cancel') finish(false);
            if (act === 'code') sendCode();
            if (act === 'keycloak') confirmWithKeycloak();
            if (act === 'passkey') {
                error.textContent = '';
                try {
                    await passkeyReauth();
                    finish(true);
                } catch (e) {
                    error.textContent = typeof passkeyErrorText === 'function' ? passkeyErrorText(e) : e.message;
                }
            }
        });
        input?.addEventListener('keydown', event => { if (event.key === 'Enter') sendCode(); });
        overlay.addEventListener('keydown', event => { if (event.key === 'Escape') finish(false); });
        document.body.appendChild(overlay);
        (passkeys ? overlay.querySelector('[data-act="passkey"]') : input || overlay.querySelector('[data-act="keycloak"]'))?.focus();
    });
}

// An administrator with no second factor: admin screens stay closed until they set one up in Account
function reauthSetupGate() {
    if (document.getElementById('reauth-setup')) return;
    reauthStyles();
    const overlay = document.createElement('div');
    overlay.className = 'reauth-overlay';
    overlay.id = 'reauth-setup';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.innerHTML = `
        <div class="reauth-box">
            <h3>Set up a second factor</h3>
            <p>Administrators need two-factor sign-in or a passkey. Admin screens and changes stay closed until you set one up.</p>
            <button type="button" class="reauth-main" data-act="setup">Set it up now</button>
            <button type="button" data-act="later">Later</button>
        </div>`;
    overlay.addEventListener('click', event => {
        const act = event.target.closest('button')?.dataset.act;
        if (!act) return;
        overlay.remove();
        if (act === 'setup') {
            if (typeof showAccount === 'function') showAccount();
            else window.location.href = 'index.php';
        }
    });
    document.body.appendChild(overlay);
}

// index.php: an administrator who has no second factor is asked to set one up as soon as the page opens
document.addEventListener('DOMContentLoaded', () => {
    if (window.homeioUser?.mfa_setup) reauthSetupGate();
});

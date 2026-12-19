// js/webauthn.js - Passkeys in the browser (passkey.php): turns passkey.php's options (binary fields as base64url) into
// what navigator.credentials wants, and the device's answer back into base64url. Used by login.php (sign in) and
// js/account.js (add a passkey) and js/reauth.js (confirm it's you).

const passkeySupported = () => typeof window.PublicKeyCredential === 'function' && !!navigator.credentials?.create;

function passkeyB64ToBytes(text) {
    const b64 = text.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((text.length + 3) % 4);
    return Uint8Array.from(atob(b64), c => c.charCodeAt(0)).buffer;
}

function passkeyBytesToB64(buffer) {
    let text = '';
    new Uint8Array(buffer).forEach(b => { text += String.fromCharCode(b); });
    return btoa(text).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

async function passkeyCall(body, retried) {
    const response = await fetch('passkey.php', body ? { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { credentials: 'same-origin' });
    const data = await response.json().catch(() => ({ success: false, error: 'No answer' }));
    // Needs a fresh second factor (auth.php step-up MFA): ask (js/reauth.js), then try once more
    if (!data.success && !retried && typeof reauthHandle === 'function' && await reauthHandle(data)) return passkeyCall(body, true);
    if (!data.success) throw new Error(data.error || 'Failed');
    return data;
}

// The device's own message for a cancelled or refused prompt, in plain words
function passkeyErrorText(error) {
    if (error?.name === 'NotAllowedError') return 'Cancelled, or the passkey prompt timed out.';
    if (error?.name === 'InvalidStateError') return 'This device already has a passkey for your account.';
    if (error?.name === 'SecurityError') return 'Passkeys only work at https://rotorcoder.com (not an IP address).';
    return error?.message || 'Passkey failed';
}

// Sign in: the device offers the HomeIO passkeys it holds; true when signed in
async function passkeySignIn(remember) {
    const { options } = await passkeyCall({ action: 'login_options' });
    const pk = options.publicKey;
    pk.challenge = passkeyB64ToBytes(pk.challenge);
    (pk.allowCredentials || []).forEach(c => { c.id = passkeyB64ToBytes(c.id); });
    const credential = await navigator.credentials.get({ publicKey: pk });
    await passkeyCall({
        action: 'login_finish', remember: !!remember,
        id: passkeyBytesToB64(credential.rawId),
        clientDataJSON: passkeyBytesToB64(credential.response.clientDataJSON),
        authenticatorData: passkeyBytesToB64(credential.response.authenticatorData),
        signature: passkeyBytesToB64(credential.response.signature)
    });
    return true;
}

// Add a passkey for the signed-in user; returns the updated list
async function passkeyRegister(name) {
    const { options } = await passkeyCall({ action: 'register_options' });
    const pk = options.publicKey;
    pk.challenge = passkeyB64ToBytes(pk.challenge);
    pk.user.id = passkeyB64ToBytes(pk.user.id);
    (pk.excludeCredentials || []).forEach(c => { c.id = passkeyB64ToBytes(c.id); });
    const credential = await navigator.credentials.create({ publicKey: pk });
    const result = await passkeyCall({
        action: 'register_finish', name,
        clientDataJSON: passkeyBytesToB64(credential.response.clientDataJSON),
        attestationObject: passkeyBytesToB64(credential.response.attestationObject)
    });
    return result.passkeys;
}

// Confirm it's you (js/reauth.js): one of the signed-in account's own passkeys, with the device's own check
async function passkeyReauth() {
    const { options } = await passkeyCall({ action: 'reauth_options' });
    const pk = options.publicKey;
    pk.challenge = passkeyB64ToBytes(pk.challenge);
    (pk.allowCredentials || []).forEach(c => { c.id = passkeyB64ToBytes(c.id); });
    const credential = await navigator.credentials.get({ publicKey: pk });
    await passkeyCall({
        action: 'reauth_finish',
        id: passkeyBytesToB64(credential.rawId),
        clientDataJSON: passkeyBytesToB64(credential.response.clientDataJSON),
        authenticatorData: passkeyBytesToB64(credential.response.authenticatorData),
        signature: passkeyBytesToB64(credential.response.signature)
    });
    return true;
}

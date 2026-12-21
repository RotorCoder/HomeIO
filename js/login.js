// js/login.js - The sign-in page's passkey button (login.php; passkey.php, js/webauthn.js). A file of its own: the
// Content-Security-Policy allows no inline JavaScript.
if (document.getElementById('passkey-login') && passkeySupported()) {
    document.getElementById('passkey-login').hidden = false;
    document.getElementById('passkey-btn').addEventListener('click', async () => {
        const message = document.getElementById('error-message');
        try {
            await passkeySignIn(document.getElementById('remember_me')?.checked);
            window.location.href = 'index.php';
        } catch (error) {
            message.textContent = passkeyErrorText(error);
            message.style.display = 'block';
        }
    });
}

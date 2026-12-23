// js/app-build.js - Reload an open page when HomeIO has been updated (shared/app_build.php), so fixes reach a phone
// that's left on HomeIO. Checked when the page comes back into view (reloaded straight away, before it's used) and
// every minute while it's on screen (reloaded only when nothing is open or being typed in, and it hasn't been touched
// for 20 seconds, so nothing is lost).
(function () {
    const meta = document.querySelector('meta[name="homeio-build"]');
    if (!meta) return;
    const current = meta.content;
    let lastTouch = Date.now();
    ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach(type =>
        addEventListener(type, () => { lastTouch = Date.now(); }, { passive: true, capture: true }));

    function busy() {
        const el = document.activeElement;
        if (el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName))) return true;
        // any popup on screen
        return [...document.querySelectorAll('.popup-overlay, [id$="-popup"], dialog[open]')]
            .some(p => p.getClientRects().length && getComputedStyle(p).display !== 'none' && getComputedStyle(p).visibility !== 'hidden');
    }

    async function check(returning) {
        if (document.hidden) return;
        try {
            const r = await fetch('app-build.php', { cache: 'no-store', credentials: 'same-origin' });
            if (!r.ok) return;
            const { build } = await r.json();
            if (!build || build === current) return;
            if (returning || (!busy() && Date.now() - lastTouch > 20000)) location.reload();
        } catch (e) { /* offline: next time */ }
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(true); });
    setInterval(() => check(false), 60000);
})();

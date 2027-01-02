// js/popups.js - Closing popups without reaching for the top of a tall phone:
//   * Back (the phone's back button or gesture, or the browser's) closes the popup on top, one at a time
//   * on phones, popups with no buttons of their own at the bottom get a Close bar there
// It watches for popups opening and closing (.popup-overlay, the full-screen camera), so each popup's own code
// stays as it is: Back presses that popup's close button, so it cleans up exactly as a tap on ✕ would.

(function () {
    const POPUPS = '.popup-overlay, .camera-viewer';
    let open = [];       // the popups open now, in the order they opened (the last one is on top)
    let pushed = 0;      // history entries added for them
    let ownBacks = 0;    // history.back() calls made here (a popup closed with ✕), not the user's Back

    const isOpen = el => el.isConnected && getComputedStyle(el).display !== 'none';

    function closeButton(popup) {
        return popup.querySelector('.popup-header .close-popup-btn, .close-popup-btn, .camera-viewer-close');
    }

    function close(popup) {
        const button = closeButton(popup);
        if (button) {
            button.click();
        } else {
            popup.style.display = 'none';
        }
    }

    // Phones: a Close button at the bottom, unless the popup already has its own bottom buttons (Cancel / Save)
    function addCloseBar(popup) {
        if (!popup.classList.contains('popup-overlay')) return;
        const container = popup.querySelector('.popup-container');
        if (!container || container.querySelector(':scope > .popup-close-bar, :scope > .device-picker-buttons')) return;
        const bar = document.createElement('div');
        bar.className = 'popup-close-bar';
        bar.innerHTML = '<button type="button"><i class="fas fa-chevron-down"></i> Close</button>';
        bar.querySelector('button').addEventListener('click', () => close(popup));
        container.appendChild(bar);
    }

    // Keep one history entry per open popup: add one as a popup opens, take one back as it closes
    function scan() {
        const now = [...document.querySelectorAll(POPUPS)].filter(isOpen);
        const before = open.length;
        const kept = open.filter(el => now.includes(el));
        const added = now.filter(el => !kept.includes(el));
        added.forEach(addCloseBar);
        open = [...kept, ...added];
        while (pushed < open.length) {
            history.pushState({ homeioPopup: ++pushed }, '');
        }
        while (pushed > open.length) {
            pushed--;
            ownBacks++;
            history.back();
        }
        if (added.length || kept.length !== before) document.dispatchEvent(new Event('homeio-popups'));
    }

    // For js/desktop.js. close() says whether it did: a popup can stay open to ask about a change that wasn't saved
    window.homeioPopups = {
        isOpen,
        open: () => open.filter(isOpen),
        close: popup => {
            close(popup);
            return !isOpen(popup);
        }
    };

    window.addEventListener('popstate', () => {
        if (ownBacks > 0) {
            ownBacks--;
            return;
        }
        // The user pressed Back: that took away the top popup's entry, so close it
        if (pushed > 0) pushed--;
        const top = open[open.length - 1];
        if (top) close(top);
        queueScan();  // still open (it saves first, or asked): it gets its entry back
    });

    // Re-check when anything that could be a popup appears, disappears or changes its display
    let queued = false;
    const queueScan = () => {
        if (queued) return;
        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            scan();
        });
    };
    const touchesPopup = node => node.nodeType === 1 && (node.matches(POPUPS) || node.querySelector?.(POPUPS));
    new MutationObserver(mutations => {
        for (const m of mutations) {
            if (m.type === 'attributes' ? m.target.matches?.(POPUPS)
                : [...m.addedNodes, ...m.removedNodes].some(touchesPopup)) {
                queueScan();
                return;
            }
        }
    }).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['style', 'class', 'hidden'] });
})();

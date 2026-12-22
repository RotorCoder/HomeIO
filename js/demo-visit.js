// js/demo-visit.js - The public demo only (index.php loads it there): once per page load, tell the demo what the
// browser openly reports about itself, for its visit record (demo-visit.php, shared/demo_visits.php; the sign-in page
// says visits are recorded).
(function () {
    const nav = navigator;
    const report = {
        screen: `${screen.width}x${screen.height}`,
        viewport: `${innerWidth}x${innerHeight}`,
        pixel_ratio: window.devicePixelRatio || 1,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
        languages: (nav.languages || [nav.language]).join(', '),
        platform: nav.userAgentData?.platform || nav.platform || '',
        touch: (nav.maxTouchPoints || 0) > 0,
        color_scheme: matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light',
        connection: nav.connection?.effectiveType || ''
    };
    fetch('demo-visit.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(report) }).catch(() => { /* not recorded */ });
})();

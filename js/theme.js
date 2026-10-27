// js/theme.js - Light/dark theme. Follows the phone/computer setting until a theme is picked here.
(function () {
    const KEY = 'homeio-theme';
    const systemDark = window.matchMedia('(prefers-color-scheme: dark)');

    function savedTheme() {
        try { return localStorage.getItem(KEY); } catch (e) { return null; }
    }

    function applyTheme(theme) {
        const dark = theme === 'dark';
        document.documentElement.dataset.theme = dark ? 'dark' : 'light';
        // Browser/phone bars around the page match the page background
        const themeColor = document.querySelector('meta[name="theme-color"]');
        if (themeColor) themeColor.content = dark ? '#0f172a' : '#c1e2f7';
        // Default text and grid colors for charts that don't set their own
        if (window.Chart) {
            Chart.defaults.color = dark ? '#94a3b8' : '#666';
            Chart.defaults.borderColor = dark ? 'rgba(255, 255, 255, 0.1)' : 'rgba(0, 0, 0, 0.1)';
        }
    }

    applyTheme(savedTheme() || (systemDark.matches ? 'dark' : 'light'));
    systemDark.addEventListener('change', e => {
        if (!savedTheme()) applyTheme(e.matches ? 'dark' : 'light');
    });

    window.isDarkTheme = () => document.documentElement.dataset.theme === 'dark';

    window.toggleTheme = function () {
        const next = isDarkTheme() ? 'light' : 'dark';
        try { localStorage.setItem(KEY, next); } catch (e) { /* still switch for this visit */ }
        applyTheme(next);
    };
})();

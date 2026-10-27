// js/theme.js - HomeIO always uses the dark theme (set on <html data-theme="dark"> in index.php)
(function () {
    document.documentElement.dataset.theme = 'dark';
    // Default text and grid colors for charts that don't set their own
    if (window.Chart) {
        Chart.defaults.color = '#9e9e9e';
        Chart.defaults.borderColor = 'rgba(255, 255, 255, 0.1)';
    }
    window.isDarkTheme = () => true;
})();

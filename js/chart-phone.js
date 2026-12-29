// js/chart-phone.js - On a phone, graphs give their width to the plot: no sideways axis names (the figures above each graph,
// its title or its legend say what it shows), and the numbers close to it. The boxes around them: styles.css "Graphs on a phone".
const CHART_PHONE_WIDTH = 700;

function chartOnPhone() {
    return window.innerWidth <= CHART_PHONE_WIDTH;
}

Chart.register({
    id: 'phoneWidth',
    beforeInit(chart) {
        if (!chartOnPhone()) return;
        Object.entries(chart.config.options.scales || {}).forEach(([id, scale]) => {
            if ((scale.axis || id[0]) === 'x') return;
            scale.title = { ...scale.title, display: false };
            scale.grid = { ...scale.grid, drawTicks: false };
            scale.ticks = { ...scale.ticks, padding: 4 };
        });
    }
});

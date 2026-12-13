// js/network.js - Configuration > Network Clients (administrators): every device the UniFi controller knows and how
// much it downloaded and uploaded over the last 24 hours, 7 days or 30 days, busiest first; tap one for its usage
// over time. The data is the controller's own (its statistics database), summed every 5 minutes by
// /usr/local/sbin/homeio-unifi-clients (api/index.php network-clients): the controller's own client charts stay empty
// on this self-hosted install.

const NETWORK_PERIODS = { '24h': '24 hours', '7d': '7 days', '30d': '30 days' };
let networkReport = null;
let networkPeriod = '24h';
let networkOpen = null;   // the client whose chart is showing (mac)
let networkChart = null;
let networkTimer = null;

// Its HomeIO name when it's one of HomeIO's devices (api/index.php links them: shared/device_network.php), else the
// name the network knows it by
function networkClientName(c) {
    return c.homeio?.name || networkOwnName(c);
}

function networkOwnName(c) {
    return c.name || c.hostname || (c.vendor ? `${c.vendor} device` : c.mac);
}

function networkBytes(bytes) {
    if (bytes >= 1e12) return `${(bytes / 1e12).toFixed(2)} TB`;
    if (bytes >= 1e9) return `${(bytes / 1e9).toFixed(1)} GB`;
    if (bytes >= 1e6) return `${(bytes / 1e6).toFixed(bytes >= 1e8 ? 0 : 1)} MB`;
    if (bytes >= 1e3) return `${Math.round(bytes / 1e3)} KB`;
    return `${Math.round(bytes)} B`;
}

function networkAgo(seconds) {
    if (!seconds) return '';
    const minutes = Math.round((Date.now() / 1000 - seconds) / 60);
    if (minutes < 15) return 'active now';  // (online devices show how long they've been connected instead)
    if (minutes < 60) return `seen ${minutes} min ago`;
    if (minutes < 48 * 60) return `seen ${Math.round(minutes / 60)} h ago`;
    return `seen ${new Date(seconds * 1000).toLocaleDateString([], { month: 'short', day: 'numeric' })}`;
}

// "2 h 5 min", "3 days" (connected this long)
function networkDuration(seconds) {
    const minutes = Math.max(1, Math.round(seconds / 60));
    if (minutes < 60) return `${minutes} min`;
    if (minutes < 48 * 60) return `${Math.floor(minutes / 60)} h${minutes % 60 ? ` ${minutes % 60} min` : ''}`;
    return `${Math.floor(minutes / 1440)} days`;
}

// Where it's connected: the AP and Wi-Fi band, or the switch and port
function networkUplink(c) {
    if (!c.uplink) return '';
    const band = { ng: '2.4 GHz', na: '5 GHz', '6e': '6 GHz' }[c.radio] || '';
    return c.wired ? `${c.uplink}${c.port ? ` port ${c.port}` : ''}` : `${c.uplink}${band ? ` ${band}` : ''}`;
}

// Online now and for how long (from the controller's statistics), else when it was last seen
function networkStatus(c) {
    if (c.online && c.since) {
        return `connected ${c.since_more ? 'over 7 days' : networkDuration(Date.now() / 1000 - c.since)}`;
    }
    return c.online ? 'online' : (networkAgo(c.last_seen) || 'offline');
}

function showNetworkClients() {
    document.getElementById('network-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'network-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-network-wired"></i> Network Clients</h3>
                <button onclick="hideNetworkClients()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="history-controls">
                    <div class="at-range" role="group" aria-label="Time range">
                        ${Object.entries(NETWORK_PERIODS).map(([key, label]) => `
                            <button type="button" class="login-range-btn${key === networkPeriod ? ' active' : ''}" data-period="${key}"
                                onclick="setNetworkPeriod('${key}')">${label}</button>`).join('')}
                    </div>
                </div>
                <div id="network-summary" class="network-summary"></div>
                <div id="network-list"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
            </div>
        </div>`;
    popup.addEventListener('click', event => { if (event.target === popup) hideNetworkClients(); });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadNetworkClients();
    clearInterval(networkTimer);
    networkTimer = setInterval(() => {  // the summary is redone every 5 minutes
        if (!document.getElementById('network-popup')) return clearInterval(networkTimer);
        if (!document.hidden) loadNetworkClients();
    }, 60000);
}

function hideNetworkClients() {
    clearInterval(networkTimer);
    networkChart?.destroy();
    networkChart = null;
    networkOpen = null;
    document.getElementById('network-popup')?.remove();
}

async function loadNetworkClients() {
    try {
        const response = await apiFetch('network-clients');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        networkReport = response.report;
        renderNetworkClients();
    } catch (error) {
        const list = document.getElementById('network-list');
        if (list) list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function setNetworkPeriod(period) {
    networkPeriod = period;
    document.querySelectorAll('#network-popup [data-period]').forEach(b => b.classList.toggle('active', b.dataset.period === period));
    renderNetworkClients();
}

function renderNetworkClients() {
    const list = document.getElementById('network-list');
    if (!list) return;
    if (!networkReport) {
        list.innerHTML = '<p class="tstat-note">No traffic summary yet (it is made every 5 minutes).</p>';
        return;
    }
    const usage = c => c.usage?.[networkPeriod] || [0, 0];
    const clients = networkReport.clients
        .filter(c => c.online || usage(c)[0] + usage(c)[1] > 0)
        .sort((a, b) => (usage(b)[0] + usage(b)[1]) - (usage(a)[0] + usage(a)[1]));
    const totalDown = clients.reduce((sum, c) => sum + usage(c)[0], 0);
    const totalUp = clients.reduce((sum, c) => sum + usage(c)[1], 0);
    const top = clients.length ? usage(clients[0])[0] + usage(clients[0])[1] : 1;
    const idle = networkReport.clients.length - clients.length;
    const online = networkReport.clients.filter(c => c.online).length;

    document.getElementById('network-summary').innerHTML = `
        <span><i class="fas fa-arrow-down"></i> ${networkBytes(totalDown)} down</span>
        <span><i class="fas fa-arrow-up"></i> ${networkBytes(totalUp)} up</span>
        <span><span class="network-dot online"></span> ${online} online · ${clients.length - online > 0 ? `${clients.length - online} offline with traffic · ` : ''}${idle ? `${idle} not seen · ` : ''}updated
            ${new Date(networkReport.generated * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</span>`;

    networkChart?.destroy();
    networkChart = null;
    list.innerHTML = `<ul class="network-list">${clients.map(c => {
        const [down, up] = usage(c);
        const share = Math.max(1, Math.round((down + up) / top * 100));
        const open = c.mac === networkOpen;
        return `
            <li class="network-client${open ? ' open' : ''}" data-mac="${escapeHtml(c.mac)}">
                <button type="button" class="network-client-row" onclick="toggleNetworkClient('${escapeHtml(c.mac)}')">
                    <i class="fas ${c.wired ? 'fa-ethernet' : 'fa-wifi'}" title="${c.wired ? 'Wired' : 'Wi-Fi'}"></i>
                    <span class="network-client-name"><span><span class="network-dot${c.online ? ' online' : ''}"></span> ${escapeHtml(networkClientName(c))}${
                        c.homeio ? ' <i class="fas fa-house-signal network-homeio" title="A HomeIO device"></i>' : ''}</span>
                        <small>${c.ip ? `<span class="network-ip">${escapeHtml(c.ip)}</span>` : 'no address'}</small>
                    </span>
                    <span class="network-client-bytes"><strong>${networkBytes(down + up)}</strong>
                        <i class="fas fa-chevron-${open ? 'up' : 'down'}"></i></span>
                    <span class="network-client-bar"><span style="width: ${share}%"></span></span>
                </button>
                ${open ? networkDetailsHtml(c, down, up) : ''}
            </li>`;
    }).join('')}</ul>
    <small class="tstat-note">From the UniFi controller's statistics. Download is what each device received, upload what it sent;
        traffic between devices at home counts for each of them. A single huge bar right after the controller or a switch restarts
        is usually a counter reset, not real traffic.</small>`;
    if (networkOpen) drawNetworkChart(networkReport.clients.find(c => c.mac === networkOpen));
}

// Opened: everything about it, one fact a line, then its chart
function networkDetailsHtml(c, down, up) {
    const row = (label, value) => value ? `<div><span>${label}</span><span>${value}</span></div>` : '';
    return `<div class="network-details">
        ${row('HomeIO device', c.homeio ? `${escapeHtml(c.homeio.name)} <small>(${escapeHtml(c.homeio.kind)})</small>` : '')}
        ${row('Network name', c.homeio ? escapeHtml(networkOwnName(c)) : '')}
        ${row('Status', escapeHtml(networkStatus(c)))}
        ${row(c.wired ? 'Connected to' : 'Access point', escapeHtml(networkUplink(c)))}
        ${row(`Download (${NETWORK_PERIODS[networkPeriod]})`, networkBytes(down))}
        ${row(`Upload (${NETWORK_PERIODS[networkPeriod]})`, networkBytes(up))}
        ${row('Name', c.name && !c.homeio ? escapeHtml(c.name) : '')}
        ${row('Hostname', c.hostname ? escapeHtml(c.hostname) : '')}
        ${row('Maker', c.vendor ? escapeHtml(c.vendor) : '')}
        ${row('IP address', c.ip ? `<span class="network-ip">${escapeHtml(c.ip)}</span>` : '')}
        ${row('MAC address', `<span class="network-ip">${escapeHtml(c.mac)}</span>`)}
        ${row('Last seen', c.online ? '' : escapeHtml(networkAgo(c.last_seen)))}
    </div>
    <div class="network-client-chart"><canvas></canvas></div>`;
}

function toggleNetworkClient(mac) {
    networkOpen = networkOpen === mac ? null : mac;
    renderNetworkClients();
}

// One client's usage over the period: hourly bars for 24 hours and 7 days, daily for 30 days
function drawNetworkChart(client) {
    const canvas = document.querySelector(`#network-popup .network-client[data-mac="${CSS.escape(client.mac)}"] canvas`);
    if (!canvas) return;
    const hours = { '24h': 24, '7d': 168, '30d': 720 }[networkPeriod];
    const since = Date.now() - hours * 3600000;
    const points = (networkPeriod === '30d' ? client.daily : client.hourly).filter(p => p[0] >= since - 86400000);
    const toMB = bytes => Math.round(bytes / 1e5) / 10;
    networkChart = new Chart(canvas.getContext('2d'), {
        type: 'bar',
        data: {
            datasets: [
                { label: 'Download', data: points.map(p => ({ x: p[0], y: toMB(p[1]) })), backgroundColor: '#3b82f6', stack: 'traffic' },
                { label: 'Upload', data: points.map(p => ({ x: p[0], y: toMB(p[2]) })), backgroundColor: '#f59e0b', stack: 'traffic' }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            scales: {
                x: { type: 'time', stacked: true, min: since, max: Date.now(), time: { unit: networkPeriod === '24h' ? 'hour' : 'day' } },
                y: { stacked: true, beginAtZero: true, title: { display: true, text: 'MB' } }
            },
            plugins: {
                tooltip: {
                    callbacks: {
                        title: items => new Date(items[0].parsed.x).toLocaleString([], networkPeriod === '30d'
                            ? { weekday: 'short', month: 'short', day: 'numeric' } : { weekday: 'short', hour: 'numeric' }),
                        label: item => `${item.dataset.label}: ${networkBytes(item.parsed.y * 1e6)}`
                    }
                }
            }
        }
    });
}

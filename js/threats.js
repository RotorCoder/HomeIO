// js/threats.js - Configuration > Internet Threats (administrators): what the UniFi gateway's threat detection
// (IDS/IPS) caught over the last 24 hours, 7 days or 30 days: totals, the most common threats, where they came from,
// which home devices were involved, and the alerts themselves, newest first. From the controller's own records,
// summed up every minute (shared/threats.php, /usr/local/sbin/homeio-unifi-clients). New high-severity alerts also
// go to phones (Notifications: Security).

const THREAT_PERIODS = { '24h': ['24 hours', 24], '7d': ['7 days', 168], '30d': ['30 days', 720] };
const THREAT_SEVERITY = { 1: ['High', 'bad'], 2: ['Medium', 'warn'], 3: ['Low', 'ok'] };
let threatReportData = null;
let threatPeriod = '24h';
let threatTimer = null;

function showInternetThreats() {
    document.getElementById('threats-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'threats-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-shield-halved"></i> Internet Threats</h3>
                <button onclick="hideInternetThreats()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="history-controls">
                    <div class="at-range" role="group" aria-label="Time range">
                        ${Object.entries(THREAT_PERIODS).map(([key, [label]]) => `
                            <button type="button" class="login-range-btn${key === threatPeriod ? ' active' : ''}" data-period="${key}"
                                onclick="setThreatPeriod('${key}')">${label}</button>`).join('')}
                    </div>
                </div>
                <div id="threats-body"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
            </div>
        </div>`;
    popup.addEventListener('click', event => { if (event.target === popup) hideInternetThreats(); });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadInternetThreats();
    clearInterval(threatTimer);
    threatTimer = setInterval(() => {
        if (!document.getElementById('threats-popup')) return clearInterval(threatTimer);
        if (!document.hidden) loadInternetThreats();
    }, 60000);
}

function hideInternetThreats() {
    clearInterval(threatTimer);
    document.getElementById('threats-popup')?.remove();
}

async function loadInternetThreats() {
    try {
        const response = await apiFetch('internet-threats');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        threatReportData = response.report;
        renderInternetThreats();
    } catch (error) {
        const body = document.getElementById('threats-body');
        if (body) body.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function setThreatPeriod(period) {
    threatPeriod = period;
    document.querySelectorAll('#threats-popup [data-period]').forEach(b => b.classList.toggle('active', b.dataset.period === period));
    renderInternetThreats();
}

function threatEnd(ip, port, country) {
    return `${escapeHtml(ip || '?')}${port ? `:${port}` : ''}${country ? ` <small>(${escapeHtml(country)})</small>` : ''}`;
}

function renderInternetThreats() {
    const body = document.getElementById('threats-body');
    if (!body) return;
    const report = threatReportData;
    if (!report) {
        body.innerHTML = '<p class="tstat-note">No summary yet (it is made every minute).</p>';
        return;
    }
    const mode = report.ips?.mode || 'disabled';
    const modeText = { ids: 'Detect only (IDS): threats are recorded, not blocked', ips: 'Detect and block (IPS)', disabled: 'Off' }[mode] || mode;
    const since = Date.now() - THREAT_PERIODS[threatPeriod][1] * 3600000;
    const alerts = (report.alerts || []).filter(a => a.time >= since).sort((a, b) => b.time - a.time);
    const count = (key, list = alerts) => Object.entries(list.reduce((m, a) => { const k = key(a); if (k) m[k] = (m[k] || 0) + 1; return m; }, {}))
        .sort((a, b) => b[1] - a[1]);
    const high = alerts.filter(a => Number(a.severity) === 1).length;
    const blocked = alerts.filter(a => a.action === 'blocked').length;
    const sources = count(a => a.src_ip);
    const top = (title, rows, label = k => escapeHtml(k)) => rows.length ? `
        <div class="threat-top"><h4>${title}</h4><ul>${rows.slice(0, 5).map(([k, n]) => `<li><span>${label(k)}</span><strong>${n}</strong></li>`).join('')}</ul></div>` : '';
    const countryOf = Object.fromEntries(alerts.map(a => [a.src_ip, a.src_country]));

    body.innerHTML = `
        <p class="tstat-note threat-mode${mode === 'disabled' ? ' off' : ''}"><i class="fas fa-shield-halved"></i> Threat detection: ${escapeHtml(modeText)}${
            report.ips?.categories ? ` · ${report.ips.categories} categories` : ''} · updated ${new Date(report.generated * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</p>
        <div class="threat-tiles">
            <div><strong>${alerts.length}</strong><span>alerts</span></div>
            <div class="${high ? 'bad' : ''}"><strong>${high}</strong><span>high severity</span></div>
            <div><strong>${blocked}</strong><span>blocked</span></div>
            <div><strong>${sources.length}</strong><span>sources</span></div>
        </div>
        ${alerts.length ? `
            ${top('Most common', count(a => a.signature || a.category))}
            ${top('From', sources, ip => `${escapeHtml(ip)}${countryOf[ip] ? ` <small>(${escapeHtml(countryOf[ip])})</small>` : ''}`)}
            ${top('Home devices involved', count(a => a.device))}
            <h4 class="threat-list-title">Alerts</h4>
            <ul class="threat-list">${alerts.slice(0, 150).map(a => {
                const [sev, level] = THREAT_SEVERITY[a.severity] || ['?', ''];
                return `<li>
                    <div><span class="threat-sev ${level}">${sev}</span> <strong>${escapeHtml(a.signature || a.category || 'Alert')}</strong></div>
                    <small>${new Date(a.time).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })}
                        · ${threatEnd(a.src_ip, a.src_port, a.src_country)} → ${a.device ? `<strong>${escapeHtml(a.device)}</strong> ` : ''}${threatEnd(a.dst_ip, a.dst_port, a.dst_country)}
                        ${a.proto ? `· ${escapeHtml(a.proto)}` : ''} · ${a.action === 'blocked' ? 'blocked' : 'not blocked'}</small>
                </li>`;
            }).join('')}</ul>`
        : `<p class="tstat-note">Nothing detected in the last ${THREAT_PERIODS[threatPeriod][0]}.${mode === 'disabled' ? ' Threat detection is off in the UniFi controller.' : ''}</p>`}`;
}

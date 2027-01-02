// js/threats.js - Configuration > Network (administrators), Threats tab: what the UniFi gateway's threat detection
// (IDS/IPS) caught over the last 24 hours, 7, 30 or 90 days: totals, the most common threats, where they came from,
// which home devices were involved, and the alerts themselves, newest first. From the controller's own records,
// summed up every minute (shared/threats.php, /usr/local/sbin/homeio-unifi-clients). New high-severity alerts also
// go to phones (Notifications: Security).

const THREAT_PERIODS = { '24h': ['24 hours', 24], '7d': ['7 days', 168], '30d': ['30 days', 720], '90d': ['90 days', 2160] };
const THREAT_SEVERITY = { 1: ['High', 'bad'], 2: ['Medium', 'warn'], 3: ['Low', 'ok'] };
let threatReportData = null;
let threatWebData = null;   // web requests the server refused (homeio-web-probes)
let ipBlockData = null;     // the automatic blackout (homeio-autoban, shared/ip_guard.php): blocks, history, allowlist
let threatPeriod = '24h';
let threatTimer = null;

// The Threats tab of Configuration > Network (js/network.js showNetwork)
function threatsPanelHtml() {
    return `
                <div class="time-row">
                    <div class="history-controls">
                        <div class="at-range" role="group" aria-label="Time range">
                            ${Object.entries(THREAT_PERIODS).map(([key, [label]]) => `
                                <button type="button" class="login-range-btn${key === threatPeriod ? ' active' : ''}" data-period="${key}"
                                    data-onclick="setThreatPeriod('${key}')">${label}</button>`).join('')}
                        </div>
                    </div>
                    ${periodNavHtml('threats')}
                </div>
                <div id="threats-body"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>`;
}

function startInternetThreats() {
    loadInternetThreats();
    clearInterval(threatTimer);
    threatTimer = setInterval(() => {
        if (!document.getElementById('threats-body')) return clearInterval(threatTimer);
        if (!document.hidden) loadInternetThreats();
    }, 60000);
}

function hideInternetThreats() {
    clearInterval(threatTimer);
}

async function loadInternetThreats() {
    const hours = () => THREAT_PERIODS[threatPeriod][1];
    showPeriodNav('threats', hours(), loadInternetThreats);
    const asked = periodQuery('threats', hours());
    try {
        const response = await apiFetch(`internet-threats${asked.replace('&', '?')}`);
        if (!response.success) throw new Error(response.error || 'Failed to load');
        if (asked !== periodQuery('threats', hours())) return;  // another period since
        threatReportData = response.report;
        threatWebData = response.web;
        try {
            const blocks = await apiFetch('ip-blocks');
            if (blocks.success) ipBlockData = blocks.state;
        } catch (e) { /* the rest still shows */ }
        renderInternetThreats();
    } catch (error) {
        const body = document.getElementById('threats-body');
        if (body) body.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function setThreatPeriod(period) {
    threatPeriod = period;
    document.querySelectorAll('#network-threats-panel [data-period]').forEach(b => b.classList.toggle('active', b.dataset.period === period));
    if (threatWebData?.periods?.[period]) renderInternetThreats();
    loadInternetThreats();
}

// "🇩🇪 Germany" from "DE" (the browser's own country names)
const threatRegionNames = typeof Intl !== 'undefined' && Intl.DisplayNames ? new Intl.DisplayNames(['en'], { type: 'region' }) : null;
function threatCountry(code, withName = true) {
    if (!code || code === '??' || !/^[A-Z]{2}$/.test(code)) return 'Unknown';
    const flag = String.fromCodePoint(...[...code].map(c => 0x1F1E6 + c.charCodeAt(0) - 65));
    let name = code;
    try { name = threatRegionNames?.of(code) || code; } catch (e) { /* unknown code */ }
    return withName ? `${flag} ${escapeHtml(name)}` : `${flag}`;
}

function threatEnd(ip, port, country) {
    return `${escapeHtml(ip || '?')}${port ? `:${port}` : ''}${country ? ` <small>${threatCountry(country, false)} ${escapeHtml(country)}</small>` : ''}`;
}

// Web requests from the internet to this server that were refused or not found (scanners trying secret files and
// admin pages), for the same period: totals, countries, the URLs tried, the busiest addresses, the latest attempts
function threatWebHtml() {
    const p = threatWebData?.periods?.chosen || threatWebData?.periods?.[threatPeriod];
    if (!p) return '<h3 class="threat-section">Web requests to this server</h3><p class="tstat-note">No summary yet (it is made every 5 minutes).</p>';
    const list = (title, rows, render) => rows.length ? `<div class="threat-top"><h4>${title}</h4><ul>${rows.map(render).join('')}</ul></div>` : '';
    const status = s => ({ 403: 'refused', 401: 'refused', 404: 'not found', 400: 'bad request', 405: 'not allowed', 408: 'timed out' }[s] || s);
    return `
        <h3 class="threat-section">Web requests to this server</h3>
        ${threatWebData.geoblock ? `<p class="tstat-note threat-geoblock"><i class="fas fa-earth-americas"></i> US-only filter on:
            <strong>${threatWebData.geoblock.packets.toLocaleString()}</strong> connection attempt${threatWebData.geoblock.packets === 1 ? '' : 's'} from outside the US blocked since
            ${new Date(threatWebData.geoblock.since * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })}
            (HomeIO and the websites; never reach the server, so they aren't in the figures below).</p>` : ''}
        <p class="tstat-note">Everything that reached HomeIO and the websites from the internet, except you (anyone logged in) and
            certificate renewals. Refused and not-found requests are attempts at things that aren't public.</p>
        <div class="threat-tiles">
            <div><strong>${p.requests.toLocaleString()}</strong><span>requests</span></div>
            <div><strong>${p.addresses.toLocaleString()}</strong><span>addresses</span></div>
            <div class="${p.refused ? 'warn' : ''}"><strong>${p.refused.toLocaleString()}</strong><span>refused</span></div>
            <div><strong>${p.not_found.toLocaleString()}</strong><span>not found</span></div>
        </div>
        <p class="tstat-note">${p.probes.toLocaleString()} looked for secrets or admin pages (like .env files, .git, WordPress or phpMyAdmin);
            ${p.served.toLocaleString()} got a public page.</p>
        ${list('Countries', p.countries.slice(0, 10), ([c, n, ips]) => `<li><span>${threatCountry(c)} <small>${ips} address${ips === 1 ? '' : 'es'}</small></span><strong>${n.toLocaleString()}</strong></li>`)}
        ${list('URLs tried (refused or not found)', p.paths.slice(0, 15), ([path, n, statuses, probe]) => `
            <li><span class="threat-url">${probe ? '<i class="fas fa-user-secret" title="Probing for secrets"></i> ' : ''}${escapeHtml(path)}
                <small>${Object.entries(statuses).map(([s, k]) => `${status(Number(s))} ${k}`).join(' · ')}</small></span><strong>${n}</strong></li>`)}
        ${list('Busiest addresses', p.addresses_top.slice(0, 10), ([ip, c, n, paths]) => `
            <li><span>${escapeHtml(ip)} <small>${threatCountry(c)}${paths.length ? ` · ${paths.map(escapeHtml).join(', ')}` : ''}</small></span><strong>${n}</strong></li>`)}
        ${p.recent.length ? `<h4 class="threat-list-title">Latest refused or not found</h4>
            <ul class="threat-list">${p.recent.slice(0, 50).map(([t, ip, c, method, path, s]) => `<li>
                <div><span class="threat-sev ${s === 403 || s === 401 ? 'warn' : ''}">${status(s)}</span> <strong class="threat-url">${escapeHtml(method)} ${escapeHtml(path)}</strong></div>
                <small>${new Date(t * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })} · ${escapeHtml(ip)} ${threatCountry(c)}</small></li>`).join('')}</ul>` : ''}
        <p class="tstat-note threat-credit">IP geolocation by <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a>${threatWebData.geoip ? ` (${escapeHtml(threatWebData.geoip)})` : ''}.</p>`;
}

// Blocked addresses (homeio-autoban): blocked at the firewall for good, until unblocked here. Failed sign-ins (5 in
// 15 min), attack probes (.env, wp-login...), or 30 refused pages in 5 min; never the home network or the allowlist.
const IP_BLOCK_REASONS = { login: 'Failed sign-ins', probe: 'Attack probe', errors: 'Too many refused pages', manual: 'Blocked by hand',
                           unblocked: 'Unblocked' };

function ipBlocksHtml() {
    const data = ipBlockData;
    if (!data) return '<h3 class="threat-section">Blocked addresses</h3><p class="tstat-note">The blocker (homeio-autoban) hasn\'t reported yet.</p>';
    const when = t => new Date(t * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    const bans = data.bans || [];
    const history = (data.history || []).slice(0, 25);
    return `
        <h3 class="threat-section">Blocked addresses</h3>
        <p class="tstat-note threat-mode${data.running ? '' : ' off'}"><i class="fas fa-ban"></i> Automatic blackout: ${data.running ? 'on' : '<strong>not running</strong>'}
            · ${bans.length} address${bans.length === 1 ? '' : 'es'} blocked for good. Blocked for 5 failed sign-ins in 15 minutes, any attack probe
            (.env, .git, wp-login...), or 30 refused pages in 5 minutes. Only US addresses reach the site at all; the home network and the
            allowlist are never blocked.</p>
        <div class="ipb-form">
            <input type="text" id="ipb-input" class="room-input" placeholder="1.2.3.4 (or 1.2.3.0/24 to allow)" autocomplete="off">
            <button type="button" class="room-delete-btn" data-onclick="ipBlockAction('block')"><i class="fas fa-ban"></i> Block</button>
            <button type="button" class="devices-btn" data-onclick="ipBlockAction('allow')"><i class="fas fa-check"></i> Always allow</button>
        </div>
        ${bans.length ? `<ul class="threat-list ipb-list">${bans.map(b => `
            <li>
                <div><strong>${escapeHtml(b.ip)}</strong> ${b.country ? threatCountry(b.country) : ''} <span class="threat-sev ${b.reason === 'login' ? 'bad' : 'warn'}">${escapeHtml(IP_BLOCK_REASONS[b.reason] || b.reason)}</span>
                    <button type="button" class="devices-btn ipb-unblock" data-onclick="ipBlockAction('unblock', '${escapeHtml(b.ip)}')">Unblock</button></div>
                <small>${when(b.at)} · ${escapeHtml(b.detail || '')}${b.by && b.by !== 'auto' ? ` · by ${escapeHtml(b.by)}` : ''}</small>
            </li>`).join('')}</ul>` : '<p class="tstat-note">Nothing blocked right now.</p>'}
        ${(data.allow || []).length ? `<h4 class="threat-list-title">Always allowed</h4><ul class="threat-list">${data.allow.map(a => `
            <li><div><strong>${escapeHtml(a.ip)}</strong>${a.note ? ` <small>${escapeHtml(a.note)}</small>` : ''}
                <button type="button" class="devices-btn ipb-unblock" data-onclick="ipBlockAction('unallow', '${escapeHtml(a.ip)}')">Remove</button></div></li>`).join('')}</ul>` : ''}
        ${history.length ? `<details class="ipb-history"><summary>Recent blocks and unblocks</summary><ul class="threat-list">${history.map(h => `
            <li><small>${when(h.at)} · <strong>${escapeHtml(h.ip)}</strong> ${h.country ? threatCountry(h.country, false) : ''} · ${escapeHtml(IP_BLOCK_REASONS[h.reason] || h.reason)}
                · ${escapeHtml(h.detail || '')}</small></li>`).join('')}</ul></details>` : ''}`;
}

async function ipBlockAction(action, ip) {
    const value = ip || document.getElementById('ipb-input')?.value.trim();
    if (!value) return showError('Enter an address');
    if (action === 'block' && !confirm(`Block ${value} for good? It won't reach anything on this server until unblocked here.`)) return;
    try {
        const response = await apiFetch('ip-blocks', { method: 'POST', body: JSON.stringify({ action, ip: value }) });
        if (!response.success) throw new Error(response.error || 'Failed');
        ipBlockData = response.state;
        renderInternetThreats();
    } catch (error) {
        showError(error.message);
    }
}

function renderInternetThreats() {
    const body = document.getElementById('threats-body');
    if (!body) return;
    const report = threatReportData;
    if (!report) {
        body.innerHTML = ipBlocksHtml() + '<p class="tstat-note">No gateway summary yet (it is made every minute).</p>';
        return;
    }
    const mode = report.ips?.mode || 'disabled';
    const modeText = { ids: 'Detect only (IDS): threats are recorded, not blocked', ips: 'Detect and block (IPS)', disabled: 'Off' }[mode] || mode;
    const span = periodSpan('threats', THREAT_PERIODS[threatPeriod][1]);
    const alerts = (report.alerts || []).filter(a => a.time >= span.start && a.time < span.end + 60000 * !span.chosen).sort((a, b) => b.time - a.time);
    const count = (key, list = alerts) => Object.entries(list.reduce((m, a) => { const k = key(a); if (k) m[k] = (m[k] || 0) + 1; return m; }, {}))
        .sort((a, b) => b[1] - a[1]);
    const high = alerts.filter(a => Number(a.severity) === 1).length;
    const blocked = alerts.filter(a => a.action === 'blocked').length;
    const sources = count(a => a.src_ip);
    const top = (title, rows, label = k => escapeHtml(k)) => rows.length ? `
        <div class="threat-top"><h4>${title}</h4><ul>${rows.slice(0, 5).map(([k, n]) => `<li><span>${label(k)}</span><strong>${n}</strong></li>`).join('')}</ul></div>` : '';
    const countryOf = Object.fromEntries(alerts.map(a => [a.src_ip, a.src_country]));

    body.innerHTML = `
        ${ipBlocksHtml()}
        <h3 class="threat-section">Gateway threat detection</h3>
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
            ${top('Countries', count(a => a.src_country || '??'), c => threatCountry(c))}
            ${top('From', sources, ip => `${escapeHtml(ip)}${countryOf[ip] ? ` <small>${threatCountry(countryOf[ip])}</small>` : ''}`)}
            ${top('Home devices involved', count(a => a.device))}
            <h4 class="threat-list-title">Alerts</h4>
            <ul class="threat-list">${alerts.slice(0, 150).map(a => {
                const [sev, level] = THREAT_SEVERITY[a.severity] || ['?', ''];
                return `<li>
                    <div><span class="threat-sev ${level}">${sev}</span> <strong>${escapeHtml(a.signature || a.category || 'Alert')}</strong></div>
                    <small>${new Date(a.time).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })}
                        · ${threatEnd(a.src_ip, a.src_port, a.src_country)} → ${a.device ? `<strong>${escapeHtml(a.device)}</strong> ` : ''}${a.dst_ip || !a.device ? threatEnd(a.dst_ip, a.dst_port, a.dst_country) : ''}
                        ${a.proto ? `· ${escapeHtml(a.proto)}` : ''} · ${a.action === 'blocked' ? 'blocked' : 'not blocked'}</small>
                </li>`;
            }).join('')}</ul>`
        : `<p class="tstat-note">Nothing detected in ${span.chosen ? 'this period' : `the last ${THREAT_PERIODS[threatPeriod][0]}`}.${mode === 'disabled' ? ' Threat detection is off in the UniFi controller.' : ''}</p>`}
        ${threatWebHtml()}`;
}

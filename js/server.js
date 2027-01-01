// js/server.js - Configuration > Server (administrators): the Linux server's load and drives, pending updates (with
// buttons to install them), known CVEs in the installed Debian packages, HomeIO's PHP libraries checked against PHP
// security advisories, and the Docker images. The data comes from /usr/local/sbin/homeio-security-scan (as root,
// every 6 hours or on Check now); updates install through /usr/local/sbin/homeio-apt-upgrade (api/index.php
// /server-security, /server-security-scan, /server-upgrade).

let serverPageTimer = null;
let serverSecurity = null;
// When an update or scan was just asked for: for a few seconds it counts as running even if a status check that was
// already on its way says otherwise (that briefly re-enabled the buttons, and a second press ran the update again)
let serverUpgradeAskedAt = 0;
let serverScanAskedAt = 0;

// Configuration > Server: two tabs, Server (administrators: below) and Services (everyone: js/ui.js
// servicesPanelHtml). Each loads when first shown; the last tab used opens next time. The server stats refresh every
// 2 s while the page is open (they also give each service's usage on the Services tab).
// Server: the machine (stats, certificates) / Services / Updates (the OS, its updates and vulnerabilities, and the
// automatic updaters: deploy/server-security, deploy/docker) / Backups (shared/backups.php, deploy/backup)
const SERVER_TABS = ['server', 'services', 'updates', 'backups'];

function showServerPage(tab) {
    const admin = Boolean(window.homeioUser?.is_admin);
    let saved = null;
    try { saved = localStorage.getItem('serverTab'); } catch (e) { /* storage blocked */ }
    tab = SERVER_TABS.includes(tab) ? tab : (SERVER_TABS.includes(saved) ? saved : 'server');
    if (!admin) tab = 'services';  // the Server tab is for administrators
    hideServerPage();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'server-popup';
    popup.innerHTML = `
        <div class="popup-container server-container">
            <div class="popup-header">
                <h3><i class="fas fa-server"></i> Server</h3>
                <div class="popup-header-actions">
                    ${admin ? `<button id="restart-all-services" class="popup-add-btn popup-secondary-btn" data-onclick="restartAllServices()">
                        <i class="fas fa-redo"></i> <span>Restart all</span>
                    </button>` : ''}
                    <button data-onclick="hideServerPage()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
                </div>
            </div>
            <div class="popup-content">
                <div class="config-tabs" id="server-tabs" role="tablist" aria-label="Server"${admin ? '' : ' hidden'}>
                    <button type="button" role="tab" data-tab="server" data-onclick="setServerTab('server')"><i class="fas fa-microchip"></i> Server</button>
                    <button type="button" role="tab" data-tab="services" data-onclick="setServerTab('services')"><i class="fas fa-gears"></i> Services</button>
                    <button type="button" role="tab" data-tab="updates" data-onclick="setServerTab('updates')"><i class="fas fa-shield-halved"></i> Updates</button>
                    <button type="button" role="tab" data-tab="backups" data-onclick="setServerTab('backups')"><i class="fas fa-box-archive"></i> Backups</button>
                </div>
                <div id="server-services-panel" hidden>${servicesPanelHtml()}</div>
                <div id="server-server-panel" hidden>${admin ? serverPanelHtml() : ''}</div>
                <div id="server-updates-panel" hidden>${admin ? `<div id="server-security">
                    <div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading the security report...</div></div>` : ''}</div>
                <div id="server-backups-panel" hidden>${admin ? `<div id="server-backups">
                    <div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading the backups...</div></div>` : ''}</div>
            </div>
        </div>`;
    popup.addEventListener('click', event => {
        if (event.target === popup) hideServerPage();
    });
    document.body.appendChild(popup);
    popup.style.display = 'block';

    systemStats = null;
    loadSystemStats();
    let tick = 0;
    clearInterval(serverPageTimer);
    serverPageTimer = setInterval(() => {
        if (!document.getElementById('server-popup')) return clearInterval(serverPageTimer);
        if (document.hidden) return;
        loadSystemStats();  // every 2 s
        // the report every 2 s while a scan or an update runs, else every 30 s (once the Updates tab has loaded)
        tick++;
        // the backups every 10 s while their tab shows (the nightly ones appear as they finish)
        if (tick % 5 === 0 && document.getElementById('server-backups-panel')?.hidden === false) loadServerBackups();
        if (!document.getElementById('server-updates-panel')?.dataset.loaded) return;
        if (serverSecurity?.scanning || serverSecurity?.upgrading || Date.now() - serverUpgradeAskedAt < 10000 || tick % 15 === 0) loadServerSecurity();
    }, 2000);
    setServerTab(tab);
}

function setServerTab(tab) {
    if (window.homeioUser?.is_admin) {
        try { localStorage.setItem('serverTab', tab); } catch (e) { /* not remembered */ }
    }
    document.querySelectorAll('#server-tabs button').forEach(b => {
        b.classList.toggle('active', b.dataset.tab === tab);
        b.setAttribute('aria-selected', b.dataset.tab === tab);
    });
    SERVER_TABS.forEach(key => { document.getElementById(`server-${key}-panel`).hidden = key !== tab; });
    const restartAll = document.getElementById('restart-all-services');
    if (restartAll) restartAll.hidden = tab !== 'services';  // Restart all belongs to the Services tab
    const panel = document.getElementById(`server-${tab}-panel`);
    if (panel.dataset.loaded) return;
    panel.dataset.loaded = '1';
    if (tab === 'services') {
        startServicesManagement();
    } else if (tab === 'updates') {
        loadServerSecurity();
    } else if (tab === 'backups') {
        loadServerBackups();
    } else {
        renderServerStats?.();
        loadServerHardware();
        loadCertificates();
    }
}

function serverPanelHtml() {
    return `
                <div class="server-section">
                    <div class="server-section-head">
                        <h4><i class="fas fa-microchip"></i> Linux server</h4>
                        <small class="server-summary" id="server-summary"></small>
                    </div>
                    <div id="server-stats" class="server-stats"></div>
                    <div class="service-actions server-actions">
                        <button data-onclick="rebootHost()" class="service-btn stop-btn"><i class="fas fa-power-off"></i> Restart Server</button>
                    </div>
                </div>
                <div class="server-section">
                    <div class="server-section-head">
                        <h4><i class="fas fa-computer"></i> PC specs</h4>
                    </div>
                    <div id="hardware-list" class="spec-list"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
                </div>
                <div class="server-section" id="cert-section">
                    <div class="server-section-head">
                        <h4><i class="fas fa-lock"></i> Certificates</h4>
                        <small class="server-summary" id="cert-summary"></small>
                    </div>
                    <div id="cert-list"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Checking...</div></div>
                </div>`;
}

// The PC's parts (deploy/server-security/homeio-hardware-report, made at each boot) and its operating system
async function loadServerHardware() {
    const list = document.getElementById('hardware-list');
    try {
        const response = await apiFetch('server-hardware');
        if (!response.success) throw new Error(response.error || 'Failed to load the specs');
        if (!document.getElementById('hardware-list')) return;
        const { hardware: h, os } = response;
        const rows = [];
        const row = (label, value, detail = '') => {
            if (value) rows.push(`<div class="spec-row"><span>${label}</span><div><strong>${escapeHtml(value)}</strong>${detail ? `<small>${escapeHtml(detail)}</small>` : ''}</div></div>`);
        };
        const join = parts => parts.filter(Boolean).join(' · ');
        if (h) {
            row('Model', `${h.pc.maker} ${h.pc.model}`.trim(), h.pc.type && `Type ${h.pc.type}`);
            row('Processor', h.cpu.name, join([`${h.cpu.cores} cores`, h.cpu.threads !== h.cpu.cores && `${h.cpu.threads} threads`,
                h.cpu.base_ghz && `${h.cpu.base_ghz} GHz`, h.cpu.max_ghz && `up to ${h.cpu.max_ghz} GHz`]));
            const { sticks, slots, max } = h.memory;
            const first = sticks[0];
            if (first) {
                const same = sticks.every(s => s.gb === first.gb && s.part === first.part);
                row('Memory', `${sticks.reduce((sum, s) => sum + s.gb, 0)} GB ${first.type}`, join([
                    same ? `${sticks.length} × ${first.gb} GB ${first.maker || ''}`.trim() : sticks.map(s => `${s.gb} GB`).join(' + '),
                    first.speed && `${first.speed} MT/s`, `${sticks.length} of ${slots} slots used`, max && `${max} max`]));
            }
            h.drives.forEach(d => row(d.use ? `${d.use} drive` : 'Drive',
                `${d.size >= 9.5e11 ? `${+(d.size / 1e12).toFixed(1)} TB` : `${Math.round(d.size / 1e9)} GB`} ${d.kind}`, d.model));
            row('Graphics', h.cards.graphics.join(', '));
            row('Ethernet', h.cards.ethernet.join(', '), h.cards.ethernet_mbps && `Connected at ${h.cards.ethernet_mbps >= 1000 ? `${h.cards.ethernet_mbps / 1000} Gbps` : `${h.cards.ethernet_mbps} Mbps`}`);
            row('Wi-Fi', h.cards.wifi.join(', '));
            if (h.usb.length) rows.push(`<div class="spec-row"><span>USB</span><div>${h.usb.map(u => `<small>${escapeHtml(u)}</small>`).join('')}</div></div>`);
            row('BIOS', h.pc.bios, h.pc.bios_date);
        }
        row('System', os.name, `Linux ${os.kernel}`);
        list.innerHTML = rows.join('');
    } catch (error) {
        if (list) list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// Each HTTPS certificate as browsers get it now (shared/certs.php): when it expires, flagged when close or wrong
async function loadCertificates() {
    const list = document.getElementById('cert-list');
    try {
        const response = await apiFetch('certificates');
        if (!response.success) throw new Error(response.error || 'Failed to check');
        if (!document.getElementById('cert-list')) return;
        const certs = response.certificates;
        const bad = certs.filter(c => c.error || c.days < response.warn_days);
        const soonest = Math.min(...certs.filter(c => c.days !== null).map(c => c.days));
        document.getElementById('cert-summary').textContent = bad.length
            ? `${bad.length} need${bad.length === 1 ? 's' : ''} attention` : `All valid · next renewal in ~${Math.max(0, soonest - 30)} days`;
        list.innerHTML = `<ul class="footage-list cert-list">${certs.map(c => {
            const where = `${escapeHtml(c.name)}${c.port !== 443 ? `:${c.port}` : ''}`;
            const when = c.expires ? new Date(c.expires * 1000).toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }) : '';
            const level = c.error || c.days < 7 ? 'bad' : c.days < response.warn_days ? 'warn' : '';
            return `<li><span>${escapeHtml(c.label)}</span><strong class="cert-days ${level}">${c.error ? 'problem' : `${c.days} days`}</strong>
                <small>${where}${when ? ` · expires ${when}` : ''}${c.error ? ` · ${escapeHtml(c.error)}` : ''}</small></li>`;
        }).join('')}</ul>
        <small class="tstat-note">Renewed automatically about 30 days before they expire (port 80 must stay forwarded to this server).
            Under ${response.warn_days} days left sends a System alert each morning.</small>`;
    } catch (error) {
        if (list) list.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// Backups tab: how each nightly backup went, its copies on this server and on Backblaze B2, and what the off-site
// package holds
async function loadServerBackups() {
    const box = document.getElementById('server-backups');
    if (!box) return;
    try {
        const response = await apiFetch('server-backups');
        if (!response.success) throw new Error(response.error || 'Failed to load the backups');
        const html = serverBackupsHtml(response);
        if (box.dataset.html === html) return;  // nothing new: leave the page (and any scrolling) alone
        box.dataset.html = html;
        box.innerHTML = html;
    } catch (error) {
        if (!box.dataset.html) box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

// Small backups in KB (formatBytes starts at MB)
function backupSize(bytes) {
    return bytes < 1e6 ? `${bytes ? Math.max(1, Math.round(bytes / 1e3)) : 0} KB` : formatBytes(bytes);
}

function backupWhen(seconds) {
    const when = new Date(seconds * 1000);
    const time = when.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(when).setHours(0, 0, 0, 0)) / 86400000);
    const day = { 0: 'Today', 1: 'Yesterday', '-1': 'Tomorrow' }[days] || when.toLocaleDateString([], { month: 'short', day: 'numeric' });
    return `${day} ${time}`;
}

function backupCopiesHtml(title, copies, note) {
    if (!copies) return `<h5>${title}</h5><p class="tstat-note">Could not be listed yet.</p>`;
    const total = copies.reduce((sum, c) => sum + c.size, 0);
    return `<h5>${title} <small>${copies.length} · ${backupSize(total)}</small></h5>
        <div class="footage-list"><ul>${copies.map(c => `
            <li><span>${escapeHtml(backupWhen(c.at))}</span><span>${backupSize(c.size)}</span></li>`).join('')}</ul></div>
        <small class="tstat-note">${note}</small>`;
}

function serverBackupsHtml(data) {
    if (!data.report_at) return '<div class="server-section"><p class="tstat-note">No backup report yet: it is made after each nightly backup.</p></div>';
    const about = {
        database: ['fa-database', 'Everything HomeIO has recorded: devices, history, users and settings.'],
        offsite: ['fa-cloud-arrow-up', 'The newest database copy plus the server\'s settings, encrypted here, then sent to Backblaze B2.'],
        suite: ['fa-briefcase', 'Heron Suite and Heron Watch: databases, settings and uploaded files, encrypted, then sent to Backblaze B2.'],
    };
    const states = { ok: ['good', 'OK'], late: ['bad', 'Late'], failed: ['bad', 'Failed'] };
    const expiry = 'Each is kept about 31 days, then stays recoverable for 30 more. This server\'s key can\'t delete them.';
    const missing = (data.contents?.groups || []).filter(g => !g.files);
    const bad = data.backups.filter(b => b.state !== 'ok');
    const away = data.backups.flatMap(b => b.away || []);
    const latest = Math.max(...data.backups.map(b => b.last || 0));

    const rows = data.backups.map(b => {
        const [icon, text] = about[b.id];
        const [level, word] = states[b.state];
        return `<div class="backup-row">
            <i class="fas ${icon}"></i>
            <div><strong>${escapeHtml(b.label)}</strong> <span class="server-badge ${level}">${word}</span>
                <small>${b.last ? `${escapeHtml(backupWhen(b.last))} · ${backupSize(b.size)}` : 'No copy yet'}</small>
                <small>Next: ${b.next ? escapeHtml(backupWhen(b.next)) : 'not scheduled'}</small>
                ${b.error ? `<small class="cert-days bad">${escapeHtml(b.error)}</small>` : ''}
                <small>${text}</small></div>
        </div>`;
    }).join('');

    return `
        <div class="server-section">
            <div class="server-section-head">
                <h4><i class="fas fa-box-archive"></i> Nightly backups</h4>
                <span class="server-badge ${bad.length ? 'bad' : 'good'}">${bad.length ? `${bad.length} need${bad.length === 1 ? 's' : ''} attention` : 'All OK'}</span>
            </div>
            <div class="server-tiles">
                ${serverTile(latest ? serverAgo(latest) : 'never', 'newest backup', bad.length ? 'bad' : 'good')}
                ${serverTile(away.length, 'off-site copies', away.length ? '' : 'bad')}
                ${serverTile(backupSize(away.reduce((sum, c) => sum + c.size, 0)), 'stored off-site', '')}
            </div>
            ${data.remote_error ? `<div class="server-notice warn"><i class="fas fa-triangle-exclamation"></i> ${escapeHtml(data.remote_error)}.
                The off-site list is from ${data.remote_at ? escapeHtml(backupWhen(data.remote_at)) : 'an earlier check'}.</div>` : ''}
            ${rows}
            <small class="tstat-note">A failed backup sends a System alert.</small>
        </div>
        ${data.contents ? serverSectionHtml('backup-contents', 'fa-list-check', 'In the off-site backup',
            missing.length ? `${missing.length} missing` : 'Complete', `
            <div class="footage-list backup-contents"><ul>${data.contents.groups.map(g => `
                <li><span><i class="fas ${g.files ? 'fa-circle-check' : 'fa-circle-xmark'}"></i> ${escapeHtml(g.label)}</span>
                    <span>${g.files ? backupSize(g.size) : 'missing'}</span></li>`).join('')}
                <li><span><i class="fas fa-circle-minus"></i> Camera recordings</span><span>not backed up</span></li></ul></div>
            <small class="tstat-note">Read from the newest package, ${escapeHtml(data.contents.package)}. Sizes are before compression.
                Camera recordings are kept only on this server.</small>`, missing.length ? 'warn' : 'good') : ''}
        ${data.backups.map(b => serverSectionHtml(`backup-${b.id}`, about[b.id][0], `${escapeHtml(b.label)} copies`,
            `${(b.offsite ? b.away : b.here)?.length ?? '–'}`,
            (b.offsite ? backupCopiesHtml('On Backblaze B2', b.away, expiry) : '')
            + backupCopiesHtml('On this server', b.here, `The newest ${b.id === 'offsite' ? 2 : 14} are kept here.`))).join('')}`;
}

function hideServerPage() {
    clearInterval(serverPageTimer);
    document.getElementById('server-popup')?.remove();
}

async function loadServerSecurity() {
    try {
        const response = await apiFetch('server-security');
        if (!response.success) throw new Error(response.error || 'Failed to load the security report');
        const wasBusy = serverSecurity && (serverSecurity.scanning || serverSecurity.upgrading);
        serverSecurity = response;
        renderServerSecurity(wasBusy && !response.scanning && !response.upgrading);
    } catch (error) {
        const box = document.getElementById('server-security');
        if (box) box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

function serverAgo(seconds) {
    return seconds ? formatAgo((Date.now() / 1000 - seconds) / 60) : 'never';
}

// Opened sections stay open as the report refreshes
const serverOpenSections = new Set(['automatic', 'updates', 'backup-contents']);

function toggleServerSection(name) {
    if (serverOpenSections.has(name)) serverOpenSections.delete(name); else serverOpenSections.add(name);
    document.querySelector(`.server-section[data-section="${name}"]`)?.classList.toggle('open', serverOpenSections.has(name));
}

function serverSectionHtml(name, icon, title, summary, body, level = '') {
    return `
        <div class="server-section collapsible${serverOpenSections.has(name) ? ' open' : ''}" data-section="${name}">
            <button type="button" class="server-section-head" data-onclick="toggleServerSection('${name}')">
                <h4><i class="fas ${icon}"></i> ${title}</h4>
                <span class="server-badge ${level}">${summary}</span>
                <i class="fas fa-chevron-down server-chevron"></i>
            </button>
            <div class="server-section-body">${body}</div>
        </div>`;
}

function renderServerSecurity(justFinished = false) {
    const box = document.getElementById('server-security');
    if (!box || !serverSecurity) return;
    const { report, upgrade, upgrade_log: log } = serverSecurity;
    const upgrading = serverSecurity.upgrading || Date.now() - serverUpgradeAskedAt < 8000;
    const scanning = serverSecurity.scanning || Date.now() - serverScanAskedAt < 5000;
    const keepLog = box.querySelector('.server-upgrade-log');
    const logScrolledUp = keepLog && keepLog.scrollTop + keepLog.clientHeight < keepLog.scrollHeight - 20;

    if (!report) {
        box.innerHTML = `<div class="server-section"><p class="tstat-note">No scan yet${scanning ? ': one is running now.' : '.'}</p>
            <button type="button" class="config-icon-reset" data-onclick="startServerScan(this)" ${scanning ? 'disabled' : ''}>
                <i class="fas fa-magnifying-glass"></i> Check now</button></div>`;
        return;
    }
    const os = report.os || {};
    const updates = report.apt?.updates || [];
    const security = updates.filter(u => u.security);
    const cves = report.cves || {};
    const composer = report.composer;
    const docker = report.docker || [];

    // At a glance: the OS, when it was checked, and anything that needs doing
    const notices = [];
    if (os.reboot_needed) notices.push(`<div class="server-notice warn"><i class="fas fa-rotate"></i> A restart is needed to run the updated kernel
        (${escapeHtml(os.kernel_installed || '')}).<button type="button" class="service-btn stop-btn" data-onclick="rebootHost()">Restart Server</button></div>`);
    // Updates installed but not in use yet (programs still running the version from before them): what each one is,
    // which update, and that a restart clears it (the scan's os.pending; an older report has only the service names)
    const pending = os.pending || (os.services_to_restart || []).map(service => ({ service, processes: [], packages: [], containers: [] }));
    if (pending.length || (os.reboot_packages || []).length) {
        const updated = value => value ? new Date(value.replace(' ', 'T')).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
        const items = pending.map(item => {
            // "updated 12/12, 8:00 PM", naming the package when it isn't the service's own
            const packages = item.packages.map(p => `${p.name === item.service ? '' : `${escapeHtml(p.name)} `}updated${p.updated ? ` ${updated(p.updated)}` : ''}`).join('; ');
            const what = item.containers.length
                ? `the helpers of the Docker containers ${item.containers.map(escapeHtml).join(', ')}`
                : item.processes.length ? item.processes.map(escapeHtml).join(', ') : escapeHtml(item.service);
            const also = item.containers.length ? 'or restarting those containers' : `or restarting the ${escapeHtml(item.service)} service`;
            return `<li><strong>${escapeHtml(item.service)}</strong>${packages ? ` (${packages})` : ''}: ${what} still run the version
                from before the update. <small>Clears with a server restart (${also}).</small></li>`;
        });
        (os.reboot_packages || []).forEach(p => items.push(`<li><strong>${escapeHtml(p)}</strong>: asks for a server restart.</li>`));
        notices.push(`<div class="server-notice server-pending"><i class="fas fa-arrows-rotate"></i>
            <div><strong>Waiting for a restart</strong> (installed updates not in use yet):<ul>${items.join('')}</ul></div>
            <button type="button" class="service-btn stop-btn" data-onclick="rebootHost()">Restart Server</button></div>`);
    }
    if (upgrade && upgrade.state === 'done' && upgrade.result === 'failed' && !upgrading) notices.push(`<div class="server-notice bad">
        <i class="fas fa-triangle-exclamation"></i> The last update (${escapeHtml(upgrade.mode)}) didn't finish cleanly: see its output below.</div>`);

    const overview = `
        <div class="server-section server-overview">
            <div class="server-overview-row">
                <div><strong>${escapeHtml(os.pretty_name || 'Linux')}</strong>
                    <small class="server-summary">Kernel ${escapeHtml(os.kernel || '')} · checked ${serverAgo(report.finished)}${scanning ? ' · checking now…' : ''}</small></div>
                <button type="button" class="config-icon-reset" data-onclick="startServerScan(this)" ${scanning || upgrading ? 'disabled' : ''}>
                    <i class="fas ${scanning ? 'fa-spinner fa-spin' : 'fa-magnifying-glass'}"></i> Check now</button>
            </div>
            <div class="server-tiles">
                ${serverTile(updates.length, 'updates pending', updates.length ? (security.length ? 'bad' : 'warn') : 'good')}
                ${serverTile(security.length, 'security updates', security.length ? 'bad' : 'good')}
                ${serverTile(cves.fixable ?? '–', 'CVE fixes to install', cves.fixable ? 'bad' : 'good')}
                ${serverTile(cves.total ?? '–', 'known CVEs in all', '')}
                ${serverTile(composer?.advisories ? composer.advisories.length : '–', 'PHP library advisories', composer?.advisories?.length ? 'warn' : 'good')}
            </div>
            ${notices.join('')}
        </div>`;

    // Pending updates, with the install buttons and, while installing, the output
    const updatesBody = `
        <div class="server-update-actions">
            <button type="button" class="save-btn" data-onclick="startServerUpgrade('security', this)" ${upgrading || !security.length ? 'disabled' : ''}>
                <i class="fas fa-shield-halved"></i> Install security updates${security.length ? ` (${security.length})` : ''}</button>
            <button type="button" class="cancel-btn" data-onclick="startServerUpgrade('all', this)" ${upgrading || !updates.length ? 'disabled' : ''}>
                <i class="fas fa-download"></i> Install all updates${updates.length ? ` (${updates.length})` : ''}</button>
        </div>
        ${serverSecurity.auto_security ? `<small class="tstat-note"><i class="fas fa-robot"></i> Security updates install by themselves within 5 minutes of their
            release, the others once they've been out a week (see Automatic updates above); or install them now here.</small>` : ''}
        ${upgrading || log ? `
        <div class="server-upgrade-status">${upgrading ? `<i class="fas fa-spinner fa-spin"></i> Installing ${escapeHtml(upgrade?.mode || '')} updates…`
            : `Last update (${escapeHtml(upgrade?.mode || '')}) ${upgrade?.result === 'ok' ? 'finished' : 'ended with errors'} ${serverAgo(upgrade?.finished)}`}</div>
        <pre class="server-upgrade-log">${escapeHtml(log || '')}</pre>` : ''}
        ${updates.length ? `
        <div class="history-table-container">
            <table class="history-table server-table">
                <thead><tr><th>Package</th><th>Installed</th><th>Update</th></tr></thead>
                <tbody>${updates.map(u => `
                    <tr><td>${escapeHtml(u.package)}${u.security ? ' <span class="server-tag bad">security</span>' : ''}</td>
                        <td class="server-version">${escapeHtml(u.current)}</td><td class="server-version">${escapeHtml(u.new)}</td></tr>`).join('')}
                </tbody>
            </table>
        </div>` : '<p class="tstat-note">Everything is up to date.</p>'}
        <small class="schedule-hint">Security installs only the updates from Debian's security archive; All installs every pending update
            (never removing packages). Services using updated libraries are restarted, and the page checks again afterwards.</small>`;

    // CVEs by package: those with a fix waiting first
    const packages = cves.packages || [];
    const cveLinks = list => list.slice(0, 60).map(c => `<a href="https://security-tracker.debian.org/tracker/${encodeURIComponent(c.id)}"
        target="_blank" rel="noopener" class="server-cve${c.urgency === 'high' ? ' high' : ''}">${escapeHtml(c.id)}</a>`).join(' ')
        + (list.length > 60 ? ` <small>and ${list.length - 60} more</small>` : '');
    const cvesBody = cves.error ? `<div class="error-message">${escapeHtml(cves.error)}</div>` : `
        <p class="schedule-hint">From Debian's security tracker. <strong>Fix to install</strong>: an update for it is available now
            (the automatic updates install it). <strong>Fix coming</strong>: Debian has fixed it, but not released the fix for
            ${escapeHtml(os.version_codename || 'this release')} yet - usually it waits for the next point release; it installs by itself
            when it's out. <strong>Open</strong>: no fix yet (most are minor, or disputed).</p>
        <div class="server-cve-list">${packages.slice(0, 80).map(p => `
            <details class="server-cve-package">
                <summary><span class="server-cve-name">${escapeHtml(p.package)}</span>
                    ${p.fixed.length ? (p.installable !== false
                        ? `<span class="server-tag bad">${p.fixed.length} fix${p.fixed.length === 1 ? '' : 'es'} to install</span>`
                        : `<span class="server-tag warn">${p.fixed.length} fix${p.fixed.length === 1 ? '' : 'es'} coming</span>`) : ''}
                    ${p.open.length ? `<span class="server-tag">${p.open.length} open</span>` : ''}</summary>
                ${p.fixed.length ? `<div class="server-cve-group"><small>${p.installable !== false ? 'Fix to install' : 'Fixed by Debian, not released yet'}</small>${cveLinks(p.fixed)}</div>` : ''}
                ${p.open.length ? `<div class="server-cve-group"><small>No fix yet</small>${cveLinks(p.open)}</div>` : ''}
            </details>`).join('')}</div>
        ${packages.length > 80 ? `<p class="tstat-note">${packages.length - 80} more packages with only a few open CVEs.</p>` : ''}`;

    // HomeIO's own PHP libraries (composer.lock)
    const phpBody = !composer ? '<p class="tstat-note">No composer.lock.</p>' : composer.error
        ? `<div class="error-message">${escapeHtml(composer.error)}</div>`
        : composer.advisories?.length ? `
            <div class="server-advisories">${composer.advisories.map(a => `
                <div class="server-advisory">
                    <strong>${escapeHtml(a.package)}</strong> <small>${escapeHtml(a.installed || '')} · affected ${escapeHtml(a.affected || '')}</small>
                    <div>${a.link ? `<a href="${escapeHtml(a.link)}" target="_blank" rel="noopener">${escapeHtml(a.title || 'Advisory')}</a>` : escapeHtml(a.title || '')}
                        ${a.cve ? `<small>${escapeHtml(a.cve)}</small>` : ''}</div>
                </div>`).join('')}</div>
            <small class="schedule-hint">Patched by themselves daily when a fixed version is within HomeIO's version ranges (checked, and
                rolled back if HomeIO stops working); see Automatic updates above.</small>`
        : `<p class="tstat-note">No known advisories for HomeIO's ${composer.packages} PHP libraries.</p>`;

    const dockerBody = docker.length ? `
        <div class="history-table-container">
            <table class="history-table server-table">
                <thead><tr><th>Image</th><th>Built</th><th>In use</th></tr></thead>
                <tbody>${docker.map(i => `
                    <tr><td>${escapeHtml(i.image)}</td>
                        <td>${i.created ? escapeHtml(formatAgo((Date.now() - new Date(i.created + 'Z').getTime()) / 60000)) : '–'}</td>
                        <td>${i.in_use ? 'Yes' : '<small>No</small>'}</td></tr>`).join('')}
                </tbody>
            </table>
        </div>
        <small class="schedule-hint">Containers update by themselves weekly within their policy, health-checked and rolled back if
            unhealthy (see Automatic updates above); Neolink is held at v0.6.2 on purpose (the latest leaks memory).</small>`
        : '<p class="tstat-note">No Docker images.</p>';

    box.innerHTML = overview
        + serverSectionHtml('automatic', 'fa-robot', 'Automatic updates', automaticUpdatesSummary(serverSecurity.automatic),
            automaticUpdatesHtml(serverSecurity.automatic), automaticUpdatesLevel(serverSecurity.automatic))
        + serverSectionHtml('updates', 'fa-download', 'Pending updates', updates.length ? `${updates.length}${security.length ? ` · ${security.length} security` : ''}` : 'Up to date',
            updatesBody, security.length ? 'bad' : updates.length ? 'warn' : 'good')
        + serverSectionHtml('cves', 'fa-bug', 'Vulnerabilities (CVEs)', cvesSummary(cves), cvesBody, cves.fixable ? 'bad' : cves.waiting ? 'warn' : '')
        + serverSectionHtml('php', 'fa-code', 'HomeIO PHP libraries', composer?.advisories?.length ? `${composer.advisories.length} advisories` : 'No advisories',
            phpBody, composer?.advisories?.length ? 'warn' : 'good')
        + serverSectionHtml('docker', 'fa-box', 'Docker images', `${docker.length}`, dockerBody);

    const newLog = box.querySelector('.server-upgrade-log');
    if (newLog && !logScrolledUp) newLog.scrollTop = newLog.scrollHeight;  // follow the output
    if (justFinished) loadSystemStats();
}

// Updates tab > Automatic updates: what installs by itself, when it next runs, and what it last did
function serverNextRun(seconds) {
    if (!seconds) return 'not scheduled';
    const when = new Date(seconds * 1000);
    const sameDay = when.toDateString() === new Date().toDateString();
    return when.toLocaleString([], sameDay ? { hour: 'numeric', minute: '2-digit' } : { weekday: 'short', hour: 'numeric', minute: '2-digit' });
}

function automaticDockerLines(docker) {
    return Object.entries(docker?.state || {}).map(([name, s]) => {
        if (s.failed) return `<li><strong>${escapeHtml(name)}</strong>: ${escapeHtml(s.failed)} was rolled back (unhealthy); still on the previous version</li>`;
        if (s.announced) return `<li><strong>${escapeHtml(name)}</strong>: <span class="server-tag warn">${escapeHtml(s.announced)} waiting</span>
            a bigger update than it installs by itself: update by hand</li>`;
        return `<li><strong>${escapeHtml(name)}</strong>: ${escapeHtml(s.version || '')} installed ${serverAgo(s.updated)}</li>`;
    }).join('');
}

function automaticUpdatesHtml(auto) {
    if (!auto) return '<p class="tstat-note">Not available.</p>';
    const row = (icon, title, how, t, extra = '') => `
        <div class="server-auto-row${t?.on ? '' : ' off'}">
            <i class="fas ${icon}"></i>
            <div><strong>${title}</strong> <span class="server-tag ${t?.on ? 'good' : 'bad'}">${t?.on ? 'on' : 'off'}</span>
                <small>${how} · next ${t?.on ? escapeHtml(serverNextRun(t.next)) : '–'}</small>${extra}</div>
        </div>`;
    const lastComposer = (auto.composer?.log || []).slice(-1)[0];
    return row('fa-shield-halved', 'Security updates', 'every 5 minutes, from Debian\'s security archive; services using them restart', auto.security)
        + row('fa-calendar-week', 'Regular updates', 'weekly, only those out for 7+ days, after a database backup', auto.weekly)
        + row('fa-box', 'Docker containers', 'weekly: patch releases (Zigbee2MQTT: minor too), health-checked, rolled back if unhealthy',
            auto.docker, `${auto.docker?.running ? '<small><i class="fas fa-spinner fa-spin"></i> checking now…</small>' : ''}
            ${Object.keys(auto.docker?.state || {}).length ? `<ul class="server-auto-list">${automaticDockerLines(auto.docker)}</ul>` : ''}`)
        + row('fa-code', 'PHP libraries', 'daily, when one has a security advisory; checked, rolled back if HomeIO stops working',
            auto.composer, lastComposer ? `<small>${escapeHtml(lastComposer)}</small>` : '')
        + `<small class="schedule-hint">Each sends a phone alert (Security or System) when it installs something, rolls something back, or
            needs you. The server never restarts itself: when an update needs that, a notice above says so.</small>`;
}

function automaticUpdatesSummary(auto) {
    if (!auto) return '–';
    const off = ['security', 'weekly', 'docker', 'composer'].filter(k => !auto[k]?.on).length;
    const waiting = Object.values(auto.docker?.state || {}).filter(s => s.announced || s.failed).length;
    return off ? `${off} off` : waiting ? `${waiting} waiting for you` : 'All on';
}

function automaticUpdatesLevel(auto) {
    if (!auto || ['security', 'weekly', 'docker', 'composer'].some(k => !auto[k]?.on)) return 'bad';
    return Object.values(auto.docker?.state || {}).some(s => s.announced || s.failed) ? 'warn' : 'good';
}

function serverTile(value, label, level) {
    return `<div class="server-tile ${level}"><strong>${value}</strong><small>${label}</small></div>`;
}

async function startServerScan(button) {
    button.disabled = true;
    try {
        const response = await apiFetch('server-security-scan', { method: 'POST', body: '{}' });
        if (!response.success) throw new Error(response.error || 'Not started');
        serverScanAskedAt = Date.now();
        if (serverSecurity) serverSecurity.scanning = true;
        setTimeout(loadServerSecurity, 800);
    } catch (error) {
        showError(error.message);
        button.disabled = false;
    }
}

async function startServerUpgrade(mode, button) {
    const count = mode === 'security'
        ? (serverSecurity?.report?.apt?.updates || []).filter(u => u.security).length
        : (serverSecurity?.report?.apt?.updates || []).length;
    if (!confirm(`Install ${count} ${mode === 'security' ? 'security ' : ''}update${count === 1 ? '' : 's'} now? `
        + 'Services using updated libraries restart (HomeIO may blink for a moment).')) return;
    button.disabled = true;
    try {
        const response = await apiFetch('server-upgrade', { method: 'POST', body: JSON.stringify({ mode }) });
        if (!response.success) throw new Error(response.error || 'Not started');
        serverOpenSections.add('updates');
        serverUpgradeAskedAt = Date.now();
        if (serverSecurity) serverSecurity.upgrading = true;
        renderServerSecurity();
        setTimeout(loadServerSecurity, 800);
    } catch (error) {
        showError(error.message);
        button.disabled = false;
    }
}

// The CVE section's badge: fixes to install now (red), fixes Debian hasn't released yet, then the total
function cvesSummary(cves) {
    const parts = [];
    if (cves.fixable) parts.push(`${cves.fixable} to install`);
    if (cves.waiting) parts.push(`${cves.waiting} fix${cves.waiting === 1 ? '' : 'es'} coming`);
    parts.push(`${cves.total ?? 0} total`);
    return parts.join(' · ');
}

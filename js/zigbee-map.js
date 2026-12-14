// js/zigbee-map.js - Configuration > Zigbee Map (administrators): the Zigbee network as Zigbee2MQTT sees it. The
// dongle in the middle, every device around it, and a line for each pair that can hear each other: coloured by the
// weaker direction, labelled with both (LQI, 0-255: above about 100 is solid, under 50 is weak). Then a list: each
// device's link with the dongle both ways and its best route. From the last scan (shared/zigbee_map.php); Scan asks
// Zigbee2MQTT for a fresh one (some seconds).

let zigbeeMap = null;

function showZigbeeMap() {
    document.getElementById('zigbee-map-popup')?.remove();
    const popup = document.createElement('div');
    popup.className = 'popup-overlay';
    popup.id = 'zigbee-map-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-diagram-project"></i> Zigbee Map</h3>
                <button onclick="document.getElementById('zigbee-map-popup').remove()" class="close-popup-btn" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="zigbee-map-bar">
                    <small class="tstat-note" id="zigbee-map-when"></small>
                    <button type="button" class="config-icon-reset" id="zigbee-map-scan" onclick="scanZigbeeMap()"><i class="fas fa-satellite-dish"></i> Scan</button>
                </div>
                <div id="zigbee-map-note"></div>
                <div id="zigbee-map-body"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>
            </div>
        </div>`;
    popup.addEventListener('click', event => { if (event.target === popup) popup.remove(); });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    loadZigbeeMap();
}

async function loadZigbeeMap() {
    try {
        const response = await apiFetch('zigbee-map');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        zigbeeMap = response.map;
        if (!zigbeeMap) return scanZigbeeMap();  // never scanned: do it now
        renderZigbeeMap();
    } catch (error) {
        zigbeeMapError(error);
    }
}

async function scanZigbeeMap() {
    const button = document.getElementById('zigbee-map-scan');
    if (button) {
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Scanning…';
    }
    // The last map stays up while it scans; a note above it says what's happening
    zigbeeMapNote('<i class="fas fa-spinner fa-spin"></i> Asking every device for its neighbours: a few seconds, or a few minutes if a device isn\'t answering…');
    if (!zigbeeMap) document.getElementById('zigbee-map-body').innerHTML = '';
    try {
        const response = await apiFetch('zigbee-map-scan', { method: 'POST', body: '{}', timeout: 200000 });
        if (!response.success) throw new Error(response.error || 'Scan failed');
        zigbeeMap = response.map;
        zigbeeMapNote('');
        renderZigbeeMap();
    } catch (error) {
        zigbeeMapNote(`<div class="error-message"><i class="fas fa-exclamation-circle"></i> Scan failed: ${escapeHtml(error.message)}${
            zigbeeMap ? '. Showing the last scan.' : ''}${/did not send|timed out/i.test(error.message) ? ' A device that isn\'t answering can hold a scan up: try again in a while.' : ''}</div>`);
    } finally {
        if (button) {
            button.disabled = false;
            button.innerHTML = '<i class="fas fa-satellite-dish"></i> Scan';
        }
    }
}

function zigbeeMapNote(html) {
    const note = document.getElementById('zigbee-map-note');
    if (note) note.innerHTML = html ? `<div class="tstat-note zigbee-map-status">${html}</div>` : '';
}

function zigbeeMapError(error) {
    const body = document.getElementById('zigbee-map-body');
    if (body) body.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
}

// 'good' | 'fair' | 'weak' | 'none' for a link quality
function zigbeeLevel(lqi) {
    return lqi >= 100 ? 'good' : lqi >= 50 ? 'fair' : lqi > 0 ? 'weak' : 'none';
}

function renderZigbeeMap() {
    const body = document.getElementById('zigbee-map-body');
    if (!body || !zigbeeMap) return;
    document.getElementById('zigbee-map-when').textContent =
        `Scanned ${new Date(zigbeeMap.scanned * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' })}`;
    const nodes = zigbeeMap.nodes;
    // hears[a][b]: how well a hears b
    const hears = {};
    zigbeeMap.links.forEach(l => { (hears[l.to] = hears[l.to] || {})[l.from] = Math.max(l.lqi, hears[l.to]?.[l.from] ?? 0); });
    const hear = (a, b) => hears[a]?.[b] ?? null;
    const coordinator = nodes.find(n => n.type === 'Coordinator');
    const others = nodes.filter(n => n !== coordinator);

    // Where each sits: the dongle in the middle, routers on a ring, end devices on an outer ring
    const W = 360, C = W / 2, pos = {};
    if (coordinator) pos[coordinator.ieee] = [C, C];
    const routers = others.filter(n => n.type === 'Router'), ends = others.filter(n => n.type !== 'Router');
    const ring = (list, r, offset) => list.forEach((n, i) => {
        const a = offset + i * 2 * Math.PI / Math.max(1, list.length) - Math.PI / 2;
        pos[n.ieee] = [C + r * Math.cos(a), C + r * Math.sin(a)];
    });
    ring(routers, 120, 0);
    ring(ends, 160, Math.PI / Math.max(2, ends.length));

    // One line per pair that hears each other at all
    const pairs = [];
    nodes.forEach((a, i) => nodes.slice(i + 1).forEach(b => {
        const ab = hear(a.ieee, b.ieee), ba = hear(b.ieee, a.ieee);
        if (ab === null && ba === null) return;
        pairs.push({ a, b, ab, ba, weak: Math.min(ab ?? 0, ba ?? 0), strong: Math.max(ab ?? 0, ba ?? 0) });
    }));
    const colour = { good: '#22c55e', fair: '#f59e0b', weak: '#ef4444', none: '#64748b' };
    const lines = pairs.filter(p => p.strong > 0).map(p => {
        const [x1, y1] = pos[p.a.ieee], [x2, y2] = pos[p.b.ieee];
        const level = zigbeeLevel(p.weak);
        const toDongle = p.a === coordinator || p.b === coordinator;
        return `<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" stroke="${colour[level]}" stroke-width="${1 + p.strong / 64}"
                    stroke-opacity="${toDongle ? .9 : .45}" ${level === 'none' ? 'stroke-dasharray="4 4"' : ''}/>
            <text x="${(x1 + x2) / 2}" y="${(y1 + y2) / 2}" class="zigbee-map-lqi">${p.ab ?? '–'}/${p.ba ?? '–'}</text>`;
    }).join('');
    const short = name => name.length > 16 ? name.slice(0, 15) + '…' : name;
    const circles = nodes.map(n => {
        const [x, y] = pos[n.ieee] || [C, C];
        const isC = n === coordinator;
        return `<g class="zigbee-node"><circle cx="${x}" cy="${y}" r="${isC ? 16 : 11}" class="${isC ? 'coordinator' : n.type === 'Router' ? 'router' : 'end'}"/>
            <text x="${x}" y="${y + (isC ? 30 : 24)}" class="zigbee-map-name">${escapeHtml(short(n.name))}</text></g>`;
    }).join('');

    // Each device: its link with the dongle both ways, and its best way in (the dongle or a router, by the weaker direction)
    const level = lqi => `<span class="zigbee-lqi ${zigbeeLevel(lqi ?? 0)}">${lqi ?? '–'}</span>`;
    const rows = others.map(n => {
        const routes = nodes.filter(m => m !== n && (m === coordinator || m.type === 'Router'))
            .map(m => ({ via: m, weak: Math.min(hear(n.ieee, m.ieee) ?? 0, hear(m.ieee, n.ieee) ?? 0),
                         strong: Math.max(hear(n.ieee, m.ieee) ?? 0, hear(m.ieee, n.ieee) ?? 0) }))
            .sort((a, b) => b.weak - a.weak || b.strong - a.strong);
        const best = routes[0];
        // Heard one way only still works, badly (commands to it get lost): weak, not "no link"
        const bestLevel = best && best.weak === 0 && best.strong > 0 ? 'weak' : zigbeeLevel(best?.weak ?? 0);
        const verdict = best && best.weak === 0 && best.strong > 0 ? 'Weak (one-way)'
            : { good: 'Good', fair: 'Fair', weak: 'Weak', none: 'No link' }[bestLevel];
        return `<li>
            <div><strong>${escapeHtml(n.name)}</strong> <span class="zigbee-verdict ${bestLevel}">${verdict}</span></div>
            <small>${n.type === 'Router' ? 'Router (relays for others)' : 'End device'}${n.model ? ` · ${escapeHtml(n.model)}` : ''}${n.z2m_name && n.z2m_name !== n.name ? ` · ${escapeHtml(n.z2m_name)} in Zigbee2MQTT` : ''}</small>
            <small>Dongle hears it ${level(coordinator ? hear(coordinator.ieee, n.ieee) : null)} · it hears the dongle ${level(coordinator ? hear(n.ieee, coordinator.ieee) : null)}
                ${best && best.via !== coordinator ? ` · best route: through <strong>${escapeHtml(best.via.name)}</strong> (${best.weak})` : ''}</small>
        </li>`;
    }).join('');

    body.innerHTML = `
        <svg viewBox="0 0 ${W} ${W}" class="zigbee-map-svg" role="img" aria-label="Zigbee network map">${lines}${circles}</svg>
        <p class="tstat-note zigbee-map-key">Lines: how well each end hears the other (0–255, the two numbers are the two directions),
            <span class="zigbee-lqi good">100+ good</span> <span class="zigbee-lqi fair">50+ fair</span> <span class="zigbee-lqi weak">under 50 weak</span>,
            coloured by the weaker direction. A device with a weak link to the dongle is fine if it has a good route through a router.</p>
        <ul class="zigbee-map-list">${rows}</ul>`;
}

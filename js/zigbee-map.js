// js/zigbee-map.js - Configuration > Network, Zigbee tab (administrators): the Zigbee network as Zigbee2MQTT sees it. The
// dongle in the middle, every device around it, and a line for each pair that can hear each other: coloured by the
// weaker direction, labelled with both (LQI, 0-255: above about 100 is solid, under 50 is weak). Then a list: each
// device's link with the dongle both ways and its best route. From the last scan (shared/zigbee_map.php); Scan asks
// Zigbee2MQTT for a fresh one (some seconds). The server rescans every 10 minutes (scripts/zigbee_map_scan.php), so
// while the tab is open the newest scan is fetched every minute.

let zigbeeMap = null;
let zigbeeMapTimer = null;
let zigbeeMapScanning = false;

// Old name (menu actions elsewhere): open the Zigbee tab of Network
function showZigbeeMap() {
    showNetwork('zigbee');
}

function zigbeeMapPanelHtml() {
    return `
                <div class="zigbee-map-bar">
                    <small class="tstat-note" id="zigbee-map-when"></small>
                    <button type="button" class="config-icon-reset" id="zigbee-map-scan" data-onclick="scanZigbeeMap()"><i class="fas fa-satellite-dish"></i> Scan</button>
                </div>
                <div id="zigbee-map-note"></div>
                <div id="zigbee-map-body"><div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div></div>`;
}

function startZigbeeMap() {
    loadZigbeeMap();
    clearInterval(zigbeeMapTimer);
    zigbeeMapTimer = setInterval(() => {
        if (!document.getElementById('zigbee-map-body')) return clearInterval(zigbeeMapTimer);
        if (!document.hidden && !zigbeeMapScanning) loadZigbeeMap(true);
    }, 60000);
}

function hideZigbeeMap() {
    clearInterval(zigbeeMapTimer);
}

// quiet: a background refresh, redrawn only when there's a newer scan
async function loadZigbeeMap(quiet = false) {
    try {
        const response = await apiFetch('zigbee-map');
        if (!response.success) throw new Error(response.error || 'Failed to load');
        if (quiet && (!response.map || response.map.scanned === zigbeeMap?.scanned)) return;
        zigbeeMap = response.map;
        if (!zigbeeMap) return scanZigbeeMap();  // never scanned: do it now
        renderZigbeeMap();
    } catch (error) {
        zigbeeMapError(error);
    }
}

async function scanZigbeeMap() {
    const button = document.getElementById('zigbee-map-scan');
    zigbeeMapScanning = true;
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
        zigbeeMapScanning = false;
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

// ---- Where each device sits: the stronger a link (0-255, both directions averaged), the shorter its line. A flat page
// can't fit every length exactly, so it's the arrangement that comes closest (stress majorization), strong links
// counting most; devices with no link to each other are kept apart. The same scan always draws the same map. Devices nobody
// hears go in a row at the bottom.
const ZIGBEE_LINE = { short: 62, long: 260, apart: 300 };  // line lengths at 255 and at 0, and for no link at all

function zigbeeLineLength(signal) {
    return ZIGBEE_LINE.long - (ZIGBEE_LINE.long - ZIGBEE_LINE.short) * Math.min(255, signal) / 255;
}

function zigbeeLayout(nodes, pairs) {
    const width = 360, side = 46, top = 28, bottom = 40;
    const linked = nodes.filter(n => pairs.some(p => p.strong > 0 && (p.a === n || p.b === n)));
    const alone = nodes.filter(n => !linked.includes(n));
    const n = linked.length;
    const want = linked.map(() => new Array(n).fill(ZIGBEE_LINE.apart));
    const weight = linked.map(() => new Array(n).fill(0.1 / ZIGBEE_LINE.apart ** 2));
    pairs.filter(p => p.strong > 0).forEach(p => {
        const i = linked.indexOf(p.a), j = linked.indexOf(p.b);
        want[i][j] = want[j][i] = zigbeeLineLength(p.signal);
        weight[i][j] = weight[j][i] = 1 / want[i][j] ** 2;
    });
    // From many starting points, keeping the best: one start can get stuck with two devices on the wrong sides
    let seed = 7;
    const random = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };
    let best = null, bestStress = Infinity;
    for (let start = 0; start < 40; start++) {
        let at = linked.map(() => [random() * 400, random() * 400]);
        for (let step = 0; step < 200; step++) {
            at = at.map(([x, y], i) => {
                let sx = 0, sy = 0, sum = 0;
                at.forEach(([ox, oy], j) => {
                    if (i === j) return;
                    const gap = Math.hypot(x - ox, y - oy) || 0.01, w = weight[i][j];
                    sx += w * (ox + want[i][j] * (x - ox) / gap);
                    sy += w * (oy + want[i][j] * (y - oy) / gap);
                    sum += w;
                });
                return sum ? [sx / sum, sy / sum] : [x, y];
            });
        }
        let stress = 0;
        at.forEach((a, i) => at.slice(i + 1).forEach((b, k) => {
            const j = i + 1 + k;
            stress += weight[i][j] * (Math.hypot(a[0] - b[0], a[1] - b[1]) - want[i][j]) ** 2;
        }));
        if (stress < bestStress) { bestStress = stress; best = at; }
    }
    // Turned so its long way runs down the page, and sized to the page's width
    const pos = {};
    let height = top;
    if (n) {
        const mean = k => best.reduce((sum, p) => sum + p[k], 0) / n;
        const mx = mean(0), my = mean(1);
        const xx = best.reduce((t, p) => t + (p[0] - mx) ** 2, 0), yy = best.reduce((t, p) => t + (p[1] - my) ** 2, 0),
            xy = best.reduce((t, p) => t + (p[0] - mx) * (p[1] - my), 0);
        const turn = Math.PI / 2 - Math.atan2(2 * xy, xx - yy) / 2;
        const turned = best.map(([x, y]) => [(x - mx) * Math.cos(turn) - (y - my) * Math.sin(turn), (x - mx) * Math.sin(turn) + (y - my) * Math.cos(turn)]);
        const xs = turned.map(p => p[0]), ys = turned.map(p => p[1]);
        const left = Math.min(...xs), high = Math.min(...ys), w = Math.max(...xs) - left, h = Math.max(...ys) - high;
        const scale = Math.min((width - 2 * side) / Math.max(w, 1), 370 / Math.max(h, 1), 1.4);
        turned.forEach(([x, y], i) => { pos[linked[i].ieee] = [width / 2 + (x - left - w / 2) * scale, top + (y - high) * scale]; });
        height = top + h * scale + bottom;
    }
    alone.forEach((node, i) => {
        const perRow = 3;
        pos[node.ieee] = [width * (i % perRow + 1) / (Math.min(perRow, alone.length - Math.floor(i / perRow) * perRow) + 1), height + 20 + Math.floor(i / perRow) * 52];
    });
    if (alone.length) height += 20 + Math.ceil(alone.length / 3) * 52;
    return { pos, width, height: Math.round(height) };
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
    // A device nobody hears now: the links it had when it was last heard (shared/zigbee_map.php)
    nodes.filter(n => n.last).forEach(n => n.last.links.forEach(l => {
        if (nodes.some(m => m.ieee === l.from) && nodes.some(m => m.ieee === l.to)) (hears[l.to] = hears[l.to] || {})[l.from] = Math.max(l.lqi, hears[l.to]?.[l.from] ?? 0);
    }));
    const hear = (a, b) => hears[a]?.[b] ?? null;
    const coordinator = nodes.find(n => n.type === 'Coordinator');
    // Only the dongle and routers are asked whom they hear. A battery device sleeps and isn't, so its links have one
    // direction (how well it's heard): that one counts, and the other isn't taken as a bad reading
    const asleep = n => n.type === 'EndDevice';
    const quality = (a, b) => {
        const ab = hear(a.ieee, b.ieee), ba = hear(b.ieee, a.ieee);
        return asleep(a) || asleep(b) ? Math.max(ab ?? 0, ba ?? 0) : Math.min(ab ?? 0, ba ?? 0);
    };
    const others = nodes.filter(n => n !== coordinator);

    // One line per pair that hears each other at all
    const pairs = [];
    nodes.forEach((a, i) => nodes.slice(i + 1).forEach(b => {
        const ab = hear(a.ieee, b.ieee), ba = hear(b.ieee, a.ieee);
        if (ab === null && ba === null) return;
        pairs.push({ a, b, ab, ba, weak: quality(a, b), strong: Math.max(ab ?? 0, ba ?? 0),
                     signal: asleep(a) || asleep(b) ? Math.max(ab ?? 0, ba ?? 0) : ((ab ?? 0) + (ba ?? 0)) / 2 });
    }));
    const { pos, width: W, height: H } = zigbeeLayout(nodes, pairs);
    const colour = { good: '#22c55e', fair: '#f59e0b', weak: '#ef4444', none: '#64748b' };
    const lines = pairs.filter(p => p.strong > 0).map(p => {
        const [x1, y1] = pos[p.a.ieee], [x2, y2] = pos[p.b.ieee];
        const level = zigbeeLevel(p.weak);
        const toDongle = p.a === coordinator || p.b === coordinator;
        const old = p.a.offline || p.b.offline;  // last known, not now
        return `<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" stroke="${colour[level]}" stroke-width="${1 + p.strong / 64}"
                    stroke-opacity="${old ? .3 : toDongle ? .9 : .45}" ${old ? 'stroke-dasharray="2 6" stroke-linecap="round"' : level === 'none' ? 'stroke-dasharray="4 4"' : ''}/>
            <text x="${(x1 + x2) / 2}" y="${(y1 + y2) / 2}" class="zigbee-map-lqi${old ? ' old' : ''}">${asleep(p.a) || asleep(p.b) ? p.strong : `${p.ab ?? '–'}/${p.ba ?? '–'}`}</text>`;
    }).join('');
    const short = name => name.length > 16 ? name.slice(0, 15) + '…' : name;
    const circles = nodes.map(n => {
        const [x, y] = pos[n.ieee];
        const isC = n === coordinator;
        return `<g class="zigbee-node"><circle cx="${x}" cy="${y}" r="${isC ? 16 : 11}" class="${isC ? 'coordinator' : n.type === 'Router' ? 'router' : 'end'}${n.offline ? ' alone' : ''}"/>
            <text x="${x}" y="${y + (isC ? 30 : 24)}" class="zigbee-map-name">${escapeHtml(short(n.name))}</text></g>`;
    }).join('');

    // Each device: its link with the dongle both ways, and its best way in (the dongle or a router, by the weaker direction)
    const level = lqi => `<span class="zigbee-lqi ${zigbeeLevel(lqi ?? 0)}">${lqi ?? '–'}</span>`;
    const rows = others.map(n => {
        const routes = nodes.filter(m => m !== n && (m === coordinator || m.type === 'Router') && (!m.offline || n.offline))
            .map(m => ({ via: m, weak: quality(n, m),
                         strong: Math.max(hear(n.ieee, m.ieee) ?? 0, hear(m.ieee, n.ieee) ?? 0) }))
            .sort((a, b) => b.weak - a.weak || b.strong - a.strong);
        const best = routes[0];
        // Heard one way only still works, badly (commands to it get lost): weak, not "no link"
        const bestLevel = best && best.weak === 0 && best.strong > 0 ? 'weak' : zigbeeLevel(best?.weak ?? 0);
        const verdict = best && best.weak === 0 && best.strong > 0 ? 'Weak (one-way)'
            : { good: 'Good', fair: 'Fair', weak: 'Weak', none: 'No link' }[bestLevel];
        const when = at => new Date(at * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        const lastKnown = !n.offline ? '' : [n.last && `<small class="zigbee-last">Last known links, ${when(n.last.at)}:</small>`,
            n.last_message && `<small class="zigbee-last">Its last message reached the dongle at ${level(n.last_message.lqi)}, ${when(n.last_message.at)}</small>`];
        return `<li${n.offline ? ' class="zigbee-offline"' : ''}>
            <div><strong>${escapeHtml(n.name)}</strong> ${n.offline ? `<span class="zigbee-verdict offline">Offline${n.last ? ` · was ${verdict}` : ''}</span>`
                : `<span class="zigbee-verdict ${bestLevel}">${verdict}</span>`}</div>
            <small>${n.type === 'Router' ? 'Router (relays for others)' : 'End device'}${n.model ? ` · ${escapeHtml(n.model)}` : ''}${n.z2m_name && n.z2m_name !== n.name ? ` · ${escapeHtml(n.z2m_name)} in Zigbee2MQTT` : ''}</small>
            ${n.offline ? lastKnown[0] || '' : ''}
            <small${n.offline && !n.last ? ' hidden' : ''}>${asleep(n) ? (best?.strong ? `Connected through <strong>${escapeHtml(best.via.name)}</strong>, which hears it ${level(best.strong)}` : 'Not heard in this scan')
                : `Dongle hears it ${level(coordinator ? hear(coordinator.ieee, n.ieee) : null)} · it hears the dongle ${level(coordinator ? hear(n.ieee, coordinator.ieee) : null)}
                ${best && best.via !== coordinator ? ` · best route: through <strong>${escapeHtml(best.via.name)}</strong> (${best.weak})` : ''}`}</small>
            ${n.offline ? lastKnown[1] || '' : ''}
        </li>`;
    }).join('');

    body.innerHTML = `
        <svg viewBox="0 0 ${W} ${H}" class="zigbee-map-svg" role="img" aria-label="Zigbee network map">${lines}${circles}</svg>
        <p class="tstat-note zigbee-map-key">The shorter a line, the stronger the link, so devices that hear each other well sit together. The numbers: how well each end
            hears the other (0–255, one for each direction),
            <span class="zigbee-lqi good">100+ good</span> <span class="zigbee-lqi fair">50+ fair</span> <span class="zigbee-lqi weak">under 50 weak</span>,
            colored by the weaker direction. Battery devices sleep, so only how well they're heard is known. Gray devices are offline, drawn where they were when last heard. A device with a weak link to the dongle is fine if it has a good route through a router.</p>
        <ul class="zigbee-map-list">${rows}</ul>`;
}

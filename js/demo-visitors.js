// js/demo-visitors.js - Users > Demo visitors (administrators): who used the public demo and what they did
// (api demo-visitors; recorded by the demo itself, shared/demo_visits.php). One row per visit; tap it for everything
// recorded: address and host name, browser, screen, time zone, languages, where they came from, each device switched.

async function loadDemoVisitors() {
    const box = document.getElementById('demo-visitors-body');
    if (!box) return;
    box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    try {
        const response = await apiFetch('demo-visitors');
        if (!response.success) throw new Error(response.error || 'Failed');
        const visits = response.visits || [];
        if (!visits.length) {
            box.innerHTML = '<p class="tstat-note">Nobody has used the demo since visits started being recorded.</p>';
            return;
        }
        const when = t => new Date(t * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        const spent = v => {
            const s = Math.max(0, v.last_seen - v.started);
            return s < 60 ? '< 1 min' : s < 3600 ? `${Math.round(s / 60)} min` : `${(s / 3600).toFixed(1)} h`;
        };
        const host = url => { try { return new URL(url).hostname.replace(/^www\./, ''); } catch (e) { return url; } };
        const day = Date.now() / 1000 - 86400;
        const recent = visits.filter(v => v.started >= day).length;
        box.innerHTML = `
            <p class="schedule-hint">${visits.length} visit${visits.length === 1 ? '' : 's'} recorded${visits.length === 500 ? ' (the latest 500)' : ''}, ${recent} in the last 24 hours.
                The demo's sign-in page tells visitors this is recorded.</p>
            <div class="demo-visits">${visits.map(v => `
                <details class="demo-visit">
                    <summary>
                        <span class="demo-visit-when">${when(v.started)}</span>
                        <span class="demo-visit-who"><strong>${escapeHtml(v.device)}</strong>
                            <small>${escapeHtml(v.hostname || v.ip_address || '')}${v.referrer ? ` · from ${escapeHtml(host(v.referrer))}` : ''}</small></span>
                        <span class="demo-visit-stats">${spent(v)} · ${v.actions} action${Number(v.actions) === 1 ? '' : 's'}${v.changes.length ? ` · ${v.changes.length} switched` : ''}</span>
                    </summary>
                    <dl class="demo-visit-details">
                        ${[['Address', `${v.ip_address || '–'} (${v.where})`],
                           ['Host name', v.hostname],
                           ['Came from', v.referrer],
                           ['Arrived', v.landed ? when(v.landed) : null],
                           ['Signed in', when(v.started)],
                           ['Last active', when(v.last_seen)],
                           ['Browser', v.user_agent],
                           ['Languages', v.languages || v.accept_language],
                           ['Time zone', v.timezone],
                           ['Platform', v.platform],
                           ['Screen', v.screen ? `${v.screen}${v.pixel_ratio ? ` @${Number(v.pixel_ratio)}x` : ''} · window ${v.viewport || '–'}${v.touch === null ? '' : Number(v.touch) ? ' · touch' : ' · no touch'}` : null],
                           ['Theme', v.color_scheme],
                           ['Connection', v.connection],
                           ['Page loads', v.page_loads],
                           ['Used', Object.entries(v.action_counts).sort((a, b) => b[1] - a[1]).map(([k, n]) => `${k} ×${n}`).join(', ')]]
                          .filter(([, value]) => value !== null && value !== undefined && value !== '')
                          .map(([label, value]) => `<dt>${label}</dt><dd>${escapeHtml(String(value))}</dd>`).join('')}
                    </dl>
                    ${v.changes.length ? `<div class="demo-visit-changes"><small>Devices switched</small>${v.changes.map(c => `
                        <div>${escapeHtml(new Date(c.at.replace(' ', 'T')).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' }))}
                            · ${escapeHtml(c.target)}: ${escapeHtml(c.command)} ${escapeHtml(String(c.value ?? ''))}</div>`).join('')}</div>` : ''}
                </details>`).join('')}</div>`;
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

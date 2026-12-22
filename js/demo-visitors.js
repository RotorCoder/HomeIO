// js/demo-visitors.js - Users > Demo visitors (administrators): who visited the public demo (api demo-visitors;
// recorded by the demo itself, shared/demo_visits.php). One row per visit; tap it for everything recorded: address and
// host name, browser, screen, time zone, languages, where they came from, and whether they went in. Not what they did.

async function loadDemoVisitors() {
    const box = document.getElementById('demo-visitors-body');
    if (!box) return;
    box.innerHTML = '<div class="loading-state"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    try {
        const response = await apiFetch('demo-visitors');
        if (!response.success) throw new Error(response.error || 'Failed');
        const visits = response.visits || [];
        if (!visits.length) {
            box.innerHTML = '<p class="tstat-note">Nobody has visited the demo since visits started being recorded.</p>';
            return;
        }
        const when = t => new Date(t * 1000).toLocaleString([], { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        const host = url => { try { return new URL(url).hostname.replace(/^www\./, ''); } catch (e) { return url; } };
        const day = Date.now() / 1000 - 86400;
        const recent = visits.filter(v => v.started >= day).length;
        const went = visits.filter(v => v.signed_in).length;
        box.innerHTML = `
            <p class="schedule-hint">${visits.length} visit${visits.length === 1 ? '' : 's'} recorded${visits.length === 500 ? ' (the latest 500)' : ''}, ${recent} in the last 24 hours; ${went} went in.
                The demo's sign-in page tells visitors this is recorded.</p>
            <div class="demo-visits">${visits.map(v => `
                <details class="demo-visit">
                    <summary>
                        <span class="demo-visit-when">${when(v.started)}</span>
                        <span class="demo-visit-who"><strong>${escapeHtml(v.device)}</strong>
                            <small>${escapeHtml(v.hostname || v.ip_address || '')}${v.referrer ? ` · from ${escapeHtml(host(v.referrer))}` : ''}</small></span>
                        <span class="demo-visit-stats">${v.signed_in ? 'Went in' : 'Only the sign-in page'}</span>
                    </summary>
                    <dl class="demo-visit-details">
                        ${[['Address', `${v.ip_address || '–'} (${v.where})`],
                           ['Host name', v.hostname],
                           ['Came from', v.referrer],
                           ['Arrived', when(v.started)],
                           ['Went in', v.signed_in ? when(v.signed_in) : 'no'],
                           ['Last seen', when(v.last_seen)],
                           ['Browser', v.user_agent],
                           ['Languages', v.languages || v.accept_language],
                           ['Time zone', v.timezone],
                           ['Platform', v.platform],
                           ['Screen', v.screen ? `${v.screen}${v.pixel_ratio ? ` @${Number(v.pixel_ratio)}x` : ''} · window ${v.viewport || '–'}${v.touch === null ? '' : Number(v.touch) ? ' · touch' : ' · no touch'}` : null],
                           ['Theme', v.color_scheme],
                           ['Connection', v.connection]]
                          .filter(([, value]) => value !== null && value !== undefined && value !== '')
                          .map(([label, value]) => `<dt>${label}</dt><dd>${escapeHtml(String(value))}</dd>`).join('')}
                    </dl>
                </details>`).join('')}</div>`;
    } catch (error) {
        box.innerHTML = `<div class="error-message"><i class="fas fa-exclamation-circle"></i> ${escapeHtml(error.message)}</div>`;
    }
}

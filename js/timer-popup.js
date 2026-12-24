// js/timer-popup.js - The Timer button on a thermostat-mode plug's card: a small dialog with the same timer as the
// plug's settings (Schedules tab): run as On or Auto, 5 / 15 / 30 min / 1 h / 2 h or hours and minutes, and while
// one runs, when it ends with Cancel. Timers themselves: shared/timers.php.

let timerPopup = { type: null, id: null, runAs: 'on', offAt: null, runAsActive: 'on', ticker: null };

function showTimerPopup(type, id, name) {
    document.getElementById('timer-popup')?.remove();
    Object.assign(timerPopup, { type, id: String(id), runAs: 'on', offAt: null, runAsActive: 'on' });
    const canAuto = type === 'device' && Boolean(plugClimates[String(id)]);
    const hours = Array.from({ length: 13 }, (_, h) => `<option value="${h}"${h === 1 ? ' selected' : ''}>${h} h</option>`).join('');
    const minutes = Array.from({ length: 12 }, (_, i) => `<option value="${i * 5}">${i * 5} min</option>`).join('');
    const popup = document.createElement('div');
    popup.id = 'timer-popup';
    popup.className = 'popup-overlay schedule-popup';
    popup.innerHTML = `
        <div class="popup-container">
            <div class="popup-header">
                <h3><i class="fas fa-hourglass-half"></i> ${escapeHtml(name)} timer</h3>
                <button type="button" class="close-popup-btn" data-onclick="hideTimerPopup()" aria-label="Close"><i class="fas fa-times"></i></button>
            </div>
            <div class="popup-content">
                <div class="form-group timer-setting">
                    <div class="timer-active" id="tp-active" hidden>
                        <span><i class="fas fa-hourglass-half"></i> <span id="tp-left"></span></span>
                        <button type="button" class="config-icon-reset" data-onclick="setPopupTimer(0)">Cancel</button>
                    </div>
                    <div class="at-range timer-run-as" id="tp-run-as" role="group" aria-label="Run as" ${canAuto ? '' : 'hidden'}>
                        <button type="button" data-run-as="on" class="active" data-onclick="setPopupRunAs('on')">Run as On</button>
                        <button type="button" data-run-as="auto" data-onclick="setPopupRunAs('auto')">Run as Auto</button>
                    </div>
                    <div class="timer-choices">
                        <div class="at-range timer-presets" role="group" aria-label="Timer length">
                            ${[[5, '5 min'], [15, '15 min'], [30, '30 min'], [60, '1 h'], [120, '2 h']].map(([m, label]) =>
                                `<button type="button" data-onclick="setPopupTimer(${m})">${label}</button>`).join('')}
                        </div>
                        <div class="timer-custom">
                            <select id="tp-hours" aria-label="Hours">${hours}</select>
                            <select id="tp-minutes" aria-label="Minutes">${minutes}</select>
                            <button type="button" class="config-icon-reset" data-onclick="startPopupCustomTimer()">Start</button>
                        </div>
                    </div>
                    <small class="schedule-hint" id="tp-hint">Turns it on now and off again when the time is up.</small>
                    <span class="room-saved" id="tp-status" aria-live="polite"></span>
                </div>
            </div>
        </div>`;
    popup.addEventListener('click', event => { if (event.target === popup) hideTimerPopup(); });
    document.body.appendChild(popup);
    popup.style.display = 'block';
    apiFetch(`timer?type=${encodeURIComponent(type)}&id=${encodeURIComponent(id)}`).then(response => {
        if (!response.success || timerPopup.id !== String(id)) return;
        timerPopup.offAt = response.timer ? parseLocalTimestamp(response.timer.off_at) : null;
        timerPopup.runAsActive = response.timer?.run_as || 'on';
        showPopupTimer();
    }).catch(error => console.error('Timer load error:', error));
}

function hideTimerPopup() {
    clearInterval(timerPopup.ticker);
    document.getElementById('timer-popup')?.remove();
}

function setPopupRunAs(runAs) {
    timerPopup.runAs = runAs;
    document.querySelectorAll('#tp-run-as button').forEach(button => button.classList.toggle('active', button.dataset.runAs === runAs));
    document.getElementById('tp-hint').textContent = runAs === 'auto'
        ? 'Auto now (thermostat mode keeps it in range) and off when the time is up.'
        : 'Turns it on now and off again when the time is up.';
}

// The running timer: when it ends and the time left, counting down
function showPopupTimer() {
    clearInterval(timerPopup.ticker);
    const update = () => {
        const active = document.getElementById('tp-active');
        if (!active) return clearInterval(timerPopup.ticker);
        const left = timerPopup.offAt ? timerPopup.offAt - Date.now() : 0;
        active.hidden = left <= 0;
        if (left <= 0) return clearInterval(timerPopup.ticker);
        document.getElementById('tp-left').textContent =
            `${timerPopup.runAsActive === 'auto' ? 'Auto until' : 'Off at'} ${timerPopup.offAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`
            + ` · ${formatTimerMinutes(Math.ceil(left / 60000))} left`;
    };
    update();
    if (timerPopup.offAt) timerPopup.ticker = setInterval(update, 1000);
}

function startPopupCustomTimer() {
    const minutes = Number(document.getElementById('tp-hours').value) * 60 + Number(document.getElementById('tp-minutes').value);
    if (minutes < 1) return showError('Choose how long the timer runs');
    setPopupTimer(Math.min(minutes, 720));
}

async function setPopupTimer(minutes) {
    const status = document.getElementById('tp-status');
    status.textContent = minutes ? 'Starting…' : 'Cancelling…';
    const check = offlineCommandCheck(timerPopup.id, timerPopup.runAs);
    try {
        const response = await apiFetch('timer', {
            method: 'POST',
            body: JSON.stringify({ type: timerPopup.type, id: timerPopup.id, minutes, run_as: timerPopup.runAs })
        });
        if (!response.success) throw new Error(response.error || 'Timer failed');
        // The card shows it straight away (the dashboard data follows)
        if (response.timer) deviceTimers[`${timerPopup.type}:${timerPopup.id}`] = response.timer.off_at;
        else delete deviceTimers[`${timerPopup.type}:${timerPopup.id}`];
        if (typeof checkForUpdates === 'function') checkForUpdates();
        if (minutes) {
            check();
            hideTimerPopup();  // started: done here
        } else {
            timerPopup.offAt = null;
            showPopupTimer();
            status.textContent = 'Cancelled';
        }
    } catch (error) {
        status.textContent = '';
        showError(error.message);
    }
}

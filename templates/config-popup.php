<!-- templates/config-popup.php -->

<div id="config-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-cog"></i> <span id="config-device-title">Device Settings</span></h3>
            <button data-onclick="hideConfigMenu()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <div class="popup-content">
            <!-- Tabs for the groups of settings (js/config.js setConfigTab); tabs that don't apply are hidden -->
            <div class="config-tabs" id="config-tabs" role="tablist" aria-label="Settings">
                <button type="button" role="tab" data-tab="activity" data-onclick="setConfigTab('activity')"><i class="fas fa-clock-rotate-left"></i> Activity</button>
                <button type="button" role="tab" data-tab="power" data-onclick="setConfigTab('power')"><i class="fas fa-bolt"></i> Power</button>
                <button type="button" role="tab" data-tab="fuel" data-onclick="setConfigTab('fuel')"><i class="fas fa-gas-pump"></i> Fuel</button>
                <button type="button" role="tab" data-tab="schedules" data-onclick="setConfigTab('schedules')"><i class="fas fa-clock"></i> Automations</button>
                <button type="button" role="tab" data-tab="alerts" data-onclick="setConfigTab('alerts')"><i class="fas fa-bell"></i> Alerts</button>
                <button type="button" role="tab" data-tab="rooms" data-onclick="setConfigTab('rooms')"><i class="fas fa-door-open"></i> Rooms</button>
                <button type="button" role="tab" data-tab="general" data-onclick="setConfigTab('general')"><i class="fas fa-sliders"></i> General</button>
            </div>
            <form id="device-config-form">
                <!-- Hidden inputs -->
                <input type="hidden" id="config-device-id">
                <input type="hidden" id="config-device-name">
                <div id="config-error-message" class="config-error-message" style="display: none;"></div>

                <!-- General: name, icon, on/off, brightness presets and light color, what it is; re-read it now -->
                <div class="config-tab-panel" data-tab="general">
                    <div class="form-group">
                        <label for="config-preferred-name">Name</label>
                        <div class="room-input-group">
                            <input type="text" id="config-preferred-name" class="room-input" placeholder="Name from the app"
                                   data-onkeydown="if (event.key === 'Enter') this.blur()">
                            <span class="room-saved" id="config-saved" aria-live="polite"></span>
                        </div>
                    </div>

                    <!-- Device icon override (not shown for groups) -->
                    <div class="form-group device-icon-setting">
                        <label>Icon</label>
                        <div class="room-input-group">
                            <button type="button" class="icon-preview" title="Change icon" data-onclick="openIconPicker(this.nextElementSibling)">
                                <i id="config-icon-preview" class="fa-solid fa-plug"></i>
                            </button>
                            <input type="hidden" id="config-icon">
                            <button type="button" class="config-icon-reset" data-onclick="resetConfigIcon()">Use default</button>
                        </div>
                        <label class="config-checkbox">
                            <input type="checkbox" id="config-spin"> Spin icon when on
                        </label>
                    </div>

                    <!-- Plugs that measure power: show what it draws in the card's corner (js/devices.js energyBadge; off by default) -->
                    <div class="form-group show-power-setting">
                        <label class="config-checkbox">
                            <input type="checkbox" id="config-show-power"> Show power draw on card
                        </label>
                    </div>

                    <!-- Plugs that measure power: a fuel-burning device's refills and cost to run, on the Fuel tab (js/fuel.js) -->
                    <div class="form-group fuel-setting">
                        <label class="config-checkbox">
                            <input type="checkbox" id="config-track-fuel" data-onchange="setFuelTracking(this.checked)"> Track fuel use (a kerosene heater, a generator...)
                        </label>
                    </div>

                    <!-- A sensor's humidity shown on the card, just for reading (e.g. a dehumidifier's room); devices only -->
                    <div class="form-group card-sensor-setting">
                        <label for="config-card-sensor">Show humidity on card from</label>
                        <select id="config-card-sensor"><option value="">No sensor</option></select>
                    </div>

                    <!-- Devices that must stay on: no on/off buttons, and HomeIO won't switch them off (not for groups) -->
                    <div class="form-group power-lock-setting">
                        <label for="config-power-lock">On/off</label>
                        <select id="config-power-lock">
                            <option value="">Normal</option>
                            <option value="locked">Lock on: hide the off button</option>
                            <option value="keep_on">Keep on: switch it back on if it's turned off</option>
                            <option value="lock_off">Lock off: nothing can turn it on until unlocked (needs your code or passkey)</option>
                        </select>
                    </div>

                    <!-- Thermostat mode: set up here, it adds Auto beside On and Off (card, timer, schedules); in Auto
                         the plug switches to keep a sensor in a range (js/config.js setupConfigClimate, shared/climate.php;
                         plugs only, not devices set to stay on) -->
                    <div class="form-group climate-setting" id="config-climate">
                        <label class="config-checkbox climate-toggle">
                            <input type="checkbox" id="config-climate-enabled"> Thermostat mode
                            <span class="room-saved" id="config-climate-status" aria-live="polite"></span>
                        </label>
                        <div class="climate-fields">
                            <select id="config-climate-mode" aria-label="What it does">
                                <option value="heat">Heater: on when too cold</option>
                                <option value="cool">Fan or AC: on when too warm</option>
                                <option value="humidify">Humidifier: on when too dry</option>
                                <option value="dehumidify">Dehumidifier: on when too humid</option>
                            </select>
                            <select id="config-climate-sensor" aria-label="Sensor"></select>
                            <!-- How far the reading drifts from the temperature set on its card before it starts again -->
                            <div class="climate-range climate-limit">
                                <span class="climate-limit-part">Difference
                                    <input type="number" id="config-climate-diff" min="1" step="1" aria-label="Difference"> <span class="climate-unit" id="config-climate-diff-unit">°F</span></span>
                            </div>
                            <!-- Run limit (optional): at most this long at a stretch, then a rest before Auto may start it again -->
                            <div class="climate-range climate-limit">
                                <span class="climate-limit-part">Run at most
                                    <input type="number" id="config-climate-max-on" min="3" max="720" step="1" placeholder="–" aria-label="Run at most, minutes"> min,</span>
                                <span class="climate-limit-part">then rest
                                    <input type="number" id="config-climate-rest" min="3" max="720" step="1" placeholder="–" aria-label="Rest, minutes"> min</span>
                            </div>
                            <!-- A heater's limit: switched off there however it was switched on (shared/heater_limit.php) -->
                            <div class="climate-range climate-limit" id="config-climate-heat-limit">
                                <span class="climate-limit-part">Never above
                                    <input type="number" id="config-climate-heat-max" min="40" max="100" step="1" placeholder="–" aria-label="Never heat above, °F"> °F</span>
                            </div>
                            <small class="schedule-hint" id="config-climate-hint"></small>
                        </div>
                    </div>

                    <!-- Regular device settings -->
                    <div id="regular-config-elements">
                        <div class="form-group brightness-setting">
                            <label>Low brightness (%)</label>
                            <input type="number" id="config-low" min="1" max="100">
                        </div>
                        <div class="form-group brightness-setting">
                            <label>Medium brightness (%)</label>
                            <input type="number" id="config-medium" min="1" max="100">
                        </div>
                        <div class="form-group brightness-setting">
                            <label>High brightness (%)</label>
                            <input type="number" id="config-high" min="1" max="100">
                        </div>
                        <div class="form-group color-temp-setting">
                            <label for="config-color-temp">Light color when turned on</label>
                            <select id="config-color-temp">
                                <option value="">Leave as is</option>
                                <option value="2700">Warm</option>
                                <option value="4000">Neutral</option>
                                <option value="5000">Cool</option>
                                <option value="6500">Daylight</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group device-make-setting" style="display: flex; gap: 10px;">
                        <div style="flex: 1;">
                            <label>Brand</label>
                            <input type="text" id="config-brand" readonly style="width: 100%;">
                        </div>
                        <div style="flex: 1;">
                            <label>Model</label>
                            <input type="text" id="config-model" readonly style="width: 100%;">
                        </div>
                    </div>

                    <!-- How it's connected and how strong its signal is (js/config.js loadConfigConnection; not for groups) -->
                    <div class="form-group device-connection-setting">
                        <label>Connection</label>
                        <div id="config-connection" class="config-connection"></div>
                    </div>

                    <div class="form-group">
                        <div class="room-input-group config-actions">
                            <!-- Re-read this device's state from its app now (not shown for groups) -->
                            <span class="device-refresh-setting config-refresh-wrap">
                                <button type="button" id="config-refresh-btn" class="config-icon-reset" data-onclick="refreshConfigDevice()">
                                    <i class="fas fa-sync-alt"></i> Refresh
                                </button>
                                <span class="room-saved" id="config-refresh-status" aria-live="polite"></span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Rooms: where its card shows, and the groups it's in -->
                <!-- Alerts: a sump pump plug's phone alerts (js/config.js setupPumpAlerts, shared/notify.php) -->
                <div class="config-tab-panel" data-tab="alerts">
                    <div class="form-group pump-alerts" id="pump-alerts">
                        <label class="config-checkbox">
                            <input type="checkbox" id="pump-alert-off"> Plug switched off (urgent)
                        </label>
                        <label class="config-checkbox">
                            <input type="checkbox" id="pump-alert-offline"> Plug offline for 5 minutes
                        </label>
                        <label class="pump-alert-row">
                            Hasn't run in
                            <input type="number" id="pump-alert-idle" min="0" max="720" step="1"> hours
                        </label>
                        <label class="pump-alert-row">
                            A run lasts over
                            <input type="number" id="pump-alert-long" min="0" max="3600" step="1"> seconds
                        </label>
                        <small class="schedule-hint">Sent to your phone (ntfy) at any hour. 0 turns an alert off.
                            <span class="room-saved" id="pump-alert-status" aria-live="polite"></span></small>
                    </div>
                </div>

                <div class="config-tab-panel" data-tab="rooms">
                    <div class="form-group">
                        <label>Rooms</label>
                        <div id="config-rooms" class="checkbox-list">
                            <!-- Room checkboxes will be populated by JavaScript -->
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Groups</label>
                        <div id="config-groups" class="checkbox-list">
                            <!-- Group checkboxes will be populated by JavaScript -->
                        </div>
                    </div>
                </div>

                <!-- Schedules: on/off or to a brightness preset at a time of day, once or on chosen days -->
                <div class="config-tab-panel" data-tab="schedules">
                    <!-- Timer: on now, off after a while (js/config.js setupConfigTimer; not for devices set to stay on) -->
                    <div class="form-group timer-setting">
                        <label>Timer <span class="room-saved" id="config-timer-status" aria-live="polite"></span></label>
                        <div class="timer-active" id="config-timer-active" hidden>
                            <span><i class="fas fa-hourglass-half"></i> <span id="config-timer-left"></span></span>
                            <button type="button" class="config-icon-reset" data-onclick="setConfigTimer(0)">Cancel</button>
                        </div>
                        <div class="at-range timer-run-as" id="config-timer-run-as" role="group" aria-label="Run as" hidden>
                            <button type="button" data-run-as="on" class="active" data-onclick="setTimerRunAs('on')">Run as On</button>
                            <button type="button" data-run-as="auto" data-onclick="setTimerRunAs('auto')">Run as Auto</button>
                        </div>
                        <div class="timer-choices">
                            <div class="at-range timer-presets" role="group" aria-label="Timer length">
                                <button type="button" data-onclick="setConfigTimer(5)">5 min</button>
                                <button type="button" data-onclick="setConfigTimer(15)">15 min</button>
                                <button type="button" data-onclick="setConfigTimer(30)">30 min</button>
                                <button type="button" data-onclick="setConfigTimer(60)">1 h</button>
                                <button type="button" data-onclick="setConfigTimer(120)">2 h</button>
                            </div>
                            <div class="timer-custom">
                                <select id="config-timer-hours" aria-label="Hours"></select>
                                <select id="config-timer-minutes" aria-label="Minutes"></select>
                                <button type="button" class="config-icon-reset" data-onclick="startCustomTimer()">Start</button>
                            </div>
                        </div>
                        <small class="schedule-hint" id="config-timer-hint">Turns it on now and off again when the time is up.</small>
                    </div>

                    <div class="form-group schedule-setting">
                        <label>Automations</label>
                        <div id="config-schedules" class="schedule-list"></div>
                        <div class="schedule-add-row">
                            <button type="button" class="config-icon-reset" data-onclick="openScheduleEditor()">
                                <i class="fas fa-plus"></i> Add automation
                            </button>
                            <span class="room-saved" id="schedule-status" aria-live="polite"></span>
                        </div>
                    </div>
                </div>

                <!-- Fuel (a fuel-burning device, General > Track fuel use): refills, usage and cost per hour (js/fuel.js) -->
                <div class="config-tab-panel" data-tab="fuel">
                    <div class="fuel-view" id="config-fuel-view"></div>
                </div>

                <!-- Activity: this device's (or group's) recent actions (js/activity.js) -->
                <div class="config-tab-panel" data-tab="activity">
                    <div class="config-activity-view" id="config-activity-view"></div>
                </div>

                <!-- Power (plugs that measure it): its power history (js/power.js); a washer, dryer or sump pump plug's
                     settings behind the gear, or for any other plug the watts that count as in use (the electricity rate is set in Configuration > Electricity only) -->
                <div class="config-tab-panel" data-tab="power">
                    <div class="config-power-head">
                        <button type="button" class="config-power-gear" id="config-power-gear" data-onclick="toggleConfigPowerSettings()"
                                aria-expanded="false" aria-controls="config-power-settings" title="Power settings">
                            <i class="fas fa-gear"></i>
                        </button>
                    </div>
                    <div class="config-power-settings" id="config-power-settings" hidden>
                        <h4><i class="fas fa-gear"></i> Power settings</h4>

                    <!-- A plug on the Washer & Dryer card (js/laundry.js): when it counts as running and done -->
                    <div class="form-group appliance-setting" style="display: none;">
                        <label id="config-appliance-label">Washer</label>
                        <div class="appliance-fields" id="appliance-fields">
                            <label class="appliance-field">
                                <span class="appliance-watts-label">Running above</span>
                                <input type="number" id="config-appliance-watts" min="1" max="3000" step="1" inputmode="numeric">
                                <span>W</span>
                            </label>
                            <label class="appliance-field appliance-idle-field">
                                <span>Done after</span>
                                <input type="number" id="config-appliance-idle" min="1" max="60" step="1" inputmode="numeric">
                                <span>min below</span>
                            </label>
                            <label class="appliance-field appliance-drying-field" title="The compressor is on above this; a dehumidifier's fan or a refrigerator's heating pad alone draws less">
                                <span class="appliance-drying-label">Drying above</span>
                                <input type="number" id="config-appliance-drying" min="1" max="3000" step="1" inputmode="numeric">
                                <span>W</span>
                            </label>
                            <label class="appliance-field appliance-off-field" title="For a machine that draws a few watts while paused and drops to almost nothing when it's finished: below this it counts as done straight away">
                                <span>Done right away below</span>
                                <input type="number" id="config-appliance-off" min="0.1" max="100" step="0.1" inputmode="decimal" placeholder="off">
                                <span>W</span>
                            </label>
                            <label class="appliance-field appliance-door-field">
                                <span>Door light</span>
                                <input type="number" id="config-appliance-door" min="0.5" max="200" step="0.1" inputmode="decimal" placeholder="none">
                                <span>W</span>
                            </label>
                            <button type="button" class="config-icon-reset appliance-door-field" id="config-door-measure" data-onclick="measureDoorLight()">
                                <i class="fas fa-door-open"></i> Measure now
                            </button>
                            <span class="room-saved" id="config-door-status" aria-live="polite"></span>
                            <small class="schedule-hint appliance-door-field">For the Washer &amp; Dryer card. Leave a number blank for the usual setting.
                                To sense the door, open it with the machine stopped and tap Measure now: its light's draw is saved.</small>
                        </div>
                    </div>

                    <!-- Any other plug: when what's on it counts as in use, on its Activity tab (shared/climate.php plugTimeline) -->
                    <div class="form-group in-use-setting" style="display: none;">
                        <div class="appliance-fields">
                            <label class="appliance-field">
                                <span>In use from</span>
                                <input type="number" id="config-in-use-watts" min="0.5" max="3000" step="0.1" inputmode="decimal">
                                <span>W up</span>
                            </label>
                            <small class="schedule-hint">For the graphs on the Activity tab, past days too. Set it above what the device draws in standby.
                                Leave it blank for the usual setting.</small>
                        </div>
                    </div>
                    </div>
                    <div class="config-power-view" id="config-power-view"></div>
                </div>
            </form>
        </div>

    </div>
</div>

<!-- Add or edit one schedule, over the device settings (js/config.js: openScheduleEditor) -->
<div id="schedule-popup" class="popup-overlay schedule-popup" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-clock"></i> <span id="schedule-popup-title">New automation</span></h3>
            <div class="schedule-popup-header-right">
                <!-- On or off for this automation, at the top so it's the first thing seen; saved with Save -->
                <label class="schedule-switch" title="Enabled when green">
                    <input type="checkbox" id="schedule-enabled" checked>
                    <span class="schedule-switch-track" aria-hidden="true"></span>
                    <span class="schedule-switch-text"></span>
                </label>
                <button type="button" data-onclick="closeScheduleEditor()" class="close-popup-btn" aria-label="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <!-- An automation that exists: its settings, or its own history (js/config.js setScheduleEditorTab) -->
            <div class="config-tabs schedule-editor-tabs" id="schedule-editor-tabs" role="tablist" hidden>
                <button type="button" role="tab" data-tab="settings" data-onclick="setScheduleEditorTab('settings')"><i class="fas fa-sliders"></i> Settings</button>
                <button type="button" role="tab" data-tab="activity" data-onclick="setScheduleEditorTab('activity')"><i class="fas fa-clock-rotate-left"></i> Activity</button>
            </div>
            <div class="schedule-editor-activity" id="schedule-editor-activity" hidden></div>
            <div class="form-group schedule-setting" id="schedule-editor-form">
                <div class="schedule-add">
                    <!-- Only when adding from the Automations screen: which device or group -->
                    <div class="schedule-target-row" id="schedule-target-row" style="display: none;">
                        <label for="schedule-target">For</label>
                        <select id="schedule-target" data-onchange="pickScheduleTarget()"></select>
                    </div>
                    <!-- An automation reads as a statement: WHEN its trigger, IF its conditions, THEN its action -->
                    <section class="auto-section">
                        <div class="auto-section-label">When</div>
                    <div class="schedule-add-row">
                        <select id="schedule-trigger" aria-label="When" data-onchange="scheduleTriggerChanged()">
                            <option value="time">At a time</option>
                            <option value="sunrise">At sunrise</option>
                            <option value="sunset">At sunset</option>
                            <option value="keep">Keep during</option>
                            <option value="motion">Motion is seen</option>
                            <option value="reading">A reading crosses a value</option>
                        </select>
                        <!-- Hour, minute and AM/PM of our own: the phone's clock dial didn't show which half was picked.
                             The 24-hour time the schedule saves is kept in the hidden input. -->
                        <div class="schedule-time-picker" id="schedule-time-picker" data-prefix="schedule">
                            <span class="schedule-time-label"><span class="schedule-keep-only">From</span></span>
                            <select id="schedule-hour" aria-label="Hour" data-onchange="updateScheduleTime('schedule')">
                                <?php for ($h = 1; $h <= 12; $h++): ?><option value="<?= $h ?>"><?= $h ?></option><?php endfor; ?>
                            </select>
                            <span class="schedule-time-colon">:</span>
                            <select id="schedule-minute" aria-label="Minute" data-onchange="updateScheduleTime('schedule')">
                                <?php for ($m = 0; $m < 60; $m++): ?><option value="<?= $m ?>"><?= sprintf('%02d', $m) ?></option><?php endfor; ?>
                            </select>
                            <div class="schedule-ampm" role="group" aria-label="AM or PM">
                                <button type="button" data-half="AM" data-onclick="setScheduleHalf('AM', 'schedule')">AM</button>
                                <button type="button" data-half="PM" data-onclick="setScheduleHalf('PM', 'schedule')">PM</button>
                            </div>
                            <input type="hidden" id="schedule-time" value="18:00">
                        </div>
                        <!-- Keep during: when the window ends -->
                        <div class="schedule-time-picker" id="schedule-end-time-picker" data-prefix="schedule-end">
                            <span class="schedule-time-label">Until</span>
                            <select id="schedule-end-hour" aria-label="Hour" data-onchange="updateScheduleTime('schedule-end')">
                                <?php for ($h = 1; $h <= 12; $h++): ?><option value="<?= $h ?>"><?= $h ?></option><?php endfor; ?>
                            </select>
                            <span class="schedule-time-colon">:</span>
                            <select id="schedule-end-minute" aria-label="Minute" data-onchange="updateScheduleTime('schedule-end')">
                                <?php for ($m = 0; $m < 60; $m++): ?><option value="<?= $m ?>"><?= sprintf('%02d', $m) ?></option><?php endfor; ?>
                            </select>
                            <div class="schedule-ampm" role="group" aria-label="AM or PM">
                                <button type="button" data-half="AM" data-onclick="setScheduleHalf('AM', 'schedule-end')">AM</button>
                                <button type="button" data-half="PM" data-onclick="setScheduleHalf('PM', 'schedule-end')">PM</button>
                            </div>
                            <input type="hidden" id="schedule-end-time" value="10:00">
                        </div>
                        <select id="schedule-offset" aria-label="Before or after" style="display: none;">
                            <option value="-120">2 hours before</option>
                            <option value="-90">1½ hours before</option>
                            <option value="-60">1 hour before</option>
                            <option value="-45">45 min before</option>
                            <option value="-30">30 min before</option>
                            <option value="-15">15 min before</option>
                            <option value="0" selected>Exactly</option>
                            <option value="15">15 min after</option>
                            <option value="30">30 min after</option>
                            <option value="45">45 min after</option>
                            <option value="60">1 hour after</option>
                            <option value="90">1½ hours after</option>
                            <option value="120">2 hours after</option>
                        </select>
                    </div>
                        <!-- A sensor reading crossing a value (shared/schedules.php runReadingAutomations) -->
                        <div class="schedule-motion-fields" id="schedule-reading-fields" style="display: none;">
                            <div class="condition-fields">
                                <select id="schedule-reading" aria-label="Reading" data-onchange="renderReadingSensors()">
                                    <option value="temp">Temperature</option>
                                    <option value="humidity">Humidity</option>
                                    <option value="light">Light level</option>
                                </select>
                                <span>of</span>
                                <select id="schedule-reading-sensor" aria-label="Sensor"></select>
                                <select id="schedule-reading-op" aria-label="Which way">
                                    <option value="below">drops below</option>
                                    <option value="above">rises above</option>
                                </select>
                                <input type="number" id="schedule-reading-value" step="1" value="50" aria-label="Value">
                                <span id="schedule-reading-unit">°F</span>
                            </div>
                        </div>
                        <div class="schedule-motion-fields" id="schedule-motion-fields" style="display: none;">
                        <div class="schedule-add-row">
                            <label for="schedule-sensor">Sensor</label>
                            <select id="schedule-sensor"></select>
                        </div>
                        </div>
                    <div class="schedule-days" id="schedule-days" role="group" aria-label="Repeat on">
                        <button type="button" data-day="0" title="Sunday">S</button>
                        <button type="button" data-day="1" title="Monday">M</button>
                        <button type="button" data-day="2" title="Tuesday">T</button>
                        <button type="button" data-day="3" title="Wednesday">W</button>
                        <button type="button" data-day="4" title="Thursday">T</button>
                        <button type="button" data-day="5" title="Friday">F</button>
                        <button type="button" data-day="6" title="Saturday">S</button>
                    </div>
                    <small class="schedule-hint" id="schedule-hint">Repeats on the highlighted days. Tap a day to skip it; with none highlighted it runs once.</small>
                    </section>
                    <section class="auto-section">
                        <div class="auto-section-label">If</div>
                    <!-- "Only if" conditions, joined by AND or OR (js/config.js renderScheduleConditions, shared/schedules.php) -->
                    <div class="schedule-conditions" id="schedule-conditions">
                        <div class="schedule-conditions-head">
                            <select id="schedule-condition-match" aria-label="All or any">
                                <option value="all">all of these (AND)</option>
                                <option value="any">any of these (OR)</option>
                            </select>
                        </div>
                        <small class="schedule-hint" id="schedule-if-none">Always: no conditions. Add some to limit when it acts.</small>
                        <div id="schedule-condition-list"></div>
                    </div>
                    </section>
                    <section class="auto-section">
                        <div class="auto-section-label">Then</div>
                        <!-- Steps in order: actions, and waits between them (js/config.js renderScheduleSteps) -->
                        <div id="schedule-steps" class="schedule-steps"></div>
                        <div class="condition-add" id="schedule-step-add">
                            <button type="button" class="config-icon-reset" data-onclick="addScheduleStep('set')"><i class="fas fa-plus"></i> Add action</button>
                            <button type="button" class="config-icon-reset" data-onclick="addScheduleStep('wait')"><i class="fas fa-hourglass-half"></i> Add wait</button>
                        </div>
                    <div class="schedule-add-row">
                        <select id="schedule-action" aria-label="Action"></select>
                    </div>
                    <small class="schedule-hint schedule-locked-note" id="schedule-locked-note" style="display: none;">
                        <i class="fas fa-lock"></i> This device is set to stay on, so its automations stay off. Set On/off to Normal in its settings to use them.
                    </small>
                    </section>
                </div>
            </div>
        </div>
        <div class="device-picker-buttons">
            <button type="button" id="schedule-delete-btn" class="cancel-btn schedule-delete-btn" data-onclick="deleteEditedSchedule()">Delete</button>
            <button type="button" class="cancel-btn" data-onclick="closeScheduleEditor()">Cancel</button>
            <button type="button" id="schedule-save-btn" class="save-btn" data-onclick="saveConfigSchedule()">Save</button>
        </div>
    </div>
</div>

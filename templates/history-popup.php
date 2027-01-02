<!-- templates/history-popup.php -->

<div id="history-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-chart-line"></i> <span id="history-device-title">Sensor History</span></h3>
            <!-- The reading now, like a room's header (js/temperature.js renderHistoryNow) -->
            <span class="room-temp-info history-now" id="history-now"></span>
            <button data-onclick="hideHistoryPopup()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="tstat-history">
                <div class="time-row">
                    <div class="history-controls">
                        <div class="at-range" id="history-range" role="group" aria-label="Time range">
                            <button type="button" class="login-range-btn" data-hours="1" data-onclick="setTempHistoryRange(1)">60 min</button>
                            <button type="button" class="login-range-btn active" data-hours="24" data-onclick="setTempHistoryRange(24)">24 hours</button>
                            <button type="button" class="login-range-btn" data-hours="168" data-onclick="setTempHistoryRange(168)">7 days</button>
                            <button type="button" class="login-range-btn" data-hours="720" data-onclick="setTempHistoryRange(720)">30 days</button>
                            <button type="button" class="login-range-btn" data-hours="2160" data-onclick="setTempHistoryRange(2160)">90 days</button>
                            <button type="button" class="login-range-btn" data-hours="8760" data-onclick="setTempHistoryRange(8760)">1 year</button>
                        </div>
                    </div>
                    <div class="period-nav" data-period-nav="sensor" role="group" aria-label="Date"></div>
                </div>
                <!-- Temp & Humidity / Battery & Signal / Alerts / Settings (js/temperature.js setHistoryTab) -->
                <div class="config-tabs history-tabs" id="history-tabs" role="tablist" aria-label="History" hidden>
                    <button type="button" role="tab" data-tab="climate" data-onclick="setHistoryTab('climate')"><i class="fas fa-temperature-half"></i> Temp &amp; Humidity</button>
                    <button type="button" role="tab" data-tab="device" data-onclick="setHistoryTab('device')"><i class="fas fa-battery-three-quarters"></i> Battery &amp; Signal</button>
                    <button type="button" role="tab" data-tab="alerts" data-onclick="setHistoryTab('alerts')"><i class="fas fa-bell"></i> Alerts</button>
                    <button type="button" role="tab" data-tab="settings" data-onclick="setHistoryTab('settings')"><i class="fas fa-gear"></i> Settings</button>
                </div>
                <!-- Settings tab: the sensor's name, rooms and options (js/temperature.js sensorSettingsHtml) -->
                <div id="history-settings" class="history-settings" hidden></div>
                <!-- Alerts tab: limits on its readings (js/sensor-alerts.js) -->
                <div id="history-alerts" class="history-settings sensor-alerts" hidden></div>
                <!-- The tab's graphs, one per reading (js/temperature.js drawHistoryGraphs) -->
                <div id="history-graphs"></div>
                <!-- Shown in a popup by the Table button (js/data-table.js) -->
                <div class="data-table-source" id="history-table-box">
                    <!-- The highs and lows (Temp & Humidity), above the readings -->
                    <div id="history-stats" class="history-stats"></div>
                    <div class="history-table-container">
                    <table id="history-table" class="history-table">
                        <thead>
                            <tr><th>Time</th><th>Temperature</th><th>Humidity</th></tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

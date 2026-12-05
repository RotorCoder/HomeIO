<!-- templates/history-popup.php -->

<div id="history-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-chart-line"></i> <span id="history-device-title">Sensor History</span></h3>
            <button onclick="hideHistoryPopup()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="tstat-history">
                <div class="history-controls">
                    <div class="at-range" id="history-range" role="group" aria-label="Time range">
                        <button type="button" class="login-range-btn active" data-hours="24" onclick="setTempHistoryRange(24)">24 hours</button>
                        <button type="button" class="login-range-btn" data-hours="168" onclick="setTempHistoryRange(168)">7 days</button>
                        <button type="button" class="login-range-btn" data-hours="720" onclick="setTempHistoryRange(720)">30 days</button>
                    </div>
                    <!-- The Bluetooth signal strength as a line on its own scale (js/temperature.js toggleHistorySignal) -->
                    <div class="at-range" role="group" aria-label="Show">
                        <button type="button" class="login-range-btn" id="history-signal-btn" onclick="toggleHistorySignal()"
                                aria-pressed="false" title="Show the Bluetooth signal strength the server received" hidden>
                            <i class="fas fa-signal"></i> Signal
                        </button>
                    </div>
                </div>
                <div id="history-stats" class="history-stats"></div>
                <div class="tstat-history-chart">
                    <canvas id="temp-history-chart"></canvas>
                </div>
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

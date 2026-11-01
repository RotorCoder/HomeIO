<!-- templates/all-temps-popup.php -->

<div id="all-temps-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-temperature-half"></i> Temperature &amp; Humidity</h3>
            <button onclick="hideAllTempsPopup()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="at-wrap">
                <div class="at-toolbar">
                    <div class="at-range" id="all-temps-history-range" role="group" aria-label="Time range">
                        <button type="button" data-hours="today" aria-pressed="false">Today</button>
                        <button type="button" data-hours="24" class="active" aria-pressed="true">24 hours</button>
                        <button type="button" data-hours="48" aria-pressed="false">48 hours</button>
                        <button type="button" data-hours="168" aria-pressed="false">7 days</button>
                        <button type="button" data-hours="720" aria-pressed="false">30 days</button>
                    </div>
                    <p class="at-hint">Tap a sensor to hide or show it on the charts.</p>
                </div>

                <div id="all-temps-sensors" class="at-sensors"></div>

                <div class="at-chart-card">
                    <div class="at-chart-title">Temperature <span>°F</span></div>
                    <div class="at-chart at-chart-temp">
                        <canvas id="all-temps-chart"></canvas>
                    </div>
                </div>

                <div class="at-chart-card">
                    <div class="at-chart-title">Humidity <span>%</span></div>
                    <div class="at-chart at-chart-humidity">
                        <canvas id="all-humidity-chart"></canvas>
                    </div>
                </div>

                <div class="at-key">
                    <span><i class="at-key-comfort"></i>Comfortable (68–76°F, 30–60%)</span>
                    <span><i class="at-key-night"></i>Night</span>
                    <span id="all-temps-forecast-key"><i class="at-key-forecast"></i>Outside forecast</span>
                </div>

                <div class="at-table-card">
                    <table id="all-temps-table" class="at-table"></table>
                </div>

                <div id="all-temps-status" class="at-status" style="display: none;"></div>
            </div>
        </div>
    </div>
</div>

<!-- templates/all-temps-popup.php: Configuration > Sensors, two tabs (js/all-temps.js setSensorsTab): Sensor Data, the
     charts of every sensor (js/all-temps.js), and Sensors, the list to name, place and hide them (js/temperature.js) -->

<div id="all-temps-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-temperature-half"></i> Sensors</h3>
            <div class="popup-header-actions">
                <button id="sensor-hidden-toggle" class="popup-add-btn popup-secondary-btn" data-onclick="toggleShowHiddenSensors()" hidden></button>
                <!-- The Sensors tab as cards (name, place, settings) or a table (js/temperature.js setSensorsView) -->
                <div class="devices-view-toggle sensors-view-toggle" role="group" aria-label="View">
                    <button type="button" data-view="cards" data-onclick="setSensorsView('cards')" title="Cards"><i class="fas fa-grip"></i> <span>Cards</span></button>
                    <button type="button" data-view="table" data-onclick="setSensorsView('table')" title="Table"><i class="fas fa-table-list"></i> <span>Table</span></button>
                </div>
                <button data-onclick="hideAllTempsPopup()" class="close-popup-btn">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
        <div class="popup-content">
            <div class="config-tabs" id="sensors-tabs" role="tablist" aria-label="Sensors">
                <button type="button" role="tab" data-tab="data" data-onclick="setSensorsTab('data')"><i class="fas fa-chart-line"></i> Sensor Data</button>
                <button type="button" role="tab" data-tab="list" data-onclick="setSensorsTab('list')"><i class="fas fa-tower-broadcast"></i> Sensors</button>
                <button type="button" role="tab" data-tab="config" data-onclick="setSensorsTab('config')"><i class="fas fa-sliders"></i> Config</button>
            </div>
            <!-- Where each comfort zone starts (js/zone-settings.js) -->
            <div id="sensors-config-panel" class="zone-settings" hidden></div>
            <div id="sensors-list-panel" hidden>
                <div class="room-cards-container" id="thermometer-list">
                    <!-- Thermometer cards will be inserted here by js/temperature.js -->
                </div>
                <div id="sensor-table" class="devices-table-wrap" hidden></div>
            </div>
            <div class="at-wrap" id="sensors-data-panel">
                <div class="time-row">
                    <div class="at-toolbar">
                        <div class="at-range" id="all-temps-history-range" role="group" aria-label="Time range">
                            <button type="button" data-hours="today" aria-pressed="false">Today</button>
                            <button type="button" data-hours="24" class="active" aria-pressed="true">24 hours</button>
                            <button type="button" data-hours="48" aria-pressed="false">48 hours</button>
                            <button type="button" data-hours="168" aria-pressed="false">7 days</button>
                            <button type="button" data-hours="720" aria-pressed="false">30 days</button>
                            <button type="button" data-hours="2160" aria-pressed="false">90 days</button>
                            <button type="button" data-hours="8760" aria-pressed="false">1 year</button>
                        </div>
                    </div>
                    <div class="period-nav" data-period-nav="sensors" role="group" aria-label="Date"></div>
                </div>

                <!-- The charts' key: a chip per sensor, tapped to hide or show it; the Table button shows the readings -->
                <div class="at-sensor-row">
                    <div id="all-temps-sensors"></div>
                    <button type="button" class="data-table-btn" data-title="Sensor Data" data-source="all-temps-table-box" data-onclick="showDataTable(this)"><i class="fas fa-table"></i> Table</button>
                </div>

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
                    <span><i class="at-key-comfort"></i><span id="all-temps-comfort-key">Comfortable</span></span>
                    <span><i class="at-key-night"></i>Night</span>
                    <span id="all-temps-forecast-key"><i class="at-key-forecast"></i>Outside forecast</span>
                </div>

                <div class="at-table-card data-table-source" id="all-temps-table-box">
                    <table id="all-temps-table" class="at-table"></table>
                </div>

                <div id="all-temps-status" class="at-status" style="display: none;"></div>
            </div>
        </div>
    </div>
</div>

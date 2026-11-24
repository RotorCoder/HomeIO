<!-- templates/house-map-popup.php -->

<!-- Floor plan with each temperature sensor's reading where it sits; "Arrange" lets the badges be dragged -->
<div id="house-map-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container house-map-container">
        <div class="popup-header">
            <h3><i class="fas fa-map"></i> House Map</h3>
            <button onclick="hideHouseMap()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="house-map-toolbar">
                <span class="house-map-updated" id="house-map-updated"></span>
                <span class="house-map-edit-hint" id="house-map-edit-hint" hidden>Drag readings to where each sensor is.</span>
                <!-- Arrange starts with a long press on a plan; Done saves and leaves it -->
                <div class="house-map-actions">
                    <button type="button" class="config-icon-reset house-map-save" id="house-map-save-btn" onclick="saveHouseMapLayout()" hidden>
                        <i class="fas fa-check"></i> Done
                    </button>
                </div>
            </div>
            <!-- Both floors at once: side by side on wide screens, stacked on narrow ones -->
            <div class="house-map-floors">
                <section class="house-map-floor">
                    <h4>Main floor</h4>
                    <div class="house-map" data-floor="main">
                        <img src="house-map-image.php?floor=main" alt="Main floor plan" draggable="false" loading="lazy"
                             onerror="setHouseMapStatus('The main floor plan image is missing on the server.')">
                        <div class="house-map-badges"></div>
                    </div>
                </section>
                <section class="house-map-floor house-map-floor-basement">
                    <h4>Basement</h4>
                    <div class="house-map" data-floor="basement">
                        <img src="house-map-image.php?floor=basement" alt="Basement plan" draggable="false" loading="lazy"
                             onerror="setHouseMapStatus('The basement plan image is missing on the server.')">
                        <div class="house-map-badges"></div>
                    </div>
                </section>
            </div>
            <div class="house-map-missing" id="house-map-missing"></div>
            <div id="house-map-status" class="at-status" style="display: none;"></div>
        </div>
    </div>
</div>

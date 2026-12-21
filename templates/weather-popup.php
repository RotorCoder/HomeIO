<!-- templates/weather-popup.php -->

<div id="weather-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-cloud-sun"></i> Weather</h3>
            <button data-onclick="hideWeather()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div id="weather-content" class="weather-wrap"></div>
        </div>
    </div>
</div>

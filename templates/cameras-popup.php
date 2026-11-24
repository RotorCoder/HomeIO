<!-- templates/cameras-popup.php -->

<!-- Cameras: live video (camera-live.php, via go2rtc), or refreshing snapshots (camera-snapshot.php) when the
     browser can't play the stream; both come from this server, logged-in users only -->
<div id="cameras-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-video"></i> Cameras</h3>
            <button onclick="hideCameras()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="popup-content">
            <div class="cameras-grid" id="cameras-grid"></div>
        </div>
    </div>
</div>

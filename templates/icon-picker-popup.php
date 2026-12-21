<!-- templates/icon-picker-popup.php -->

<div id="icon-picker-popup" class="popup-overlay" style="display: none;">
    <div class="popup-container">
        <div class="popup-header">
            <h3><i class="fas fa-icons"></i> Choose an Icon</h3>
            <button data-onclick="hideIconPicker()" class="close-popup-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="icon-picker-controls">
            <input type="search" id="icon-picker-search" placeholder="Search icons, e.g. bed, sofa, tree" autocomplete="off">
            <select id="icon-picker-category">
                <option value="">All categories</option>
            </select>
        </div>
        <div class="popup-content">
            <div id="icon-picker-count" class="icon-picker-count"></div>
            <div id="icon-picker-grid" class="icon-picker-grid"></div>
        </div>
    </div>
</div>

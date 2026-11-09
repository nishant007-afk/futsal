<?php
if (!isset($conn)) {
    require_once __DIR__ . '/../../config/db.php';
}
$lp = $editing ?: [];
$lpLat = isset($lp['latitude']) && $lp['latitude'] !== null ? (float)$lp['latitude'] : null;
$lpLng = isset($lp['longitude']) && $lp['longitude'] !== null ? (float)$lp['longitude'] : null;
$mapLat = $lpLat !== null ? $lpLat : 27.7172;
$mapLng = $lpLng !== null ? $lpLng : 85.3240;
?>
<div class="form-group map-picker-group">
    <label for="mapSearch">Location pin <span class="muted">(search for a place, or click and drag the pin)</span></label>
    <div class="map-search-row">
        <i class="fa-solid fa-magnifying-glass map-search-ico" id="mapSearchIcon"></i>
        <input type="text" id="mapSearch" class="map-search-input" placeholder="Search for a place or landmark" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="mapResults">
        <button type="button" class="map-search-clear" id="mapSearchClear" title="Clear search" aria-label="Clear search" style="display: none;"><i class="fa-solid fa-xmark"></i></button>
        <button type="button" class="btn btn-outline btn-sm map-locate-btn" id="mapLocateBtn" title="Use your current location"><i class="fa-solid fa-location-crosshairs"></i> Use my location</button>
        <div class="map-results" id="mapResults" role="listbox" hidden></div>
    </div>
    <div class="location-map" id="locationMap"></div>
    <div class="map-picker-foot">
        <span class="map-picker-hint"><i class="fa-solid fa-hand-pointer"></i> Click the map or drag the pin to set the court location.</span>
        <span class="map-coords" id="mapCoords"><?php echo $lpLat !== null ? e(number_format($lpLat, 6) . ', ' . number_format($lpLng, 6)) : 'No pin set yet'; ?></span>
    </div>
    <input type="hidden" id="gmLatitude" name="latitude" value="<?php echo $lpLat !== null ? e($lpLat) : ''; ?>">
    <input type="hidden" id="gmLongitude" name="longitude" value="<?php echo $lpLng !== null ? e($lpLng) : ''; ?>">
    <input type="hidden" id="gmMapLat" value="<?php echo e($mapLat); ?>">
    <input type="hidden" id="gmMapLng" value="<?php echo e($mapLng); ?>">
</div>

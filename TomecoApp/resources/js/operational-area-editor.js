const dialog = document.getElementById('addAreaModal');

if (dialog) {
    const field = id => document.getElementById(id);
    const form = field('addAreaForm');
    const createUrl = form.action;
    const add = field('openAddArea');
    const title = field('addAreaTitle');
    const description = field('addAreaDescription');
    const dismiss = field('dismissAreaEditor');
    const editorControls = dialog.querySelectorAll('[data-area-editor-control]');
    const catalog = field('areaCatalogModal');
    const catalogOpener = field('openAreaCatalog');
    const catalogSearch = field('areaCatalogSearch');
    const addFromCatalog = field('addAreaFromCatalog');
    const editButtons = [...catalog.querySelectorAll('[data-edit-operational-area]')];
    const deleteDialog = field('deleteOperationalAreaModal');
    const deleteForm = field('deleteOperationalAreaForm');
    const deleteSubmit = deleteForm.querySelector('[type="submit"]');
    const name = field('newAreaName');
    const search = field('areaMapSearch');
    const searchButton = field('findAreaOnMap');
    const matches = field('areaMapMatches');
    const mapElement = field('operationalAreaMap');
    const mapStatus = field('areaMapStatus');
    const searchStatus = field('areaMapSearchStatus');
    const help = field('areaMapHelp');
    const shape = field('areaShape');
    const radius = field('areaRadius');
    const place = field('useAreaMapCenter');
    const undo = field('undoAreaPoint');
    const clear = field('clearAreaShape');
    const coverageError = field('areaCoverageError');
    const nameError = field('newAreaError');
    const save = form.querySelector('[type="submit"]');
    const serverName = name.value;
    const serverCoverage = parseCoverage(form.elements.coverage.value);
    const configuredCenter = JSON.parse(dialog.dataset.mapCenter);
    const cityCenter = {lat: configuredCenter.latitude, lng: configuredCenter.longitude};
    const overlayStyle = {strokeColor: getComputedStyle(dialog).getPropertyValue('--accent').trim(), strokeWeight: 2, fillOpacity: 0.16, clickable: false};
    overlayStyle.fillColor = overlayStyle.strokeColor;
    let opener;
    let viewing = false;
    let coverageRequired;
    let map;
    let mapLoading;
    let geocoder;
    let overlay;
    let pin;
    let center = null;
    let corners = [];
    let searchResults = [];
    let searchVersion = 0;

    function parseCoverage(value) {
        try { return JSON.parse(value); }
        catch { return null; }
    }

    function renderCoverage() {
        const circle = shape.value === 'circle';
        const meters = radius.valueAsNumber;
        const validRadius = meters >= 1 && meters <= 50000;
        const coverage = circle
            ? center && validRadius && {type: 'circle', center, radius: meters}
            : corners.length >= 3 && {type: 'polygon', vertices: corners};
        form.elements.coverage.value = coverage ? JSON.stringify(coverage) : '';
        field('areaRadiusField').hidden = !circle;
        place.textContent = circle ? 'Place pin at map center' : 'Add corner at map center';
        undo.hidden = circle;
        undo.disabled = !corners.length;
        clear.disabled = circle ? !center : !corners.length;
        help.textContent = circle
            ? center ? 'Pin placed. Click the map to move it or adjust the radius.' : 'Click the map to place the pin, then enter a radius.'
            : `Click the map to add corners. The boundary closes automatically. ${corners.length} of 100 corners placed.`;

        if (!map) return;
        overlay?.setMap(null);
        pin?.setMap(null);
        overlay = pin = null;
        if (circle && center) {
            pin = new google.maps.Marker({map, position: center, title: 'Area center', clickable: false});
            if (validRadius) overlay = new google.maps.Circle({...overlayStyle, map, center, radius: meters});
        } else if (!circle && corners.length >= 3) {
            overlay = new google.maps.Polygon({...overlayStyle, map, paths: corners});
        } else if (!circle && corners.length) {
            pin = new google.maps.Marker({map, position: corners[0], title: 'First boundary corner', clickable: false});
            overlay = new google.maps.Polyline({...overlayStyle, map, path: corners});
        }
    }

    function setCoverage(coverage) {
        shape.value = coverage?.type === 'polygon' ? 'polygon' : 'circle';
        center = coverage?.type === 'circle' && Number.isFinite(coverage.center?.lat) && Number.isFinite(coverage.center?.lng) ? coverage.center : null;
        corners = coverage?.type === 'polygon' && Array.isArray(coverage.vertices)
            ? coverage.vertices.filter(point => Number.isFinite(point?.lat) && Number.isFinite(point?.lng)).slice(0, 100) : [];
        radius.value = center ? coverage.radius : '';
        renderCoverage();
    }

    function fitCoverage() {
        if (!map || mapElement.hidden) return;
        if (overlay?.getBounds) map.fitBounds(overlay.getBounds(), 48);
        else if (shape.value === 'polygon' && corners.length) {
            const bounds = new google.maps.LatLngBounds();
            corners.forEach(point => bounds.extend(point));
            if (corners.length > 1) map.fitBounds(bounds, 48);
            else { map.setCenter(corners[0]); map.setZoom(17); }
        } else {
            map.setCenter(center ?? cityCenter);
            map.setZoom(center ? 17 : 13);
        }
    }

    function placeAt(point) {
        if (viewing) return;
        point = {lat: Number(point.lat.toFixed(7)), lng: Number(point.lng.toFixed(7))};
        if (shape.value === 'circle') center = point;
        else if (corners.length < 100 && !corners.some(corner => corner.lat === point.lat && corner.lng === point.lng)) corners.push(point);
        coverageError.hidden = true;
        renderCoverage();
    }

    function loadMap() {
        if (map) { fitCoverage(); return; }
        if (mapLoading) return;
        if (!dialog.dataset.mapKey) {
            mapStatus.textContent = 'Map service is unavailable. Ask your administrator to configure Google Maps.';
            return;
        }
        mapLoading = true;
        mapStatus.textContent = 'Loading map…';
        const script = document.createElement('script');
        const failed = () => {
            mapStatus.textContent = 'Map could not load. Check Google Maps access and reload the page.';
            searchButton.disabled = place.disabled = true;
        };
        window.gm_authFailure = failed;
        const timeout = window.setTimeout(failed, 15000);
        window.initOperationalAreaMap = () => {
            window.clearTimeout(timeout);
            try {
                geocoder = new google.maps.Geocoder();
                map = new google.maps.Map(mapElement, {center: cityCenter, zoom: 13, clickableIcons: false, mapTypeControl: false, streetViewControl: false, fullscreenControl: false});
                map.addListener('click', event => { if (event.latLng) placeAt(event.latLng.toJSON()); });
                searchButton.disabled = place.disabled = false;
                mapStatus.textContent = '';
                renderCoverage();
                fitCoverage();
            } catch {
                failed();
            }
        };
        script.onerror = () => { window.clearTimeout(timeout); failed(); };
        script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(dialog.dataset.mapKey)}&loading=async&callback=initOperationalAreaMap`;
        script.async = true;
        document.head.append(script);
    }

    function clearSearchResults() {
        searchVersion++;
        searchResults = [];
        field('areaMapMatchesLabel').hidden = matches.hidden = true;
        matches.replaceChildren();
        searchStatus.textContent = '';
    }

    function showLocation(result) {
        if (result.geometry.viewport) map.fitBounds(result.geometry.viewport, 36);
        else { map.panTo(result.geometry.location); map.setZoom(17); }
    }

    async function findLocation() {
        if (!geocoder) return;
        const query = search.value.trim() || name.value.trim();
        clearSearchResults();
        if (!query) { searchStatus.textContent = 'Enter a street, barangay, or landmark.'; search.focus(); return; }
        const version = searchVersion;
        searchStatus.textContent = 'Searching…';
        try {
            const {results} = await geocoder.geocode({address: query, bounds: map.getBounds(), region: 'ph', componentRestrictions: {country: 'PH'}, fulfillOnZeroResults: true});
            if (version !== searchVersion) return;
            if (!results.length) { searchStatus.textContent = 'No matching places. Try adding the city or barangay to your search.'; return; }
            searchResults = results;
            matches.replaceChildren(...results.map((result, index) => new Option(result.formatted_address, index)));
            field('areaMapMatchesLabel').hidden = matches.hidden = false;
            searchStatus.textContent = 'Confirm the location on the map before placing your coverage.';
            showLocation(results[0]);
        } catch {
            if (version === searchVersion) searchStatus.textContent = 'Search is unavailable. You can still pan and zoom to the area.';
        }
    }

    function open(button, retry = false) {
        opener = button;
        viewing = button.hasAttribute('data-view-operational-area');
        const editing = button.hasAttribute('data-edit-operational-area');
        const shared = button.hasAttribute('data-shared');
        const row = button.closest('[data-catalog-row]');
        const saved = parseCoverage(row?.dataset.coverage);
        coverageRequired = !editing || saved !== null;
        form.elements._method.disabled = !editing;
        form.elements.coverage_area_id.disabled = !editing;
        form.elements.coverage_area_id.value = button.dataset.editOperationalArea ?? '';
        form.action = button.dataset.url ?? createUrl;
        name.disabled = viewing || shared;
        field('sharedAreaNameHint').hidden = !shared;
        if (viewing) {
            title.textContent = row.dataset.name;
            description.textContent = row.querySelector('[data-catalog-coverage]').textContent;
        } else {
            title.textContent = editing ? 'Edit operational area' : 'Add operational area';
            description.textContent = editing ? 'Update the area used for future assignments and time-outs.' : 'Define the area enforcers can time out in.';
        }
        dismiss.textContent = viewing ? 'Close' : 'Cancel';
        editorControls.forEach(control => { control.hidden = viewing; });
        mapElement.hidden = viewing && saved === null;
        mapElement.setAttribute('aria-describedby', viewing ? description.id : help.id);
        mapStatus.hidden = mapElement.hidden;
        save.textContent = editing ? 'Save changes' : 'Add area';
        save.disabled = viewing;
        name.value = retry && !shared ? serverName : row?.dataset.name ?? '';
        search.value = name.value;
        if (!retry) { coverageError.hidden = nameError.hidden = true; name.removeAttribute('aria-invalid'); }
        button.focus();
        dialog.showModal();
        clearSearchResults();
        setCoverage(retry ? serverCoverage ?? saved : saved);
        if (!mapElement.hidden) loadMap();
        (viewing ? title : shared ? search : name).focus();
    }

    function showCatalog() {
        catalog.showModal();
        (catalogSearch ?? addFromCatalog ?? catalog.querySelector('[data-close-area-modal]')).focus();
    }

    add.addEventListener('click', () => open(add));
    addFromCatalog?.addEventListener('click', () => open(addFromCatalog));
    catalogOpener.addEventListener('click', showCatalog);
    catalog.addEventListener('close', () => catalogOpener.focus());
    if (catalogSearch) {
        const rows = [...catalog.querySelectorAll('[data-catalog-row]')];
        catalogSearch.addEventListener('input', () => {
            const query = catalogSearch.value.trim().toLowerCase();
            rows.forEach(row => { row.hidden = !row.querySelector('[data-catalog-name]').textContent.toLowerCase().includes(query); });
            field('areaCatalogEmpty').hidden = rows.some(row => !row.hidden);
        });
    }
    catalog.querySelectorAll('[data-view-operational-area], [data-edit-operational-area]')
        .forEach(button => button.addEventListener('click', () => open(button)));
    let deleteOpener;
    catalog.querySelectorAll('[data-delete-operational-area]').forEach(button => button.addEventListener('click', () => {
        deleteOpener = button;
        deleteForm.action = button.dataset.url;
        field('deleteOperationalAreaName').textContent = button.dataset.name;
        button.focus();
        deleteDialog.showModal();
    }));
    deleteDialog.addEventListener('close', () => deleteOpener?.focus());
    deleteForm.addEventListener('submit', event => {
        if (deleteSubmit.disabled) event.preventDefault();
        else deleteSubmit.disabled = true;
    });
    [dialog, catalog, deleteDialog].forEach(modal => {
        modal.querySelectorAll('[data-close-area-modal]').forEach(button => button.addEventListener('click', () => modal.close()));
        modal.addEventListener('click', event => { if (event.target === modal) modal.close(); });
    });
    dialog.addEventListener('close', () => { clearSearchResults(); opener?.focus(); });
    name.addEventListener('input', () => { name.removeAttribute('aria-invalid'); nameError.hidden = true; });
    search.addEventListener('input', clearSearchResults);
    searchButton.addEventListener('click', findLocation);
    search.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); findLocation(); } });
    matches.addEventListener('change', () => showLocation(searchResults[Number(matches.value)]));
    place.addEventListener('click', () => { const point = map.getCenter(); if (point) placeAt(point.toJSON()); });
    undo.addEventListener('click', () => { corners.pop(); coverageError.hidden = true; renderCoverage(); });
    clear.addEventListener('click', () => { if (shape.value === 'circle') center = null; else corners = []; renderCoverage(); });
    shape.addEventListener('change', () => { coverageError.hidden = true; renderCoverage(); });
    radius.addEventListener('input', () => { coverageError.hidden = true; renderCoverage(); });
    form.addEventListener('submit', event => {
        if (viewing || form.dataset.submitting) { event.preventDefault(); return; }
        if (!name.disabled && !name.value.trim()) {
            event.preventDefault();
            name.setAttribute('aria-invalid', 'true');
            nameError.textContent = 'Enter an area name.';
            nameError.hidden = false;
            name.focus();
        } else if (!form.elements.coverage.value && (coverageRequired || (shape.value === 'circle' ? center || radius.value : corners.length))) {
            event.preventDefault();
            coverageError.textContent = shape.value === 'circle' ? 'Place a pin and enter a radius from 1 to 50,000 meters.' : 'Add at least three corners to draw the boundary.';
            coverageError.hidden = false;
            (shape.value === 'circle' && center ? radius : shape).focus();
        } else {
            form.dataset.submitting = 'true';
            save.disabled = true;
        }
    });
    window.addEventListener('pageshow', () => {
        delete form.dataset.submitting;
        save.disabled = viewing;
        deleteSubmit.disabled = false;
    });

    const retryButton = editButtons.find(button => button.dataset.editOperationalArea === dialog.dataset.retry);
    if (catalog.hasAttribute('data-show-on-load') || retryButton) showCatalog();
    if (dialog.dataset.retry === 'new') open(add, true);
    else if (retryButton) open(retryButton, true);
}

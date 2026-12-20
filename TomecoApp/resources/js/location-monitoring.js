import './bootstrap';
import {createTimeOutAreaChecker} from './location-monitoring-area-check';

const root = document.getElementById('locationMonitor');

if (root) {
    const endpoint = root.dataset.endpoint;
    const center = JSON.parse(root.dataset.center);
    const thresholds = JSON.parse(root.dataset.thresholds);
    const officers = new Map();
    const officerMarkers = {};
    const portraitImages = new Map();
    const subscriptions = new Set();
    let authorizedTeamIds = [];
    let areaCoverage = new Map();
    let areaOverlays = [];
    let displayedCoverage = '';
    let areaBounds = null;
    let map;
    let selectedId = null;
    let serverOffset = 0;
    let hasFittedBounds = false;
    let locationRequest;
    let requestVersion = 0;
    let hasLoaded = false;
    let rosterCollapsed = false;
    let lastListMarkup = '';

    const elements = Object.fromEntries(['liveConnection','summaryOnDuty','summaryOffline','summaryOffDuty','summaryTeams','summaryAlerts','officerSearch','clearOfficerSearch','teamFilter','statusFilter','areaFilter','refreshLocations','fitAllLocations','officerList','officerCount','mapStatus','toggleOfficerPanel','officerPanelBody','selectedOfficer','selectedOfficerContent','closeOfficerDetails','locationDataStatus'].map(id => [id, document.getElementById(id)]));
    const timeOutAreaChecker = createTimeOutAreaChecker({geocode: root.dataset.mapKey ? undefined : null, onChange: refreshTimeOutAreas});
    const statusText = { active: 'Live', delayed: 'Location Delayed', offline: 'Offline', off_duty: 'Off Duty' };
    const colors = { active: '#18864b', delayed: '#d69000', offline: '#c23832', off_duty: '#596270' };
    const verificationReasons = {
        missing_location: 'No GPS location was saved at time-out.',
        missing_assignment: 'The officer has no assigned areas.',
        lookup_unavailable: 'The address lookup was unavailable. Use Refresh to retry.',
        uncertain_assignment: 'An assigned area could not be identified on the map.',
        uncertain_location: 'The saved GPS point could not be matched to a comparable street or area.',
        missing_accuracy: 'The app did not report GPS accuracy for this time-out.',
        near_boundary: 'The GPS accuracy estimate overlaps an assigned boundary.',
        unmapped_assignment: 'Map coverage is missing for one or more assigned areas.',
    };
    const timeOutBadges = {
        inside: {label: 'Within assigned area', symbol: '✓', color: '#166534'},
        outside: {label: 'Outside assigned area', symbol: '!'},
        unverified: {label: 'Time-out area unverified', symbol: '?', color: '#8a5a00'},
    };
    const now = () => Date.now() + serverOffset;
    const escapeHtml = value => String(value ?? '').replace(/[&<>'"]/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[character]));
    const assignedAreaNames = officer => Array.isArray(officer.assigned_areas) ? officer.assigned_areas : officer.area ? [officer.area] : [];
    const coverageFor = name => areaCoverage.get(name.toLowerCase());
    const ageText = timestamp => {
        if (!timestamp) return 'Location unavailable';
        const seconds = Math.max(0, Math.floor((now() - new Date(timestamp).getTime()) / 1000));
        if (seconds < 10) return 'Just now';
        if (seconds < 60) return `${seconds} sec ago`;
        if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
        return `${Math.floor(seconds / 3600)} hr ago`;
    };
    const validTimestamp = timestamp => timestamp != null && String(timestamp).trim() !== '' && Number.isFinite(new Date(timestamp).getTime());
    const timeText = timestamp => validTimestamp(timestamp) ? new Date(timestamp).toLocaleTimeString('en-PH', {hour:'numeric',minute:'2-digit',timeZone:'Asia/Manila'}) : 'Unavailable';
    const computedStatus = officer => {
        if (!officer.on_duty || !officer.is_sharing) return 'off_duty';
        const age = Math.max(0, (now() - new Date(officer.received_at).getTime()) / 1000);
        return age <= thresholds.active ? 'active' : age <= thresholds.offline ? 'delayed' : 'offline';
    };
    const filtered = () => [...officers.values()].filter(officer => {
        officer.status = computedStatus(officer);
        const term = elements.officerSearch.value.trim().toLowerCase();
        return (!term || `${officer.name} ${officer.personnel_id || ''}`.toLowerCase().includes(term))
            && (!elements.teamFilter.value || String(officer.team_id) === elements.teamFilter.value)
            && (!elements.statusFilter.value || officer.status === elements.statusFilter.value)
            && (!elements.areaFilter.value || officer.area === elements.areaFilter.value);
    });
    const avatar = officer => `<span class="location-avatar"><span>${escapeHtml(officer.name.split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join(''))}</span>${officer.profile_photo_url ? `<img src="${escapeHtml(officer.profile_photo_url)}" alt="" onerror="this.remove()">` : ''}</span>`;
    function initialsIcon(officer) {
        const initials = officer.name.split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase();
        const canvas = document.createElement('canvas'); canvas.width = canvas.height = 80;
        const ctx = canvas.getContext('2d');
        ctx.beginPath(); ctx.arc(40, 40, 34, 0, Math.PI * 2); ctx.fillStyle = '#e8edf4'; ctx.fill();
        ctx.fillStyle = '#34445a'; ctx.font = `600 ${initials.length > 1 ? 24 : 29}px "Segoe UI", Tahoma, Arial, sans-serif`; ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.fillText(initials, 40, 41);
        ctx.beginPath(); ctx.arc(40, 40, 36, 0, Math.PI * 2); ctx.strokeStyle = colors[officer.status]; ctx.lineWidth = 6; ctx.stroke();
        return {url: canvas.toDataURL(), scaledSize: new google.maps.Size(40, 40), anchor: new google.maps.Point(20, 20)};
    }
    // Preserve the portrait center as the geographic anchor when the tag is present.
    const timeOutMarker = {
        width: 192, height: 96, scale: 2,
        tagX: 2, tagY: 2, tagWidth: 188, tagHeight: 42, radiusFallback: 8,
        avatarX: 76, avatarY: 52, avatarSize: 40, anchorX: 96, anchorY: 72,
        textX: 12, headingY: 18, timeY: 34, headingSize: 12, timeSize: 10,
        badgeX: 110, badgeY: 60, badgeRadius: 10, badgeSize: 14, stroke: 2,
    };
    function markerTheme() {
        const style = getComputedStyle(root);
        return {
            accent: style.getPropertyValue('--accent').trim(),
            panel: style.getPropertyValue('--panel').trim(),
            text: style.getPropertyValue('--text').trim(),
            muted: style.getPropertyValue('--muted').trim(),
            line: style.getPropertyValue('--line').trim(),
            radius: Number.parseFloat(style.getPropertyValue('--radius-surface')) || timeOutMarker.radiusFallback,
            font: style.fontFamily,
        };
    }
    function roundedTag(ctx, x, y, width, height, radius) {
        const corner = Math.min(radius, width / 2, height / 2);
        ctx.beginPath(); ctx.moveTo(x + corner, y); ctx.lineTo(x + width - corner, y);
        ctx.quadraticCurveTo(x + width, y, x + width, y + corner); ctx.lineTo(x + width, y + height - corner);
        ctx.quadraticCurveTo(x + width, y + height, x + width - corner, y + height); ctx.lineTo(x + corner, y + height);
        ctx.quadraticCurveTo(x, y + height, x, y + height - corner); ctx.lineTo(x, y + corner);
        ctx.quadraticCurveTo(x, y, x + corner, y); ctx.closePath();
    }
    function timeOutIcon(officer, badge, image) {
        const dimensions = timeOutMarker;
        const theme = markerTheme();
        const badgeColor = badge.color ?? theme.accent;
        const canvas = document.createElement('canvas');
        canvas.width = dimensions.width * dimensions.scale; canvas.height = dimensions.height * dimensions.scale;
        const ctx = canvas.getContext('2d'); ctx.scale(dimensions.scale, dimensions.scale);
        ctx.beginPath(); ctx.moveTo(dimensions.anchorX, dimensions.tagY + dimensions.tagHeight);
        ctx.lineTo(dimensions.anchorX, dimensions.avatarY); ctx.strokeStyle = theme.line; ctx.lineWidth = dimensions.stroke; ctx.stroke();
        roundedTag(ctx, dimensions.tagX, dimensions.tagY, dimensions.tagWidth, dimensions.tagHeight, theme.radius);
        ctx.fillStyle = theme.panel; ctx.fill(); ctx.strokeStyle = theme.line; ctx.lineWidth = dimensions.stroke; ctx.stroke();
        ctx.textAlign = 'left'; ctx.textBaseline = 'middle';
        ctx.font = `650 ${dimensions.headingSize}px ${theme.font}`; ctx.fillStyle = badgeColor;
        ctx.fillText(badge.label, dimensions.textX, dimensions.headingY);
        ctx.font = `400 ${dimensions.timeSize}px ${theme.font}`; ctx.fillStyle = theme.muted;
        const time = timeText(officer.time_out);
        ctx.fillText(officer.time_out_location ? `Time-out · ${time}` : `${time} · Last known location`, dimensions.textX, dimensions.timeY);
        const avatarX = dimensions.avatarX + dimensions.avatarSize / 2;
        const avatarY = dimensions.avatarY + dimensions.avatarSize / 2;
        ctx.beginPath(); ctx.arc(avatarX, avatarY, 17, 0, Math.PI * 2); ctx.fillStyle = theme.panel; ctx.fill();
        const initials = officer.name.split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase();
        ctx.fillStyle = theme.text; ctx.font = `600 ${initials.length > 1 ? 12 : 14}px ${theme.font}`;
        ctx.textAlign = 'center'; ctx.fillText(initials, avatarX, avatarY);
        if (image) {
            ctx.save(); ctx.beginPath(); ctx.arc(avatarX, avatarY, 17, 0, Math.PI * 2); ctx.clip();
            const size = Math.min(image.naturalWidth, image.naturalHeight);
            ctx.drawImage(image, (image.naturalWidth - size) / 2, (image.naturalHeight - size) / 2, size, size, dimensions.avatarX + 3, dimensions.avatarY + 3, 34, 34);
            ctx.restore();
        }
        ctx.beginPath(); ctx.arc(avatarX, avatarY, 18, 0, Math.PI * 2);
        ctx.strokeStyle = colors[officer.status]; ctx.lineWidth = 3; ctx.stroke();
        ctx.beginPath(); ctx.arc(dimensions.badgeX, dimensions.badgeY, dimensions.badgeRadius, 0, Math.PI * 2);
        ctx.fillStyle = badgeColor; ctx.fill(); ctx.strokeStyle = theme.panel; ctx.lineWidth = dimensions.stroke; ctx.stroke();
        ctx.fillStyle = theme.panel; ctx.font = `650 ${dimensions.badgeSize}px ${theme.font}`;
        ctx.fillText(badge.symbol, dimensions.badgeX, dimensions.badgeY);
        return {url: canvas.toDataURL(), scaledSize: new google.maps.Size(dimensions.width, dimensions.height), anchor: new google.maps.Point(dimensions.anchorX, dimensions.anchorY)};
    }
    function refreshPortraitMarkers(url) {
        Object.keys(officerMarkers).forEach(id => {
            const officer = officers.get(Number(id));
            if (officer?.profile_photo_url === url) refreshMarker(officer);
        });
    }
    function portraitIcon(officer, badge) {
        const url = officer.profile_photo_url;
        if (url && !portraitImages.has(url)) {
            portraitImages.set(url, null);
            const image = new Image();
            image.crossOrigin = 'anonymous';
            image.onload = () => {
                portraitImages.set(url, image.naturalWidth > 0 && image.naturalHeight > 0 ? image : false);
                refreshPortraitMarkers(url);
            };
            image.onerror = () => { portraitImages.set(url, false); refreshPortraitMarkers(url); };
            image.src = url;
        }
        const image = portraitImages.get(url);
        if (badge) {
            try { return timeOutIcon(officer, badge, image); }
            catch {
                // Keep the result visible if the portrait cannot be drawn.
                if (image) portraitImages.set(url, false);
                return timeOutIcon(officer, badge, null);
            }
        }
        if (!image) return initialsIcon(officer);
        const canvas = document.createElement('canvas'); canvas.width = canvas.height = 80;
        const ctx = canvas.getContext('2d');
        ctx.save(); ctx.beginPath(); ctx.arc(40, 40, 34, 0, Math.PI * 2); ctx.clip();
        const size = Math.min(image.naturalWidth, image.naturalHeight);
        try { ctx.drawImage(image, (image.naturalWidth - size) / 2, (image.naturalHeight - size) / 2, size, size, 6, 6, 68, 68); }
        catch { portraitImages.set(url, false); return initialsIcon(officer); }
        ctx.restore(); ctx.beginPath(); ctx.arc(40, 40, 36, 0, Math.PI * 2); ctx.strokeStyle = colors[officer.status]; ctx.lineWidth = 6; ctx.stroke();
        try { return {url: canvas.toDataURL(), scaledSize: new google.maps.Size(40, 40), anchor: new google.maps.Point(20, 20)}; }
        catch { portraitImages.set(url, false); return initialsIcon(officer); }
    }
    function markerPosition(officer) {
        const timeoutLocation = officer.status === 'off_duty' ? officer.time_out_location : null;
        const latitude = timeoutLocation?.latitude ?? officer.latitude;
        const longitude = timeoutLocation?.longitude ?? officer.longitude;
        return latitude == null || longitude == null ? null : {lat: Number(latitude), lng: Number(longitude)};
    }
    function markerTitle(officer, badge, result) {
        if (badge) {
            const detail = result.area || verificationReasons[result.reason];
            return `${officer.name} — ${badge.label} · ${timeText(officer.time_out)} (Asia/Manila)${detail ? ` · ${detail}` : ''}`;
        }
        return officer.status === 'off_duty' && validTimestamp(officer.time_out)
            ? `${officer.name} — Clocked out at ${timeText(officer.time_out)}`
            : `${officer.name} — ${statusText[officer.status]}`;
    }
    function refreshMarker(officer) {
        const marker = officerMarkers[officer.id];
        if (!marker) return;
        officer.status = computedStatus(officer);
        const result = officer.status === 'off_duty' && validTimestamp(officer.time_out) ? timeOutAreaChecker.get(officer) : null;
        const badge = result && timeOutBadges[result.status];
        marker.setIcon(portraitIcon(officer, badge));
        marker.setTitle(markerTitle(officer, badge, result));
    }
    function refreshMarkers() {
        Object.keys(officerMarkers).forEach(id => {
            const officer = officers.get(Number(id));
            if (officer) refreshMarker(officer);
        });
    }
    function refreshTimeOutAreas() {
        refreshMarkers();
        renderSelected();
    }

    function pointCheckText(point) {
        if (!point) return '';
        const prefix = point.current_coverage ? 'Using the current map boundaries, the saved GPS point' : 'The saved GPS point';
        if (point.status === 'inside') return `${prefix} falls inside ${point.area}.`;
        if (point.status === 'outside') return `${prefix} falls outside the mapped assigned areas.`;
        if (point.status === 'boundary') return `${prefix} falls on a mapped assigned boundary.`;
        return '';
    }

    function infoContent(officer) {
        const speed = officer.speed == null ? '' : `<dt>Speed</dt><dd>${(officer.speed * 3.6).toFixed(1)} km/h</dd>`;
        const accuracy = officer.time_out
            ? officer.time_out_accuracy == null ? '' : `<dt>Time-out GPS accuracy</dt><dd>±${Math.ceil(officer.time_out_accuracy)} m</dd>`
            : officer.accuracy == null ? '' : `<dt>GPS Accuracy</dt><dd>±${Math.round(officer.accuracy)} m${officer.low_accuracy ? ' · Low accuracy' : ''}</dd>`;
        const personnel = officer.personnel_id ? `<dt>Personnel ID</dt><dd>${escapeHtml(officer.personnel_id)}</dd>` : '';
        const assignedAreas = assignedAreaNames(officer);
        const assignedAreasMarkup = assignedAreas.length
            ? assignedAreas.map(name => `${escapeHtml(name)}${coverageFor(name) ? '' : ' · No saved boundary'}`).join('<br>')
            : 'Not assigned';
        const positionText = officer.time_out_location ? 'Clock-out location' : officer.latitude == null || officer.longitude == null ? 'Not available' : officer.status === 'active' ? 'Latest reported location' : 'Last known location';
        const timeOutArea = timeOutAreaChecker.get(officer);
        const remarks = {
            outside: timeOutArea.area ? `Timed out in a different area: ${timeOutArea.area}.` : 'Timed out outside the assigned areas.',
            inside: timeOutArea.area ? `Timed out within ${timeOutArea.area}.` : 'Timed out in an assigned area.',
            pending: 'Checking time-out area…',
            unverified: 'Time-out area could not be verified.',
        };
        const remark = remarks[timeOutArea.status];
        const remarksMarkup = remark ? `<dt>Remarks</dt><dd aria-live="polite">${[
            remark, verificationReasons[timeOutArea.reason], pointCheckText(timeOutArea.point_check),
        ].filter(Boolean).map(escapeHtml).join('<br>')}</dd>` : '';
        return `<div class="selected-officer-head">${avatar(officer)}<div><h3>${escapeHtml(officer.name)}</h3><span class="map-status-label status-${officer.status}">${statusText[officer.status]}</span></div></div><dl>${personnel}<dt>Team</dt><dd>${escapeHtml(officer.team)}</dd><dt>Assigned area</dt><dd>${assignedAreasMarkup}</dd><dt>Supervisor</dt><dd>${escapeHtml(officer.supervisor || 'Not assigned')}</dd><dt>Time in</dt><dd>${timeText(officer.time_in)}</dd>${officer.time_out ? `<dt>Time out</dt><dd>${timeText(officer.time_out)}</dd>` : ''}${remarksMarkup}<dt>Last reported</dt><dd>${ageText(officer.received_at)}</dd>${accuracy}${speed}<dt>Position</dt><dd>${positionText}</dd></dl><a href="${escapeHtml(officer.details_url)}">View officer details</a>`;
    }
    function renderAreaCoverage(officer) {
        if (!map) return;
        const mappedAreas = officer
            ? assignedAreaNames(officer).map(name => [name, coverageFor(name)]).filter(([, coverage]) => coverage)
            : [];
        const coverageKey = JSON.stringify(mappedAreas);
        if (coverageKey === displayedCoverage) return;

        areaOverlays.forEach(overlay => overlay.setMap(null));
        areaOverlays = [];
        displayedCoverage = coverageKey;
        areaBounds = mappedAreas.length ? new google.maps.LatLngBounds() : null;
        const accent = getComputedStyle(root).getPropertyValue('--accent').trim();
        const style = {map, strokeColor: accent, fillColor: accent, strokeWeight: 2, fillOpacity: 0.16, clickable: false};

        for (const [name, coverage] of mappedAreas) {
            if (coverage.type === 'circle') {
                const {center, radius} = coverage;
                const circle = new google.maps.Circle({...style, center, radius});
                areaBounds.union(circle.getBounds());
                areaOverlays.push(circle, new google.maps.Marker({map, position: center, title: name, clickable: false, zIndex: 0}));
            } else {
                areaOverlays.push(new google.maps.Polygon({...style, paths: coverage.vertices}));
                coverage.vertices.forEach(point => areaBounds.extend(point));
            }
        }
    }
    function renderSelected() {
        const officer = officers.get(selectedId);
        elements.selectedOfficer.hidden = !officer;
        renderAreaCoverage(officer);
        if (!officer) return;
        const markup = infoContent(officer);
        if (elements.selectedOfficerContent.innerHTML !== markup) {
            const restoreLink = elements.selectedOfficerContent.contains(document.activeElement);
            elements.selectedOfficerContent.innerHTML = markup;
            if (restoreLink) elements.selectedOfficerContent.querySelector('a').focus({preventScroll:true});
        }
    }
    function setRosterCollapsed(collapsed) {
        rosterCollapsed = collapsed;
        root.querySelector('.officer-panel').classList.toggle('is-collapsed', collapsed);
        root.querySelector('.location-main').classList.toggle('is-roster-collapsed', collapsed);
        elements.officerPanelBody.hidden = collapsed;
        elements.toggleOfficerPanel.setAttribute('aria-expanded', String(!collapsed));
        const label = collapsed ? 'Expand officer list' : 'Collapse officer list';
        elements.toggleOfficerPanel.setAttribute('aria-label', label);
        elements.toggleOfficerPanel.title = label;
        elements.toggleOfficerPanel.firstElementChild.textContent = collapsed ? '›' : '‹';
    }
    function selectOfficer(id) {
        const officer = officers.get(Number(id));
        if (!officer) return;
        selectedId = Number(id); renderList(); renderSelected();
        if (window.matchMedia('(max-width: 760px)').matches) {
            setRosterCollapsed(true);
            elements.closeOfficerDetails.focus({preventScroll:true});
        }
        focusSelectedOfficer();
    }
    function focusSelectedOfficer() {
        if (!map) return;
        const position = officerMarkers[selectedId]?.getPosition();
        const surface = root.querySelector('.location-main');
        if (areaBounds) {
            const bounds = new google.maps.LatLngBounds().union(areaBounds);
            if (position) bounds.extend(position);
            map.fitBounds(bounds, {
                top: 84, right: 64,
                bottom: Math.min(elements.selectedOfficer.offsetHeight + 56, surface.clientHeight - 184),
                left: !rosterCollapsed && surface.clientWidth > 600 ? 350 : 48,
            });
            return;
        }
        if (!position) return;
        map.setZoom(16);
        const projection = map.getProjection();
        const point = projection?.fromLatLngToPoint(position);
        // Keep the selected marker beside the roster and above the detail card.
        if (point) {
            const offsetX = !rosterCollapsed && surface.clientWidth > 600 ? 160 : 0;
            const offsetY = surface.clientHeight / 2 - Math.min(160, surface.clientHeight / 4);
            const scale = 2 ** map.getZoom();
            map.panTo(projection.fromPointToLatLng(new google.maps.Point(point.x - offsetX / scale, point.y + offsetY / scale)));
        } else map.panTo(position);
    }
    function upsertMarker(officer) {
        officer.status = computedStatus(officer);
        const position = markerPosition(officer);
        if (!map || !position) return;
        if (officerMarkers[officer.id]) {
            officerMarkers[officer.id].setPosition(position);
        } else {
            const marker = new google.maps.Marker({map, position, zIndex: 1});
            marker.addListener('click', () => selectOfficer(officer.id)); officerMarkers[officer.id] = marker;
        }
        refreshMarker(officer);
    }
    function renderList() {
        const visible = filtered(); elements.officerCount.textContent = `${visible.length} of ${officers.size} officers`;
        elements.clearOfficerSearch.hidden = !elements.officerSearch.value;
        const hasFilters = [elements.officerSearch,elements.teamFilter,elements.statusFilter,elements.areaFilter].some(control => control.value);
        const markup = visible.length ? visible.map(officer => `<button type="button" class="officer-row ${selectedId === Number(officer.id) ? 'is-selected' : ''}" aria-pressed="${selectedId === Number(officer.id)}" data-officer-id="${Number(officer.id)}">${avatar(officer)}<span class="status-dot status-${officer.status}" aria-hidden="true"></span><span class="officer-copy"><strong>${escapeHtml(officer.name)}</strong>${officer.personnel_id ? `<small>${escapeHtml(officer.personnel_id)}</small>` : ''}<small>${escapeHtml(officer.team)}${officer.area ? ` · ${escapeHtml(officer.area)}` : ''}</small><small class="officer-age">${statusText[officer.status]} · ${ageText(officer.received_at)}</small></span>${officer.low_accuracy ? '<span class="accuracy-alert" title="Low GPS accuracy" aria-label="Low GPS accuracy">!</span>' : ''}</button>`).join('') : `<div class="location-empty"><strong>${hasFilters ? 'No matching officers' : 'No locations yet'}</strong>${hasFilters ? 'Try another name, team, area, or status.<br><button type="button" class="location-button" data-reset-filters>Clear filters</button>' : 'Officer positions appear here when location reports are received.'}</div>`;
        if (markup !== lastListMarkup) {
            const focusedId = elements.officerList.contains(document.activeElement) ? document.activeElement.dataset.officerId : null;
            elements.officerList.innerHTML = markup;
            lastListMarkup = markup;
            if (focusedId) elements.officerList.querySelector(`[data-officer-id="${Number(focusedId)}"]`)?.focus({preventScroll:true});
        }
        const visibleIds = new Set(visible.map(item => item.id));
        Object.entries(officerMarkers).forEach(([id, marker]) => marker.setMap(visibleIds.has(Number(id)) ? map : null));
        if (selectedId !== null && !visible.some(officer => Number(officer.id) === selectedId)) closeSelection();
    }
    function updateSummary() {
        const list = [...officers.values()]; list.forEach(item => item.status = computedStatus(item));
        elements.summaryOnDuty.textContent = list.length;
        elements.summaryTeams.textContent = list.filter(item => item.status === 'active').length;
        elements.summaryAlerts.textContent = list.filter(item => item.status === 'delayed').length;
        elements.summaryOffline.textContent = list.filter(item => item.status === 'offline').length;
        elements.summaryOffDuty.textContent = list.filter(item => item.status === 'off_duty').length;
    }
    function fillOptions(select, values, key = null) {
        const current = select.value; const first = select.options[0].outerHTML;
        select.innerHTML = first + values.map(value => `<option value="${escapeHtml(key ? value[key] : value)}">${escapeHtml(key ? value.name : value)}</option>`).join('');
        select.value = [...select.options].some(option => option.value === current) ? current : '';
    }
    function syncSubscriptions() {
        const selectedTeam = Number(elements.teamFilter.value);
        const desired = new Set((selectedTeam ? [selectedTeam] : authorizedTeamIds).filter(Boolean));
        [...subscriptions].filter(id => !desired.has(id)).forEach(id => {
            window.Echo.leave(`team.${id}.locations`);
            subscriptions.delete(id);
        });
        [...desired].forEach(id => {
            if (subscriptions.has(id)) return;
            subscriptions.add(id);
            window.Echo.private(`team.${id}.locations`).listen('.OfficerLocationUpdated', event => {
                const officer = event.officer; officer.status = computedStatus(officer); officers.set(Number(officer.id), officer);
                upsertMarker(officer); renderList(); updateSummary(); renderSelected();
            });
        });
    }
    async function loadLocations({fit = false} = {}) {
        locationRequest?.abort();
        locationRequest = new AbortController();
        const controller = locationRequest;
        const version = ++requestVersion;
        const timeout = window.setTimeout(() => controller.abort(), 15000);
        elements.refreshLocations.disabled = true;
        elements.refreshLocations.setAttribute('aria-busy', 'true');
        elements.officerList.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(endpoint, {headers: {'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}, credentials:'same-origin', signal:controller.signal});
            if (response.status === 401 || response.status === 419) { window.location.reload(); return; }
            if (!response.ok) throw new Error('Location data request failed');
            const data = await response.json();
            if (version !== requestVersion) return;
            serverOffset = new Date(data.server_time).getTime() - Date.now();
            areaCoverage = new Map((data.area_coverage ?? []).map(({name, coverage}) => [name.toLowerCase(), coverage]));
            officers.clear(); data.officers.forEach(officer => { officer.status = computedStatus(officer); officers.set(Number(officer.id), officer); upsertMarker(officer); });
            Object.keys(officerMarkers).filter(id => !officers.has(Number(id))).forEach(id => { officerMarkers[id].setMap(null); delete officerMarkers[id]; });
            fillOptions(elements.teamFilter, data.teams, 'id'); fillOptions(elements.areaFilter, data.areas);
            authorizedTeamIds = data.teams.map(team => Number(team.id)); syncSubscriptions();
            hasLoaded = true;
            elements.locationDataStatus.hidden = true;
            renderList(); updateSummary(); renderSelected();
            if (selectedId !== null) {
                if (fit) focusSelectedOfficer();
            } else if (map && (fit || !hasFittedBounds)) fitBounds();
        } catch (error) {
            if (version !== requestVersion) return;
            elements.locationDataStatus.hidden = false;
            elements.locationDataStatus.textContent = hasLoaded ? 'Could not refresh. Showing previously received locations. Try Refresh.' : 'Officer locations could not be loaded. Try Refresh.';
            if (!hasLoaded) {
                elements.officerList.innerHTML = '<div class="location-empty"><strong>Locations unavailable</strong>Use Refresh to try again.</div>';
                lastListMarkup = '';
                elements.officerCount.textContent = 'Unavailable';
            }
        } finally {
            window.clearTimeout(timeout);
            if (version === requestVersion) {
                locationRequest = null;
                elements.refreshLocations.disabled = false;
                elements.refreshLocations.setAttribute('aria-busy', 'false');
                elements.officerList.setAttribute('aria-busy', 'false');
            }
        }
    }
    function fitBounds() {
        const points = filtered().map(officer => markerPosition(officer)).filter(Boolean);
        if (!map || !points.length) return;
        if (points.length === 1) { map.setCenter(points[0]); map.setZoom(15); }
        else { const bounds = new google.maps.LatLngBounds(); points.forEach(point => bounds.extend(point)); map.fitBounds(bounds, {top:100,right:110,bottom:60,left:!rosterCollapsed && root.querySelector('.location-main').clientWidth > 760 ? 350 : 110}); }
        hasFittedBounds = true;
    }
    window.initOfficerMap = () => {
        try {
            map = new google.maps.Map(document.getElementById('officerMap'), {center:{lat:center.latitude,lng:center.longitude},zoom:13,mapTypeControl:false,streetViewControl:false,fullscreenControl:true,fullscreenControlOptions:{position:google.maps.ControlPosition.RIGHT_TOP},zoomControlOptions:{position:google.maps.ControlPosition.RIGHT_CENTER}});
            const geocoder = new google.maps.Geocoder();
            timeOutAreaChecker.setGeocode(request => geocoder.geocode({...request, fulfillOnZeroResults: true}));
            elements.mapStatus.hidden = true;
            [...officers.values()].forEach(upsertMarker);
            if (selectedId === null) fitBounds();
            else { renderSelected(); focusSelectedOfficer(); }
        } catch {
            showMapError('Map could not load. Refresh the page to try again. Officer details are still available in the list.');
        }
    };
    function showMapError(message) {
        elements.mapStatus.hidden = false;
        elements.mapStatus.textContent = message;
        elements.mapStatus.classList.add('is-error');
        timeOutAreaChecker.setGeocode(null);
    }
    function loadMap() {
        if (!root.dataset.mapKey) { showMapError('Map unavailable. Ask your administrator to configure the map service. Officer details are still available in the list.'); return; }
        window.gm_authFailure = () => {
            showMapError('The map service could not connect. Ask your administrator to check map access. Officer details are still available in the list.');
        };
        const mapTimeout = window.setTimeout(() => { if (!map) showMapError('The map is taking longer to load. Refresh the page to try again. Officer details are still available in the list.'); }, 20000);
        const script = document.createElement('script'); script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(root.dataset.mapKey)}&callback=initOfficerMap`; script.async = true; script.onerror = () => { window.clearTimeout(mapTimeout); showMapError('Map could not load. Refresh the page to try again. Officer details are still available in the list.'); }; document.head.appendChild(script);
    }
    function closeSelection({restoreFocus = false} = {}) {
        const previousId = selectedId;
        selectedId = null;
        renderSelected();
        if (restoreFocus) {
            setRosterCollapsed(false);
            renderList();
            (elements.officerList.querySelector(`[data-officer-id="${Number(previousId)}"]`) || elements.officerSearch).focus({preventScroll:true});
        }
    }
    elements.officerList.addEventListener('click', event => {
        const row = event.target.closest('[data-officer-id]');
        if (row) selectOfficer(row.dataset.officerId);
        if (event.target.closest('[data-reset-filters]')) {
            [elements.officerSearch,elements.teamFilter,elements.statusFilter,elements.areaFilter].forEach(control => { control.value = ''; });
            syncSubscriptions(); renderList(); elements.officerSearch.focus();
        }
    });
    elements.toggleOfficerPanel.addEventListener('click', () => setRosterCollapsed(!rosterCollapsed));
    elements.closeOfficerDetails.addEventListener('click', () => closeSelection({restoreFocus:true}));
    elements.selectedOfficer.addEventListener('keydown', event => { if (event.key === 'Escape') closeSelection({restoreFocus:true}); });
    elements.clearOfficerSearch.addEventListener('click', () => { elements.officerSearch.value = ''; renderList(); elements.officerSearch.focus(); });
    elements.officerSearch.addEventListener('input', event => { if (!event.isComposing) renderList(); });
    elements.officerSearch.addEventListener('compositionend', renderList);
    [elements.statusFilter,elements.areaFilter].forEach(control => control.addEventListener('change', renderList));
    elements.teamFilter.addEventListener('change', () => { syncSubscriptions(); renderList(); loadLocations(); });
    elements.refreshLocations.addEventListener('click', () => { timeOutAreaChecker.retryFailures(); renderSelected(); loadLocations({fit:true}); });
    elements.fitAllLocations.addEventListener('click', fitBounds);
    const connection = window.Echo?.connector?.pusher?.connection;
    if (connection) {
        const showConnected = () => { elements.liveConnection.className = 'connection-state is-live'; elements.liveConnection.innerHTML = '<span></span>Connected'; };
        connection.bind('connected', () => { showConnected(); loadLocations(); });
        connection.bind('disconnected', () => { elements.liveConnection.className = 'connection-state is-warning'; elements.liveConnection.innerHTML = '<span></span>Live connection unavailable. Reconnecting…'; });
        connection.bind('error', () => { elements.liveConnection.className = 'connection-state is-warning'; elements.liveConnection.innerHTML = '<span></span>Live connection unavailable. Reconnecting…'; });
        if (connection.state === 'connected') showConnected();
    } else {
        elements.liveConnection.className = 'connection-state is-warning';
        elements.liveConnection.innerHTML = '<span></span>Live updates unavailable';
    }
    loadLocations(); loadMap(); window.setInterval(() => { if (!hasLoaded) return; renderList(); updateSummary(); renderSelected(); refreshMarkers(); }, 10000);
    window.setInterval(() => { if (!document.hidden && !locationRequest) loadLocations(); }, 30000);
}

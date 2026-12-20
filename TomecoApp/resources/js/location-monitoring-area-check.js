const AREA_COMPONENT_TYPES = new Set(['route', 'neighborhood', 'sublocality_level_1', 'sublocality_level_2', 'sublocality_level_3', 'sublocality_level_4', 'sublocality_level_5', 'sublocality']);
const NAME_ALIASES = {st: 'street', ave: 'avenue', avenida: 'avenue', rd: 'road', blvd: 'boulevard', brgy: 'barangay', bgy: 'barangay'};
const LOCAL_CITY = 'tacloban';
const DEFAULT_TIMEOUT_MS = 8000;
const unverified = reason => ({status: 'unverified', reason});

// Compare complete names only. Street suffixes and Avenida's prefix spelling are
// aliases; a shared word (or the shared city) is never an area match.
export function normalizeAreaName(value) {
    const words = String(value ?? '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim().split(/\s+/).filter(Boolean);
    const normalized = words.map(word => Object.hasOwn(NAME_ALIASES, word) ? NAME_ALIASES[word] : word);
    if (normalized[0] === 'avenue' && normalized.length > 1) normalized.push(normalized.shift());
    if (normalized[0] === 'barangay' && /^\d+[a-z]?$/.test(normalized[1] ?? '')) {
        normalized[1] = normalized[1].replace(/^0+(?=\d)/, '').replace(/(\d)([a-z])$/, '$1 $2');
    }
    return normalized.join(' ');
}

function coordinate(value, limit) {
    if ((typeof value !== 'number' && typeof value !== 'string') || String(value).trim() === '') return null;
    const number = Number(value);
    return Number.isFinite(number) && Math.abs(number) <= limit ? number : null;
}

function savedLocation(location) {
    const lat = coordinate(location?.latitude ?? location?.lat, 90);
    const lng = coordinate(location?.longitude ?? location?.lng, 180);
    return lat === null || lng === null ? null : {lat, lng};
}

function cleanAssignments(areas) {
    const names = (Array.isArray(areas) ? areas : []).filter(area => typeof area === 'string');
    return [...new Map(names.map(area => [normalizeAreaName(area), area.trim()]).filter(([name]) => name)).values()];
}

export function timeOutAreaInput(officer) {
    if (!officer?.time_out) return {status: 'none'};
    const location = savedLocation(officer.time_out_location);
    const assignedAreas = cleanAssignments(Array.isArray(officer.assigned_areas) ? officer.assigned_areas : [officer.area]);
    if (!location) return unverified('missing_location');
    if (!assignedAreas.length) return unverified('missing_assignment');
    return {status: 'ready', location, assignedAreas, key: JSON.stringify([location.lat, location.lng, assignedAreas.map(normalizeAreaName).sort()])};
}

function bounded(promise, timeoutMs) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('Area lookup timed out')), timeoutMs);
        Promise.resolve(promise).then(value => { clearTimeout(timer); resolve(value); }, error => { clearTimeout(timer); reject(error); });
    });
}

function aliasesFor(component) {
    return new Set([component.long_name, component.short_name].map(normalizeAreaName).filter(Boolean));
}

function localityName(value) {
    return normalizeAreaName(value).replace(/^city of /, '').replace(/ city$/, '');
}

function jurisdiction(components) {
    const country = components.find(component => component.types?.includes('country'));
    const locality = components.find(component => component.types?.includes('locality'))
        || components.find(component => component.types?.some(type => /^administrative_area_level_[23]$/.test(type))
            && /^(city of )| city$/.test(normalizeAreaName(component.long_name)));
    const countryName = normalizeAreaName(country?.short_name || country?.long_name);
    const label = locality?.long_name || locality?.short_name;
    return {country: countryName === 'philippines' ? 'ph' : countryName, city: localityName(label), label};
}

function namedAreas(result, fallback = {}) {
    const components = Array.isArray(result.address_components) ? result.address_components : [];
    const ownScope = jurisdiction(components);
    const scope = {country: ownScope.country || fallback.country, city: ownScope.city || fallback.city, label: ownScope.label || fallback.label};
    if (!scope.country || !scope.city || result.partial_match) return [];
    return components.flatMap(component => {
        const types = component.types ?? [];
        const type = [...AREA_COMPONENT_TYPES].find(candidate => types.includes(candidate));
        const aliases = aliasesFor(component);
        const barangay = type !== 'route' && [...aliases].some(name => name.startsWith('barangay '))
            && (type || types.some(candidate => /^administrative_area_level_[45]$/.test(candidate)));
        if ((!type && !barangay) || !aliases.size) return [];
        return [{kind: barangay ? 'barangay' : type, aliases, label: component.long_name || component.short_name, scope}];
    });
}

function areaSignature(area) {
    const name = area.kind === 'barangay' ? [...area.aliases].find(alias => alias.startsWith('barangay ')) : normalizeAreaName(area.label);
    return JSON.stringify([area.kind, area.scope.country, area.scope.city, name]);
}

function isLocal(scope) {
    return scope.country === 'ph' && scope.city === LOCAL_CITY;
}

function canonicalAssignment(results, name) {
    const requested = normalizeAreaName(name);
    const candidates = results.flatMap(result => namedAreas(result).filter(area => area.aliases.has(requested)));
    const distinct = new Map(candidates.map(area => [areaSignature(area), area]));
    if (distinct.size !== 1) return null;
    const assigned = [...distinct.values()][0];
    return isLocal(assigned.scope) ? assigned : null;
}

function reverseAreas(results) {
    const tier = result => result.types?.some(type => ['street_address', 'intersection'].includes(type)) ? 0
        : result.types?.some(type => ['premise', 'subpremise'].includes(type)) ? 1
            : result.types?.includes('route') ? 2
                : result.types?.some(type => AREA_COMPONENT_TYPES.has(type) || /^administrative_area_level_[45]$/.test(type)) ? 3 : 4;
    const complete = results.filter(result => !result.partial_match);
    const scopes = complete.map(result => jurisdiction(result.address_components ?? []));
    const countries = new Set(scopes.map(scope => scope.country).filter(Boolean));
    const cities = new Set(scopes.map(scope => scope.city).filter(Boolean));
    if (countries.size > 1 || cities.size > 1) return [];
    const fallback = {...scopes.find(scope => scope.city), country: [...countries][0]};
    const candidates = complete.filter(result => tier(result) < 4)
        .flatMap(result => namedAreas(result, fallback).map(area => ({...area, tier: tier(result)})));
    // A street address can omit its neighborhood. Use the strongest evidence
    // separately for each type, and leave conflicting names unresolved.
    return [...new Set(candidates.map(area => area.kind))].flatMap(kind => {
        const areas = candidates.filter(area => area.kind === kind);
        const bestTier = Math.min(...areas.map(area => area.tier));
        const distinct = new Map(areas.filter(area => area.tier === bestTier).map(area => [areaSignature(area), area]));
        return distinct.size === 1 ? [...distinct.values()] : [];
    });
}

function sameArea(actual, assigned) {
    return actual.kind === assigned.kind
        && actual.scope.country === assigned.scope.country && actual.scope.city === assigned.scope.city
        && [...actual.aliases].some(alias => assigned.aliases.has(alias));
}

function matchesTypedName(area, name) {
    if (!isLocal(area.scope) || !area.aliases.has(name)) return false;
    if (area.kind === 'route') return / (street|avenue|road|boulevard)$/.test(name);
    return area.kind === 'barangay' && name.startsWith('barangay ');
}

/** Named-address inference only: there are no assignment boundary polygons. */
export async function checkTimeOutArea({location, assignedAreas, geocode, timeoutMs = DEFAULT_TIMEOUT_MS}) {
    const point = savedLocation(location);
    const assignments = cleanAssignments(assignedAreas);
    if (!point) return unverified('missing_location');
    if (!assignments.length) return unverified('missing_assignment');
    if (typeof geocode !== 'function') return unverified('lookup_unavailable');
    const lookup = async request => {
        try {
            const response = await bounded(geocode(request), timeoutMs);
            return Array.isArray(response?.results) ? response.results : [];
        } catch {
            return null;
        }
    };
    const [reverse, ...resolved] = await Promise.all([
        lookup({location: point}),
        ...assignments.map(address => lookup({
            address: `${address}, Tacloban City`, region: 'ph', componentRestrictions: {country: 'PH'},
        })),
    ]);
    if (!reverse) return unverified('lookup_unavailable');
    const actualAreas = reverseAreas(reverse);
    if (!actualAreas.length) return unverified('uncertain_location');
    const canonical = resolved.map((results, index) => canonicalAssignment(results ?? [], assignments[index]));
    if (canonical.some(assigned => assigned && actualAreas.some(actual => sameArea(actual, assigned)))) return {status: 'inside'};
    const names = assignments.map(normalizeAreaName);
    if (actualAreas.some(actual => names.some(name => matchesTypedName(actual, name)))) return {status: 'inside'};
    if (resolved.includes(null)) return unverified('lookup_unavailable');
    if (canonical.includes(null)) return unverified('uncertain_assignment');
    if (canonical.some(assigned => !actualAreas.some(actual => actual.kind === assigned.kind))) return unverified('uncertain_location');
    const identified = actualAreas.find(area => canonical.some(assigned => assigned.kind === area.kind));
    const area = isLocal(identified.scope) ? identified.label : `${identified.label}, ${identified.scope.label}`;
    return {status: 'outside', area};
}

/** Page-lifetime cache, shared across officers and poll/rerender cycles. */
export function createTimeOutAreaChecker({geocode, timeoutMs = DEFAULT_TIMEOUT_MS, onChange = () => {}} = {}) {
    let geocodeService = geocode;
    let generation = 0;
    const checks = new Map();
    const requests = new Map();
    const notify = () => { onChange(); };
    function cachedGeocode(request) {
        const key = request.location ? `point:${request.location.lat},${request.location.lng}` : `area:${normalizeAreaName(request.address)}`;
        if (!requests.has(key)) {
            const entry = {pending: true};
            // Capture this service. A later map failure/retry must not resurrect
            // an older lookup as the result of the new service generation.
            const service = geocodeService;
            entry.promise = bounded(Promise.resolve().then(() => service(request)), timeoutMs).then(
                value => { entry.pending = false; return value; },
                error => { entry.pending = false; throw error; },
            );
            requests.set(key, entry);
        }
        return requests.get(key).promise;
    }
    return {
        get(officer) {
            if (officer?.time_out && officer.time_out_area_check) return officer.time_out_area_check;
            const input = timeOutAreaInput(officer);
            if (input.status !== 'ready') return input;
            if (typeof geocodeService !== 'function') return geocodeService === undefined ? {status: 'pending'} : unverified('lookup_unavailable');
            if (!checks.has(input.key)) {
                const state = {status: 'pending'};
                const version = generation;
                checks.set(input.key, state);
                checkTimeOutArea({...input, timeoutMs, geocode: cachedGeocode}).catch(() => unverified('lookup_unavailable')).then(result => {
                    if (version !== generation || checks.get(input.key) !== state) return;
                    checks.set(input.key, result);
                    notify();
                });
            }
            return checks.get(input.key);
        },
        setGeocode(service) {
            if (geocodeService === service) return;
            geocodeService = service;
            generation += 1;
            checks.clear();
            requests.clear();
            notify();
        },
        retryFailures() {
            for (const [key, result] of checks) if (result.status === 'unverified') checks.delete(key);
            for (const [key, request] of requests) if (!request.pending) requests.delete(key);
        },
    };
}

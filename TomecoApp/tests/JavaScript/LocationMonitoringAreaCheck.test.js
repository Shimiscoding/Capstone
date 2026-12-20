import test from 'node:test';
import assert from 'node:assert/strict';
import { checkTimeOutArea, createTimeOutAreaChecker, normalizeAreaName } from '../../resources/js/location-monitoring-area-check.js';

const location = { latitude: 11.2445, longitude: 125.0031 };
const center = { latitude: 11.2445, longitude: 125.0031 };
const component = (name, type, short = name) => ({ long_name: name, short_name: short, types: [type] });
const place = (name, type = 'route', city = 'Tacloban City', extra = {}) => ({
    types: [type],
    formatted_address: `${name}, ${city}, Philippines`,
    address_components: [component(name, type), component(city, 'locality'), component('Philippines', 'country', 'PH')],
    ...extra,
});
const street = (name, city = 'Tacloban City') => place(name, 'route', city);
const savedOfficer = (extra = {}) => ({
    id: 1, time_out: '2026-12-08T17:00:00+08:00', time_out_location: location,
    area: 'Burgos St.', assigned_areas: ['Burgos St.'], ...extra,
});
function geocoder(reverse, assignments, calls = []) {
    return async request => {
        calls.push(request);
        if (request.location) return { results: reverse };
        const name = Object.keys(assignments).find(area => request.address.startsWith(`${area},`));
        return { results: name ? assignments[name] : [] };
    };
}
const check = (assignedAreas, reverse, assignments, options = {}) => checkTimeOutArea({
    location, center, assignedAreas, geocode: geocoder(reverse, assignments), ...options,
});
async function settled(checker, officer) {
    for (let attempt = 0; attempt < 100; attempt++) {
        const result = checker.get(officer);
        if (result.status !== 'pending') return result;
        await new Promise(resolve => setImmediate(resolve));
    }
    assert.fail('Area check did not settle');
}

test('flags a time-out on a different street from all assigned areas', async () => {
    const result = await check(['Burgos St.', 'Avenida Veteranos'], [street('Real Street')], {
        'Burgos St.': [street('Burgos Street')], 'Avenida Veteranos': [street('Veteranos Avenue')],
    });
    assert.equal(result.status, 'outside');
    assert.match(result.area, /Real/);
});

test('accepts an additional assigned area and canonical street names', async () => {
    const result = await check(['Burgos St.', 'Avenida Veteranos'], [street('Veteranos Avenue')], {
        'Burgos St.': [street('Burgos Street')], 'Avenida Veteranos': [street('Veteranos Avenue')],
    });
    assert.equal(result.status, 'inside');
});

test('normalizes common road abbreviations without substring matching', () => {
    assert.equal(normalizeAreaName('Burgos St.'), normalizeAreaName('Burgos Street'));
    assert.equal(normalizeAreaName('Avenida Veteranos'), normalizeAreaName('Veteranos Avenue'));
    assert.equal(normalizeAreaName('Real Rd.'), normalizeAreaName('Real Road'));
    assert.notEqual(normalizeAreaName('Burgos Street'), normalizeAreaName('Burgos Extension Street'));
});

test('does not accept a street with the same name in a different city', async () => {
    const result = await check(['Burgos St.'], [street('Burgos Street', 'Ormoc City')], {
        'Burgos St.': [street('Burgos Street')],
    });
    assert.equal(result.status, 'outside');
});

test('matches a named neighborhood without treating its city as a street match', async () => {
    const reverse = street('Real Street');
    reverse.address_components.push(component('San Jose', 'neighborhood'));
    assert.equal((await check(['San Jose'], [reverse], { 'San Jose': [place('San Jose', 'neighborhood')] })).status, 'inside');
    assert.equal((await check(['Burgos St.'], [reverse], { 'Burgos St.': [street('Burgos Street')] })).status, 'outside');
});

test('does not flag when an assigned area cannot be identified', async () => {
    const result = await check(['Burgos St.', 'Unknown area'], [street('Real Street')], {
        'Burgos St.': [street('Burgos Street')], 'Unknown area': [],
    });
    assert.equal(result.status, 'unverified');
});

test('a verified match is accepted even if another assignment cannot be resolved', async () => {
    const result = await check(['Burgos St.', 'Unknown area'], [street('Burgos Street')], {
        'Burgos St.': [street('Burgos Street')], 'Unknown area': [],
    });
    assert.equal(result.status, 'inside');
});

test('uses a separate locality result when the reverse street address omits the city', async () => {
    const streetAddress = { types: ['street_address'], address_components: [component('Real Street', 'route')] };
    const resolvedAssignment = { ...street('Burgos Street'), types: ['street_address'] };
    const result = await check(['Burgos St.'], [streetAddress, place('Tacloban City', 'locality')], {
        'Burgos St.': [resolvedAssignment],
    });
    assert.deepEqual(result, { status: 'outside', area: 'Real Street' });
});

test('keeps barangay evidence from a separate result and compares equivalent labels across types', async () => {
    const address = { ...street('Real Street'), types: ['street_address'] };
    const barangay = place('Barangay 83 A', 'sublocality_level_1');
    const reverse = [address, barangay];
    const areas = {
        'Brgy. 083-A': [place('Barangay 83A', 'administrative_area_level_4')],
        'Brgy. 84': [place('Barangay 84', 'administrative_area_level_4')],
    };

    assert.deepEqual(await check(['Brgy. 083-A'], reverse, areas), { status: 'inside' });
    assert.deepEqual(await check(['Brgy. 84'], reverse, areas), { status: 'outside', area: 'Barangay 83 A' });
});

test('multiple streets in a reverse intersection do not produce an outside warning', async () => {
    const intersection = { ...street('Real Street'), types: ['intersection'] };
    intersection.address_components.push(component('Burgos Street', 'route'));
    const result = await check(['Burgos St.'], [intersection, street('Real Street')], {
        'Burgos St.': [street('Burgos Street')],
    });

    assert.deepEqual(result, { status: 'unverified', reason: 'uncertain_location' });
});

test('an exact typed street match in Tacloban is usable when the name lookup is empty', async () => {
    assert.deepEqual(await check(['Burgos St.'], [street('Burgos Street')], {}), { status: 'inside' });
    assert.deepEqual(await check(['Burgos St.'], [street('Burgos Street', 'Ormoc City')], {}), {
        status: 'unverified', reason: 'uncertain_assignment',
    });
});

test('partial or ambiguous assignment lookups do not produce an outside warning', async () => {
    assert.equal((await check(['Burgos St.'], [street('Real Street')], {
        'Burgos St.': [place('Burgos Street', 'route', 'Tacloban City', { partial_match: true })],
    })).status, 'unverified');
    assert.equal((await check(['Burgos St.'], [street('Real Street')], {
        'Burgos St.': [street('Burgos Street'), place('Burgos Street', 'neighborhood')],
    })).status, 'unverified');
});

test('city-only reverse lookup cannot prove a time-out is outside a street assignment', async () => {
    const result = await check(['Burgos St.'], [place('Tacloban City', 'locality')], {
        'Burgos St.': [street('Burgos Street')],
    });
    assert.equal(result.status, 'unverified');
});

test('missing or invalid saved coordinates and missing assignments stay unverified', async () => {
    const failIfCalled = () => assert.fail('No lookup should run for missing input');
    for (const invalid of [null, {}, { latitude: null, longitude: 125 }, { latitude: 91, longitude: 125 }]) {
        assert.equal((await checkTimeOutArea({ location: invalid, assignedAreas: ['Burgos St.'], geocode: failIfCalled, center })).status, 'unverified');
    }
    assert.equal((await checkTimeOutArea({ location, assignedAreas: [], geocode: failIfCalled, center })).status, 'unverified');
});

test('geocoder rejection and request timeout remain unverified', async () => {
    assert.deepEqual(await checkTimeOutArea({ location, assignedAreas: ['Burgos St.'], center, geocode: async () => { throw new Error('REQUEST_DENIED'); } }), { status: 'unverified', reason: 'lookup_unavailable' });
    assert.equal((await checkTimeOutArea({ location, assignedAreas: ['Burgos St.'], center, timeoutMs: 5, geocode: () => new Promise(() => {}) })).status, 'unverified');
});

test('checks saved time-out coordinates only and skips officers without a time-out', async () => {
    const calls = [];
    const checker = createTimeOutAreaChecker({ center, geocode: geocoder([street('Real Street')], { 'Burgos St.': [street('Burgos Street')] }, calls) });
    assert.equal(checker.get(savedOfficer({ time_out: null, latitude: 12, longitude: 124 })).status, 'none');
    assert.equal(calls.length, 0);
    assert.equal((await settled(checker, savedOfficer({ latitude: 12, longitude: 124 }))).status, 'outside');
    assert.deepEqual(calls.find(request => request.location).location, { lat: location.latitude, lng: location.longitude });
});

test('deduplicates pending and completed checks across periodic renders', async () => {
    const calls = [];
    const checker = createTimeOutAreaChecker({ center, geocode: geocoder([street('Real Street')], { 'Burgos St.': [street('Burgos Street')] }, calls) });
    const officer = savedOfficer();
    for (let count = 0; count < 5; count++) checker.get(officer);
    assert.equal((await settled(checker, officer)).status, 'outside');
    const count = calls.length;
    for (let repeat = 0; repeat < 5; repeat++) checker.get(officer);
    assert.equal(calls.length, count);
});

test('an explicit empty assignment list does not fall back to a stale primary area', () => {
    const checker = createTimeOutAreaChecker({ center, geocode: () => assert.fail('Empty assignments must not be looked up') });
    assert.equal(checker.get(savedOfficer({ assigned_areas: [] })).status, 'unverified');
});

test('a saved boundary check takes precedence over name matching and remains usable with Maps unavailable', () => {
    const checker = createTimeOutAreaChecker({geocode: null});
    for (const result of [
        {status: 'outside'},
        {status: 'unverified', reason: 'near_boundary'},
        {status: 'unverified', reason: 'missing_accuracy', point_check: {status: 'inside', area: 'Burgos St.'}},
        {status: 'inside', area: 'Burgos St.'},
    ]) {
        assert.deepEqual(checker.get(savedOfficer({time_out_area_check: result})), result);
    }
});

test('a late result for previous coordinates cannot replace the current check', async () => {
    let resolveOld;
    const current = { latitude: 11.25, longitude: 125.01 };
    const checker = createTimeOutAreaChecker({ center, geocode: async request => {
        if (!request.location) return { results: [street('Burgos Street')] };
        if (request.location.lat === location.latitude) return new Promise(resolve => { resolveOld = resolve; });
        return { results: [street('Real Street')] };
    } });
    const original = savedOfficer();
    assert.equal(checker.get(original).status, 'pending');
    const updated = savedOfficer({ time_out_location: current });
    assert.equal((await settled(checker, updated)).status, 'outside');
    assert.equal(typeof resolveOld, 'function');
    resolveOld({ results: [street('Burgos Street')] });
    assert.equal((await settled(checker, original)).status, 'inside');
    assert.equal(checker.get(updated).status, 'outside');
});

test('assignment changes invalidate a previous mismatch', async () => {
    const checker = createTimeOutAreaChecker({ center, geocode: geocoder([street('Real Street')], { 'Burgos St.': [street('Burgos Street')], 'Real St.': [street('Real Street')] }) });
    assert.equal((await settled(checker, savedOfficer())).status, 'outside');
    assert.equal((await settled(checker, savedOfficer({ area: 'Real St.', assigned_areas: ['Real St.'] }))).status, 'inside');
});

test('manual retry recovers a failed lookup', async () => {
    let failed = true;
    const success = geocoder([street('Real Street')], { 'Burgos St.': [street('Burgos Street')] });
    const checker = createTimeOutAreaChecker({ center, geocode: async request => {
        if (failed) throw new Error('Temporarily unavailable');
        return success(request);
    } });
    assert.equal((await settled(checker, savedOfficer())).status, 'unverified');
    failed = false;
    checker.retryFailures();
    assert.equal((await settled(checker, savedOfficer())).status, 'outside');
});

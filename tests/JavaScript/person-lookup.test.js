import assert from 'node:assert/strict';
import test from 'node:test';
import { resolvePersonIdentityField } from '../../resources/js/modules/person-lookup.js';

test('person lookup selects the administrator name instead of the site name', () => {
    const siteName = { name: 'nombre', dataset: {} };
    const administratorName = {
        name: 'nombre_administrador',
        dataset: { personField: 'nombre' },
    };
    const form = {
        elements: [siteName, administratorName],
        querySelector: () => ({ dataset: {} }),
    };

    assert.equal(resolvePersonIdentityField(form, 'nombre'), administratorName);
});

test('person lookup keeps the unmarked fallback for legacy forms', () => {
    const patientName = { name: 'nombre', dataset: {} };
    const form = {
        elements: [patientName],
        querySelector: () => null,
        namedItem: (name) => name === 'nombre' ? patientName : null,
    };

    assert.equal(resolvePersonIdentityField(form, 'nombre'), patientName);
});

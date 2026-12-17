import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveLookupRecord, resolvePersonIdentityField } from '../../resources/js/modules/person-lookup.js';

test('a duplicate account in another site does not suppress the local staff identity', () => {
    const staff = { nombre: 'Prueba', tiene_cuenta: false };
    const records = { personal_salud: staff, pacientes: { nombre: 'Paciente' } };
    assert.equal(resolveLookupRecord('usuarios', records, 'Cuenta activa'), staff);
    assert.equal(resolveLookupRecord('usuarios', records, null), staff);
});

test('account conflicts only display authorized account or staff data', () => {
    const records = { pacientes: { nombre: 'Paciente' } };
    const identity = { nombre: 'Personal' };
    assert.equal(resolveLookupRecord('usuarios', records, 'Cuenta activa'), undefined);
    assert.equal(resolveLookupRecord('usuarios', records, 'Cuenta activa', identity), identity);
});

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

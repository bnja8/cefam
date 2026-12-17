import assert from 'node:assert/strict';
import test from 'node:test';
import { findListingNavigation } from '../../resources/js/modules/listing-pagination.js';

const navigation = (listingId, firstUrl, urls) => ({
    dataset: { paginationListing: listingId, paginationFirstUrl: firstUrl },
    querySelectorAll: () => urls.map((href) => ({ href })),
});

test('finds the list to restore when returning to its base URL without history state', () => {
    const inventory = navigation(
        'inventory.index.page',
        'https://example.test/inventario?per_page=10',
        ['https://example.test/inventario/pagina/2?per_page=10'],
    );
    const patients = navigation(
        'patients.index.page',
        'https://example.test/pacientes?per_page=10',
        ['https://example.test/pacientes/pagina/2?per_page=10'],
    );

    assert.equal(
        findListingNavigation([inventory, patients], null, new URL('https://example.test/inventario')),
        inventory,
    );
});

// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
import { beginListingRequest, finishListingRequest, isCurrentListingRequest } from './listing-requests.js';

let initialized = false;
let initializePage = () => {};

const listingContainer = (navigation) => navigation.closest('[data-record-list]')
    || navigation.closest('section')
    || navigation.closest('.card');

export const findListingNavigation = (navigations, listingId, targetUrl) => navigations.find(
    (element) => listingId && element.dataset.paginationListing === listingId,
) || navigations.find((element) => [
    element.dataset.paginationFirstUrl,
    ...[...element.querySelectorAll('a[data-pagination-link]')].map((link) => link.href),
].filter(Boolean).some((href) => new URL(href, targetUrl).pathname === targetUrl.pathname));

const updateListing = async (container, navigation, target, { historyMode = 'push' } = {}) => {
    const listingId = navigation.dataset.paginationListing;
    if (!listingId || !container) return;

    const controller = beginListingRequest(listingId);
    container.setAttribute('aria-busy', 'true');
    navigation.classList.add('is-pagination-loading');

    try {
        const response = await fetch(target.href, {
            credentials: 'same-origin',
            headers: {
                Accept: 'text/html',
                'X-Pagination-Listing': listingId,
            },
            signal: controller.signal,
        });
        if (response.redirected && ['/login', '/contrasena-temporal'].includes(new URL(response.url).pathname)) {
            window.location.assign(response.url);
            return;
        }
        if (response.redirected || response.status === 401 || response.status === 403) {
            container.replaceChildren();
            window.location.assign(response.url || target.href);
            return;
        }
        if (!response.ok || !(response.headers.get('content-type') || '').includes('text/html')) {
            throw new Error('No se pudo actualizar este listado.');
        }

        const fragment = document.createRange().createContextualFragment(await response.text());
        const replacement = fragment.querySelector(`[data-record-list="${CSS.escape(listingId)}"]`);
        if (!replacement || controller.signal.aborted || !isCurrentListingRequest(listingId, controller)) {
            throw new Error('La respuesta del listado no tiene el formato esperado.');
        }

        container.replaceWith(replacement);
        const state = { ...(window.history.state || {}), paginationListing: listingId };
        if (historyMode === 'push') {
            window.history.pushState(state, '', target.href);
        } else if (historyMode === 'replace') {
            window.history.replaceState(state, '', target.href);
        }
        replacement.dispatchEvent(new CustomEvent('app:listing-updated', { bubbles: true }));
    } catch (error) {
        if (error.name !== 'AbortError') {
            console.error('Falló la actualización del listado.', error);
            const status = container.querySelector('[data-pagination-status]');
            if (status) {
                status.textContent = 'No se pudo actualizar. Intenta nuevamente.';
                status.setAttribute('role', 'alert');
            }
        }
    } finally {
        if (isCurrentListingRequest(listingId, controller)) {
            finishListingRequest(listingId, controller);
            container.removeAttribute('aria-busy');
            navigation.classList.remove('is-pagination-loading');
        }
    }
};

export const initializeListingPagination = (pageInitializer) => {
    if (typeof pageInitializer === 'function') initializePage = pageInitializer;
    if (initialized) return;
    initialized = true;

    document.addEventListener('click', (event) => {
        const link = event.target.closest('.record-pagination a[data-pagination-link]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey
            || event.shiftKey || event.altKey || link.target && link.target !== '_self') return;

        const navigation = link.closest('[data-pagination-listing]');
        if (navigation?.dataset.paginationDriver) return;
        const container = navigation && listingContainer(navigation);
        if (!navigation || !container) return;
        event.preventDefault();
        updateListing(container, navigation, new URL(link.href), { historyMode: 'push' });
    });

    window.addEventListener('popstate', (event) => {
        const listingId = event.state?.paginationListing;
        const navigations = [...document.querySelectorAll('[data-pagination-listing]')];
        const navigation = findListingNavigation(navigations, listingId, new URL(window.location.href));
        if (navigation?.dataset.paginationDriver) return;
        const container = navigation && listingContainer(navigation);
        if (navigation && container) {
            updateListing(container, navigation, new URL(window.location.href), { historyMode: 'none' });
        }
    });

    document.addEventListener('app:listing-updated', (event) => {
        initializePage(event.target);
    });

    document.querySelectorAll('[data-pagination-listing]').forEach((navigation) => {
        const container = listingContainer(navigation);
        if (container && !container.hasAttribute('data-record-list')) {
            container.setAttribute('data-record-list', navigation.dataset.paginationListing);
        }
    });
};

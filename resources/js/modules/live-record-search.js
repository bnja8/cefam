// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
import { beginListingRequest, finishListingRequest } from './listing-requests.js';
import { personSearchTerm } from './rut-validation.js';

const SEARCH_DELAY = 450;

const navigateTo = (url) => {
    const navigationEvent = new CustomEvent('app:navigate', {
        cancelable: true,
        detail: { url: url.toString() },
    });
    document.dispatchEvent(navigationEvent);
    if (!navigationEvent.defaultPrevented) window.location.assign(url.toString());
};

const replaceMatchingNodes = (currentSection, nextSection, selector) => {
    const currentNodes = [...currentSection.querySelectorAll(selector)];
    const nextNodes = [...nextSection.querySelectorAll(selector)];

    currentNodes.forEach((currentNode, index) => {
        const nextNode = nextNodes[index];
        if (!nextNode) return;
        currentNode.replaceWith(nextNode.cloneNode(true));
    });
};

const updateSectionResults = (form, input, html) => {
    const parser = new DOMParser();
    const nextDocument = parser.parseFromString(html, 'text/html');
    const currentSection = form.closest('section');
    if (!currentSection) return false;

    let nextSection = null;
    if (currentSection.id) {
        nextSection = nextDocument.getElementById(currentSection.id);
    }
    if (!nextSection) {
        const formAction = new URL(form.action, window.location.origin).pathname;
        nextSection = [...nextDocument.querySelectorAll('section')]
            .find((section) => section.querySelector(`form[action="${formAction}"]`) || section.querySelector('form'));
    }
    if (!nextSection) return false;

    const resultSelector = '.searchable-cards, .table-responsive, .record-pagination';
    if (!currentSection.querySelector(resultSelector) || !nextSection.querySelector(resultSelector)) {
        return false;
    }

    replaceMatchingNodes(currentSection, nextSection, '.searchable-cards');
    replaceMatchingNodes(currentSection, nextSection, '.table-responsive');
    replaceMatchingNodes(currentSection, nextSection, '.record-pagination');
    replaceMatchingNodes(currentSection, nextSection, '[data-live-search-count]');

    const currentHeader = currentSection.querySelector('.card-header');
    const nextHeader = nextSection.querySelector('.card-header');
    if (currentHeader && nextHeader) {
        const currentMuted = currentHeader.querySelector('.muted');
        const nextMuted = nextHeader.querySelector('.muted');
        if (currentMuted && nextMuted) currentMuted.replaceWith(nextMuted.cloneNode(true));
    }

    input.focus({ preventScroll: true });
    return true;
};

export const initializeLiveRecordSearch = () => {
    const timers = new WeakMap();
    const controllers = new WeakMap();
    const searchInputSelector = 'input[name*="buscar"]';

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        window.clearTimeout(timers.get(form));
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post'
            || !form.hasAttribute('data-live-search') || form.hasAttribute('data-no-partial-navigation')) return;

        const section = form.closest('section');
        const navigation = section?.querySelector('[data-pagination-listing]');
        if (!navigation) return;

        event.preventDefault();
        const listingId = navigation.dataset.paginationListing;
        const container = navigation.closest('[data-record-list]') || navigation.closest('section') || navigation.closest('.card');
        if (!container) return;
        const controller = beginListingRequest(listingId);
        controllers.set(form, controller);
        const formData = new FormData(form);
        container.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html',
                    'X-Pagination-Listing': navigation.dataset.paginationListing,
                },
                body: formData,
                signal: controller.signal,
            });
            if ((response.redirected && ['/login', '/contrasena-temporal'].includes(new URL(response.url).pathname))
                || response.status === 401 || response.status === 403) {
                window.location.assign(response.url || form.action);
                return;
            }
            if (!response.ok || !(response.headers.get('content-type') || '').includes('text/html')) {
                throw new Error(`Búsqueda no disponible (${response.status})`);
            }
            const fragment = document.createRange().createContextualFragment(await response.text());
            const replacement = fragment.querySelector(`[data-record-list="${CSS.escape(listingId)}"]`);
            if (!replacement || controller.signal.aborted) throw new Error('No se pudo actualizar el listado.');
            container.replaceWith(replacement);
            window.history.pushState({ ...(window.history.state || {}), paginationListing: listingId }, '', response.url);
            replacement.dispatchEvent(new CustomEvent('app:listing-updated', { bubbles: true }));
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error('No se pudo actualizar la búsqueda.', error);
            const status = navigation.querySelector('[data-pagination-status]');
            if (status) {
                status.textContent = 'No se pudo actualizar la búsqueda. Intenta nuevamente.';
                status.setAttribute('role', 'alert');
            }
        } finally {
            finishListingRequest(listingId, controller);
            if (controllers.get(form) === controller) controllers.delete(form);
            container.removeAttribute('aria-busy');
        }
    });

    document.addEventListener('input', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.matches(searchInputSelector)) return;

        const form = input.form;
        if (!form?.hasAttribute('data-live-search')) return;

        const previousTimer = timers.get(form);
        if (previousTimer !== undefined) window.clearTimeout(previousTimer);

        let delay = SEARCH_DELAY;
        if (input.hasAttribute('data-live-rut-search')) {
            controllers.get(form)?.abort();
            const search = personSearchTerm(input.value, delay);
            if (!search) return;
            delay = search.delay;
        }

        if (form.method.toLowerCase() === 'post') {
            timers.set(form, window.setTimeout(() => form.requestSubmit(), delay));
            return;
        }
        if (form.method.toLowerCase() !== 'get') return;

        timers.set(form, window.setTimeout(async () => {
            const previousController = controllers.get(form);
            if (previousController) previousController.abort();

            const controller = new AbortController();
            controllers.set(form, controller);
            const url = new URL(form.action, window.location.origin);
            new URLSearchParams(new FormData(form)).forEach((value, key) => url.searchParams.set(key, value));

            try {
                const response = await fetch(url, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error(`Búsqueda no disponible (${response.status})`);

                const html = await response.text();
                if (!input.isConnected || input.value.trim() !== url.searchParams.get(input.name)?.trim()) return;
                if (!updateSectionResults(form, input, html)) {
                    navigateTo(url);
                    return;
                }
                window.history.replaceState({}, '', `${url.pathname}${url.search}${window.location.hash}`);
            } catch (error) {
                if (error.name === 'AbortError') return;
                console.error('No se pudo actualizar la búsqueda.', error);
                navigateTo(url);
            }
        }, delay));
    });

    document.addEventListener('click', (event) => {
        const link = event.target.closest('.record-pagination a');
        if (!link || link.hasAttribute('data-pagination-link')) return;

        event.preventDefault();
        const section = link.closest('section');
        const form = section?.querySelector('form[data-live-search][method="get"]');
        if (!form) {
            navigateTo(link.href);
            return;
        }

        const url = new URL(link.href, window.location.origin);
        fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
        }).then((response) => {
            if (!response.ok) throw new Error(`Paginación no disponible (${response.status})`);
            return response.text();
        }).then((html) => {
            const input = form.querySelector(searchInputSelector);
            if (!input || !updateSectionResults(form, input, html)) {
                navigateTo(url);
                return;
            }
            window.history.replaceState({}, '', `${url.pathname}${url.search}${window.location.hash}`);
        }).catch((error) => {
            console.error('No se pudo cargar la página solicitada.', error);
            navigateTo(url);
        });
    });
};

// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
let initialized = false;
let activeController = null;
let navigationSequence = 0;
let pageInitializer = null;

const showPageInitializationError = () => {
    const content = document.querySelector('[data-partial-content]');
    if (!content || content.querySelector('[data-partial-init-error]')) return;

    const notice = document.createElement('div');
    notice.className = 'notification-toast notification-toast-error';
    notice.setAttribute('role', 'alert');
    notice.setAttribute('aria-live', 'assertive');
    notice.dataset.partialInitError = 'true';

    const copy = document.createElement('div');
    copy.className = 'notification-toast-copy';
    const heading = document.createElement('strong');
    heading.textContent = 'No se pudieron activar algunos controles.';
    const message = document.createElement('p');
    message.textContent = 'El contenido se cargó, pero algunos controles no iniciaron correctamente. Recarga la página para volver a intentarlo.';
    copy.append(heading, message);
    notice.append(copy);
    content.prepend(notice);
};

const parentRoutes = {
    'professionals.create': 'professionals.index',
    'users.create': 'users.index',
    'supplies.requests.create': 'supplies.requests.index',
    'supplies.receive.form': 'supplies.index',
    'recipes.create': 'recipes.index',
    'categories.create': 'categories.index',
    'inventory.transfer.form': 'inventory.transfers.index',
};

const preferredAction = {
    store: 'create',
    edit: 'index',
    update: 'index',
    toggle: 'index',
    show: 'index',
    print: 'index',
};

const activeNavigationLink = (routeName) => {
    const links = [...document.querySelectorAll('#sidebar .nav-item[data-navigation-route]')];
    if (!routeName || links.length === 0) return null;

    const mappedRoute = parentRoutes[routeName] || routeName;
    const exactLink = links.find((link) => link.dataset.navigationRoute === mappedRoute);
    if (exactLink) return exactLink;

    const currentParts = routeName.split('.');
    const desiredAction = preferredAction[currentParts[currentParts.length - 1]]
        || currentParts[currentParts.length - 1];
    let bestLink = null;
    let bestScore = 0;

    links.forEach((link) => {
        const parts = link.dataset.navigationRoute.split('.');
        let sharedPrefix = 0;
        for (let index = 0; index < parts.length; index += 1) {
            if (currentParts[index] !== parts[index]) break;
            sharedPrefix += 1;
        }
        const score = (sharedPrefix * 100) + (parts[parts.length - 1] === desiredAction ? 1 : 0);
        if (score > bestScore) {
            bestScore = score;
            bestLink = link;
        }
    });

    return bestLink;
};

const updateSidebarState = (routeName) => {
    const links = [...document.querySelectorAll('#sidebar .nav-item[data-navigation-route]')];
    const activeLink = activeNavigationLink(routeName);

    links.forEach((link) => {
        const isActive = link === activeLink;
        link.classList.toggle('active', isActive);
        link.setAttribute('aria-current', isActive
            ? (link.dataset.navigationRoute === routeName ? 'page' : 'location')
            : 'false');
    });

    document.querySelectorAll('#sidebar .nav-group').forEach((group) => {
        group.classList.toggle('nav-group-active', Boolean(activeLink && group.contains(activeLink)));
    });
};

const navigate = async (target, { addHistory = true, restoreScroll = false } = {}) => {
    const url = new URL(target, window.location.href);
    if (url.origin !== window.location.origin) {
        window.location.assign(url.href);
        return;
    }

    activeController?.abort();
    const controller = new AbortController();
    activeController = controller;
    const sequence = ++navigationSequence;
    const main = document.querySelector('#main-content');
    let contentReplaced = false;
    document.body.classList.add('is-partial-navigation-loading');
    main?.setAttribute('aria-busy', 'true');
    document.dispatchEvent(new Event('app:before-navigation'));

    try {
        const response = await fetch(url.href, {
            credentials: 'same-origin',
            headers: {
                Accept: 'text/html',
                'X-Partial-Navigation': 'true',
            },
            signal: controller.signal,
        });
        const contentType = response.headers.get('content-type') || '';
        if (!response.ok || !contentType.includes('text/html')) {
            throw new Error(`La navegación no devolvió una página HTML (${response.status}).`);
        }
        const html = await response.text();
        const responseUrl = new URL(response.url);
        const nextDocument = new DOMParser().parseFromString(html, 'text/html');
        const nextContent = nextDocument.querySelector('[data-partial-content]');
        const currentContent = document.querySelector('[data-partial-content]');
        if (!nextContent || !currentContent || responseUrl.origin !== window.location.origin) {
            window.location.assign(responseUrl.href);
            return;
        }
        if (sequence !== navigationSequence) return;

        if (addHistory) {
            window.history.replaceState(
                { ...(window.history.state || {}), scrollY: window.scrollY },
                '',
                window.location.href,
            );
            window.history.pushState({ partialNavigation: true, scrollY: 0 }, '', responseUrl.href);
        } else if (responseUrl.href !== window.location.href) {
            window.history.replaceState(
                { ...(window.history.state || {}), partialNavigation: true },
                '',
                responseUrl.href,
            );
        }

        currentContent.replaceWith(document.importNode(nextContent, true));
        contentReplaced = true;
        document.title = `${nextContent.dataset.pageTitle || 'Farmacia Asistencial'} | CESFAM`;
        document.body.className = nextContent.dataset.pageBodyClass || '';
        updateSidebarState(nextContent.dataset.pageRoute || '');
        if (restoreScroll) {
            window.scrollTo(0, Number(window.history.state?.scrollY) || 0);
        } else if (responseUrl.hash) {
            window.requestAnimationFrame(() => {
                document.getElementById(decodeURIComponent(responseUrl.hash.slice(1)))?.scrollIntoView();
            });
        } else {
            window.scrollTo(0, 0);
        }

        main?.focus({ preventScroll: true });
        pageInitializer();
        document.dispatchEvent(new CustomEvent('app:page-loaded', {
            detail: { url: responseUrl.href },
        }));
        window.dispatchEvent(new CustomEvent('app:page-loaded', {
            detail: { url: responseUrl.href },
        }));
        window.dispatchEvent(new Event('resize'));
    } catch (error) {
        if (error.name === 'AbortError') return;
        if (contentReplaced) {
            console.error('La vista se cargó, pero falló la inicialización de sus controles.', error);
            showPageInitializationError();
            return;
        }
        console.error('No se pudo cargar la página mediante navegación parcial.', error);
        if (restoreScroll) window.location.reload();
        else window.location.assign(url.href);
    } finally {
        if (sequence === navigationSequence) {
            document.body.classList.remove('is-partial-navigation-loading');
            main?.removeAttribute('aria-busy');
            activeController = null;
        }
    }
};

const isEligibleLinkClick = (event, link) => {
    if (event.defaultPrevented || event.button !== 0
        || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
        || link.hasAttribute('download')
        || link.target && link.target !== '_self'
        || link.relList.contains('external')
        || link.hasAttribute('data-no-partial-navigation')) {
        return false;
    }

    const target = new URL(link.href, window.location.href);
    if (target.origin !== window.location.origin || !['http:', 'https:'].includes(target.protocol)) return false;
    if (target.pathname === window.location.pathname && target.search === window.location.search) return false;

    return true;
};

const navigateGetForm = (form) => {
    const url = new URL(form.action, window.location.href);
    const formData = new FormData(form);
    const valuesByName = new Map();
    formData.forEach((value, name) => {
        if (value instanceof File && value.name) return;
        if (!valuesByName.has(name)) valuesByName.set(name, []);
        valuesByName.get(name).push(String(value));
    });
    valuesByName.forEach((values, name) => {
        url.searchParams.delete(name);
        values.forEach((value) => url.searchParams.append(name, value));
    });
    navigate(url.href);
};

export const initializePartialNavigation = (initializePageCallback) => {
    if (typeof initializePageCallback !== 'function') {
        throw new TypeError('La navegación parcial requiere un inicializador de página.');
    }
    pageInitializer = initializePageCallback;
    if (initialized || !document.querySelector('[data-partial-content]')) return;
    initialized = true;
    window.history.replaceState(
        { ...(window.history.state || {}), partialNavigation: true, scrollY: window.scrollY },
        '',
        window.location.href,
    );

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || !isEligibleLinkClick(event, link)) return;

        event.preventDefault();
        navigate(link.href);
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)
            || form.method.toLowerCase() !== 'get'
            || form.hasAttribute('data-no-partial-navigation')
            || form.target && form.target !== '_self'
            || event.defaultPrevented) {
            return;
        }

        const submitter = event.submitter;
        if (submitter?.hasAttribute('data-no-partial-navigation')
            || submitter?.hasAttribute('formtarget')
            || submitter?.hasAttribute('formmethod')
            || submitter?.hasAttribute('formaction')) {
            return;
        }

        const action = new URL(form.action, window.location.href);
        if (action.origin !== window.location.origin) return;

        event.preventDefault();
        navigateGetForm(form);
    });

    document.addEventListener('app:navigate', (event) => {
        const target = event.detail?.url;
        if (typeof target !== 'string' || target === '') return;
        event.preventDefault();
        navigate(target);
    });

    window.addEventListener('popstate', (event) => {
        if (event.state?.inventoryCatalog && document.querySelector('[data-inventory-api]')) return;
        navigate(window.location.href, { addHistory: false, restoreScroll: true });
    });
};

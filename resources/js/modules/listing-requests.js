// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const controllers = new Map();

export const beginListingRequest = (listingId) => {
    controllers.get(listingId)?.abort();
    const controller = new AbortController();
    controllers.set(listingId, controller);
    return controller;
};

export const isCurrentListingRequest = (listingId, controller) => controllers.get(listingId) === controller;

export const finishListingRequest = (listingId, controller) => {
    if (isCurrentListingRequest(listingId, controller)) controllers.delete(listingId);
};

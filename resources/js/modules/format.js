// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const formatQuantity = (quantity) /* Callback que procesa el paso actual. */ => new Intl.NumberFormat('es-CL', { maximumFractionDigits: 2 })
    .format(Number(quantity));

// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const prepareDeliveryOrderPrint = (printDocument) => {
    const receipt = printDocument?.querySelector('[data-delivery-order-receipt]');
    const pageStyle = printDocument?.querySelector('[data-delivery-order-page-size]');
    if (!receipt || !pageStyle) return;

    // Ajusta el alto del comprobante al contenido; con 210 mm de ancho el diseño coincide con la referencia horizontal.
    const widthMm = Number(receipt.dataset.pageWidthMm) || 210;
    const receiptHeightMm = receipt.getBoundingClientRect().height * 25.4 / 96;
    const pageHeightMm = Math.max(154, Math.ceil(receiptHeightMm + 5));
    // Algunas vistas móviles ignoran el nombre de la página; ambas reglas conservan el tamaño calculado.
    pageStyle.textContent = `@page delivery-order { size: ${widthMm}mm ${pageHeightMm}mm; margin: 0; } @page { size: ${widthMm}mm ${pageHeightMm}mm; margin: 0; }`;
};

export const initializeDeliveryOrderPrint = () => {
    window.addEventListener('beforeprint', () => prepareDeliveryOrderPrint(document));

    const prescriptionPreviewFrame = document.querySelector('[data-prescription-preview-frame]');
    const fitPrescriptionPreviewToContent = () => {
        const previewDocument = prescriptionPreviewFrame?.contentDocument;
        const sheet = previewDocument?.querySelector('.prescription-print-sheet');
        if (!sheet || !previewDocument) return;

        // Ajusta el iframe al final real de la receta; así el cuadro no reserva una pantalla completa vacía.
        const sheetStyles = previewDocument.defaultView.getComputedStyle(sheet);
        const pageStyles = previewDocument.defaultView.getComputedStyle(previewDocument.body);
        const bottomSpacing = Number.parseFloat(sheetStyles.marginBottom) || 0;
        const pagePadding = Number.parseFloat(pageStyles.paddingBottom) || 0;
        const contentHeight = sheet.getBoundingClientRect().bottom + bottomSpacing + pagePadding;

        prescriptionPreviewFrame.style.height = `${Math.ceil(contentHeight)}px`;
    };

    if (prescriptionPreviewFrame) {
        prescriptionPreviewFrame.addEventListener('load', fitPrescriptionPreviewToContent);
        window.addEventListener('resize', fitPrescriptionPreviewToContent);
        fitPrescriptionPreviewToContent();
    }

    document.addEventListener('click', (event) => {
        const reportButton = event.target.closest('[data-open-report-export]');
        if (reportButton) {
            const dialog = document.querySelector('[data-report-export-dialog]');
            if (dialog && typeof dialog.showModal === 'function') {
                event.preventDefault();
                if (!dialog.open) dialog.showModal();
            }
            return;
        }
        if (event.target.closest('[data-close-report-export]')) {
            document.querySelector('[data-report-export-dialog]')?.close();
        }
        if (event.target.closest('[data-close-intake-document]')) {
            document.querySelector('[data-patient-intake-document-dialog]')?.close();
        }
    });
    document.addEventListener('click', (event) => {
        const printButton = event.target.closest('[data-page-print]');
        if (printButton) {
            window.print();
            return;
        }

        const closeButton = event.target.closest('[data-window-close]');
        if (closeButton) {
            const dialog = closeButton.closest('dialog');
            if (dialog?.open) dialog.close();
            else window.close();
        }
    });

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-open-intake-document]');
        if (!button) return;

        const dialog = document.querySelector('[data-patient-intake-document-dialog]');
        const frame = dialog?.querySelector('[data-patient-intake-document-frame]');
        const error = dialog?.querySelector('[data-patient-intake-document-error]');
        const status = document.querySelector('[data-print-status]');
        const url = button.getAttribute('data-intake-document-url');
        if (!dialog || !frame || !url) {
            console.error('No se pudo abrir el documento del ingreso: faltan el diálogo, el visor o la URL.');
            if (status) {
                status.hidden = false;
                status.textContent = 'No se pudo abrir el documento del ingreso. Actualiza la ficha e inténtalo nuevamente.';
            }
            return;
        }

        try {
            if (typeof dialog.showModal !== 'function') {
                throw new Error('Este navegador no admite ventanas de diálogo modales.');
            }
            if (error) error.hidden = true;
            frame.src = url;
            if (!dialog.open) dialog.showModal();
        } catch (cause) {
            console.error('No se pudo abrir el documento del ingreso.', cause);
            if (error) {
                error.hidden = false;
                error.textContent = 'No se pudo abrir el documento en esta ventana. Actualiza la ficha e inténtalo nuevamente.';
            }
        }
    });

    document.querySelector('[data-patient-intake-document-dialog]')?.addEventListener('close', (event) => {
        const dialog = event.currentTarget;
        const frame = dialog.querySelector('[data-patient-intake-document-frame]');
        const error = dialog.querySelector('[data-patient-intake-document-error]');
        if (frame) frame.src = 'about:blank';
        if (error) error.hidden = true;
    });

    document.querySelector('[data-prescription-result-dialog]')?.addEventListener('close', (event) => {
        const frame = event.currentTarget.querySelector('[data-prescription-preview-frame]');
        if (frame) frame.src = 'about:blank';
    });

    const openResultDialogs = () => {
        document.querySelectorAll('[data-dispensation-result-dialog][data-open-on-load="true"], [data-prescription-result-dialog][data-open-on-load="true"]').forEach((dialog) => {
            const clearReceiptQuery = () => {
                const url = new URL(window.location.href);
                let changed = false;
                ['comprobante', 'receta_confirmada'].forEach((parameter) => {
                    if (url.searchParams.has(parameter)) {
                        url.searchParams.delete(parameter);
                        changed = true;
                    }
                });
                if (!changed) return;
                window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
            };
            try {
                if (dialog.open) dialog.close();
                if (typeof dialog.showModal !== 'function') {
                    throw new Error('Este navegador no admite ventanas de diálogo modales.');
                }
                dialog.showModal();
                dialog.addEventListener('close', clearReceiptQuery, { once: true });
            } catch (error) {
                console.error('No se pudo abrir el comprobante de dispensación.', error);
                dialog.setAttribute('open', '');
                dialog.dataset.modalFallback = 'true';
                document.body.classList.add('delivery-order-dialog-fallback-open');
                dialog.addEventListener('close', clearReceiptQuery, { once: true });
                dialog.addEventListener('close', () => {
                    delete dialog.dataset.modalFallback;
                    document.body.classList.remove('delivery-order-dialog-fallback-open');
                }, { once: true });
            }
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', openResultDialogs, { once: true });
    } else {
        openResultDialogs();
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-print-label-url], [data-print-order-url], [data-print-prescription-url], [data-print-unidosis-url]');
        if (!button) return;

        const printOrder = button.hasAttribute('data-print-order-url');
        const printPrescription = button.hasAttribute('data-print-prescription-url');
        const printUnidosis = button.hasAttribute('data-print-unidosis-url');
        const expectedBodyClass = printOrder
            ? 'print-delivery-order'
            : printPrescription
                ? 'print-prescription'
                : printUnidosis
                    ? 'print-unidosis'
                    : 'print-delivery-label';
        const printUrl = button.getAttribute(printOrder
            ? 'data-print-order-url'
            : printPrescription
                ? 'data-print-prescription-url'
                : printUnidosis
                    ? 'data-print-unidosis-url'
                    : 'data-print-label-url');
        const status = button.closest('[data-print-status-scope]')?.querySelector('[data-print-status]')
            || document.querySelector('[data-print-status]');
        if (!printUrl) {
            if (status) {
                status.hidden = false;
                status.textContent = 'No se encontró el documento para imprimir.';
            }
            return;
        }
        const mobilePrintPreview = typeof window.matchMedia === 'function'
            && window.matchMedia('(pointer: coarse), (max-width: 760px)').matches;
        if (mobilePrintPreview) {
            const printTab = window.open(printUrl, '_blank');
            if (printTab) {
                printTab.opener = null;
                setPrintStatusForMobile(status, printOrder, printPrescription, printUnidosis);
            } else if (status) {
                status.hidden = false;
                status.textContent = 'El navegador bloqueó la vista imprimible. Permite ventanas emergentes e inténtalo nuevamente.';
            }
            return;
        }
        const frame = document.createElement('iframe');
        frame.title = printPrescription
            ? 'Receta médica para imprimir'
            : printOrder
                ? 'Comprobante de entrega para guardar como PDF'
                : printUnidosis
                    ? 'Preparación unidosis para imprimir'
                    : 'Etiqueta para imprimir';
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:1000px;height:1000px;border:0';
        button.disabled = true;
        const setPrintStatus = (message) => {
            if (!status) return;
            status.hidden = false;
            status.textContent = message;
        };
        setPrintStatus(printPrescription
            ? 'Preparando la receta para guardar como PDF…'
            : printOrder
                ? 'Preparando el comprobante para guardar como PDF…'
                : printUnidosis
                    ? 'Preparando los rótulos unidosis…'
                    : 'Preparando las etiquetas…');

        let frameRemoved = false;
        const removeFrame = () => {
            if (frameRemoved) return;
            frameRemoved = true;
            frame.remove();
            button.disabled = false;
        };
        const showError = (error) => {
            console.error(error);
            setPrintStatus(printPrescription
                ? 'No se pudo preparar la receta. Intenta nuevamente.'
                : printOrder
                    ? 'No se pudo preparar el comprobante. Intenta nuevamente.'
                    : printUnidosis
                    ? 'No se pudieron preparar los rótulos unidosis. Intenta nuevamente.'
                        : 'No se pudo preparar la etiqueta. Intenta nuevamente.');
            removeFrame();
        };

        frame.addEventListener('load', () => {
            if (!frame.contentDocument?.body.classList.contains(expectedBodyClass)) {
                showError(new Error('La respuesta no contiene un documento imprimible.'));
                return;
            }
            if (!printOrder && !printPrescription && !printUnidosis) {
                const readiness = frame.contentDocument.querySelector('[data-label-print-ready]');
                if (readiness?.dataset.labelPrintReady !== 'true') {
                    setPrintStatus(readiness?.textContent.trim()
                        || 'Configura las dimensiones reales de la etiqueta antes de imprimir.');
                    removeFrame();
                    return;
                }
            }

            const printWindow = frame.contentWindow;
            if (!printWindow) {
                showError(new Error('No se pudo acceder al diálogo de impresión.'));
                return;
            }
            if (printOrder) prepareDeliveryOrderPrint(frame.contentDocument);
            printWindow.addEventListener('afterprint', () => {
                if (status) {
                    status.hidden = true;
                    status.textContent = '';
                }
                removeFrame();
            }, { once: true });
            setPrintStatus(printPrescription
                ? 'Elige «Guardar como PDF» o cancela en el cuadro de impresión.'
                : printOrder
                    ? 'Elige «Guardar como PDF» para guardar el comprobante o cancela para volver.'
                    : printUnidosis
                        ? 'Elige «Guardar como PDF» o cancela en el cuadro de impresión.'
                        : 'Selecciona la impresora de etiquetas y deja una copia por etiqueta.');
            try {
                printWindow.focus();
                printWindow.print();
            } catch (error) {
                showError(error);
            }
        }, { once: true });
        frame.addEventListener('error', () => showError(new Error(
            printPrescription
                ? 'No se pudo cargar la receta para imprimir.'
                : printOrder
                    ? 'No se pudo cargar el comprobante para imprimir.'
                    : printUnidosis
                        ? 'No se pudo cargar la preparación unidosis para imprimir.'
                        : 'No se pudo cargar la etiqueta para imprimir.',
        )), { once: true });
        frame.src = printUrl;
        document.body.append(frame);
    });
};

const setPrintStatusForMobile = (status, printOrder, printPrescription, printUnidosis) => {
    if (!status) return;
    status.hidden = false;
    status.textContent = printPrescription
        ? 'Se abrió una vista previa en otra pestaña. Desde allí puedes imprimir o guardar como PDF.'
        : printOrder
            ? 'Se abrió el comprobante en otra pestaña. Desde allí puedes imprimir o guardar como PDF.'
            : printUnidosis
                ? 'Se abrió la preparación Unidosis en otra pestaña. Desde allí puedes imprimir o guardar como PDF.'
                : 'Se abrió la etiqueta en otra pestaña. Desde allí puedes imprimir o guardar como PDF.';
};

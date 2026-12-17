// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeUnidosisForm = () => {
    const form = document.querySelector('[data-unidosis-form]');
    if (!form) return;

    const prescriptionSelect = form.querySelector('[data-unidosis-prescription-select]');
    const treatmentInput = form.querySelector('[data-unidosis-treatment-id]');
    const list = form.querySelector('[data-unidosis-medicine-list]');
    const template = document.getElementById('unidosis-prescribed-medicine-template');
    const hint = form.querySelector('[data-unidosis-selection-hint]');
    if (!prescriptionSelect || !treatmentInput || !list || !template) return;

    const renderPrescriptionDetails = () => {
        list.replaceChildren();
        const option = prescriptionSelect.selectedOptions[0];
        treatmentInput.value = option?.dataset.treatmentId || '';
        if (!option?.value) {
            if (hint) {
                hint.textContent = 'Selecciona una receta para consultar sus indicaciones y saldo.';
                list.append(hint);
            }
            return;
        }

        let details;
        try {
            details = JSON.parse(option.dataset.details || '[]');
        } catch (error) {
            console.error(error);
            if (hint) {
                hint.textContent = 'No se pudieron leer los medicamentos de esta receta. Vuelve a cargar la página.';
                list.append(hint);
            }
            return;
        }
        if (!Array.isArray(details) || details.length === 0) {
            if (hint) {
                hint.textContent = 'La receta no tiene medicamentos con saldo disponible para Unidosis.';
                list.append(hint);
            }
            return;
        }

        details.forEach((detail, index) => {
            const row = template.content.firstElementChild.cloneNode(true);
            const checkbox = row.querySelector('[data-unidosis-include]');
            const detailId = row.querySelector('[data-unidosis-detail-id]');
            const quantity = row.querySelector('[data-unidosis-quantity]');
            const quantityLabel = row.querySelector('[data-unidosis-quantity-label]');
            const product = row.querySelector('[data-unidosis-product]');
            const instructions = row.querySelector('[data-unidosis-instructions]');
            const regimen = row.querySelector('[data-unidosis-regimen]');
            const balance = row.querySelector('[data-unidosis-balance]');
            const remaining = Math.max(0, Number(detail.cantidad_restante || 0));
            const stock = Math.max(0, Number(detail.stock_disponible || 0));
            const maximum = Math.min(remaining, stock);

            checkbox.name = `detalles[${index}][incluir]`;
            checkbox.value = '1';
            checkbox.disabled = maximum <= 0;
            detailId.name = `detalles[${index}][receta_detalle_id]`;
            detailId.value = String(detail.receta_detalle_id);
            quantity.name = `detalles[${index}][cantidad]`;
            quantity.max = String(maximum);
            quantity.disabled = true;
            quantityLabel.textContent = `Cantidad a preparar (máx. ${maximum} ${detail.unidad_base_codigo || 'unid.'})`;
            product.textContent = `${detail.producto}${detail.producto_concentracion_snapshot ? ` · ${detail.producto_concentracion_snapshot}` : ''}${detail.producto_forma_snapshot ? ` · ${detail.producto_forma_snapshot}` : ''}`;
            instructions.textContent = detail.indicaciones ? `Indicaciones: ${detail.indicaciones}` : '';
            regimen.textContent = [
                detail.via_administracion && `Vía: ${detail.via_administracion}`,
                detail.dosis && `Dosis: ${detail.dosis}`,
                detail.frecuencia && `Frecuencia: ${detail.frecuencia}`,
                detail.horario && `Horario: ${detail.horario}`,
                detail.duracion_dias && `Duración: ${detail.duracion_dias} días`,
            ].filter(Boolean).join(' · ');
            balance.textContent = `Saldo de receta: ${remaining} ${detail.unidad_base_codigo || 'unid.'} · Stock en Unidosis: ${stock} ${detail.unidad_base_codigo || 'unid.'}.`;
            checkbox.addEventListener('change', () => {
                quantity.disabled = !checkbox.checked;
                quantity.required = checkbox.checked;
                if (!checkbox.checked) quantity.value = '';
            });
            list.append(row);
        });
    };

    prescriptionSelect.addEventListener('change', renderPrescriptionDetails);
    renderPrescriptionDetails();
};

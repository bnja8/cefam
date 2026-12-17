// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const setField = (field, name, labelText, type = 'text', options = {}) => {
    const wrapper = document.createElement('div');
    wrapper.className = 'form-group';
    const label = document.createElement('label');
    label.textContent = labelText;
    const input = document.createElement(type === 'select' ? 'select' : 'input');
    input.className = 'form-control';
    input.name = `detalles[${field}][${name}]`;
    if (type !== 'select') input.type = type;
    Object.entries(options).forEach(([key, value]) => {
        if (key === 'value') input.value = value;
        else input.setAttribute(key, value);
    });
    wrapper.append(label, input);

    return { wrapper, input };
};

const buildReceiptIssueControls = (lotIndex) => {
    const toggleLabel = document.createElement('label');
    toggleLabel.className = 'check-label receipt-issue-toggle';
    const toggle = document.createElement('input');
    toggle.type = 'checkbox';
    toggle.dataset.receiptIssueToggle = 'true';
    const toggleText = document.createElement('span');
    toggleText.textContent = 'Informar diferencias o unidades con problemas';
    toggleLabel.append(toggle, toggleText);

    const panel = document.createElement('div');
    panel.className = 'receipt-issue-fields';
    panel.dataset.receiptIssueFields = 'true';
    panel.hidden = true;

    const rejectionQuantity = setField(lotIndex, 'cantidad_rechazada', 'Cantidad rechazada', 'number', { min: '0', step: '0.01' });
    const rejectionReason = setField(lotIndex, 'motivo_rechazo', 'Motivo de rechazo', 'text', { maxlength: '500' });
    const quarantineQuantity = setField(lotIndex, 'cantidad_cuarentena', 'Cantidad en cuarentena', 'number', { min: '0', step: '0.01' });
    const quarantineReason = setField(lotIndex, 'motivo_cuarentena', 'Motivo de cuarentena', 'text', { maxlength: '500' });
    const incident = setField(lotIndex, 'tipo_incidencia', 'Incidencia', 'select');
    [
        ['', 'Selecciona una incidencia'],
        ['PRODUCTO_EQUIVOCADO', 'Producto equivocado'],
        ['DANADO', 'Dañado'],
        ['SOSPECHOSO', 'Sospechoso'],
        ['VIDA_UTIL_INSUFICIENTE', 'Vida útil insuficiente'],
        ['OTRA', 'Otra'],
    ].forEach(([value, label]) => incident.input.add(new Option(label, value)));
    const resolution = setField(lotIndex, 'incidencia_resolucion', 'Resolución / detalle de incidencia', 'text', { maxlength: '2000' });

    [rejectionQuantity, rejectionReason, quarantineQuantity, quarantineReason, incident, resolution]
        .forEach(({ wrapper, input }) => {
            input.disabled = true;
            panel.append(wrapper);
        });

    return { toggleLabel, toggle, panel };
};

const initializeSupplyReceipt = (form) => {
    const requestSelect = form.querySelector('[data-supply-request-select]');
    const lineList = form.querySelector('[data-receipt-lines]');
    const status = form.querySelector('[data-supply-request-status]');
    const manualAddButton = form.querySelector('[data-manual-add-button]');
    const manualRows = () => [...lineList.querySelectorAll('[data-manual-receipt-row]')];
    const unlinkedControls = form.querySelector('[data-unlinked-controls]');
    const unlinkedReason = form.querySelector('[name="justificacion_sin_solicitud"]');
    const unlinkedAuthorization = form.querySelector('[name="autoriza_sin_solicitud"]');
    const locationTemplate = manualRows()[0]?.querySelector('[name$="[ubicacion_id]"]');
    let requestSequence = 0;
    let lineIndex = Number(lineList.dataset.nextIndex || 0);

    const syncReceiptIssueControls = (row, clearWhenClosed = false) => {
        const toggle = row.querySelector('[data-receipt-issue-toggle]');
        const panel = row.querySelector('[data-receipt-issue-fields]');
        if (!toggle || !panel) return;

        panel.hidden = !toggle.checked;
        panel.querySelectorAll('input, select, textarea').forEach((field) => {
            field.disabled = !toggle.checked;
            if (!toggle.checked && clearWhenClosed) field.value = '';
        });
    };

    const showManualRows = () => {
        lineList.querySelectorAll('[data-request-receipt-row]').forEach((row) => row.remove());
        manualRows().forEach((row) => {
            row.hidden = false;
            row.querySelectorAll('input, select, textarea').forEach((field) => { field.disabled = false; });
            syncReceiptIssueControls(row);
        });
        if (manualAddButton) manualAddButton.hidden = false;
        if (unlinkedControls) unlinkedControls.hidden = false;
        if (unlinkedReason) unlinkedReason.required = true;
        if (unlinkedAuthorization) unlinkedAuthorization.required = true;
    };

    const buildLotRow = (detail, lotIndex) => {
        const row = document.createElement('div');
        row.className = 'detail-row shipment-row supply-detail-row supply-receipt-row';
        row.dataset.requestReceiptRow = 'true';
        const hiddenProduct = document.createElement('input');
        hiddenProduct.type = 'hidden';
        hiddenProduct.name = `detalles[${lotIndex}][producto_id]`;
        hiddenProduct.value = detail.producto_id;
        row.append(hiddenProduct);
        const mainFields = document.createElement('div');
        mainFields.className = 'receipt-main-fields';

        const summary = document.createElement('div');
        summary.className = 'form-group receipt-field-product receipt-product-summary';
        const productName = document.createElement('strong');
        productName.textContent = detail.producto;
        const amounts = document.createElement('p');
        amounts.className = 'muted';
        amounts.textContent = `Solicitada: ${detail.cantidad_solicitada} · Aprobada: ${detail.cantidad_aprobada} · Aceptada anteriormente: ${detail.cantidad_aceptada_previamente} · Pendiente: ${detail.saldo_pendiente} ${detail.unidad_base_codigo || ''}`;
        summary.append(productName, amounts);
        mainFields.append(summary);

        const lotField = setField(lotIndex, 'numero_lote', 'Lote *', 'text', { maxlength: '100', required: '' });
        lotField.wrapper.classList.add('receipt-field-lot');
        const manufacturingField = setField(lotIndex, 'fecha_fabricacion', 'Fabricación', 'date');
        manufacturingField.wrapper.classList.add('receipt-field-manufacture');
        const expiryField = setField(lotIndex, 'fecha_vencimiento', 'Vencimiento *', 'date', { required: '' });
        expiryField.wrapper.classList.add('receipt-field-expiry');
        const packagesField = setField(lotIndex, 'cantidad_envases', 'Envases recibidos', 'number', { min: '0', step: '1', value: '0' });
        packagesField.wrapper.classList.add('receipt-field-packs');
        const unitsField = setField(lotIndex, 'unidades_por_envase', 'Unidades por envase', 'number', { min: '0.0001', step: '0.0001' });
        unitsField.wrapper.classList.add('receipt-field-units');
        const looseUnitsField = setField(lotIndex, 'unidades_sueltas', 'Unidades sueltas', 'number', { min: '0', step: '0.01', value: '0' });
        looseUnitsField.wrapper.classList.add('receipt-field-loose');
        mainFields.append(
            lotField.wrapper,
            manufacturingField.wrapper,
            expiryField.wrapper,
            packagesField.wrapper,
            unitsField.wrapper,
            looseUnitsField.wrapper
        );

        const locationField = setField(lotIndex, 'ubicacion_id', 'Ubicación de destino *', 'select', { required: '' });
        locationField.wrapper.classList.add('receipt-field-location');
        if (locationTemplate) {
            [...locationTemplate.options].forEach((option) => {
                const copy = document.createElement('option');
                copy.value = option.value;
                copy.textContent = option.textContent;
                locationField.input.append(copy);
            });
        }
        if (detail.ubicacion_destino_id) locationField.input.value = String(detail.ubicacion_destino_id);
        mainFields.append(locationField.wrapper);
        row.append(mainFields);

        const issueControls = buildReceiptIssueControls(lotIndex);
        row.append(issueControls.toggleLabel, issueControls.panel);

        const actions = document.createElement('div');
        actions.className = 'receipt-row-actions';
        const remove = document.createElement('button');
        remove.className = 'icon-btn detail-remove';
        remove.type = 'button';
        remove.setAttribute('aria-label', 'Eliminar lote');
        remove.textContent = '×';
        remove.addEventListener('click', () => row.remove());
        actions.append(remove);
        const addLot = document.createElement('button');
        addLot.className = 'btn btn-outline btn-small';
        addLot.type = 'button';
        addLot.textContent = 'Agregar otro lote';
        addLot.addEventListener('click', () => {
            lineList.append(buildLotRow(detail, lineIndex++));
            lineList.dataset.nextIndex = String(lineIndex);
        });
        actions.append(addLot);
        row.append(actions);

        return row;
    };

    const loadRequestLines = async () => {
        const requestId = requestSelect.value;
        const currentSequence = ++requestSequence;
        if (!requestId) {
            showManualRows();
            status.textContent = '';
            return;
        }

        manualRows().forEach((row) => {
            row.hidden = true;
            row.querySelectorAll('input, select, textarea').forEach((field) => { field.disabled = true; });
        });
        lineList.querySelectorAll('[data-request-receipt-row]').forEach((row) => row.remove());
        if (manualAddButton) manualAddButton.hidden = true;
        if (unlinkedControls) unlinkedControls.hidden = true;
        if (unlinkedReason) unlinkedReason.required = false;
        if (unlinkedAuthorization) unlinkedAuthorization.required = false;
        status.textContent = 'Cargando productos y saldos de la solicitud…';

        try {
            const response = await fetch(`${form.dataset.linesUrl}${encodeURIComponent(requestId)}/receipt-lines`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'No se pudo cargar la solicitud autorizada.');
            if (currentSequence !== requestSequence) return;
            if (!Array.isArray(result?.detalles)) throw new Error('La respuesta no contiene las líneas de la solicitud.');

            result.detalles.forEach((detail) => {
                if (Number(detail.saldo_pendiente) <= 0) return;
                lineList.append(buildLotRow(detail, lineIndex++, true));
            });
            lineList.dataset.nextIndex = String(lineIndex);
            status.textContent = result.detalles.length
                ? `Solicitud ${result.solicitud.folio} · ${result.solicitud.sede} · ${result.solicitud.unidad_solicitante || 'Unidad no especificada'} · Responsable: ${result.solicitud.responsable}`
                : 'La solicitud no tiene productos pendientes.';
        } catch (error) {
            console.error('No se pudieron cargar las líneas de la solicitud de remesa.', error);
            if (currentSequence !== requestSequence) return;
            status.textContent = error.message;
            requestSelect.value = '';
            showManualRows();
        }
    };

    requestSelect.addEventListener('change', loadRequestLines);
    form.addEventListener('change', (event) => {
        const toggle = event.target.closest('[data-receipt-issue-toggle]');
        const row = toggle?.closest('[data-shipment-row]');
        if (toggle && row) syncReceiptIssueControls(row, !toggle.checked);
    });
    form.addEventListener('submit', (event) => {
        if (requestSelect.value && lineList.querySelectorAll('[data-request-receipt-row]').length === 0) {
            event.preventDefault();
            status.textContent = 'La solicitud seleccionada no tiene líneas pendientes para recibir.';
        }
    });
    showManualRows();
    if (requestSelect.value) loadRequestLines();
};

export const initializeSupplyReceiptForms = () => {
    document.querySelectorAll('[data-supply-receipt]').forEach(initializeSupplyReceipt);
};

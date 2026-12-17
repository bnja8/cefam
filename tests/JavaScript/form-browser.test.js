import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { promisify } from 'node:util';

const chrome = [
    process.env.CHROME_PATH,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    '/usr/bin/google-chrome', '/usr/bin/chromium',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
].find((file) => file && existsSync(file));

test('forms remain responsive after disabling fields, submitting and repeating a RUT lookup', {
    skip: chrome ? false : 'Define CHROME_PATH para ejecutar las pruebas del navegador.',
}, async (t) => {
    const dir = await mkdtemp(join(tmpdir(), 'cefam-forms-'));
    t.after(() => rm(dir, { recursive: true, force: true, maxRetries: 5 }));
    const modules = new Map();
    for (const name of [
        'form-experience', 'loading', 'rut-validation', 'patient-intake-form',
        'patient-search', 'live-record-search', 'listing-requests',
    ]) {
        modules.set('/' + name + '.js', await readFile(new URL(`../../resources/js/modules/${name}.js`, import.meta.url), 'utf8'));
    }
    const html = `<!doctype html><meta charset="utf-8">
        <form method="post" id="consult">
            <input required><input required><input required><input required><input required>
            <button type="submit" name="accion" value="BORRADOR">Guardar</button>
            <button type="submit" name="accion" value="FINALIZAR">Finalizar</button>
        </form>
        <form method="dialog"><button type="submit">Cerrar</button></form>
        <form data-patient-intake-form data-can-create-patient="true"
              data-lookup-url="/rut" data-empty-action="#">
            <input name="rut" data-intake-rut><input type="hidden" data-intake-patient-public-id>
            <div data-intake-form-sections><textarea name="motivo_consulta" data-intake-dependent></textarea></div>
            <button data-intake-submit>Ingresar</button><small data-intake-prefill-status></small>
        </form>
        <div class="patient-picker-control">
            <input id="picker" data-patient-search-url="/buscar" data-rut-search-input
                data-patient-value-target="selected" aria-controls="patients">
            <input id="selected" type="hidden"><div id="patients" hidden></div>
        </div>
        <form data-live-search method="post"><input name="buscar" data-live-rut-search></form>
        <output></output>
        <script type="module">
        import { initializeFormExperience } from '/form-experience.js';
        import { initializeSubmissionGuard } from '/loading.js';
        import { initializeRutValidation } from '/rut-validation.js';
        import { initializePatientIntakeForm } from '/patient-intake-form.js';
        import { initializePatientSearch } from '/patient-search.js';
        import { initializeLiveRecordSearch } from '/live-record-search.js';
        const check = (ok, message) => { if (!ok) throw new Error(message); };
        const tick = (delay = 0) => new Promise(resolve => setTimeout(resolve, delay));
        const submit = (button) => button.form.dispatchEvent(new SubmitEvent('submit', {
            submitter: button, bubbles: true, cancelable: true,
        }));
        try {
            initializeFormExperience();
            initializeSubmissionGuard();
            initializeRutValidation();
            initializePatientIntakeForm();
            initializePatientIntakeForm();
            const [consult, dialog, intake] = document.forms;
            const bar = consult.querySelector('.form-progress');
            for (const disabled of [true, false, true, false]) {
                consult.elements[0].disabled = disabled;
                await tick();
                check(bar.hidden === disabled, 'Barra de progreso desactualizada');
            }
            const [draft, finish] = consult.querySelectorAll('button');
            check(submit(draft) && !submit(finish), 'Envío duplicado');
            check(new FormData(consult, draft).get('accion') === 'BORRADOR', 'Se perdió la acción');
            check(submit(dialog.elements[0]) && !dialog.elements[0].disabled, 'Diálogo bloqueado');

            let requests = 0;
            window.fetch = async () => {
                requests++;
                return { ok: true, json: async () => ({ status: 'new', can_create: true }) };
            };
            const rut = intake.elements.rut;
            rut.value = '123456785';
            rut.dispatchEvent(new Event('input'));
            rut.dispatchEvent(new Event('blur'));
            await tick();
            check(!intake.elements.motivo_consulta.disabled, 'Ingreso bloqueado');
            intake.elements.motivo_consulta.value = 'Control';
            rut.dispatchEvent(new Event('blur'));
            await tick();
            check(requests === 1 && intake.elements.motivo_consulta.value === 'Control', 'Consulta repetida');

            initializePatientSearch();
            initializePatientSearch();
            initializeLiveRecordSearch();
            const picker = document.getElementById('picker');
            const filter = document.querySelector('[data-live-rut-search]');
            const searches = [];
            let submissions = 0;
            filter.form.onsubmit = (event) => { event.preventDefault(); submissions++; };
            window.fetch = async url => {
                const term = url.searchParams.get('q');
                searches.push(term);
                const matches = [{ rut: '123456785', nombre_completo: 'Ana' }];
                if (term === '123456') matches.push({ rut: '123456807', nombre_completo: 'Juan' });
                if (term === '765432') return { ok: true, json: async () => Array(10).fill(matches[0]) };
                return { ok: true, json: async () => matches };
            };
            const type = (input, value) => {
                input.value = value;
                input.dispatchEvent(new Event('input', { bubbles: true }));
            };
            for (const part of ['12', '1.234', '12.345', '12.345.678-9']) {
                type(picker, part);
                type(filter, part);
                await tick(1500);
            }
            check(searches.length === 0 && submissions === 0, 'Búsquedas prematuras: ' + searches.join(','));
            type(picker, '123.456');
            type(filter, '123456');
            await tick(1000);
            const options = () => document.querySelectorAll('#patients [role=option]');
            check(options().length === 2 && submissions === 1, 'Faltan coincidencias al sexto dígito');
            for (const part of ['1234567', '12345678']) {
                type(picker, part);
                await tick(1000);
                check(options().length === 1 && searches.join() === '123456', 'No se filtró la lista local');
            }
            type(picker, '12.345.678-5');
            type(filter, '123456785');
            await tick(1000);
            type(picker, '123456785');
            await tick(1000);
            check(searches.join() === '123456,123456785' && submissions === 2, 'Se repitió la búsqueda del RUT');
            picker.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
            check(document.getElementById('selected').value === '123456785', 'No se seleccionó el paciente');
            type(picker, '12');
            picker.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
            check(!document.getElementById('selected').value, 'Se seleccionó un resultado anterior');
            for (const term of ['1.234.567-4', '1.234.578-k', 'An']) {
                type(picker, term);
                await tick(1200);
            }
            check(searches.join() === '123456,123456785,12345674,1234578K,An', 'Falló RUT corto, K o nombre');
            searches.length = 0;
            for (const part of ['123456', '1234567', '12345678', '123456785']) {
                type(picker, part);
                await tick(100);
            }
            await tick(1000);
            check(searches.join() === '123456785', 'Búsquedas intermedias al escribir sin pausa');
            searches.length = 0;
            type(picker, '765432');
            await tick(1000);
            type(picker, '7654321');
            await tick(1000);
            check(searches.join() === '765432,7654321', 'Se filtró una lista potencialmente incompleta');
            document.querySelector('output').textContent = 'OK';
        } catch (error) {
            document.querySelector('output').textContent = error.message;
        }
        </script>`;
    const server = createServer((request, response) => {
        if (modules.has(request.url)) {
            response.setHeader('Content-Type', 'application/javascript; charset=utf-8');
            return response.end(modules.get(request.url));
        }
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        response.end(html);
    });
    await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
    t.after(() => server.close());
    const { stdout } = await promisify(execFile)(chrome, [
        '--headless', '--disable-background-networking', '--no-first-run', '--dump-dom',
        '--virtual-time-budget=25000', `--user-data-dir=${join(dir, 'profile')}`, `http://127.0.0.1:${server.address().port}/`,
    ], { timeout: 15000, windowsHide: true });
    assert.equal(stdout.match(/<output>(.*?)<\/output>/)?.[1], 'OK');
});

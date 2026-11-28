/* Offline adapters for the original Units table and Add/Edit modals. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' ||
        (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const onPage = () => offlineDashboardPolicy.unitRoute(window.location?.href || document.baseURI, base);
    const notify = (message, error = false) => { if (window.toastr) toastr[error ? 'error' : 'info'](message); };
    function url(value) {
        const app = new URL(base);
        return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base);
    }
    function kind(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const target = url(settings.url), app = new URL(base);
        if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const path = target.pathname.slice(app.pathname.length);
        if (path === 'units' && (settings.dataType === 'json' || String(settings.data || '').includes('draw'))) return 'table';
        // Quick Add from other modules keeps its original online workflow.
        if (path === 'units/create' && !target.searchParams.has('quick_add')) return 'create';
        if (/^units\/(?:\d+|local-[a-f0-9-]+)\/edit$/.test(path)) return 'edit';
        return null;
    }
    function markup() {
        const config = document.getElementById('offline_unit_markup');
        if (!config) throw new Error('Open Units online once after this update.');
        return JSON.parse(config.textContent);
    }
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    async function state() {
        const records = new Map((markup().bases || []).map(record => [String(record.id), record]));
        for (const item of await offlineStore.list('unit-records')) records.set(String(item.data.record.id), item.data.record);
        const results = await offlineStore.list('unit-results');
        const aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)]));
        const accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('unit.'));
        for (const item of operations) {
            if (accepted.has(item.id) || (item.status === 'conflict' && item.type !== 'unit.create')) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type === 'unit.delete') records.delete(key);
            else records.set(key, { ...(records.get(key) || {}), ...item.payload, id: item.payload.targetId || item.payload.entityId });
        }
        for (const item of await offlineStore.list('unit-deletions')) records.delete(String(item.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    async function formHtml(record = null) {
        const current = await state(), doc = new DOMParser().parseFromString(markup()[record ? 'edit' : 'create'], 'text/html');
        const form = doc.querySelector(record ? '#unit_edit_form' : '#unit_add_form');
        form.dataset.offlineEntity = record ? String(record.id) : 'local-' + crypto.randomUUID();
        const select = form.querySelector('[name="base_unit_id"]');
        [...select.options].filter(option => option.value).forEach(option => option.remove());
        for (const candidate of current.records.values()) {
            if (candidate.base_unit_id || candidate.id === record?.id) continue;
            const option = doc.createElement('option'); option.value = String(candidate.id);
            option.textContent = candidate.actual_name + ' (' + candidate.short_name + ')';
            if (String(candidate.id) === String(record?.base_unit_id ? current.get(record.base_unit_id)?.id || record.base_unit_id : null)) option.setAttribute('selected', 'selected');
            select.append(option);
        }
        if (record) {
            form.setAttribute('action', new URL('units/' + record.id, base).href);
            for (const name of ['actual_name', 'short_name']) form.querySelector('[name="' + name + '"]').setAttribute('value', record[name]);
            const decimal = form.querySelector('[name="allow_decimal"]');
            for (const option of decimal.options) { option.removeAttribute('selected'); if (option.value === (record.allow_decimal ? '1' : '0')) option.setAttribute('selected', 'selected'); }
            form.querySelector('#unit_name').textContent = record.actual_name;
            if (record.base_unit_id) {
                form.querySelector('[name="define_base_unit"]').setAttribute('checked', 'checked');
                form.querySelector('#base_unit_div').classList.remove('hide');
                const decimalMark = document.getElementById('__decimal')?.value || '.';
                let multiplier = String(record.base_unit_multiplier);
                if (decimalMark !== '.') multiplier = multiplier.replace('.', decimalMark);
                form.querySelector('[name="base_unit_multiplier"]').setAttribute('value', multiplier);
            }
        }
        form.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || '');
        return doc.body.innerHTML;
    }
    async function save(form) {
        const entries = new Map(new FormData(form).entries()), edit = form.id === 'unit_edit_form';
        if (!markup().permissions[edit ? 'update' : 'create']) throw new Error('You do not have permission for this action.');
        const actual_name = String(entries.get('actual_name') || '').trim(), short_name = String(entries.get('short_name') || '').trim();
        if (!actual_name || actual_name.length > 191 || !short_name || short_name.length > 191) throw new Error('Enter a unit name and short name of up to 191 characters each.');
        if (!['0', '1'].includes(entries.get('allow_decimal'))) throw new Error('Select whether the unit allows decimals.');
        const current = await state();
        let entityId = form.dataset.offlineEntity;
        if (!entityId) entityId = edit ? url(form.action).pathname.split('/').at(-1) : 'local-' + crypto.randomUUID();
        form.dataset.offlineEntity = entityId;
        const record = current.get(entityId);
        if (edit && !record) throw new Error('This unit is not saved on this device. Refresh the list online.');
        let base_unit_id = null, base_unit_multiplier = null;
        if (entries.has('define_base_unit')) {
            base_unit_id = entries.get('base_unit_id');
            const parent = current.get(base_unit_id);
            if (!parent || parent.base_unit_id || String(parent.id) === entityId) throw new Error('Select another available base unit.');
            base_unit_id = parent.id;
            let amount = String(entries.get('base_unit_multiplier') || '').trim();
            const thousand = document.getElementById('__thousand')?.value || '', decimal = document.getElementById('__decimal')?.value || '.';
            if (thousand) amount = amount.split(thousand).join('');
            if (decimal !== '.') amount = amount.replace(decimal, '.');
            base_unit_multiplier = Number(amount);
            if (!Number.isFinite(base_unit_multiplier) || base_unit_multiplier <= 0 || base_unit_multiplier > 9999999999.9999) throw new Error('Enter a positive base-unit multiplier.');
            if ([...current.records.values()].some(row => row.base_unit_id && String(current.get(row.base_unit_id)?.id || row.base_unit_id) === String(record?.id || entityId))) throw new Error('A base unit with dependent units cannot become a sub-unit.');
        }
        const payload = { entityId, targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null,
            actual_name, short_name, allow_decimal: entries.get('allow_decimal') === '1', base_unit_id, base_unit_multiplier };
        const earlier = current.operations.find(item => item.payload.entityId === entityId || (record && item.payload.targetId === record.id));
        if (earlier) {
            if (earlier.type === 'unit.delete') throw new Error('This unit has a pending deletion.');
            if (earlier.attempts > 0 && !['validation', 'dependency'].includes(earlier.errorCode)) throw new Error('The previous save is awaiting server confirmation. Synchronize it before making changes.');
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue(edit ? 'unit.update' : 'unit.create', payload, 'business');
    }
    async function remove(entityId) {
        if (!markup().permissions.delete) throw new Error('You do not have permission to delete units.');
        const current = await state(), record = current.get(entityId);
        const earlier = current.operations.find(item => item.payload.entityId === String(entityId) || item.payload.targetId === Number(entityId));
        if (earlier?.type === 'unit.delete') {
            if (earlier.status === 'conflict') throw new Error(earlier.error || 'Review this rejected deletion online.');
            return earlier.id;
        }
        if (!record) throw new Error('This unit is not saved on this device.');
        if ([...current.records.values()].some(row => row.base_unit_id && String(current.get(row.base_unit_id)?.id || row.base_unit_id) === String(record.id))) throw new Error('This base unit has dependent units and cannot be deleted.');
        if (earlier) {
            if (earlier.attempts > 0 && !['validation', 'dependency'].includes(earlier.errorCode)) throw new Error('The previous save is awaiting confirmation. Synchronize it before deleting.');
            if (earlier.type === 'unit.create') { await offlineStore.update(earlier, true); return null; }
            earlier.type = 'unit.delete'; earlier.payload = { entityId: earlier.payload.entityId, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue('unit.delete', { entityId: String(record.id), targetId: record.id, version: record.version }, 'business');
    }
    let refreshingLocal = false;
    function refresh() {
        if (onPage() && window.jQuery && jQuery.fn.dataTable.isDataTable('#unit_table')) {
            refreshingLocal = true; jQuery('#unit_table').DataTable().ajax.reload(() => { refreshingLocal = false; }, false);
        }
    }
    async function locked(work) {
        if (!navigator.locks) throw new Error('This browser does not support safe offline saving.');
        return navigator.locks.request('innfusion-offline-sync', work);
    }
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!onPage() || !['unit_add_form', 'unit_edit_form'].includes(form.id) || (!local() && !form.dataset.offlineEntity)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (form.dataset.offlineSaving) return; form.dataset.offlineSaving = 'true';
        locked(() => save(form)).then(async () => {
            notify('Unit saved on this device. It will synchronize when connected.'); jQuery('.unit_modal').modal('hide'); refresh();
            if (!local() && offlineApp.connected) await syncManager.syncAll();
        }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.delete_unit_button');
        if (!onPage() || !button || !local()) return; event.preventDefault(); event.stopImmediatePropagation();
        (async () => {
            if (!await swal({ title: LANG.sure, text: LANG.confirm_delete_unit, icon: 'warning', buttons: true, dangerMode: true })) return;
            const target = url(button.dataset.href), app = new URL('units/', base);
            const id = target.origin === app.origin && target.pathname.startsWith(app.pathname) ? target.pathname.slice(app.pathname.length) : '';
            if (!/^(?:\d+|local-[a-f0-9-]+)$/.test(id)) throw new Error('Invalid unit action.');
            const operation = await locked(() => remove(id));
            notify(operation ? 'Unit deletion saved locally. The server will check product and unit references during synchronization.' : 'Locally created unit removed from this device.'); refresh();
        })().catch(error => notify(error.message, true));
    }, true);
    if (window.jQuery) {
        jQuery.ajaxTransport('+*', settings => {
            const type = kind(settings), alias = type === 'edit' && url(settings.url).pathname.includes('/local-');
            if (!onPage() || !type || (!local() && !alias && !(type === 'table' && refreshingLocal))) return;
            refreshingLocal = false; let cancelled = false;
            return { send(headers, complete) {
                (async () => {
                    await offlineStore.identity(); const current = await state();
                    if (type !== 'table') {
                        const record = type === 'edit' ? current.get(url(settings.url).pathname.split('/').at(-2)) : null;
                        if (type === 'edit' && !record) throw new Error('This unit is not saved on this device.');
                        const html = await formHtml(record); if (!cancelled) complete(200, 'OK', { text: html }, 'Content-Type: text/html'); return;
                    }
                    const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
                    for (const [key, value] of url(settings.url).searchParams) params.set(key, value);
                    const all = [...current.records.values()], term = (params.get('search[value]') || '').toLowerCase(), config = markup();
                    const labels = row => row.allow_decimal ? config.labels.yes : config.labels.no;
                    const rows = all.filter(row => [row.actual_name, row.short_name, labels(row)].some(value => String(value || '').toLowerCase().includes(term)));
                    const column = params.get('order[0][column]'), value = row => column === '1' ? row.short_name : column === '2' ? labels(row) : row.actual_name;
                    rows.sort((a, b) => value(a).localeCompare(value(b), undefined, { numeric: true }) * (params.get('order[0][dir]') === 'desc' ? -1 : 1));
                    const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
                    const data = (length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length))).map(record => {
                        const doc = new DOMParser().parseFromString(config.actions.replace(/OFFLINE_ID/g, String(record.id)), 'text/html');
                        if (!config.permissions.update) doc.querySelector('.edit_unit_button')?.remove();
                        if (!config.permissions.delete) doc.querySelector('.delete_unit_button')?.remove();
                        const parent = record.base_unit_id ? current.get(record.base_unit_id) : null;
                        return { actual_name: escape(record.actual_name + (parent ? ' (' + record.base_unit_multiplier + parent.short_name + ')' : '')),
                            short_name: escape(record.short_name), allow_decimal: escape(labels(record)), action: doc.body.innerHTML, offline_meta: record };
                    });
                    if (!cancelled) complete(200, 'OK', { json: { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: rows.length, data } }, 'Content-Type: application/json');
                })().catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); });
            }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            if (kind(settings) !== 'table' || local() || !Array.isArray(response?.data)) return;
            try {
                const owner = await offlineStore.identity();
                if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                for (const row of response.data) {
                    const raw = row.offline_meta;
                    const record = typeof raw === 'string' ? JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), char => char.charCodeAt(0)))) : raw;
                    if (record?.id && record.version) await offlineStore.put('unit-records', String(record.id), { record }, 'business', owner.scope);
                }
            } catch (error) { /* Preserve normal online behavior on storage failure. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const { entityId, ...payload } = item.payload;
        if (typeof payload.base_unit_id === 'string' && payload.base_unit_id.startsWith('local-')) {
            const resolved = (await offlineStore.list('unit-results')).find(entry => entry.data.entityId === payload.base_unit_id && !entry.data.record.deleted);
            if (!resolved) return { accepted: false, errorCode: 'dependency', message: 'The new base unit must synchronize first. This unit remains saved.' };
            payload.base_unit_id = resolved.data.record.id;
        }
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000);
        let response;
        try {
            response = await fetch(new URL('offline/units/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '',
                    'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status),
            errors: data.errors, message: data.message || 'Unit synchronization failed; the request remains saved.' };
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id <= 0 ||
            (payload.targetId && data.record.id !== payload.targetId) || (item.type === 'unit.delete' ? data.record.deleted !== true
                : !/^[a-f0-9]{64}$/.test(data.record.version || '') || typeof data.record.allow_decimal !== 'boolean')) {
            return { accepted: false, message: 'A matching server confirmation is required; this request remains saved.' };
        }
        if (item.type === 'unit.delete') await offlineStore.put('unit-deletions', String(data.record.id), { id: data.record.id }, 'business', owner.scope);
        else await offlineStore.put('unit-records', String(data.record.id), { record: data.record }, 'business', owner.scope);
        await offlineStore.put('unit-results', item.id, { record: data.record, entityId }, 'business', owner.scope);
        return data;
    }
    for (const type of ['unit.create', 'unit.update', 'unit.delete']) syncManager.register(type, send);
    const reported = new Map(); let reporting = false;
    async function report() {
        if (!onPage() || reporting) return; reporting = true;
        try {
            for (const item of (await offlineStore.pending()).filter(item => item.type.startsWith('unit.'))) {
                if (!reported.has(item.id)) reported.set(item.id, 'pending');
                if (item.error && reported.get(item.id) !== item.error) {
                    reported.set(item.id, item.error); const errors = [...new Set(Object.values(item.errors || {}).flat())];
                    notify(errors.length ? errors.join(' ') : item.error, true); refresh();
                }
            }
            for (const item of await offlineStore.list('unit-results')) {
                if (reported.has(item.key) && reported.get(item.key) !== 'accepted') { notify('Unit synchronized: ' + item.data.record.actual_name); refresh(); }
                reported.set(item.key, 'accepted');
            }
        } catch (error) { /* Local access is locked or expired. */ }
        finally { reporting = false; }
    }
    window.offlineUnits = { canRead: settings => Boolean(onPage() && kind(settings) && (local() || url(settings.url).pathname.includes('/local-'))), save, remove, state };
    window.addEventListener('offline:changed', report);
    if (window.jQuery) jQuery(report);
})();

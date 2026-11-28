/* Offline adapters for the original Variation Templates table and modals. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' ||
        (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const onPage = () => offlineDashboardPolicy.variationRoute(window.location?.href || document.baseURI, base);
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
        if (path === 'variation-templates' && (settings.dataType === 'json' || String(settings.data || '').includes('draw'))) return 'table';
        if (path === 'variation-templates/create') return 'create';
        if (/^variation-templates\/(?:\d+|local-[a-f0-9-]+)\/edit$/.test(path)) return 'edit';
        return null;
    }
    function markup() {
        const config = document.getElementById('offline_variation_markup');
        if (!config) throw new Error('Open Variation Templates online once after this update.');
        return JSON.parse(config.textContent);
    }
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    async function state() {
        const records = new Map((await offlineStore.list('variation-records')).map(item => [String(item.data.record.id), item.data.record]));
        const results = await offlineStore.list('variation-results');
        const aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)]));
        const accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('variation.'));
        for (const item of operations) {
            if (accepted.has(item.id)) continue;
            if (item.status === 'conflict' && item.type !== 'variation.create') continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type === 'variation.delete') records.delete(key);
            else records.set(key, { ...(records.get(key) || {}), ...item.payload, id: item.payload.targetId || item.payload.entityId });
        }
        for (const item of await offlineStore.list('variation-deletions')) records.delete(String(item.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    function table(records, params) {
        const all = [...records.values()];
        const term = (params.get('search[value]') || '').toLowerCase();
        const rows = all.filter(record => [record.name, ...record.values.map(value => value.name)].some(value => String(value).toLowerCase().includes(term)));
        const column = params.get('order[0][column]') === '1' ? 'values' : 'name', direction = params.get('order[0][dir]') === 'desc' ? -1 : 1;
        const label = record => column === 'values' ? record.values.map(value => value.name).join(', ') : record.name;
        rows.sort((a, b) => label(a).localeCompare(label(b), undefined, { numeric: true }) * direction);
        const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
        const visible = length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length));
        const config = markup();
        const data = visible.map(record => {
            let actions = config.actions.replace(/OFFLINE_ID/g, String(record.id));
            const copy = new DOMParser().parseFromString(actions, 'text/html');
            if (!config.permissions.update) copy.querySelector('.edit_variation_button')?.remove();
            if (!config.permissions.delete || record.used) copy.querySelector('.delete_variation_button')?.remove();
            return [escape(record.name), record.values.map(value => escape(value.name)).join(', '), copy.body.innerHTML, record];
        });
        return { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: rows.length, data };
    }
    function editHtml(record) {
        const doc = new DOMParser().parseFromString(markup().edit, 'text/html');
        const form = doc.querySelector('#variation_edit_form');
        form.setAttribute('action', new URL('variation-templates/' + record.id, base).href);
        form.dataset.offlineEntity = String(record.id);
        form.querySelector('[name="name"]').setAttribute('value', record.name);
        const inputs = [...form.querySelectorAll('[name^="edit_variation_values["]')];
        const extra = inputs[1].closest('.form-group').cloneNode(true);
        inputs.slice(1).forEach(input => input.closest('.form-group').remove());
        const first = inputs[0];
        if (!record.values.length) first.setAttribute('name', 'variation_values[]');
        record.values.forEach((value, index) => {
            const group = index ? extra.cloneNode(true) : null;
            const input = index ? group.querySelector('input') : first;
            input.setAttribute('name', 'edit_variation_values[' + (value.id || 'local-value-' + index) + ']');
            input.setAttribute('value', value.name);
            if (group) form.querySelector('#variation_values').append(group);
        });
        form.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || '');
        return doc.body.innerHTML;
    }
    async function save(form) {
        const config = markup(), edit = form.id === 'variation_edit_form';
        if (!config.permissions[edit ? 'update' : 'create']) throw new Error('You do not have permission for this action.');
        const entries = [...new FormData(form).entries()];
        const name = String(entries.find(([key]) => key === 'name')?.[1] || '').trim();
        const values = entries.filter(([key]) => key === 'variation_values[]' || /^edit_variation_values\[.+\]$/.test(key))
            .map(([key, value]) => ({ id: key.startsWith('edit_') && /^\d+$/.test(key.slice(22, -1)) ? Number(key.slice(22, -1)) : null, name: String(value).trim() }));
        if (!name || name.length > 191) throw new Error('Enter a variation name of up to 191 characters.');
        if (!values.length || values.length > 200 || values.some(value => !value.name || value.name.length > 191)) throw new Error('Enter at least one value; each value must contain 1–191 characters.');
        if (new Set(values.map(value => value.name.toLowerCase())).size !== values.length) throw new Error('Variation values must be distinct.');
        const current = await state();
        let entityId = form.dataset.offlineEntity;
        if (edit && !entityId) entityId = url(form.action).pathname.split('/').at(-1);
        if (!entityId) { entityId = 'local-' + crypto.randomUUID(); form.dataset.offlineEntity = entityId; }
        const record = edit ? current.get(entityId) : null;
        if (edit && !record) throw new Error('This template is not saved on this device. Refresh the list online.');
        const earlier = current.operations.find(item => item.payload.entityId === entityId || (record && item.payload.targetId === record.id));
        if (earlier?.type === 'variation.delete') throw new Error('This template has a pending deletion.');
        const payload = { entityId, targetId: record && Number.isInteger(record.id) ? record.id : null,
            version: record?.version || null, name, values };
        let id;
        if (earlier) {
            if (earlier.attempts > 0 && earlier.errorCode !== 'validation') throw new Error('The previous save is awaiting server confirmation. Synchronize it before changing this template.');
            // A never-sent operation or confirmed validation rejection has no committed server result.
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); id = earlier.id;
        } else id = await syncManager.enqueue(edit ? 'variation.update' : 'variation.create', payload, 'business');
        notify('Variation template saved on this device. It will synchronize when connected.');
        return id;
    }
    async function remove(entityId) {
        if (!markup().permissions.delete) throw new Error('You do not have permission to delete variation templates.');
        const current = await state(), record = current.get(entityId);
        const earlier = current.operations.find(item => item.payload.entityId === String(entityId) || item.payload.targetId === Number(entityId));
        if (earlier?.type === 'variation.delete') return earlier.id;
        if (!record) throw new Error('This template is not saved on this device.');
        if (record.used) throw new Error('A variation template used by products cannot be deleted.');
        if (earlier) {
            if (earlier.attempts > 0 && earlier.errorCode !== 'validation') throw new Error('The previous save is awaiting confirmation. Synchronize it before deleting.');
            if (earlier.type === 'variation.create') { await offlineStore.update(earlier, true); return null; }
            earlier.type = 'variation.delete'; earlier.payload = { entityId: earlier.payload.entityId, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue('variation.delete', { entityId: String(record.id), targetId: record.id, version: record.version }, 'business');
    }
    let refreshingLocal = false;
    function refresh() {
        if (onPage() && window.jQuery && jQuery.fn.dataTable.isDataTable('#variation_table')) {
            refreshingLocal = true;
            jQuery('#variation_table').DataTable().ajax.reload(() => { refreshingLocal = false; }, false);
        }
    }
    async function locked(work) {
        if (!navigator.locks) throw new Error('This browser does not support safe offline saving.');
        return navigator.locks.request('innfusion-offline-sync', work);
    }
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!['variation_add_form', 'variation_edit_form'].includes(form.id) || (!local() && !form.dataset.offlineEntity)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (form.dataset.offlineSaving) return;
        form.dataset.offlineSaving = 'true';
        locked(() => save(form)).then(async () => {
            jQuery('.variation_modal').modal('hide'); refresh();
            if (!local() && offlineApp.connected) await syncManager.syncAll();
        }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.delete_variation_button');
        if (!button || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        (async () => {
            if (!await swal({ title: LANG.sure, text: LANG.confirm_delete_variation, icon: 'warning', buttons: true, dangerMode: true })) return;
            const target = url(button.dataset.href), app = new URL('variation-templates/', base);
            if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) throw new Error('Invalid delete action.');
            const id = await locked(() => remove(target.pathname.slice(app.pathname.length)));
            notify(id ? 'Variation deletion saved locally. The server will verify it during synchronization.' : 'Locally created template removed from this device.'); refresh();
        })().catch(error => notify(error.message, true));
    }, true);
    if (window.jQuery) {
        jQuery.ajaxTransport('+*', settings => {
            const type = kind(settings);
            const localAlias = type === 'edit' && url(settings.url).pathname.includes('/local-');
            if (!type || (!local() && !localAlias && !(type === 'table' && refreshingLocal))) return;
            refreshingLocal = false;
            let cancelled = false;
            return { send(headers, complete) {
                (async () => {
                    await offlineStore.identity();
                    const current = await state();
                    if (type === 'table') {
                        const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
                        for (const [key, value] of url(settings.url).searchParams) params.set(key, value);
                        if (!cancelled) complete(200, 'OK', { json: table(current.records, params) }, 'Content-Type: application/json');
                    } else {
                        let html;
                        if (type === 'create') {
                            const copy = new DOMParser().parseFromString(markup().create, 'text/html');
                            copy.querySelector('#variation_add_form').dataset.offlineEntity = 'local-' + crypto.randomUUID();
                            copy.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || '');
                            html = copy.body.innerHTML;
                        }
                        else {
                            const record = current.get(url(settings.url).pathname.split('/').at(-2));
                            if (!record) throw new Error('This template is not saved on this device.');
                            html = editHtml(record);
                        }
                        if (!cancelled) complete(200, 'OK', { text: html }, 'Content-Type: text/html');
                    }
                })().catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); });
            }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            if (kind(settings) !== 'table' || local() || !Array.isArray(response?.data)) return;
            try {
                const owner = await offlineStore.identity();
                if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                for (const row of response.data) {
                    const raw = row[3] || row.offline_meta;
                    const record = typeof raw === 'string' ? JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), char => char.charCodeAt(0)))) : raw;
                    if (record?.id && Array.isArray(record.values)) await offlineStore.put('variation-records', String(record.id), { record }, 'business', owner.scope);
                }
            } catch (error) { /* Preserve normal online behavior on storage failure. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const { entityId, ...payload } = item.payload;
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000);
        let response;
        try {
            response = await fetch(new URL('offline/variation-templates/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '',
                    'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status),
            errors: data.errors, message: data.message || 'Variation synchronization failed; the request remains saved.' };
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id <= 0 ||
            (payload.targetId && data.record.id !== payload.targetId) || (item.type === 'variation.delete' && data.record.deleted !== true)) {
            return { accepted: false, message: 'A matching server confirmation is required; this request remains saved.' };
        }
        if (item.type !== 'variation.delete' && (!/^[a-f0-9]{64}$/.test(data.record.version || '') || !Array.isArray(data.record.values) ||
            data.record.values.some(value => !Number.isInteger(value.id) || value.id <= 0 || typeof value.name !== 'string'))) {
            return { accepted: false, message: 'The confirmed variation values are incomplete; this request remains saved.' };
        }
        if (item.type === 'variation.delete') await offlineStore.put('variation-deletions', String(data.record.id), { id: data.record.id }, 'business', owner.scope);
        else await offlineStore.put('variation-records', String(data.record.id), { record: data.record }, 'business', owner.scope);
        await offlineStore.put('variation-results', item.id, { record: data.record, entityId }, 'business', owner.scope);
        return data;
    }
    for (const type of ['variation.create', 'variation.update', 'variation.delete']) syncManager.register(type, send);
    const reported = new Map();
    let reporting = false;
    async function report() {
        if (!onPage() || reporting) return;
        reporting = true;
        try {
            for (const item of (await offlineStore.pending()).filter(item => item.type.startsWith('variation.'))) {
                if (!reported.has(item.id)) reported.set(item.id, 'pending');
                if (item.error && reported.get(item.id) !== item.error) {
                    reported.set(item.id, item.error);
                    const errors = [...new Set(Object.values(item.errors || {}).flat())];
                    notify(errors.length ? errors.join(' ') : item.error, true); refresh();
                }
            }
            for (const item of await offlineStore.list('variation-results')) {
                if (reported.has(item.key) && reported.get(item.key) !== 'accepted') { notify('Variation synchronized: ' + item.data.record.name); refresh(); }
                reported.set(item.key, 'accepted');
            }
        } catch (error) { /* Locked or expired local account. */ }
        finally { reporting = false; }
    }
    window.offlineVariations = { canRead: settings => Boolean(kind(settings) && (local() || url(settings.url).pathname.includes('/local-'))), save, remove, state, editHtml };
    window.addEventListener('offline:changed', report);
    if (window.jQuery) jQuery(report);
})();

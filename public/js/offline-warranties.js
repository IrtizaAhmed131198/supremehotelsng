/* Offline adapters for the existing Warranties table and Add/Edit modals. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const onPage = () => offlineDashboardPolicy.warrantyRoute(window.location?.href || document.baseURI, base);
    const notify = (message, error = false) => { if (window.toastr) toastr[error ? 'error' : 'info'](message); };
    function url(value) {
        const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base);
    }
    function kind(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const target = url(settings.url), app = new URL(base);
        if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const path = target.pathname.slice(app.pathname.length);
        if (path === 'warranties' && (settings.dataType === 'json' || String(settings.data || '').includes('draw'))) return 'table';
        if (path === 'warranties/create' && !target.searchParams.has('quick_add')) return 'create';
        if (/^warranties\/(?:\d+|local-[a-f0-9-]+)\/edit$/.test(path)) return 'edit'; return null;
    }
    function markup() {
        const config = document.getElementById('offline_warranty_markup');
        if (!config) throw new Error('Open Warranties online once after this update.'); return JSON.parse(config.textContent);
    }
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    async function state() {
        const records = new Map((await offlineStore.list('warranty-records')).map(item => [String(item.data.record.id), item.data.record]));
        const results = await offlineStore.list('warranty-results'), aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)])), accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('warranty.'));
        for (const item of operations) {
            if (accepted.has(item.id) || (item.status === 'conflict' && item.type !== 'warranty.create')) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type === 'warranty.delete') records.delete(key);
            else records.set(key, { ...(records.get(key) || {}), ...item.payload, id: item.payload.targetId || item.payload.entityId });
        }
        for (const item of await offlineStore.list('warranty-deletions')) records.delete(String(item.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    function formHtml(record = null) {
        const doc = new DOMParser().parseFromString(markup()[record ? 'edit' : 'create'], 'text/html');
        const form = doc.querySelector('#warranty_form');
        form.dataset.offlineEntity = record ? String(record.id) : 'local-' + crypto.randomUUID();
        if (record) {
            form.setAttribute('action', new URL('warranties/' + record.id, base).href);
            form.querySelector('[name="name"]').setAttribute('value', record.name);
            form.querySelector('[name="description"]').textContent = record.description || '';
            form.querySelector('[name="duration"]').setAttribute('value', String(record.duration));
            for (const option of form.querySelector('[name="duration_type"]').options) {
                option.removeAttribute('selected'); if (option.value === record.duration_type) option.setAttribute('selected', 'selected');
            }
        }
        form.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || ''); return doc.body.innerHTML;
    }
    async function save(form) {
        const entries = new Map(new FormData(form).entries()), edit = String(entries.get('_method') || '').toUpperCase() === 'PUT', config = markup();
        if (!config.permissions[edit ? 'update' : 'create']) throw new Error('You do not have permission for this action.');
        const name = String(entries.get('name') || '').trim(), description = String(entries.get('description') || '');
        if (!name || name.length > 191) throw new Error('Enter a warranty name of up to 191 characters.');
        if (description.length > 5000) throw new Error('Description must contain no more than 5000 characters.');
        const rawDuration = String(entries.get('duration') || '').trim(), duration = Number(rawDuration), duration_type = entries.get('duration_type');
        if (!/^\d+$/.test(rawDuration) || !Number.isInteger(duration) || duration < 1 || duration > 9999) throw new Error('Enter a whole-number duration from 1 to 9999.');
        if (!['days', 'months', 'years'].includes(duration_type)) throw new Error('Select days, months or years.');
        const current = await state(); let entityId = form.dataset.offlineEntity;
        if (!entityId) entityId = edit ? url(form.action).pathname.split('/').at(-1) : 'local-' + crypto.randomUUID(); form.dataset.offlineEntity = entityId;
        const record = current.get(entityId); if (edit && !record) throw new Error('This warranty is not saved on this device. Refresh the list online.');
        const payload = { entityId, targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null, name, description, duration, duration_type };
        const earlier = current.operations.find(item => item.payload.entityId === entityId || (record && item.payload.targetId === record.id));
        if (earlier) {
            if (earlier.type === 'warranty.delete') throw new Error('This warranty has a pending deletion.');
            if (earlier.attempts > 0 && earlier.errorCode !== 'validation') throw new Error('The previous save is awaiting server confirmation. Synchronize it before making changes.');
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue(edit ? 'warranty.update' : 'warranty.create', payload, 'business');
    }
    async function remove(entityId) {
        if (!markup().permissions.delete) throw new Error('You do not have permission to delete warranties.');
        const current = await state(), record = current.get(entityId), earlier = current.operations.find(item => item.payload.entityId === String(entityId) || item.payload.targetId === Number(entityId));
        if (earlier?.type === 'warranty.delete') { if (earlier.status === 'conflict') throw new Error(earlier.error || 'Review this rejected deletion online.'); return earlier.id; }
        if (!record) throw new Error('This warranty is not saved on this device.');
        if (earlier) {
            if (earlier.attempts > 0 && earlier.errorCode !== 'validation') throw new Error('The previous save is awaiting confirmation. Synchronize it before deleting.');
            if (earlier.type === 'warranty.create') { await offlineStore.update(earlier, true); return null; }
            earlier.type = 'warranty.delete'; earlier.payload = { entityId: earlier.payload.entityId, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue('warranty.delete', { entityId: String(record.id), targetId: record.id, version: record.version }, 'business');
    }
    let refreshingLocal = false;
    function refresh() {
        if (onPage() && window.jQuery && jQuery.fn.dataTable.isDataTable('#warranty_table')) { refreshingLocal = true; jQuery('#warranty_table').DataTable().ajax.reload(() => { refreshingLocal = false; }, false); }
    }
    async function locked(work) { if (!navigator.locks) throw new Error('This browser does not support safe offline saving.'); return navigator.locks.request('innfusion-offline-sync', work); }
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!onPage() || form.id !== 'warranty_form' || (!local() && !form.dataset.offlineEntity)) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return; form.dataset.offlineSaving = 'true';
        locked(() => save(form)).then(async () => { notify('Warranty saved on this device. It will synchronize when connected.'); jQuery('.view_modal').modal('hide'); refresh();
            if (!local() && offlineApp.connected) await syncManager.syncAll();
        }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.delete_warranty_button'); if (!onPage() || !button || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        (async () => {
            if (!await swal({ title: LANG.sure, icon: 'warning', buttons: true, dangerMode: true })) return;
            const target = url(button.dataset.href), app = new URL('warranties/', base), id = target.origin === app.origin && target.pathname.startsWith(app.pathname) ? target.pathname.slice(app.pathname.length) : '';
            if (!/^(?:\d+|local-[a-f0-9-]+)$/.test(id)) throw new Error('Invalid warranty action.'); const operation = await locked(() => remove(id));
            notify(operation ? 'Warranty deletion saved locally. The server will verify it during synchronization.' : 'Locally created warranty removed from this device.'); refresh();
        })().catch(error => notify(error.message, true));
    }, true);
    if (window.jQuery) {
        jQuery.ajaxTransport('+*', settings => {
            const type = kind(settings), alias = type === 'edit' && url(settings.url).pathname.includes('/local-');
            if (!onPage() || !type || (!local() && !alias && !(type === 'table' && refreshingLocal))) return; refreshingLocal = false; let cancelled = false;
            return { send(headers, complete) {
                (async () => {
                    await offlineStore.identity(); const current = await state();
                    if (type !== 'table') {
                        const record = type === 'edit' ? current.get(url(settings.url).pathname.split('/').at(-2)) : null;
                        if (type === 'edit' && !record) throw new Error('This warranty is not saved on this device.');
                        if (!cancelled) complete(200, 'OK', { text: formHtml(record) }, 'Content-Type: text/html'); return;
                    }
                    const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {}); for (const [key, value] of url(settings.url).searchParams) params.set(key, value);
                    const config = markup(), all = [...current.records.values()], term = (params.get('search[value]') || '').toLowerCase();
                    const durationLabel = row => row.duration + ' ' + (config.duration_labels[row.duration_type] || row.duration_type);
                    const rows = all.filter(row => [row.name, row.description, durationLabel(row)].some(value => String(value || '').toLowerCase().includes(term)));
                    const column = params.get('order[0][column]'), label = row => column === '2' ? durationLabel(row) : column === '1' ? row.description : row.name;
                    rows.sort((a, b) => String(label(a) || '').localeCompare(String(label(b) || ''), undefined, { numeric: true }) * (params.get('order[0][dir]') === 'desc' ? -1 : 1));
                    const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
                    const data = (length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length))).map(record => {
                        const doc = new DOMParser().parseFromString(config.actions.replace(/OFFLINE_ID/g, String(record.id)), 'text/html');
                        if (!config.permissions.update) doc.querySelector('.btn-modal')?.remove();
                        return { name: escape(record.name), description: escape(record.description), duration: escape(durationLabel(record)), duration_type: record.duration_type, action: doc.body.innerHTML, offline_meta: record };
                    });
                    if (!cancelled) complete(200, 'OK', { json: { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: rows.length, data } }, 'Content-Type: application/json');
                })().catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); });
            }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            if (kind(settings) !== 'table' || local() || !Array.isArray(response?.data)) return;
            try {
                const owner = await offlineStore.identity(); if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                for (const row of response.data) {
                    const raw = row.offline_meta, record = typeof raw === 'string' ? JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), char => char.charCodeAt(0)))) : raw;
                    if (record?.id && record.version) await offlineStore.put('warranty-records', String(record.id), { record }, 'business', owner.scope);
                }
            } catch (error) { /* Preserve normal online behavior on storage failure. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.'); const { entityId, ...payload } = item.payload;
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000); let response;
        try {
            response = await fetch(new URL('offline/warranties/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.'); if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: data.errors,
            message: data.message || 'Warranty synchronization failed; the request remains saved.' };
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id <= 0 || (payload.targetId && data.record.id !== payload.targetId) ||
            (item.type === 'warranty.delete' ? data.record.deleted !== true : !/^[a-f0-9]{64}$/.test(data.record.version || '') || !Number.isInteger(data.record.duration) || data.record.duration < 1 || !['days', 'months', 'years'].includes(data.record.duration_type))) {
            return { accepted: false, message: 'A matching server confirmation is required; this request remains saved.' };
        }
        if (item.type === 'warranty.delete') await offlineStore.put('warranty-deletions', String(data.record.id), { id: data.record.id }, 'business', owner.scope);
        else await offlineStore.put('warranty-records', String(data.record.id), { record: data.record }, 'business', owner.scope);
        await offlineStore.put('warranty-results', item.id, { record: data.record, entityId }, 'business', owner.scope); return data;
    }
    for (const type of ['warranty.create', 'warranty.update', 'warranty.delete']) syncManager.register(type, send);
    const reported = new Map(); let reporting = false;
    async function report() {
        if (!onPage() || reporting) return; reporting = true;
        try {
            for (const item of (await offlineStore.pending()).filter(item => item.type.startsWith('warranty.'))) {
                if (!reported.has(item.id)) reported.set(item.id, 'pending');
                if (item.error && reported.get(item.id) !== item.error) { reported.set(item.id, item.error); const errors = [...new Set(Object.values(item.errors || {}).flat())]; notify(errors.length ? errors.join(' ') : item.error, true); refresh(); }
            }
            for (const item of await offlineStore.list('warranty-results')) {
                if (reported.has(item.key) && reported.get(item.key) !== 'accepted') { notify('Warranty synchronized: ' + item.data.record.name); refresh(); } reported.set(item.key, 'accepted');
            }
        } catch (error) { /* Local access is locked or expired. */ } finally { reporting = false; }
    }
    window.offlineWarranties = { canRead: settings => Boolean(onPage() && kind(settings) && (local() || url(settings.url).pathname.includes('/local-'))), save, remove, state };
    window.addEventListener('offline:changed', report); if (window.jQuery) jQuery(report);
})();

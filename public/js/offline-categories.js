/* Offline logic for the original product Categories table and modals. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const onPage = () => offlineDashboardPolicy.categoryRoute(window.location?.href || document.baseURI, base);
    const notify = (message, error = false) => { if (window.toastr) toastr[error ? 'error' : 'info'](message); };
    function url(value) {
        const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base);
    }
    function kind(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const target = url(settings.url), app = new URL(base);
        if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
        const type = target.searchParams.get('type') || target.searchParams.get('category_type') || params.get('category_type') || params.get('type') || 'product';
        if (type !== 'product') return null;
        const path = target.pathname.slice(app.pathname.length);
        if (path === 'taxonomies' && (settings.dataType === 'json' || params.has('draw'))) return 'table';
        if (path === 'taxonomies/create') return 'create';
        if (/^taxonomies\/(?:\d+|local-[a-f0-9-]+)\/edit$/.test(path)) return 'edit';
        return null;
    }
    function markup() {
        const config = document.getElementById('offline_category_markup');
        if (!config) throw new Error('Open product Categories online once after this update.'); return JSON.parse(config.textContent);
    }
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    async function state() {
        const records = new Map((markup().parents || []).map(record => [String(record.id), record]));
        for (const item of await offlineStore.list('category-records')) records.set(String(item.data.record.id), item.data.record);
        const results = await offlineStore.list('category-results'), aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)]));
        const accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('category.'));
        for (const item of operations) {
            if (accepted.has(item.id) || (item.status === 'conflict' && item.type !== 'category.create')) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type === 'category.delete') records.delete(key);
            else records.set(key, { ...(records.get(key) || {}), ...item.payload, id: item.payload.targetId || item.payload.entityId });
        }
        for (const item of await offlineStore.list('category-deletions')) records.delete(String(item.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    async function formHtml(record = null) {
        const current = await state(), config = markup(), doc = new DOMParser().parseFromString(config[record ? 'edit' : 'create'], 'text/html');
        const form = doc.querySelector(record ? '#category_edit_form' : '#category_add_form');
        form.dataset.offlineEntity = record ? String(record.id) : 'local-' + crypto.randomUUID();
        const select = form.querySelector('[name="parent_id"]');
        if (select) {
            [...select.options].forEach(option => option.remove());
            for (const parent of current.records.values()) {
                if (parent.parent_id || parent.id === record?.id) continue;
                const option = doc.createElement('option'); option.value = String(parent.id); option.textContent = parent.name;
                if (String(parent.id) === String(record?.parent_id ? current.get(record.parent_id)?.id || record.parent_id : null)) option.setAttribute('selected', 'selected'); select.append(option);
            }
            if (!select.options.length) {
                form.querySelector('[name="add_as_sub_cat"]')?.closest('.form-group')?.remove(); select.closest('.form-group').remove();
            }
        }
        if (record) {
            form.setAttribute('action', new URL('taxonomies/' + record.id, base).href);
            form.querySelector('[name="name"]').setAttribute('value', record.name);
            form.querySelector('[name="short_code"]')?.setAttribute('value', record.short_code || '');
            form.querySelector('[name="description"]').textContent = record.description || '';
            if (record.parent_id && form.querySelector('[name="add_as_sub_cat"]')) {
                form.querySelector('[name="add_as_sub_cat"]').setAttribute('checked', 'checked'); form.querySelector('#parent_cat_div').classList.remove('hide');
            }
            const image = form.querySelector('img');
            if (image) {
                if (record.icon && /^uploads\/category_icons\/[a-zA-Z0-9_.-]+$/.test(record.icon)) image.setAttribute('src', new URL(record.icon, base).href);
                else image.closest('.help-block').remove();
            }
        }
        const locations = record?.business_location?.length ? record.business_location : config.single_location || [];
        for (const input of form.querySelectorAll('[name="business_location[]"]')) {
            if (locations.map(String).includes(input.value)) input.setAttribute('checked', 'checked'); else input.removeAttribute('checked');
        }
        form.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || ''); return doc.body.innerHTML;
    }
    async function save(form) {
        const entries = [...new FormData(form).entries()], values = new Map(entries), edit = form.id === 'category_edit_form', config = markup();
        if (!config.permissions[edit ? 'update' : 'create']) throw new Error('You do not have permission for this action.');
        if (values.has('category_type') && values.get('category_type') !== 'product') throw new Error('Only product categories support this offline workflow.');
        let skippedImages = 0;
        for (const [name, value] of entries) if (typeof value !== 'string' && value?.size) {
            if (name === 'icon') skippedImages++; else throw new Error('Other attachments require an online save.');
        }
        const name = String(values.get('name') || '').trim(), short_code = String(values.get('short_code') || '').trim(), description = String(values.get('description') || '');
        if (!name || name.length > 191) throw new Error('Enter a category name of up to 191 characters.');
        if (short_code.length > 191 || description.length > 5000) throw new Error('Category code or description is too long.');
        let business_location = [...new Set(entries.filter(([key]) => key === 'business_location[]').map(([, value]) => Number(value)))];
        if (!business_location.length) business_location = config.single_location || [];
        if (!business_location.length || business_location.some(id => !Number.isInteger(id) || !Object.hasOwn(config.locations, String(id)))) throw new Error('Select at least one available business location.');
        const current = await state(); let entityId = form.dataset.offlineEntity;
        if (!entityId) entityId = edit ? url(form.action).pathname.split('/').at(-1) : 'local-' + crypto.randomUUID(); form.dataset.offlineEntity = entityId;
        const record = current.get(entityId); if (edit && !record) throw new Error('This category is not saved on this device. Refresh the list online.');
        let parent_id = 0;
        if (values.has('add_as_sub_cat')) {
            const parent = current.get(values.get('parent_id'));
            if (!parent || parent.parent_id || String(parent.id) === entityId) throw new Error('Select another available parent category.'); parent_id = parent.id;
            if ([...current.records.values()].some(row => row.parent_id && String(current.get(row.parent_id)?.id || row.parent_id) === String(record?.id || entityId))) throw new Error('A category with subcategories cannot become a subcategory.');
        }
        const payload = { entityId, targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null,
            name, short_code, description, parent_id, business_location };
        const earlier = current.operations.find(item => item.payload.entityId === entityId || (record && item.payload.targetId === record.id));
        let id;
        if (earlier) {
            if (earlier.type === 'category.delete') throw new Error('This category has a pending deletion.');
            if (earlier.attempts > 0 && !['validation', 'dependency'].includes(earlier.errorCode)) throw new Error('The previous save is awaiting server confirmation. Synchronize it before making changes.');
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); id = earlier.id;
        } else id = await syncManager.enqueue(edit ? 'category.update' : 'category.create', payload, 'business');
        if (skippedImages && window.toastr) toastr.warning('Category saved on this device without the selected image. Images cannot be uploaded offline and have not been stored for synchronization. After the category synchronizes, open Edit Category and select the image again.');
        return id;
    }
    async function remove(entityId) {
        if (!markup().permissions.delete) throw new Error('You do not have permission to delete categories.');
        const current = await state(), record = current.get(entityId), earlier = current.operations.find(item => item.payload.entityId === String(entityId) || item.payload.targetId === Number(entityId));
        if (earlier?.type === 'category.delete') { if (earlier.status === 'conflict') throw new Error(earlier.error || 'Review this rejected deletion online.'); return earlier.id; }
        if (!record) throw new Error('This category is not saved on this device.');
        if ([...current.records.values()].some(row => row.parent_id && String(current.get(row.parent_id)?.id || row.parent_id) === String(record.id))) throw new Error('This category has subcategories and cannot be deleted.');
        if (earlier) {
            if (earlier.attempts > 0 && !['validation', 'dependency'].includes(earlier.errorCode)) throw new Error('The previous save is awaiting confirmation. Synchronize it before deleting.');
            if (earlier.type === 'category.create') { await offlineStore.update(earlier, true); return null; }
            earlier.type = 'category.delete'; earlier.payload = { entityId: earlier.payload.entityId, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue('category.delete', { entityId: String(record.id), targetId: record.id, version: record.version }, 'business');
    }
    let refreshingLocal = false;
    function refresh() {
        if (onPage() && window.jQuery && jQuery.fn.dataTable.isDataTable('#category_table')) { refreshingLocal = true; jQuery('#category_table').DataTable().ajax.reload(() => { refreshingLocal = false; }, false); }
    }
    async function locked(work) { if (!navigator.locks) throw new Error('This browser does not support safe offline saving.'); return navigator.locks.request('innfusion-offline-sync', work); }
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!onPage() || !['category_add_form', 'category_edit_form'].includes(form.id) || (!local() && !form.dataset.offlineEntity)) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return; form.dataset.offlineSaving = 'true';
        locked(() => save(form)).then(async () => { notify('Category saved on this device. It will synchronize when connected.'); jQuery('.category_modal').modal('hide'); refresh();
            if (!local() && offlineApp.connected) await syncManager.syncAll();
        }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.delete_category_button'); if (!onPage() || !button || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        (async () => {
            if (!await swal({ title: LANG.sure, icon: 'warning', buttons: true, dangerMode: true })) return;
            const target = url(button.dataset.href), app = new URL('taxonomies/', base), id = target.origin === app.origin && target.pathname.startsWith(app.pathname) ? target.pathname.slice(app.pathname.length) : '';
            if (!/^(?:\d+|local-[a-f0-9-]+)$/.test(id)) throw new Error('Invalid category action.'); const operation = await locked(() => remove(id));
            notify(operation ? 'Category deletion saved locally. The server will check product and subcategory references during synchronization.' : 'Locally created category removed from this device.'); refresh();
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
                        if (type === 'edit' && !record) throw new Error('This category is not saved on this device.'); const html = await formHtml(record);
                        if (!cancelled) complete(200, 'OK', { text: html }, 'Content-Type: text/html'); return;
                    }
                    const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {}); for (const [key, value] of url(settings.url).searchParams) params.set(key, value);
                    const config = markup(), all = [...current.records.values()], term = (params.get('search[value]') || '').toLowerCase();
                    const locationName = row => (row.business_location?.length ? row.business_location : config.single_location || []).map(id => config.locations[id] || '').filter(Boolean).join(', ');
                    const rows = all.filter(row => [row.name, row.short_code, row.description, locationName(row)].some(value => String(value || '').toLowerCase().includes(term)));
                    const column = params.get('columns[' + (params.get('order[0][column]') || 0) + '][data]') || 'name';
                    rows.sort((a, b) => String(a[column] || '').localeCompare(String(b[column] || ''), undefined, { numeric: true }) * (params.get('order[0][dir]') === 'desc' ? -1 : 1));
                    const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 10);
                    const data = (length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length))).map(record => {
                        const doc = new DOMParser().parseFromString(config.actions.replace(/OFFLINE_ID/g, String(record.id)), 'text/html');
                        if (!config.permissions.update) doc.querySelector('.edit_category_button')?.remove(); if (!config.permissions.delete) doc.querySelector('.delete_category_button')?.remove();
                        return { name: escape((record.parent_id ? '--' : '') + record.name), short_code: escape(record.short_code), description: escape(record.description), location_name: escape(locationName(record)), action: doc.body.innerHTML, offline_meta: record };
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
                    if (record?.id && record.version) await offlineStore.put('category-records', String(record.id), { record }, 'business', owner.scope);
                }
            } catch (error) { /* Preserve the normal online screen on storage failure. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.'); const { entityId, ...payload } = item.payload;
        if (typeof payload.parent_id === 'string' && payload.parent_id.startsWith('local-')) {
            const parent = (await offlineStore.list('category-results')).find(entry => entry.data.entityId === payload.parent_id && !entry.data.record.deleted);
            if (!parent) return { accepted: false, errorCode: 'dependency', message: 'The new parent category must synchronize first. This subcategory remains saved.' }; payload.parent_id = parent.data.record.id;
        }
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000); let response;
        try {
            response = await fetch(new URL('offline/categories/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.'); if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: data.errors,
            message: data.message || 'Category synchronization failed; the request remains saved.' };
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id <= 0 || (payload.targetId && data.record.id !== payload.targetId) ||
            (item.type === 'category.delete' ? data.record.deleted !== true : !/^[a-f0-9]{64}$/.test(data.record.version || '') || !Array.isArray(data.record.business_location))) {
            return { accepted: false, message: 'A matching server confirmation is required; this request remains saved.' };
        }
        if (item.type === 'category.delete') await offlineStore.put('category-deletions', String(data.record.id), { id: data.record.id }, 'business', owner.scope);
        else await offlineStore.put('category-records', String(data.record.id), { record: data.record }, 'business', owner.scope);
        await offlineStore.put('category-results', item.id, { record: data.record, entityId }, 'business', owner.scope); return data;
    }
    for (const type of ['category.create', 'category.update', 'category.delete']) syncManager.register(type, send);
    const reported = new Map(); let reporting = false;
    async function report() {
        if (!onPage() || reporting) return; reporting = true;
        try {
            for (const item of (await offlineStore.pending()).filter(item => item.type.startsWith('category.'))) {
                if (!reported.has(item.id)) reported.set(item.id, 'pending');
                if (item.error && reported.get(item.id) !== item.error) { reported.set(item.id, item.error); const errors = [...new Set(Object.values(item.errors || {}).flat())]; notify(errors.length ? errors.join(' ') : item.error, true); refresh(); }
            }
            for (const item of await offlineStore.list('category-results')) {
                if (reported.has(item.key) && reported.get(item.key) !== 'accepted') { notify('Category synchronized: ' + item.data.record.name); refresh(); } reported.set(item.key, 'accepted');
            }
        } catch (error) { /* Local access is locked or expired. */ } finally { reporting = false; }
    }
    window.offlineCategories = { canRead: settings => Boolean(onPage() && kind(settings) && (local() || url(settings.url).pathname.includes('/local-'))), save, remove, state };
    window.addEventListener('offline:changed', report); if (window.jQuery) jQuery(report);
})();

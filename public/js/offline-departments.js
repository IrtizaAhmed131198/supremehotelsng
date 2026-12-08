/* HRM departments: route forms, scoped snapshots and confirmed offline CRUD. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const route = () => offlineDashboardPolicy.departmentRoute(location.href, base);
    const local = () => !navigator.onLine || !offlineApp.connected;
    const link = path => new URL('taxonomies' + path + '?type=hrm_department', base).href;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    let initialized = false, starting = false, table, editing, rendering = false;
    function message(text, error = false) {
        const node = document.getElementById('department_status');
        if (node) { node.hidden = !text; node.className = 'alert ' + (error ? 'alert-danger' : 'alert-info'); node.textContent = text; }
        else if (error && window.toastr) toastr.error(text);
    }
    async function state() {
        const snapshot = await offlineStore.get('department-data', 'snapshot');
        const records = new Map((snapshot?.data.records || []).map(record => [String(record.id), record]));
        const results = await offlineStore.list('department-results');
        const aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)]));
        for (const item of results.sort((a, b) => a.updatedAt - b.updatedAt)) {
            if (snapshot && item.updatedAt <= snapshot.updatedAt) continue;
            if (item.data.record.deleted) records.delete(String(item.data.record.id));
            else records.set(String(item.data.record.id), item.data.record);
        }
        const accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('department.') && !accepted.has(item.id));
        for (const item of operations) {
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type === 'department.delete') { if (item.status !== 'conflict') records.delete(key); }
            else records.set(key, { ...records.get(key), ...item.payload, id: item.payload.targetId || key, pending: true });
        }
        return { records, operations, locations: snapshot?.data.locations || {}, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    async function locked(work) {
        if (!navigator.locks) throw new Error('This browser does not support safe offline saving.');
        return navigator.locks.request('innfusion-offline-sync', work);
    }
    function editable(item) {
        if (item && item.attempts > 0 && item.errorCode !== 'validation') {
            throw new Error(item.error || 'The previous change is awaiting confirmation. Synchronize it before making more changes.');
        }
    }
    async function save(form) {
        const current = await state(), values = new FormData(form), selected = route();
        const record = selected.kind === 'edit' ? current.get(selected.id) : null;
        if (selected.kind === 'edit' && !record) throw new Error('This department is no longer available on this device.');
        const entityId = record ? String(record.id) : (form.dataset.entityId ||= 'local-' + crypto.randomUUID());
        const earlier = current.operations.find(item => item.payload.entityId === entityId || (record && item.payload.targetId === record.id));
        editable(earlier);
        const name = String(values.get('name') || '').trim(), short_code = String(values.get('short_code') || '').trim(), description = String(values.get('description') || '');
        if (!name || name.length > 191 || short_code.length > 191 || description.length > 5000) throw new Error('Enter a department name and keep the fields within their length limits.');
        const business_location = values.getAll('business_location[]').map(Number);
        if (business_location.some(id => !Object.hasOwn(current.locations, id))) throw new Error('Select an available business location.');
        const icon = values.get('icon');
        if (icon?.size) {
            if (local()) throw new Error('Images need a connection. Clear the selected image to save this department offline.');
            if (earlier || (record && !Number.isInteger(record.id))) throw new Error('Synchronize this department before uploading an image.');
            values.set('category_type', 'hrm_department');
            values.set('_token', offlineApp.csrfToken || '');
            if (record) values.set('_method', 'PUT');
            const response = await fetch(new URL('taxonomies' + (record ? '/' + record.id : ''), base), {
                method: 'POST', credentials: 'same-origin', redirect: 'error', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: values,
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.msg || 'Department could not be saved.');
            return;
        }
        const payload = { entityId, targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null,
            name, short_code, description, business_location };
        if (earlier) {
            if (earlier.type === 'department.delete') throw new Error('This department has a pending deletion.');
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier);
        } else await syncManager.enqueue(record ? 'department.update' : 'department.create', payload, 'business');
    }
    async function remove(id) {
        const current = await state(), record = current.get(id);
        if (!record) throw new Error('This department is no longer available on this device.');
        const earlier = current.operations.find(item => item.payload.entityId === String(record.id) || item.payload.targetId === record.id);
        editable(earlier);
        if (earlier) {
            if (earlier.type === 'department.create') { await offlineStore.update(earlier, true); return; }
            earlier.type = 'department.delete';
            earlier.payload = { entityId: earlier.payload.entityId, targetId: earlier.payload.targetId, version: earlier.payload.version };
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier);
        } else await syncManager.enqueue('department.delete', { entityId: String(record.id), targetId: record.id, version: record.version }, 'business');
    }
    async function render() {
        if (!initialized || rendering || !route()) return;
        rendering = true;
        try {
            const current = await state(), selected = route();
            const errors = current.operations.filter(item => item.error).map(item => item.error);
            message(errors.length ? [...new Set(errors)].join(' ') : current.operations.length ? current.operations.length + ' department change(s) saved on this device, awaiting synchronization.' : '', errors.length > 0);
            if (selected.kind !== 'list') return;
            const rows = [...current.records.values()].map(record => [escape(record.name), escape(record.short_code),
                escape((record.business_location || []).map(id => current.locations[id] || '').filter(Boolean).join(', ')), escape(record.description),
                '<a class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary" href="' + escape(link('/' + record.id + '/edit')) + '"><i class="glyphicon glyphicon-edit"></i> ' + escape(window.LANG?.edit || 'Edit') + '</a> <button type="button" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error department_delete" data-id="' + escape(record.id) + '"><i class="glyphicon glyphicon-trash"></i> ' + escape(window.LANG?.delete || 'Delete') + '</button>']);
            if (table) table.clear().rows.add(rows).draw(false);
            else if (window.jQuery && jQuery.fn.DataTable) table = jQuery('#department_table').DataTable({
                data: rows, pageLength: 10, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
                fixedHeader: false, order: [[0, 'asc']],
                columnDefs: [{ targets: 4, orderable: false, searchable: false }, { targets: 2, orderable: false, searchable: false }],
                initComplete: function () {
                    // The shared layout applies this theme cleanup on ready, before this async table exists.
                    jQuery(this.api().table().container()).find('.dt-buttons a.btn').removeClass('btn-default btn');
                },
            });
            else document.querySelector('#department_table tbody').innerHTML = rows.map(row => '<tr>' + row.map(cell => '<td>' + cell + '</td>').join('') + '</tr>').join('');
        } finally { rendering = false; }
    }
    async function start() {
        if (!route() || !document.getElementById('department_data') || starting || initialized) return;
        starting = true;
        try {
            await offlineStore.identity();
            if (document.documentElement.dataset.offlineProductPage !== 'true') {
                const config = JSON.parse(document.getElementById('department_data').textContent);
                await offlineStore.put('department-data', 'snapshot', config, 'business');
            }
            const current = await state(), selected = route();
            if (selected.kind === 'list') document.getElementById('department_list').hidden = false;
            else {
                editing = selected.kind === 'edit' ? current.get(selected.id) : null;
                if (selected.kind === 'edit' && !editing) throw new Error('This department is not available. Return to Departments and synchronize.');
                document.getElementById('department_form_heading').textContent = editing ? 'Edit Department' : 'Add Department';
                const form = document.getElementById('department_form');
                for (const name of ['name', 'short_code', 'description']) form.elements[name].value = editing?.[name] || '';
                for (const checkbox of form.querySelectorAll('[name="business_location[]"]')) checkbox.checked = (editing?.business_location || []).map(String).includes(checkbox.value);
                if (/^uploads\/category_icons\/[a-zA-Z0-9_.-]+$/.test(editing?.icon || '')) {
                    const image = document.getElementById('department_current_icon'); image.src = new URL(editing.icon, base).href; image.hidden = false;
                }
                document.getElementById('department_form_box').hidden = false;
            }
            initialized = true;
            await render();
            if (!local() && document.documentElement.dataset.offlineProductPage !== 'true') prepare().catch(() => {});
        } catch (error) { message(error.message, true); } finally { starting = false; }
    }
    let preparing = false, prepared = false;
    async function prepare() {
        if (!route() || !navigator.serviceWorker || preparing || prepared || local()) return;
        preparing = true;
        try {
            const owner = await offlineStore.identity(), registration = await navigator.serviceWorker.ready;
            const assets = [...new Set([...document.querySelectorAll('script[src],link[rel="stylesheet"][href]')]
                .map(node => node.src || node.href).filter(value => offlineDashboardPolicy.isAsset(value, base)))];
            registration.active?.postMessage({ type: 'PREPARE_DEPARTMENTS', scope: owner.scope, assets });
            prepared = Boolean(registration.active);
        } finally { preparing = false; }
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const { entityId, ...payload } = item.payload;
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000);
        let response;
        try {
            response = await fetch(new URL('offline/departments/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status),
            errors: data.errors, message: data.message || 'Department synchronization failed. The change remains saved.' };
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id <= 0 ||
            (payload.targetId && payload.targetId !== data.record.id) || (item.type === 'department.delete' ? data.record.deleted !== true : !/^[a-f0-9]{64}$/.test(data.record.version || ''))) {
            return { accepted: false, message: 'A matching server confirmation is required. The change remains saved.' };
        }
        await offlineStore.put('department-results', item.id, { record: data.record, entityId }, 'business', owner.scope);
        return data;
    }
    for (const type of ['department.create', 'department.update', 'department.delete']) syncManager.register(type, send);
    document.addEventListener('submit', event => {
        if (event.target.id !== 'department_form' || !route()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        const form = event.target, button = form.querySelector('[type="submit"]');
        if (button.disabled) return; button.disabled = true;
        locked(() => save(form)).then(async () => {
            await syncManager.syncAll(); location.assign(link(''));
        }).catch(error => message(error.message, true)).finally(() => { button.disabled = false; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.department_delete');
        if (!button || !route() || button.disabled) return;
        event.preventDefault();
        (async () => {
            if (!await swal({ title: LANG.sure, icon: 'warning', buttons: true, dangerMode: true })) return;
            button.disabled = true;
            await locked(() => remove(button.dataset.id)); await render(); await syncManager.syncAll(); await render();
        })().catch(error => message(error.message, true)).finally(() => { button.disabled = false; });
    });
    document.addEventListener('change', event => {
        if (event.target.id === 'department_all_locations') {
            for (const input of document.querySelectorAll('#department_form [name="business_location[]"]')) input.checked = event.target.checked;
        }
    });
    window.addEventListener('offline:connected', start);
    window.addEventListener('offline:connected', () => { if (initialized) prepare().catch(() => {}); });
    window.addEventListener('offline:changed', () => { if (initialized) render().catch(error => message(error.message, true)); else start(); });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true }); else start();
    window.offlineDepartments = { state, save, remove };
})();

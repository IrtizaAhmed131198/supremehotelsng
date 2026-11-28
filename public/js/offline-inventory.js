/* Offline adapters for the existing Inventory Requests screens and controls. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href, data = offlineInventoryData;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const onPage = () => offlineDashboardPolicy.inventoryRoute(window.location?.href || document.baseURI, base);
    const config = () => { const node = document.getElementById('offline_inventory_config'); if (!node) throw new Error('Open Inventory Requests online after this update.'); return JSON.parse(node.textContent); };
    const notify = (message, error = false) => { if (window.toastr) toastr[error ? 'error' : 'info'](message); };
    function url(value) { const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base); }
    function kind(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const target = url(settings.url), app = new URL(base); if (target.origin !== app.origin) return null;
        if (target.pathname === new URL('inventory-requests', base).pathname && (settings.dataType === 'json' || String(settings.data || '').includes('draw'))) return 'table';
        if (target.pathname === new URL('purchases/get_products', base).pathname && document.getElementById('inventory_request_form')) return 'products';
        return null;
    }
    const editable = item => !item.attempts || ['validation', 'dependency'].includes(item.errorCode);
    async function products() { return (await offlineStore.list('inventory-products')).map(item => item.data.record); }
    function fields(form) {
        const lines = new Map(), output = {}, seen = new Set();
        for (const [name, value] of new FormData(form).entries()) {
            if (['_token', '_method'].includes(name)) continue;
            const match = name.match(/^products\[([^\]]+)\]\[(product_id|variation_id|quantity)\]$/);
            if (match) {
                if (seen.has(name)) throw new Error('Duplicate product-row indexes were found. Remove and re-add the affected row.'); seen.add(name);
                const row = lines.get(match[1]) || {}; row[match[2]] = Number(value); lines.set(match[1], row);
            } else if (['source_location_id', 'destination_location_id'].includes(name)) output[name] = Number(value);
            else if (name === 'notes') output.notes = String(value || '');
            else if (value) throw new Error('This additional module field requires an online save.');
        }
        if (!Number.isInteger(output.source_location_id) || output.source_location_id <= 0 || !Number.isInteger(output.destination_location_id) || output.destination_location_id <= 0 || output.source_location_id === output.destination_location_id) throw new Error('Select different source and destination locations.');
        output.products = [...lines.values()]; if (!output.products.length || output.products.length > 200) throw new Error('Add between 1 and 200 product lines.');
        const variations = new Set();
        for (const row of output.products) {
            if (!Number.isInteger(row.product_id) || row.product_id <= 0 || !Number.isInteger(row.variation_id) || row.variation_id <= 0 || !Number.isFinite(row.quantity) || row.quantity <= 0 || row.quantity > 999999999) throw new Error('Select a valid product and enter a positive quantity.');
            if (variations.has(row.variation_id)) throw new Error('Use one row per variation and adjust its quantity.'); variations.add(row.variation_id);
        }
        if ((output.notes || '').length > 5000) throw new Error('Notes must contain no more than 5000 characters.'); return output;
    }
    async function save(form, entityId = form.dataset.offlineEntity) {
        const cfg = config(), current = await data.state(), record = entityId ? current.get(entityId) : null;
        if (!cfg.permissions.create && !(record && cfg.permissions.update)) throw new Error('You do not have permission to save inventory requests.');
        if (entityId && !record) throw new Error('This request is not saved on this device.');
        if (record && record.status !== 'Pending Approval') throw new Error('Only pending requests can be edited.');
        if (record && Number(record.requested_by) !== Number(window.OfflineConfig.userId) && !cfg.permissions.update) throw new Error('Only the requester or an authorized editor can change this request.');
        const values = fields(form), downloaded = await products();
        if (![values.source_location_id, values.destination_location_id].every(id => cfg.allowedLocations === 'all' || cfg.allowedLocations.map(Number).includes(id))) throw new Error('Select locations assigned to you.');
        const lines = values.products.map(line => {
            const item = downloaded.find(row => Number(row.variation_id) === line.variation_id && Number(row.product_id) === line.product_id && row.locations.map(Number).includes(values.source_location_id));
            if (!item) throw new Error('This source product is not downloaded. Connect and let the offline records synchronize.');
            return { name: item.name, category_id: item.category_id, available_qty: Number(item.stock?.[values.source_location_id] || 0) };
        });
        entityId ||= 'local-' + crypto.randomUUID(); form.dataset.offlineEntity = String(entityId);
        const earlier = current.operations.filter(item => item.payload.entityId === String(entityId) || (record && item.payload.targetId === record.id)).at(-1);
        const payload = { entityId: String(entityId), targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null, form: values,
            display: { source_name: cfg.locations[values.source_location_id], destination_name: cfg.locations[values.destination_location_id], requested_by: record?.requested_by || Number(window.OfflineConfig.userId), requester_name: record?.requester_name || cfg.requester || '', lines } };
        if (earlier) {
            if (!['inventory.create', 'inventory.update'].includes(earlier.type)) throw new Error('This request has a queued review, acceptance or deletion.');
            if (!editable(earlier)) throw new Error('The previous save is awaiting server confirmation.');
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version }; earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue(record ? 'inventory.update' : 'inventory.create', payload, 'business');
    }
    async function action(entityId, name, form = null) {
        const cfg = config(), current = await data.state(), record = current.get(entityId);
        const permission = name === 'delete' ? cfg.permissions.delete || cfg.permissions.create : cfg.permissions[name];
        if (!permission) throw new Error('You do not have permission for this inventory action.');
        const earlier = current.operations.filter(item => item.payload.entityId === String(entityId) || (record && item.payload.targetId === record.id)).at(-1);
        if (earlier?.type === 'inventory.' + name && !editable(earlier)) throw new Error('The previous action is awaiting server confirmation.');
        if (!record) throw new Error('This inventory request is not downloaded.');
        const location = name === 'approve' ? record.source_location_id : record.destination_location_id;
        if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations.map(Number).includes(Number(location))) throw new Error('This request location is not assigned to you.');
        let values = {};
        if (name === 'approve') {
            if (record.status !== 'Pending Approval' && earlier?.type !== 'inventory.approve') throw new Error('This request has already been reviewed.');
            const entries = new Map(new FormData(form).entries()); values = { status: entries.get('status'), rejection_reason: entries.get('rejection_reason') || null, approved_lines: {} };
            if (!['Approved', 'Partially Approved', 'Rejected'].includes(values.status)) throw new Error('Select approve or reject.');
            if (values.status === 'Rejected' && !String(values.rejection_reason || '').trim()) throw new Error('Enter a rejection reason.');
            if (values.status !== 'Rejected') for (const line of record.lines) {
                const raw = entries.get('approved_lines[' + line.id + ']'), qty = Number(raw);
                if (raw === undefined || raw === '' || !Number.isFinite(qty) || qty < 0 || qty > Number(line.quantity_requested) || qty > Math.max(0, Number(line.available_qty || 0))) throw new Error('Review each line and approve no more than the requested or downloaded source quantity.');
                values.approved_lines[line.variation_id] = qty;
            }
            if (values.status !== 'Rejected' && !Object.values(values.approved_lines).some(qty => qty > 0)) throw new Error('Approve a positive quantity or reject the request.');
        } else if (name === 'accept') {
            if (!['Approved', 'Partially Approved'].includes(record.status)) throw new Error('Only approved requests can be accepted.');
            if (record.pending_accept && earlier?.type !== 'inventory.accept') throw new Error('An acceptance is already waiting for synchronization.');
        } else if (name === 'delete') {
            if (record.status !== 'Pending Approval') throw new Error('Only pending requests can be deleted.');
            if (Number(record.requested_by) !== Number(window.OfflineConfig.userId) && !cfg.permissions.delete) throw new Error('Only the requester or an authorized user can delete this request.');
            if (earlier) {
                if (!editable(earlier)) throw new Error('The previous save is awaiting confirmation.');
                if (earlier.type === 'inventory.create') { await offlineStore.update(earlier, true); return null; }
            }
        }
        const same = earlier?.type === 'inventory.' + name;
        const payload = { entityId: earlier?.payload.entityId || String(record.id), targetId: Number.isInteger(record.id) ? record.id : null, version: record.version || null, form: values,
            dependsOn: same ? earlier.payload.dependsOn : earlier?.id || null };
        if (same) { earlier.payload = payload; earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id; }
        return syncManager.enqueue('inventory.' + name, payload, 'business');
    }
    function actions(record, cfg) {
        const target = new URL('inventory-requests/' + record.id, base).href, allowed = id => cfg.allowedLocations === 'all' || cfg.allowedLocations.map(Number).includes(Number(id));
        let html = '<div class="btn-group"><button type="button" class="btn btn-info dropdown-toggle btn-xs" data-toggle="dropdown" aria-expanded="false">' + data.escape(window.LANG?.actions || 'Actions') + '<span class="caret"></span><span class="sr-only">Toggle Dropdown</span></button><ul class="dropdown-menu dropdown-menu-right" role="menu"><li><a href="' + target + '"><i class="fas fa-eye" aria-hidden="true"></i> ' + data.escape(window.LANG?.view || 'View') + '</a></li>';
        if (record.status === 'Pending Approval' && cfg.permissions.approve && allowed(record.source_location_id)) html += '<li><a href="' + target + '/edit"><i class="fas fa-check-circle"></i> Approve / Reject</a></li>';
        if (['Approved', 'Partially Approved'].includes(record.status) && cfg.permissions.accept && allowed(record.destination_location_id) && !record.pending_accept) html += '<li><a href="#" class="accept-request" data-href="' + target + '/accept"><i class="fas fa-check"></i> Accept Stock</a></li>';
        return html + '</ul></div>';
    }
    let refreshing = false;
    function refresh() { if (onPage()?.kind === 'list' && window.jQuery && jQuery.fn.dataTable.isDataTable('#inventory_requests_table')) { refreshing = true; jQuery('#inventory_requests_table').DataTable().ajax.reload(() => { refreshing = false; }, false); } }
    async function locked(work) { if (!navigator.locks) throw new Error('This browser does not support safe offline synchronization.'); return navigator.locks.request('innfusion-offline-sync', work); }
    document.addEventListener('submit', event => {
        const form = event.target; if (!onPage() || !['inventory_request_form', 'inventory_request_review_form'].includes(form.id) || (!local() && !form.dataset.offlineEntity && !onPage().id?.startsWith('local-'))) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return; form.dataset.offlineSaving = 'true';
        locked(() => form.id === 'inventory_request_form' ? save(form) : action(onPage().id, 'approve', form)).then(async () => {
            notify('Inventory request action saved on this device. Stock changes occur only after server confirmation.');
            if (offlineApp.connected && !local()) await syncManager.syncAll(); window.location.assign(new URL('inventory-requests', base).href);
        }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.accept-request'); if (!button || !onPage() || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        (async () => { if (!await swal({ title: LANG.sure, icon: 'warning', buttons: true, dangerMode: true })) return;
            const target = url(button.dataset.href), route = offlineDashboardPolicy.inventoryRoute(target.href.replace(/\/accept$/, ''), base); if (!route?.id) throw new Error('Invalid acceptance action.');
            await locked(() => action(route.id, 'accept')); notify('Acceptance saved locally. Stock transfers only after server confirmation.'); refresh();
        })().catch(error => notify(error.message, true));
    }, true);
    if (window.jQuery) {
        jQuery.ajaxTransport('+*', settings => {
            const type = kind(settings); if (!onPage() || !type || (!local() && !(type === 'table' && refreshing))) return; refreshing = false; let cancelled = false;
            return { send(headers, complete) { (async () => {
                await offlineStore.identity(); const params = new URLSearchParams(settings.data || {});
                if (type === 'products') {
                    const term = (params.get('term') || '').toLowerCase(), location = Number(params.get('location_id'));
                    const result = (await products()).filter(row => row.locations.map(Number).includes(location) && [row.name, row.sku].some(value => String(value || '').toLowerCase().includes(term))).slice(0, 50)
                        .map(row => ({ product_id: row.product_id, variation_id: row.variation_id, text: data.escape(row.name + ' (' + row.sku + ')') }));
                    if (!cancelled) complete(200, 'OK', { json: result }, 'Content-Type: application/json'); return;
                }
                const cfg = config(), state = await data.state(), all = [...state.records.values()], term = (params.get('search[value]') || '').toLowerCase();
                const records = all.filter(record => {
                    for (const field of ['source_location_id', 'destination_location_id', 'requested_by', 'approved_by', 'status']) if (params.get(field) && String(record[field]) !== params.get(field)) return false;
                    if (params.get('product_id') && !record.lines.some(line => String(line.product_id) === params.get('product_id'))) return false;
                    if (params.get('category_id') && !record.lines.some(line => String(line.category_id) === params.get('category_id'))) return false;
                    const date = String(record.created_at || '').slice(0, 10); if (params.get('start_date') && date < params.get('start_date')) return false; if (params.get('end_date') && date > params.get('end_date')) return false;
                    return [record.request_number, record.source_name, record.destination_name, record.requester_name, record.status, ...record.lines.map(line => line.name)].some(value => String(value || '').toLowerCase().includes(term));
                });
                const column = params.get('columns[' + (params.get('order[0][column]') || 8) + '][data]') || 'created_at';
                const field = ({ source_location: 'source_name', destination_location: 'destination_name', requested_by: 'requester_name' })[column] || column;
                records.sort((a, b) => String(a[field] || '').localeCompare(String(b[field] || ''), undefined, { numeric: true }) * (params.get('order[0][dir]') === 'asc' ? 1 : -1));
                const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25), colors = { 'Pending Approval': 'bg-yellow', Approved: 'bg-green', 'Partially Approved': 'bg-light-blue', Rejected: 'bg-red', Completed: 'bg-green' };
                const rows = (length === -1 ? records.slice(start) : records.slice(start, start + Math.max(0, length))).map(record => ({ request_number: data.escape(record.request_number), products: record.lines.map(line => data.escape(line.name)).join('<br>'),
                    qty_requested: record.lines.map(line => Number(line.quantity_requested).toFixed(1)).join('<br>'), qty_approved: record.lines.map(line => Number(line.quantity_approved || 0).toFixed(1)).join('<br>'),
                    source_location: data.escape(record.source_name), destination_location: data.escape(record.destination_name), requested_by: data.escape(record.requester_name),
                    status: '<span class="label ' + (colors[record.status] || 'bg-gray') + '">' + data.escape(record.status) + '</span>',
                    created_at: data.escape(typeof window.moment === 'function' && window.moment_date_format && window.moment_time_format ? window.moment(record.created_at).format(window.moment_date_format + ' ' + window.moment_time_format) : record.created_at),
                    action: actions(record, cfg), offline_meta: record }));
                if (!cancelled) complete(200, 'OK', { json: { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: records.length, data: rows } }, 'Content-Type: application/json');
            })().catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); }); }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            if (kind(settings) !== 'table' || local() || !Array.isArray(response?.data)) return;
            try {
                const owner = await offlineStore.identity(); if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                for (const row of response.data) { const raw = row.offline_meta, record = typeof raw === 'string' ? JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), c => c.charCodeAt(0)))) : raw;
                    if (record?.id && record.version) await offlineStore.put('inventory-records', String(record.id), { record }, 'business', owner.scope);
                }
            } catch (error) { /* Preserve the original online workflow if storage fails. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const { entityId, display, dependsOn, ...payload } = structuredClone(item.payload);
        if (dependsOn) {
            const accepted = (await offlineStore.get('inventory-results', dependsOn))?.data.record;
            if (!accepted || accepted.deleted) return { accepted: false, errorCode: 'dependency', message: 'The previous inventory action must synchronize first. This action remains saved.' };
            payload.targetId = accepted.id; payload.version = accepted.version;
        }
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000); let response, result;
        try {
            response = await fetch(new URL('offline/inventory-requests/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
            result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors, message: result.message || 'Inventory synchronization failed. Your saved entry remains on this device.' };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id < 1 || (payload.targetId && payload.targetId !== result.record.id) ||
            (item.type === 'inventory.delete' ? result.record.deleted !== true : !/^[a-f0-9]{64}$/.test(result.record.version || '') || !Array.isArray(result.record.lines))) return { accepted: false, message: 'A matching inventory confirmation is required. This entry remains saved.' };
        if (result.record.deleted) await offlineStore.put('inventory-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope);
        else await offlineStore.put('inventory-records', String(result.record.id), { record: result.record }, 'business', owner.scope);
        await offlineStore.put('inventory-results', item.id, { record: result.record, entityId }, 'business', owner.scope); return result;
    }
    for (const name of ['create', 'update', 'delete', 'approve', 'accept']) syncManager.register('inventory.' + name, send);
    const reported = new Map(); let reporting = false;
    async function report() {
        if (!onPage() || reporting) return; reporting = true;
        try {
            for (const item of (await offlineStore.pending()).filter(item => item.type.startsWith('inventory.'))) {
                if (!reported.has(item.id)) reported.set(item.id, 'pending');
                if (item.error && reported.get(item.id) !== item.error) { reported.set(item.id, item.error); const errors = [...new Set(Object.values(item.errors || {}).flat())]; notify(errors.length ? errors.join(' ') : item.error, true); refresh(); }
            }
            for (const item of await offlineStore.list('inventory-results')) { if (reported.has(item.key) && reported.get(item.key) !== 'accepted') { notify('Inventory action synchronized: ' + item.data.record.request_number); refresh(); } reported.set(item.key, 'accepted'); }
        } catch (error) { /* Local access is locked or expired. */ } finally { reporting = false; }
    }
    window.offlineInventoryRequests = { save, update: (id, form) => locked(() => save(form, String(id))), remove: id => locked(() => action(String(id), 'delete')), action, state: data.state,
        canRead: settings => Boolean(onPage() && kind(settings) && local()) };
    window.addEventListener('offline:changed', report);
    async function capture() {
        const record = document.getElementById('offline_inventory_record');
        if (record && document.documentElement.dataset.offlineProductPage !== 'true') {
            try { const owner = await offlineStore.identity(), value = JSON.parse(record.textContent); await offlineStore.put('inventory-records', String(value.id), { record: value }, 'business', owner.scope); } catch (error) { /* Normal server pages keep working. */ }
        }
        report();
    }
    window.addEventListener('offline:connected', capture);
    if (window.jQuery) jQuery(capture);
})();

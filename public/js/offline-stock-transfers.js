(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href, data = offlineStockTransfersData;
    const page = () => offlineDashboardPolicy.transferRoute(location.href, base);
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const cfg = async () => (await offlineStore.get('workspace', 'templates'))?.data.stockTransfers;
    const notify = (message, error = false) => window.toastr?.[error ? 'error' : 'success'](message);
    const lock = work => { if (!navigator.locks) throw new Error('Safe offline saving requires browser locks.'); return navigator.locks.request('innfusion-offline-sync', work); };
    const number = value => window.__number_uf ? __number_uf(value) : Number(String(value ?? 0).replace(/,/g, ''));
    async function products() { return (await offlineStore.list('transfer-products')).map(row => row.data.record); }
    function allowed(config, ...locations) { return config.allowedLocations === 'all' || locations.every(id => config.allowedLocations?.map(String).includes(String(id))); }
    async function save(form) {
        const config = await cfg(); if (!config?.permissions.create) throw new Error('Prepare an authorized stock transfer form online first.');
        const values = offlinePos.parse(new URLSearchParams(new FormData(form)).toString());
        if (!values.location_id || !values.transfer_location_id || values.location_id === values.transfer_location_id || !allowed(config, values.location_id, values.transfer_location_id)) throw new Error('Select different assigned source and destination locations.');
        if (!['pending', 'in_transit', 'completed'].includes(values.status)) throw new Error('Select a valid transfer status.');
        const lines = Object.values(values.products || {}); if (!lines.length || lines.length > 200) throw new Error('Add between 1 and 200 products.');
        const current = await data.state(), catalogue = await products(), needs = new Map(), display = [], pending = (await offlineStore.pending()).filter(row => (row.type === 'transfer.create' && row.payload.form.status === 'completed') || row.type === 'adjustment.create');
        const previous = form.dataset.offlineOperation && current.operations.find(item => item.id === form.dataset.offlineOperation);
        if (previous && (previous.attempts && previous.errorCode !== 'validation')) throw new Error('This transfer is awaiting server confirmation.');
        let total = 0;
        for (const line of lines) {
            const product = catalogue.find(row => String(row.variation_id) === String(line.variation_id) && String(row.product_id) === String(line.product_id));
            if (!product?.locations?.[values.location_id]) throw new Error('Prepare this product at the source location online.');
            const quantity = number(line.quantity), price = number(line.unit_price), unit = product.units?.[line.sub_unit_id || line.product_unit_id];
            if (!unit || !Number.isFinite(quantity) || quantity <= 0 || quantity > 999999999 || !Number.isFinite(price) || price < 0) throw new Error('Enter a valid quantity, unit and price.');
            if (!Number(unit.allow_decimal) && !Number.isInteger(quantity)) throw new Error('This unit requires a whole-number quantity.');
            const multiplier = Number(unit.multiplier || 1); line.base_unit_multiplier = multiplier; line.enable_stock = 1;
            needs.set(product.variation_id, (needs.get(product.variation_id) || 0) + quantity * multiplier);
            const reserved = pending.filter(item => item.id !== previous?.id && String(item.payload.form.location_id) === String(values.location_id)).reduce((sum, item) => sum + Object.values(item.payload.form.products).filter(row => String(row.variation_id) === String(line.variation_id)).reduce((n, row) => n + number(row.quantity) * Number(row.base_unit_multiplier || 1), 0), 0);
            if (values.status === 'completed' && needs.get(product.variation_id) + reserved > Number(product.locations[values.location_id].stock) + 0.000001) throw new Error('Downloaded source stock is insufficient, including other pending transfers.');
            display.push({ name: product.name + (product.type === 'variable' ? ' - ' + product.variation : '') + ' (' + product.sub_sku + ')', quantity, unit: unit.name || product.unit, subtotal: quantity * price }); total += quantity * price;
        }
        const shipping = number(values.shipping_charges || 0); if (!Number.isFinite(shipping) || shipping < 0) throw new Error('Enter valid shipping charges.');
        values.final_total = total + shipping; delete values._token;
        const payload = { entityId: previous?.payload.entityId || 'local-' + crypto.randomUUID(), form: values, display: { lines: display, shipping_charges: shipping,
            location_from: form.querySelector('[name="location_id"] option:checked')?.textContent || '', location_to: form.querySelector('[name="transfer_location_id"] option:checked')?.textContent || '' } };
        if (previous) { previous.payload = payload; previous.status = 'pending'; delete previous.error; delete previous.errorCode; await offlineStore.update(previous); return previous.id; }
        form.dataset.offlineOperation = await syncManager.enqueue('transfer.create', payload, String(values.location_id)); return form.dataset.offlineOperation;
    }
    async function remove(id) {
        const config = await cfg(), state = await data.state(), record = state.get(id);
        if (!config?.permissions.delete) throw new Error('You do not have permission to delete stock transfers.');
        if (!record) throw new Error('This transfer is unavailable.');
        if (!allowed(config, record.location_id, record.transfer_location_id)) throw new Error('Both transfer locations must be assigned to you.');
        const previous = state.operations.find(item => item.payload.entityId === String(id) || String(item.payload.targetId) === String(id));
        if (previous?.type === 'transfer.create') {
            if (previous.attempts && previous.errorCode !== 'validation') throw new Error('Confirm the previous save before deleting this transfer.');
            await offlineStore.update(previous, true); return;
        }
        if (previous) throw new Error('This transfer already has a pending operation.');
        return syncManager.enqueue('transfer.delete', { targetId: record.id, version: record.version }, String(record.location_id));
    }
    function kind(settings) {
        if (!page()) return null;
        const app = new URL(base), url = new URL(settings.url.startsWith('/') && !settings.url.startsWith(app.pathname) ? settings.url.slice(1) : settings.url, base);
        if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
        const path = url.pathname.slice(app.pathname.length), method = String(settings.type || settings.method || 'GET').toUpperCase();
        const match = path.match(/^stock-transfers\/(\d+|local-[a-f0-9-]+)$/);
        if (match && ['GET', 'DELETE'].includes(method)) return [method === 'DELETE' ? 'delete' : 'view', match[1]];
        if (path === 'stock-transfers' && method === 'GET') return ['table'];
        if (path === 'products/list' && method === 'GET') return ['products'];
        if (path === 'stock-adjustments/get_product_row' && method === 'POST') return ['row'];
        return null;
    }
    function actions(record, config) {
        const url = new URL('stock-transfers/' + record.id, base).href, escape = data.escape;
        return '<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-accent btn-modal" data-container=".view_modal" data-href="' + escape(url) + '"><i class="fa fa-eye"></i> View</button>' + (config.permissions.delete ? ' <button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-error delete_stock_transfer" data-href="' + escape(url) + '"><i class="fa fa-trash"></i> Delete</button>' : '');
    }
    async function read(type, settings) {
        const config = await cfg(); if (!config?.permissions.view) throw new Error('Prepare stock transfer access online first.');
        const params = offlinePos.parameters(settings);
        if (type[0] === 'delete') { await lock(() => remove(type[1])); return { success: true, msg: 'Stock transfer deletion saved on this device.' }; }
        const state = await data.state();
        if (type[0] === 'view') { const record = state.get(type[1]); if (record && !allowed(config, record.location_id, record.transfer_location_id)) throw new Error('Transfer locations are unavailable.'); return data.detail(record, config); }
        if (type[0] === 'products') {
            const catalogue = await products(); if (!catalogue.length) throw new Error('Stock transfer products are not downloaded yet. Prepare this page online first.');
            const term = (params.get('term') || '').toLowerCase(), source = params.get('location_id');
            return catalogue.filter(row => row.locations?.[source] && [row.name, row.variation, row.sub_sku].some(value => String(value || '').toLowerCase().includes(term))).slice(0, 50).map(row => ({ ...row, name: data.escape(row.name), variation: data.escape(row.variation), sub_sku: data.escape(row.sub_sku), qty_available: row.locations[source].stock }));
        }
        if (type[0] === 'row') {
            const product = (await products()).find(row => String(row.variation_id) === params.get('variation_id'));
            const row = product?.locations?.[params.get('location_id')]?.row; if (!row || !allowed(config, params.get('location_id'))) throw new Error('This product row is not prepared at the source location.');
            return row.replace(/987654321/g, () => String(Number(params.get('row_index')) || 0));
        }
        const rows = [...state.records.values()].filter(row => allowed(config, row.location_id, row.transfer_location_id));
        const term = (params.get('search[value]') || '').toLowerCase(), filtered = rows.filter(row => !term || [row.ref_no, row.location_from, row.location_to, row.additional_notes].some(value => String(value || '').toLowerCase().includes(term)));
        filtered.sort((a, b) => String(b.transaction_date).localeCompare(String(a.transaction_date)));
        const start = Number(params.get('start')) || 0, length = Number(params.get('length')) || 25;
        return { draw: Number(params.get('draw')) || 1, recordsTotal: rows.length, recordsFiltered: filtered.length, data: filtered.slice(start, length < 0 ? undefined : start + length).map(row => ({ ...row,
            transaction_date: data.escape(row.transaction_date), ref_no: data.escape(row.ref_no || 'Pending sync'), location_from: data.escape(row.location_from), location_to: data.escape(row.location_to), additional_notes: data.escape(row.additional_notes),
            final_total: config.viewPrices ? data.escape(row.final_total) : '-', shipping_charges: data.escape(row.shipping_charges), status: data.escape((row.pending ? 'Pending sync · ' : '') + (config.statuses[row.status === 'completed' ? 'final' : row.status] || row.status)),
            action: actions(row, config), DT_RowId: String(row.id), DT_RowAttr: { 'data-href': new URL('stock-transfers/' + row.id, base).href } })) };
    }
    function submit(event) {
        const form = event.target; if (form.id !== 'stock_transfer_form' || !page() || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return;
        form.dataset.offlineSaving = 'true'; lock(() => save(form)).then(() => { notify('Stock transfer saved on this device for synchronization.'); location.assign(new URL('stock-transfers', base).href); }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; form.querySelectorAll('button').forEach(button => button.removeAttribute('disabled')); });
    }
    document.addEventListener('submit', submit, true);
    if (window.jQuery) {
        jQuery(document).on('submit', '#stock_transfer_form', submit);
        jQuery.ajaxTransport('+*', settings => { const type = kind(settings); if (!type || (!local() && !type[1]?.startsWith('local-'))) return; let cancelled = false;
            return { send(headers, complete) { read(type, settings).then(result => { if (!cancelled) complete(200, 'OK', typeof result === 'string' ? { text: result } : { json: result }, 'Content-Type: ' + (typeof result === 'string' ? 'text/html' : 'application/json')); }).catch(error => { notify(error.message, true); if (!cancelled) complete(422, 'Offline validation', { json: { success: false, msg: error.message } }, 'Content-Type: application/json'); }); }, abort() { cancelled = true; } };
        });
        jQuery(async () => {
            if (page()?.kind !== 'view') return;
            try { const html = await read(['view', page().id], { url: location.href }); jQuery('.view_modal').html(html).modal('show').one('hidden.bs.modal', () => location.assign(new URL('stock-transfers', base).href)); } catch (error) { notify(error.message, true); }
        });
    }
    async function send(item, owner) {
        const payload = item.type === 'transfer.create' ? { form: item.payload.form } : { targetId: item.payload.targetId, version: item.payload.version };
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 25000); let response, result;
        try { response = await fetch(new URL('offline/stock-transfers/sync', base), { method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal: controller.signal,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) }); result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {}; } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), message: result.message || 'Transfer remains saved on this device.', errors: result.errors };
        if (!result.accepted || result.operationId !== item.id || !Number.isInteger(result.record?.id) || (item.type === 'transfer.delete' ? result.record.id !== item.payload.targetId || !result.record.deleted : !/^[a-f0-9]{64}$/.test(result.record.version || ''))) return { accepted: false, message: 'A matching stock transfer confirmation is required.' };
        await data.applyStock(result, owner);
        if (result.record.deleted) { await offlineStore.remove('transfer-records', String(result.record.id), owner.scope); await offlineStore.put('transfer-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope); }
        else await offlineStore.put('transfer-records', String(result.record.id), { record: result.record }, 'business', owner.scope);
        await offlineStore.put('transfer-results', item.id, { ...result, entityId: item.payload.entityId }, 'business', owner.scope); return result;
    }
    for (const type of ['transfer.create', 'transfer.delete']) syncManager.register(type, send);
    window.offlineStockTransfers = { save, remove, read, send, handlesForm: form => Boolean(page() && local() && form.id === 'stock_transfer_form'), canRead: settings => Boolean(kind(settings) && (local() || kind(settings)[1]?.startsWith('local-'))) };
})();

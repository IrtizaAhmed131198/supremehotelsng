/* Adapter for the existing direct draft and quotation forms; no new visible controls. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const editRecord = () => { const node = document.getElementById('offline_quotation_record'); return node ? JSON.parse(node.textContent) : null; };
    const quoteList = () => offlineDashboardPolicy.quotationListRoute(location.href, base);
    const quotation = () => offlineDashboardPolicy.quotationRoute(location.href, base) || Boolean(editRecord());
    const page = () => offlineDashboardPolicy.draftRoute(location.href, base) || quotation();
    const label = () => quotation() ? 'Quotation' : 'Draft';
    const listPage = () => offlineDashboardPolicy.draftListRoute(location.href, base) || quoteList();
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const editable = row => !row.attempts || row.errorCode === 'validation';
    async function config() {
        const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
        const node = document.getElementById('offline_draft_config');
        const current = node ? JSON.parse(node.textContent) : {};
        return { ...bundle?.drafts, ...current, ...((quotation() || quoteList()) ? bundle?.quotations || (current.quotationPermissions ? { permissions: current.quotationPermissions } : {}) : {}), bundle };
    }
    const notify = (message, failed = false) => window.toastr?.[failed ? 'error' : 'success'](message);
    const number = (value, cfg) => Number(String(value ?? 0).split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.'));
    let originalPage;
    async function capturePage() {
        if (!page() || document.documentElement.dataset.offlineProductPage === 'true') return;
        const node = document.getElementById('offline_draft_config'); if (!node || !JSON.parse(node.textContent).allowed) return;
        originalPage ||= offlinePosData.stripSecrets(document.documentElement.outerHTML.replace(/<html\b/i, '<html data-offline-product-page="true"').replace(/<meta\b(?=[^>]*name=["']csrf-token["'])[^>]*>/gi, tag => tag.replace(/content=["'][^"']*["']/i, 'content=""')));
        try {
            const owner = await offlineStore.identity(); const target = new URL(location.href); target.searchParams.delete('_'); target.searchParams.sort(); await offlineStore.put('draft-pages', target.href, { html: originalPage }, 'business', owner.scope);
            const current = editRecord();
            if (current && !(await offlineStore.pending()).some(row => String(row.payload.targetId) === String(current.id))) {
                const old = (await offlineStore.get('quotation-records', String(current.id)))?.data.record;
                await offlineStore.put('quotation-records', String(current.id), { record: { ...old, ...current, edit_html: originalPage } }, 'business', owner.scope);
            }
        } catch (error) { /* Session verification is required before caching. */ }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', capturePage, { once: true }); else capturePage();
    window.addEventListener('offline:connected', capturePage);
    async function save(form, serialized) {
        const cfg = await config(); if (!cfg?.allowed) throw new Error('Prepare this document screen online before saving offline.');
        if (form.dataset.offlineOperation && await offlineStore.get('draft-results', form.dataset.offlineOperation)) throw new Error('This document is already synchronized. Open a fresh form to create another.');
        const values = offlinePos.parse(serialized || new URLSearchParams(new FormData(form)).toString());
        if (form.id === 'edit_pos_sell_form' && !values.status) values.status = 'quotation';
        const record = editRecord() ? (await offlineQuotationsData.state()).get(editRecord().id) : null;
        if (editRecord() && (!record || record.sub_status !== 'quotation' || !cfg.permissions?.update)) throw new Error('This quotation is not available for offline editing.');
        if (record && String(record.location_id) !== String(values.location_id)) throw new Error('A quotation must keep its original location.');
        const status = quotation() ? 'quotation' : 'draft', operationType = quotation() ? (record && !String(record.id).startsWith('local-') ? 'quotation.update' : 'quotation.create') : 'draft.create';
        if (values.status !== status || (values.type && values.type !== 'sell')) throw new Error(quotation() ? 'This queue saves quotations only.' : 'This queue saves drafts only.');
        if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations.map(Number).includes(Number(values.location_id))) throw new Error('Select an assigned location.');
        for (const input of form.querySelectorAll('input[type=file]')) if (input.files?.length) throw new Error('Save attachments online. Your draft remains in the form.');
        const products = Object.values(values.products || {}); if (!products.length || products.length > 200) throw new Error('Add between 1 and 200 product rows.');
        if (!(await offlineStore.get('pos-customers', String(values.contact_id)))?.data.record && String(record?.contact_id) !== String(values.contact_id)) throw new Error('This customer is not downloaded.');
        for (const line of products) {
            const product = (await offlineStore.get('draft-products', line.variation_id + ':' + values.location_id))?.data.record;
            const existingLine = record?.lines?.some(old => String(old.id) === String(line.transaction_sell_lines_id) && String(old.product_id) === String(line.product_id) && String(old.variation_id) === String(line.variation_id));
            if ((!product || String(product.product_id) !== String(line.product_id)) && !existingLine) throw new Error('This location product is not downloaded.');
            if (!Number.isFinite(number(line.quantity, cfg)) || number(line.quantity, cfg) <= 0) throw new Error('Enter positive quantities.');
            for (const field of ['unit_price', 'unit_price_inc_tax', 'item_tax', 'line_discount_amount']) if (!Number.isFinite(number(line[field], cfg)) || number(line[field], cfg) < 0) throw new Error('Enter valid product amounts.');
        }
        if (!Number.isFinite(number(values.final_total, cfg)) || number(values.final_total, cfg) < 0) throw new Error('Recalculate the draft total.');
        for (const field of ['is_recurring', 'sales_order_ids', 'sub_type', 'rp_redeemed', 'rp_redeemed_amount']) if (values[field] && values[field] !== '0') throw new Error('This additional option requires an online save.');
        for (const payment of Object.values(values.payment || {})) {
            for (const secret of ['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name']) if (payment[secret]) throw new Error('Card credentials cannot be saved offline.');
        }
        delete values.payment;
        const customer = (await offlineStore.get('pos-customers', String(values.contact_id)))?.data.record || record?.customer;
        const owner = await offlineStore.identity();
        let date = values.transaction_date;
        if (window.moment && date) { const parsed = moment(date, [(window.moment_date_format || 'DD/MM/YYYY') + ' ' + (window.moment_time_format || 'HH:mm'), 'YYYY-MM-DD HH:mm:ss'], true); if (parsed.isValid()) date = parsed.format('YYYY-MM-DD HH:mm:ss'); }
        const display = { location_name: form.querySelector?.('[name="location_id"] option:checked')?.textContent || record?.location_name || '', contact_name: customer?.name || '', mobile: customer?.mobile || '', customer, date, created_by: record?.created_by || Number(owner.userId) };
        const editHtml = quotation() && form.cloneNode ? offlineSalesOrders.snapshot(form, cfg, record, originalPage || record?.edit_html || cfg.bundle?.pages?.['sells/create?status=quotation']) : undefined;
        const earlier = (await offlineStore.pending()).find(row => row.id === (form.dataset.offlineOperation || record?.pending_operation));
        if (earlier) {
            if (earlier.type !== operationType) throw new Error('The document type cannot change after saving offline.');
            if (!editable(earlier)) throw new Error('The previous save is awaiting confirmation.');
            earlier.payload.form = values; earlier.payload.display = display; earlier.payload.editHtml = editHtml; earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id;
        }
        const id = await syncManager.enqueue(operationType, { form: values, display, editHtml, ...(record ? { targetId: Number.isInteger(Number(record.id)) ? Number(record.id) : null, version: record.version, entityId: String(record.id) } : {}) }, String(values.location_id)); form.dataset.offlineOperation = id; return id;
    }
    function kind(settings) {
        if (listPage()) {
            const app = new URL(base), target = new URL(settings.url.startsWith('/') && !settings.url.startsWith(app.pathname) ? settings.url.slice(1) : settings.url, base);
            if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
            const path = target.pathname.slice(app.pathname.length), method = String(settings.type || settings.method || 'GET').toUpperCase(); let match;
            if (method === 'DELETE' && (match = path.match(/^pos\/(\d+|local-[a-f0-9-]+)$/))) return ['delete', match[1]];
            if (method !== 'GET') return null;
            if (path === 'sells/draft-dt') return ['table'];
            if ((match = path.match(/^sells\/convert-to-proforma\/(\d+|local-[a-f0-9-]+)$/))) return ['convert', match[1]];
            if ((match = path.match(/^sells\/(\d+|local-[a-f0-9-]+)$/))) return ['detail', match[1]];
            return null;
        }
        if (!page()) return null;
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) {
            const app = new URL(base), target = new URL(settings.url, base);
            if (editRecord() && target.origin === app.origin && target.pathname === new URL('pos/' + editRecord().id, base).pathname && ['POST', 'PUT', 'PATCH'].includes(String(settings.type || settings.method).toUpperCase())) return 'save';
            return null;
        }
        const target = new URL(settings.url, base), app = new URL(base); if (target.origin !== app.origin) return null;
        const path = target.pathname.startsWith(app.pathname) ? target.pathname.slice(app.pathname.length) : target.pathname.replace(/^\//, '');
        if (path === 'sells/pos/get-product-suggestion' || path.startsWith('sells/pos/get-featured-products/')) return 'suggestions';
        if (path === 'sells/pos/get-recent-transactions') return 'recent';
        if (path === 'products/list') return 'products'; if (path === 'contacts/customers') return 'customers';
        if (path.includes('get_product_row/')) return 'row'; if (path.startsWith('get-contact-due/')) return 'due';
        if (path === 'sells/pos/get-reward-details') return 'rewards';
        if (path === 'sells/pos/get-types-of-service-details') return 'service';
        return null;
    }
    async function read(type, settings) {
        const cfg = await config();
        if (Array.isArray(type)) return listRead(type, settings, cfg);
        if (type === 'save') {
            const form = document.getElementById('edit_pos_sell_form') || document.getElementById('edit_sell_form');
            await navigator.locks.request('innfusion-offline-sync', () => save(form, settings.data));
            return { success: true, receipt: { is_enabled: false }, msg: 'Quotation saved on this device.' };
        }
        if (!cfg?.allowed) throw new Error('Prepare this document page online first.');
        const p = offlinePos.parameters(settings);
        if (type === 'recent') return '';
        if (type === 'suggestions') { const locationId = p.get('location_id') || new URL(settings.url, base).pathname.split('get-featured-products/')[1]; let rows = (await offlineStore.list('draft-products')).map(row => row.data.record).filter(row => String(row.location_id) === String(locationId) && (!p.get('category_id') || String(row.category_id) === p.get('category_id')) && (!p.get('brand_id') || String(row.brand_id) === p.get('brand_id'))); const start = Math.max(0, Number(p.get('page') || 1) - 1) * 20; return rows.slice(start, start + 20).map(row => row.suggestion || '').join(''); }
        if (type === 'row') return offlinePos.productRow(settings.url, Object.fromEntries(p), { config: cfg, collection: 'draft-products' });
        if (type === 'due') return ''; if (type === 'rewards') return { points: 0 };
        if (type === 'service') { const service = cfg.services?.[p.get('location_id') + ':' + p.get('types_of_service_id')]; if (!service) throw new Error('Prepare this service online first.'); return service; }
        const rows = (await offlineStore.list(type === 'customers' ? 'pos-customers' : 'draft-products')).map(row => row.data.record);
        if (type === 'products' && !rows.some(row => String(row.location_id) === p.get('location_id'))) throw new Error(label() + ' products for this location are not downloaded yet. Open this page online and let product preparation finish. Your entry has not been cleared.');
        const term = (p.get(type === 'customers' ? 'q' : 'term') || '').toLowerCase();
        return rows.filter(row => (type === 'customers' || String(row.location_id) === p.get('location_id')) && [row.name, row.sub_sku, row.variation, row.mobile].some(value => String(value || '').toLowerCase().includes(term))).slice(0, 50).map(row => ({ ...row, name: offlinePosData.escape(row.name), text: offlinePosData.escape(row.text || row.name), variation: offlinePosData.escape(row.variation) }));
    }
    async function submit(event) {
        const form = event.target; if (!page() || !['add_sell_form', 'edit_sell_form', 'edit_pos_sell_form'].includes(form.id) || (!local() && !form.dataset.offlineOperation)) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return;
        if (window.jQuery && form.id !== 'edit_pos_sell_form' && !jQuery(form).valid()) return;
        form.dataset.offlineSaving = 'true';
        try { await navigator.locks.request('innfusion-offline-sync', () => save(form)); notify(label() + ' saved on this device. It will synchronize when connected.'); if (navigator.onLine && offlineApp.connected) await syncManager.syncAll(); }
        catch (error) { notify(error.message, true); }
        finally { delete form.dataset.offlineSaving; form.querySelectorAll('#submit-sell,#save-and-print').forEach(button => button.removeAttribute('disabled')); }
    }
    document.addEventListener('submit', submit, true);
    if (window.jQuery) {
        jQuery(document).on('submit', 'form#add_sell_form,form#edit_sell_form,form#edit_pos_sell_form', submit);
        jQuery.ajaxTransport('+*', settings => {
            const type = kind(settings); if (!type || !local()) return; let cancelled = false;
            return { send(headers, complete) { read(type, settings).then(value => { if (!cancelled) complete(200, 'OK', typeof value === 'string' ? { text: value } : { json: value }, 'Content-Type: ' + (typeof value === 'string' ? 'text/html' : 'application/json')); }).catch(error => { notify(error.message, true); if (!cancelled) complete(422, 'Offline validation', { json: { success: false, msg: error.message } }, 'Content-Type: application/json'); }); }, abort() { cancelled = true; } };
        });
    }
    async function state() {
        if (quoteList()) return (await offlineQuotationsData.state()).records;
        const records = new Map((await offlineStore.list('draft-records')).map(row => [String(row.data.record.id), row.data.record]));
        for (const row of await offlineStore.list('draft-deletions')) records.delete(String(row.data.id));
        for (const item of await offlineStore.pending()) {
            if (item.type === 'draft.delete') records.delete(String(item.payload.targetId));
            if (item.type !== 'draft.create' || await offlineStore.get('draft-results', item.id)) continue;
            const form = item.payload.form, id = 'local-' + item.id;
            let date = form.transaction_date || new Date(item.createdAt || Date.now()).toISOString();
            if (window.moment && form.transaction_date) {
                const parsed = moment(form.transaction_date, [(window.moment_date_format || 'DD/MM/YYYY') + ' ' + (window.moment_time_format || 'HH:mm'), window.moment_date_format || 'DD/MM/YYYY', 'YYYY-MM-DD HH:mm:ss', moment.ISO_8601], true);
                if (parsed.isValid()) date = parsed.format('YYYY-MM-DD HH:mm:ss');
            }
            records.set(id, { ...form, ...item.payload.display, id, form, status: 'draft', pending_operation: item.id, total_items: Object.keys(form.products || {}).length, invoice_no: form.invoice_no || '', transaction_date: date });
        }
        return records;
    }
    async function remove(id) {
        if (quoteList()) return action(id, 'delete');
        const cfg = await config(); if (!cfg.permissions?.view || !cfg.permissions?.delete) throw new Error('Draft delete permission is required.');
        const record = (await state()).get(String(id)); if (!record) throw new Error('This draft is not downloaded.');
        const previous = (await offlineStore.pending()).find(row => row.id === record.pending_operation);
        if (previous) {
            if (!editable(previous)) throw new Error('This draft is awaiting server confirmation.');
            await offlineStore.update(previous, true); return;
        }
        if (!Number.isInteger(Number(id)) || !/^[a-f0-9]{64}$/.test(record.version || '')) throw new Error('Synchronize this draft before deleting.');
        await syncManager.enqueue('draft.delete', { targetId: Number(id), version: record.version }, String(record.location_id));
    }
    async function action(id, name) {
        const cfg = await config();
        if (!cfg.permissions?.view || !cfg.permissions?.[name]) throw new Error('Quotation ' + name + ' permission is required.');
        const record = (await offlineQuotationsData.state()).get(id);
        if (!record || record.sub_status !== 'quotation') throw new Error('This quotation is not available.');
        const previous = (await offlineStore.pending()).find(row => row.id === record.pending_operation);
        if (previous) {
            if (!editable(previous)) throw new Error('This quotation is awaiting server confirmation.');
            if (name === 'delete') {
                if (previous.type === 'quotation.create') { await offlineStore.update(previous, true); return; }
                previous.type = 'quotation.delete'; previous.payload = { targetId: previous.payload.targetId, version: previous.payload.version };
            } else previous.payload.convertToProforma = true;
            previous.status = 'pending'; delete previous.error; delete previous.errorCode; delete previous.errors;
            await offlineStore.update(previous); return previous.id;
        }
        if (!Number.isInteger(Number(record.id)) || !/^[a-f0-9]{64}$/.test(record.version || '')) throw new Error('Synchronize this quotation first.');
        return syncManager.enqueue('quotation.' + name, { targetId: Number(record.id), version: record.version }, String(record.location_id));
    }
    async function listRead(type, settings, cfg) {
        if (!cfg.permissions?.view) throw new Error('Prepare the draft list online with draft view permission.');
        if (type[0] === 'delete' || type[0] === 'convert') { await navigator.locks.request('innfusion-offline-sync', () => type[0] === 'delete' ? remove(type[1]) : action(type[1], 'convert')); if (navigator.onLine && offlineApp.connected) syncManager.syncAll().catch(error => notify(error.message, true)); return { success: true, msg: 'Document action saved on this device.' }; }
        const records = await state();
        if (type[0] === 'detail') return offlineSalesOrders.detail(records.get(type[1]), cfg, 'draft-products');
        const p = offlinePos.parameters(settings), term = (p.get('search[value]') || '').toLowerCase();
        const rows = [...records.values()].filter(row => (!quoteList() || row.sub_status === 'quotation') && (cfg.allowedLocations === 'all' || cfg.allowedLocations?.map(Number).includes(Number(row.location_id))));
        let filtered = rows.filter(row => ['location_id', 'customer_id', 'created_by'].every(field => !p.get(field) || String(row[field === 'customer_id' ? 'contact_id' : field]) === p.get(field)) && (!p.get('start_date') || String(row.transaction_date).slice(0, 10) >= p.get('start_date')) && (!p.get('end_date') || String(row.transaction_date).slice(0, 10) <= p.get('end_date')) && [row.invoice_no, row.contact_name, row.mobile, row.location_name, row.added_by].some(value => String(value || '').toLowerCase().includes(term)));
        const column = ['transaction_date', 'invoice_no', 'contact_name', 'mobile', 'location_name', 'total_items', 'added_by'][Number(p.get('order[0][column]') || 0)] || 'transaction_date', direction = p.get('order[0][dir]') === 'asc' ? 1 : -1;
        filtered.sort((a, b) => String(a[column] ?? '').localeCompare(String(b[column] ?? ''), undefined, { numeric: true }) * direction);
        const count = filtered.length, start = Math.max(0, Number(p.get('start')) || 0), length = Number(p.get('length') || 10), escape = offlinePosData.escape;
        filtered = length === -1 ? filtered.slice(start) : filtered.slice(start, start + Math.max(0, length));
        return { draw: Number(p.get('draw') || 0), recordsTotal: rows.length, recordsFiltered: count, data: filtered.map(row => ({ transaction_date: escape(window.moment ? moment(row.transaction_date).format(window.moment_date_format || 'DD/MM/YYYY') : row.transaction_date), invoice_no: escape(row.invoice_no), conatct_name: escape(row.contact_name), mobile: escape(row.mobile), business_location: escape(row.location_name), total_items: escape(row.total_items), added_by: escape(row.added_by), action: row.action || cfg.actions?.replace(/__SO_ID__/g, escape(row.id)) || '' })) };
    }
    async function send(item, owner) {
        const isQuote = item.type.startsWith('quotation.'), actionName = item.type.split('.')[1], payload = item.payload;
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 25000); let response, result;
        try { response = await fetch(new URL('offline/drafts/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...(actionName !== 'create' ? { targetId: payload.targetId, version: payload.version } : {}), ...(['create', 'update'].includes(actionName) ? { form: payload.form } : {}), ...(payload.convertToProforma ? { convertToProforma: true } : {}) }) }); result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {}; } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again. Your document remains saved.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors, message: result.message || 'Document sync failed. Your entry remains on this device.' };
        const expectedStatus = actionName === 'convert' || payload.convertToProforma ? 'proforma' : 'quotation';
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id < 1 || (payload.targetId && result.record.id !== payload.targetId) || (actionName === 'delete' ? result.record.deleted !== true : result.record.status !== 'draft' || !/^[a-f0-9]{64}$/.test(result.record.version || '') || (isQuote ? result.record.sub_status !== expectedStatus || (expectedStatus === 'quotation' && !Number(result.record.is_quotation)) : result.record.sub_status === 'quotation'))) return { accepted: false, message: 'A matching document confirmation is required.' };
        const collection = isQuote ? 'quotation-records' : 'draft-records';
        if (actionName === 'delete') {
            await offlineStore.put(isQuote ? 'quotation-deletions' : 'draft-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope);
            await offlineStore.remove(collection, String(result.record.id), owner.scope);
        } else {
            const old = (await offlineStore.get(collection, String(result.record.id)))?.data.record || {};
            const fallback = payload.editHtml || old.edit_html;
            const form = payload.form ? offlinePosData.confirmedForm(payload.form, result.record, await config()) : undefined;
            await offlineStore.put(collection, String(result.record.id), { record: { ...old, ...payload.display, ...result.record, edit_html: result.record.edit_html || fallback, form: result.record.edit_html ? undefined : form } }, 'business', owner.scope);
        }
        await offlineStore.put('draft-results', item.id, result, 'business', owner.scope); return result;
    }
    for (const type of ['draft.create', 'draft.delete', 'quotation.create', 'quotation.update', 'quotation.delete', 'quotation.convert']) syncManager.register(type, send);
    window.offlineDrafts = { save, read, state, remove, action, onPage: page, productRow: async (path, params) => offlinePos.productRow(path, params, { config: await config(), collection: 'draft-products' }), handlesForm: form => Boolean(page() && (local() || form.dataset.offlineOperation) && ['add_sell_form', 'edit_sell_form', 'edit_pos_sell_form'].includes(form.id)), canRead: settings => Boolean(local() && kind(settings)) };
})();

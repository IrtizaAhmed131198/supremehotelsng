/* Existing Sales Order screens, controls and native markup; scoped durable offline CRUD. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href, data = offlineSalesOrdersData, escape = offlinePosData.escape;
    const page = () => document.getElementById('offline_quotation_record') ? null : offlineDashboardPolicy.salesOrderRoute(location.href, base);
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const notify = (message, error = false) => window.toastr?.[error ? 'error' : 'success'](message);
    const editable = item => !item.attempts || ['validation', 'dependency'].includes(item.errorCode);
    const url = value => { const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base); };
    const params = settings => offlinePos.parameters(settings);
    const number = (value, cfg) => Number(String(value ?? 0).split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.'));
    const lock = work => { if (!navigator.locks) throw new Error('Safe offline saving requires browser locks.'); return navigator.locks.request('innfusion-offline-sync', work); };
    let original, seeded = false;
    function capture() {
        if (!page()) return;
        original = offlinePosData.stripSecrets(document.documentElement.outerHTML.replace(/<html\b/i, '<html data-offline-product-page="true"'));
        seed().catch(error => notify(error.message, true));
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', capture, { once: true }); else capture();
    async function config() {
        const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
        const element = document.getElementById('offline_sales_order_config'), current = element ? JSON.parse(element.textContent) : {};
        return { ...bundle?.salesOrders, ...current, permissions: current.salesOrderPermissions || bundle?.salesOrders?.permissions || {}, bundle };
    }
    async function seed() {
        if (seeded) return;
        const node = document.getElementById('offline_sales_order_record'); if (!node || !original) return;
        seeded = true;
        const record = JSON.parse(node.textContent), old = (await offlineStore.get('sales-order-records', String(record.id)))?.data.record;
        if ((await data.state()).operations.some(row => String(row.payload.targetId) === String(record.id))) return;
        await offlineStore.put('sales-order-records', String(record.id), { record: { ...old, ...record, edit_html: original } }, 'business');
    }
    function snapshot(form, cfg, record, sourceHtml) {
        const source = sourceHtml || original || record?.edit_html || cfg.bundle?.pages?.['sells/create?sale_type=sales_order'];
        if (!source) throw new Error('Prepare the Sales Order form online before saving offline.');
        const clone = form.cloneNode(true), fields = form.querySelectorAll('input,select,textarea'), copies = clone.querySelectorAll('input,select,textarea');
        clone.removeAttribute('data-offline-operation'); clone.removeAttribute('data-offline-saving');
        fields.forEach((field, i) => {
            const copy = copies[i];
            if (field.tagName === 'SELECT') [...copy.options].forEach((option, n) => { if (field.options[n].selected) option.setAttribute('selected', 'selected'); else option.removeAttribute('selected'); });
            else if (field.tagName === 'TEXTAREA') copy.textContent = field.value;
            else { copy.setAttribute('value', field.type === 'file' || field.type === 'password' || field.name === '_token' ? '' : field.value); if (field.checked) copy.setAttribute('checked', 'checked'); else copy.removeAttribute('checked'); }
        });
        clone.querySelectorAll('.select2-container,.bootstrap-datetimepicker-widget,.ui-autocomplete').forEach(node => node.remove());
        clone.querySelectorAll('select').forEach(node => { node.classList.remove('select2-hidden-accessible'); for (const name of ['data-select2-id', 'aria-hidden', 'tabindex']) node.removeAttribute(name); });
        clone.querySelectorAll('button').forEach(node => node.removeAttribute('disabled'));
        clone.querySelectorAll('[data-select2-id]').forEach(node => node.removeAttribute('data-select2-id'));
        return offlinePosData.stripSecrets(source.replace(/<form\b(?=[^>]*\bid=["'](?:(?:add|edit)_sell_form|edit_pos_sell_form)["'])[^>]*>[\s\S]*?<\/form>/i, () => clone.outerHTML));
    }
    async function save(form, entityId) {
        const cfg = await config(); await seed(); const current = await data.state(), record = entityId ? current.get(entityId) : null;
        const previous = current.operations.findLast(row => row.payload.entityId === String(entityId) || (record && String(row.payload.targetId) === String(record.id)));
        if (!cfg.permissions[record && !String(record.id).startsWith('local-') ? 'update' : 'create']) throw new Error('You do not have permission to save this sales order.');
        if (entityId && !record) throw new Error('This sales order is not downloaded.');
        if (record?.invoiced > 0) throw new Error('This order has linked sales. Review it online.');
        const node = document.getElementById('offline_sales_order_record'), opened = node ? JSON.parse(node.textContent) : null;
        if (record && opened && !record.pending_operation && opened.version !== record.version) throw new Error('This order changed after this form opened. Reload before saving.');
        const values = offlinePos.parse(new URLSearchParams(new FormData(form)).toString());
        if (!values.type && document.getElementById('sale_type')?.value === 'sales_order') values.type = 'sales_order';
        for (const field of form.querySelectorAll('input[type="file"]')) if (field.files?.length) throw new Error('Save attachments online; the order form has been retained.');
        const products = Object.values(values.products || {});
        if (values.type !== 'sales_order' || !['ordered', 'partial', 'completed'].includes(values.status) || !products.length || products.length > 200) throw new Error('Add products and select a valid sales order status.');
        if (!record && values.status !== 'ordered') throw new Error('New orders must start as ordered.');
        if (record && String(record.location_id) !== String(values.location_id)) throw new Error('An order must keep its original location.');
        if (record && record.status !== values.status) throw new Error('Use the existing order-status action to change status.');
        if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(values.location_id))) throw new Error('Select an assigned location.');
        let customer = (await offlineStore.get('pos-customers', String(values.contact_id)))?.data.record;
        if (!customer && cfg.defaultCustomer && String(cfg.defaultCustomer.id) === String(values.contact_id)) customer = cfg.defaultCustomer;
        if (!customer && record && String(record.contact_id) === String(values.contact_id)) customer = record.customer;
        if (!customer) throw new Error('This customer is not downloaded. Prepare Sales Order data online first.');
        for (const line of products) {
            const product = (await offlineStore.get('sales-order-products', line.variation_id + ':' + values.location_id))?.data.record;
            if (!product || String(product.product_id) !== String(line.product_id)) throw new Error('A selected product is not downloaded at this location.');
            if (!Number.isFinite(number(line.quantity, cfg)) || number(line.quantity, cfg) <= 0 || number(line.quantity, cfg) > 999999999) throw new Error('Enter valid positive quantities.');
            for (const name of ['unit_price', 'unit_price_inc_tax', 'item_tax', 'line_discount_amount']) if (!Number.isFinite(number(line[name], cfg)) || number(line[name], cfg) < 0) throw new Error('Enter valid product amounts.');
        }
        for (const field of ['is_recurring', 'sales_order_ids', 'sub_type', 'rp_redeemed', 'rp_redeemed_amount']) if (values[field] && values[field] !== '0') throw new Error('This additional sale option requires an online save.');
        for (const payment of Object.values(values.payment || {})) {
            if (number(payment.amount, cfg) !== 0) throw new Error('Sales orders do not record payments.');
            for (const secret of ['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name']) if (payment[secret]) throw new Error('Card credentials cannot be saved offline.');
        }
        delete values.payment;
        if (!Number.isFinite(number(values.final_total, cfg)) || number(values.final_total, cfg) < 0) throw new Error('Recalculate the order total.');
        entityId = previous?.payload.entityId || String(record?.id || form.dataset.offlineEntity || 'local-' + crypto.randomUUID()); form.dataset.offlineEntity = entityId;
        const payload = { entityId, targetId: Number.isInteger(record?.id) ? record.id : null, version: record?.version || null, form: values,
            editHtml: snapshot(form, cfg, record), display: { contact_name: customer.name || customer.text, customer, location_name: document.querySelector('#select_location_id option:checked')?.textContent || record?.location_name || '', remaining: products.reduce((sum, line) => sum + number(line.quantity, cfg), 0) } };
        if (previous) {
            if (!['salesOrder.create', 'salesOrder.update'].includes(previous.type) || !editable(previous)) throw new Error('The previous order action is awaiting confirmation.');
            previous.payload = { ...payload, targetId: previous.payload.targetId, version: previous.payload.version }; previous.status = 'pending'; delete previous.error; delete previous.errorCode; delete previous.errors;
            await offlineStore.update(previous); return previous.id;
        }
        return syncManager.enqueue(record ? 'salesOrder.update' : 'salesOrder.create', payload, String(values.location_id));
    }
    async function action(id, name, form = {}) {
        const cfg = await config(), current = await data.state(), record = current.get(id);
        if (!cfg.permissions[name]) throw new Error('Your sales order permission does not allow this action.');
        if (!record) throw new Error('This sales order is not downloaded.');
        if (name === 'delete' && record.invoiced > 0) throw new Error('An invoiced order must be reviewed online.');
        if (name === 'status' && !Object.hasOwn(cfg.statuses || {}, form.status)) throw new Error('Select a valid order status.');
        const previous = current.operations.findLast(row => row.payload.entityId === String(id) || String(row.payload.targetId) === String(record.id));
        if (previous && !editable(previous)) throw new Error('The previous order action is awaiting confirmation.');
        if (previous?.type === 'salesOrder.create' && name === 'delete') { await offlineStore.update(previous, true); return; }
        if (previous?.type === 'salesOrder.create' && name === 'status') throw new Error('Synchronize the new order before changing its status.');
        if (previous && name === 'status' && previous.type !== 'salesOrder.status') throw new Error('Synchronize the order edit before changing status.');
        const payload = { entityId: previous?.payload.entityId || String(id), targetId: record.id, version: previous?.payload.version || record.version, form };
        if (previous) { previous.type = 'salesOrder.' + name; previous.payload = payload; previous.status = 'pending'; delete previous.error; delete previous.errorCode; await offlineStore.update(previous); return previous.id; }
        return syncManager.enqueue('salesOrder.' + name, payload, String(record.location_id));
    }
    function kind(settings) {
        if (!page()) return null;
        const target = url(settings.url), app = new URL(base); if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const path = target.pathname.slice(app.pathname.length), method = String(settings.type || settings.method || 'GET').toUpperCase();
        let match;
        if (method === 'DELETE' && (match = path.match(/^pos\/([\w-]+)$/))) return ['delete', match[1]];
        if (['PUT', 'POST'].includes(method) && (match = path.match(/^update-sales-orders\/([\w-]+)\/status$/))) return ['status', match[1]];
        if (!['GET', 'HEAD'].includes(method)) return null;
        if (path === 'sells' && params(settings).get('sale_type') === 'sales_order') return ['table'];
        if ((match = path.match(/^sells\/([\w-]+)$/))) return ['detail', match[1]];
        if ((match = path.match(/^edit-sales-orders\/([\w-]+)\/status$/))) return ['status-form', match[1]];
        if (path === 'products/list') return ['products'];
        if (path === 'contacts/customers') return ['customers'];
        if (path.startsWith('get-contact-due/')) return ['due', path.split('/')[1]];
        if (path.includes('get_product_row/')) return ['row'];
        if (path === 'sells/pos/get-types-of-service-details') return ['service'];
        if (path === 'sales/validate-referral-code') return ['referral'];
        if (path === 'sells/pos/get-reward-details') return ['rewards'];
        return null;
    }
    async function detail(record, cfg, collection = 'sales-order-products') {
        if (!record) throw new Error('This order is not downloaded.');
        const html = (record.detail_html || cfg.detail)?.replace(/__SO_ID__/g, escape(record.id)); if (!html) throw new Error('The order view has not been prepared.');
        if (!record.pending_operation && !record.form) return html;
        const dom = new DOMParser().parseFromString(html, 'text/html'), values = { ...record, ...record.form, status_label: cfg.statuses?.[record.status] || record.status, shipping_status_label: cfg.shippingStatuses?.[record.shipping_status] || '' };
        if (record.form?.products) {
            values.total_before_tax = Object.values(record.form.products).reduce((sum, line) => sum + number(line.quantity, cfg) * number(line.unit_price_inc_tax, cfg), 0);
            const discount = record.form.discount_type === 'percentage' ? values.total_before_tax * number(record.form.discount_amount, cfg) / 100 : number(record.form.discount_amount, cfg);
            values.order_tax = (values.total_before_tax - discount) * Number(cfg.taxes?.[record.form.tax_rate_id] || 0) / 100;
            values.additional_notes = record.form.sale_note || '--';
        }
        for (const field of dom.querySelectorAll('[data-offline-so]')) if (Object.hasOwn(values, field.dataset.offlineSo)) field.textContent = values[field.dataset.offlineSo] ?? '--';
        if (window.moment && record.transaction_date) for (const field of dom.querySelectorAll('[data-offline-so="transaction_date"]')) field.textContent = moment(record.transaction_date).format(window.moment_date_format || 'DD/MM/YYYY');
        const table = dom.querySelector('[data-offline-so-lines]');
        if (table && record.form?.products) {
            const header = table.querySelector('tr').cloneNode(true); table.replaceChildren(header); let index = 0;
            for (const line of Object.values(record.form.products)) {
                const product = (await offlineStore.get(collection, line.variation_id + ':' + record.location_id))?.data.record || record.line_views?.[line.transaction_sell_lines_id];
                if (!product?.detail_row) throw new Error('The order product view has not been prepared.');
                const row = document.createElement('tbody'); row.innerHTML = product.detail_row;
                const quantity = number(line.quantity, cfg), price = number(line.unit_price, cfg), discount = number(line.line_discount_amount, cfg);
                const calculated = { ...line, index: ++index, remaining: quantity, subtotal: quantity * number(line.unit_price_inc_tax, cfg), unit_price_before_discount: price,
                    discount: line.line_discount_type === 'percentage' ? price * discount / 100 : discount };
                for (const node of row.querySelectorAll('[data-offline-so-line]')) if (Object.hasOwn(calculated, node.dataset.offlineSoLine)) node.textContent = calculated[node.dataset.offlineSoLine];
                table.append(...row.children);
            }
        }
        return dom.body.innerHTML;
    }
    async function read(type, settings) {
        const cfg = await config(), p = params(settings);
        if (type[0] === 'delete' || type[0] === 'status') { await lock(() => action(type[1], type[0], type[0] === 'status' ? offlinePos.parse(settings.data) : {})); return { success: true, msg: 'Sales order action saved on this device.' }; }
        if (type[0] === 'detail') return detail((await data.state()).get(type[1]), cfg);
        if (type[0] === 'status-form') {
            const record = (await data.state()).get(type[1]); if (!cfg.permissions.status || !record?.status_html) throw new Error('This status form is not prepared. Synchronize new orders first.');
            return offlineWorkspaceRender.fill(record.status_html, { status: record.status });
        }
        if (type[0] === 'customers') return (await offlineStore.list('pos-customers')).map(row => row.data.record).filter(row => [row.name, row.text, row.mobile].some(value => String(value || '').toLowerCase().includes((p.get('q') || '').toLowerCase()))).slice(0, 50).map(row => ({ ...row, text: escape(row.text || row.name), ...(cfg.groups?.[row.customer_group_id] || {}), discount_percent: cfg.groups?.[row.customer_group_id]?.amount || 0 }));
        if (type[0] === 'due') return (await offlineStore.get('pos-customers', type[1]))?.data.record.due || '';
        if (type[0] === 'service') { const value = cfg.services?.[p.get('location_id') + ':' + p.get('types_of_service_id')]; if (!value) throw new Error('Prepare this service online first.'); return value; }
        if (type[0] === 'rewards') return { points: 0 };
        if (type[0] === 'referral') {
            const clean = value => String(value || '').toUpperCase().replace(/[ :\-]/g, ''), code = clean(p.get('code'));
            const person = code && cfg.referrals?.find(row => clean(row.code) === code || clean(row.code) === 'REF' + code);
            return person ? { is_valid: true, user_id: person.id, name: person.name, referral_code: person.code, msg: escape('Staff Verified: ' + person.name + ' (' + person.code + ')') } : { is_valid: false, msg: 'This referral code is not downloaded. Verify it online.' };
        }
        if (type[0] === 'products') {
            const term = (p.get('term') || '').toLowerCase();
            return (await offlineStore.list('sales-order-products')).map(row => row.data.record).filter(row => String(row.location_id) === p.get('location_id') && [row.name, row.sub_sku, row.variation].some(value => String(value || '').toLowerCase().includes(term))).slice(0, 50).map(row => ({ ...row, name: escape(row.name), product_id: row.product_id, variation_id: row.variation_id, selling_price: row.selling_price }));
        }
        if (type[0] === 'row') return offlinePos.productRow(settings.url, Object.fromEntries(p), { config: cfg, collection: 'sales-order-products' });
        if (!cfg.permissions.view) throw new Error('You do not have permission to view sales orders.');
        const records = [...(await data.state()).records.values()], term = (p.get('search[value]') || '').toLowerCase();
        let filtered = records.filter(row => (!p.get('location_id') || String(row.location_id) === p.get('location_id')) && (!p.get('customer_id') || String(row.contact_id) === p.get('customer_id')) && (!p.get('status') || row.status === p.get('status')) && (!p.get('shipping_status') || row.shipping_status === p.get('shipping_status')) && (!p.get('created_by') || String(row.created_by) === p.get('created_by')) && (!p.get('start_date') || String(row.transaction_date).slice(0, 10) >= p.get('start_date')) && (!p.get('end_date') || String(row.transaction_date).slice(0, 10) <= p.get('end_date')) && [row.invoice_no, row.contact_name, row.mobile, row.location_name].some(value => String(value || '').toLowerCase().includes(term)));
        const columns = ['action', 'transaction_date', 'invoice_no', 'contact_name', 'mobile', 'location_name', 'status', 'shipping_status', 'remaining', 'created_by'], column = columns[Number(p.get('order[0][column]') || 1)] || 'transaction_date', direction = p.get('order[0][dir]') === 'asc' ? 1 : -1;
        filtered.sort((a, b) => String(a[column] ?? '').localeCompare(String(b[column] ?? ''), undefined, { numeric: true }) * direction);
        const start = Math.max(0, Number(p.get('start')) || 0), length = Number(p.get('length') || 10);
        return { draw: Number(p.get('draw') || 0), recordsTotal: records.length, recordsFiltered: filtered.length, data: (length === -1 ? filtered.slice(start) : filtered.slice(start, start + length)).map(row => ({
            DT_RowAttr: { 'data-href': cfg.rowView ? new URL('sells/' + row.id, base).href : '' },
            action: row.action || cfg.actions?.replace(/__SO_ID__/g, escape(row.id)) || '', transaction_date: escape(window.moment ? moment(row.transaction_date).format(window.moment_date_format || 'DD/MM/YYYY') : row.transaction_date), invoice_no: escape(row.invoice_no),
            conatct_name: escape(row.contact_name), mobile: escape(row.mobile), business_location: escape(row.location_name), shipping_status: escape(cfg.shippingStatuses?.[row.shipping_status] || row.shipping_status || ''), so_qty_remaining: escape(row.remaining || 0), added_by: escape(row.added_by || ''),
            status: cfg.permissions.status && !String(row.id).startsWith('local-') ? '<span class="edit-so-status label ' + escape(cfg.statusClasses?.[row.status]?.class || 'bg-gray') + '" data-href="' + escape(new URL('edit-sales-orders/' + row.id + '/status', base).href) + '">' + escape(cfg.statuses?.[row.status] || row.status) + '</span>' : '<span class="label ' + escape(cfg.statusClasses?.[row.status]?.class || 'bg-gray') + '">' + escape(cfg.statuses?.[row.status] || row.status) + '</span>'
        })) };
    }
    function submit(event) {
        const form = event.target;
        if (!page() || !['add_sell_form', 'edit_sell_form'].includes(form.id) || (!local() && document.documentElement.dataset.offlineProductPage !== 'true' && !page().id?.startsWith('local-') && !form.dataset.offlineEntity)) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return;
        if (window.jQuery && !jQuery(form).valid()) return;
        form.dataset.offlineSaving = 'true';
        lock(() => save(form, page().id || form.dataset.offlineEntity)).then(() => { notify('Sales order saved on this device for synchronization.'); if (offlineApp.connected && navigator.onLine) syncManager.syncAll().catch(error => notify(error.message, true)); location.assign(new URL('sales-order', base).href); }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; form.querySelectorAll('#submit-sell,#save-and-print').forEach(button => button.removeAttribute('disabled')); });
    }
    document.addEventListener('submit', submit, true);
    // Native direct-sale scripts submit through jQuery, whose synthetic submit does not emit a DOM event.
    if (window.jQuery) jQuery(document).on('submit', 'form#add_sell_form,form#edit_sell_form', submit);
    if (window.jQuery) jQuery.ajaxTransport('+*', settings => {
        const type = kind(settings); if (!type || (!local() && !type[1]?.startsWith('local-'))) return; let cancelled = false;
        return { send(headers, complete) { read(type, settings).then(result => { if (!cancelled) complete(200, 'OK', typeof result === 'string' ? { text: result } : { json: result }, 'Content-Type: ' + (typeof result === 'string' ? 'text/html' : 'application/json')); }).catch(error => { notify(error.message, true); if (!cancelled) complete(422, 'Offline validation', { json: { success: false, msg: error.message } }, 'Content-Type: application/json'); }); }, abort() { cancelled = true; } };
    });
    async function send(item, owner) {
        const { entityId, display, editHtml, ...payload } = structuredClone(item.payload);
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 25000); let response, result;
        try {
            response = await fetch(new URL('offline/sales-order/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
            result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors, message: result.message || 'Order synchronization failed. The order remains saved.' };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id <= 0 || (payload.targetId && result.record.id !== payload.targetId) || (item.type === 'salesOrder.delete' ? result.record.deleted !== true : !/^[a-f0-9]{64}$/.test(result.record.version || ''))) return { accepted: false, message: 'A matching order confirmation is required.' };
        const old = (await offlineStore.get('sales-order-records', String(result.record.id)))?.data.record || {};
        if (result.record.deleted) { await offlineStore.remove('sales-order-records', String(result.record.id), owner.scope); await offlineStore.put('sales-order-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope); }
        else {
            const form = item.type === 'salesOrder.status' ? { ...old.form, ...payload.form } : offlinePosData.confirmedForm(payload.form, result.record, await config());
            await offlineStore.put('sales-order-records', String(result.record.id), { record: { ...old, ...display, ...result.record, form, edit_html: editHtml || old.edit_html } }, 'business', owner.scope);
        }
        await offlineStore.put('sales-order-results', item.id, { entityId, record: result.record }, 'business', owner.scope); return result;
    }
    for (const name of ['create', 'update', 'delete', 'status']) syncManager.register('salesOrder.' + name, send);
    window.offlineSalesOrders = { save, action, read, send, detail, snapshot, handlesForm: form => Boolean(page() && (local() || document.documentElement.dataset.offlineProductPage === 'true' || page().id?.startsWith('local-')) && ['add_sell_form', 'edit_sell_form', 'update_so_status_form'].includes(form.id)), canRead: settings => Boolean(kind(settings) && local()) };
})();

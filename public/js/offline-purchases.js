/* Native purchase forms, scoped IndexedDB storage and confirmed server replay. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const page = () => offlineDashboardPolicy.purchaseRoute(location.href, base);
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const formIds = ['add_purchase_form', 'add_purchase_requisition_form'];
    const notify = (message, error = false) => window.toastr?.[error ? 'error' : 'success'](message);
    const config = async () => (await offlineStore.get('workspace', 'templates'))?.data;
    const records = async collection => (await offlineStore.list(collection)).map(row => row.data.record);
    const productRecord = async id => (await offlineStore.get(String(id).startsWith('local-') ? 'purchase-local-products' : 'purchase-products', String(id)))?.data.record;
    async function addQuickProduct(operationId) {
        if (!page()) return;
        const item = (await offlineStore.pending()).find(row => row.id === operationId && row.type === 'product.create');
        if (!item) return;
        const bundle = await config(), values = item.payload, template = bundle?.purchaseQuickRows?.[values.unit_id];
        if (!template) throw new Error('Inventory is saved locally. Reload online to prepare the purchase inventory rows.');
        const id = 'local-' + operationId, locations = {};
        const number = value => {
            const decimal = bundle.purchaseCurrency?.decimal || bundle.settings?.decimal || '.';
            return Number(value || 0).toFixed(6).replace('.', decimal);
        };
        for (const [kind, source] of Object.entries(template)) {
            const html = source.replace(/__PURCHASE_PRODUCT__|__PURCHASE_VARIATION__|__PURCHASE_NAME__|__PURCHASE_SKU__/g, marker => escape({ __PURCHASE_PRODUCT__: id, __PURCHASE_VARIATION__: id, __PURCHASE_NAME__: values.name, __PURCHASE_SKU__: values.sku || 'Pending sync' }[marker]));
            const doc = new DOMParser().parseFromString('<table><tbody>' + html + '</tbody></table>', 'text/html');
            const tax = values.tax_id ? doc.querySelector('select.purchase_line_tax_id option[value="' + Number(values.tax_id) + '"]') : null;
            const rate = Number(tax?.dataset.tax_amount || tax?.dataset.taxAmount || 0);
            const exclusive = Number(values.purchase_price || 0) / (1 + rate / 100);
            for (const [selector, amount] of Object.entries({ '.base_unit_cost': exclusive, '.purchase_unit_cost_without_discount': exclusive, '.purchase_unit_cost': exclusive, '.purchase_unit_cost_after_tax': exclusive * (1 + rate / 100), '.default_sell_price': values.selling_price || 0 })) {
                doc.querySelectorAll(selector).forEach(field => field.setAttribute('value', number(amount)));
            }
            if (tax) { tax.parentElement.querySelectorAll('option').forEach(option => option.removeAttribute('selected')); tax.setAttribute('selected', 'selected'); }
            (locations[item.locationId] ||= {})[kind] = doc.querySelector('tbody').innerHTML;
        }
        const record = { id, product_id: id, variation_id: id, name: values.name, variation: 'DUMMY', sub_sku: values.sku || 'Pending sync', pendingProduct: operationId, locations };
        await offlineStore.put('purchase-local-products', id, { record }, 'business');
        if (String(document.getElementById('location_id')?.value) === String(item.locationId) && typeof window.get_purchase_entry_row === 'function') window.get_purchase_entry_row(id, id);
    }
    const escape = value => offlinePosData.escape(String(value ?? ''));
    const lock = work => {
        if (!navigator.locks) throw new Error('Safe offline saving requires browser locks.');
        return navigator.locks.request('innfusion-offline-sync', work);
    };
    let original;
    const capture = () => { if (page()) original = offlinePosData.stripSecrets(document.documentElement.outerHTML); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', capture, { once: true }); else capture();
    function snapshot(form) {
        const clone = form.cloneNode(true);
        const fields = form.querySelectorAll('input,select,textarea'), copies = clone.querySelectorAll('input,select,textarea');
        fields.forEach((field, index) => {
            const copy = copies[index];
            if (field.tagName === 'SELECT') [...copy.options].forEach((option, n) => { option.toggleAttribute('selected', field.options[n].selected); });
            else if (field.tagName === 'TEXTAREA') copy.textContent = field.value;
            else { copy.setAttribute('value', ['file', 'password'].includes(field.type) || field.name === '_token' ? '' : field.value); copy.toggleAttribute('checked', field.checked); }
        });
        clone.querySelectorAll('.select2-container,.ui-autocomplete,.bootstrap-datetimepicker-widget').forEach(node => node.remove());
        clone.querySelectorAll('[disabled]').forEach(node => node.removeAttribute('disabled'));
        clone.querySelectorAll('select').forEach(node => { node.classList.remove('select2-hidden-accessible'); ['data-select2-id', 'aria-hidden', 'tabindex'].forEach(name => node.removeAttribute(name)); });
        clone.removeAttribute('data-offline-saving');
        return offlinePosData.stripSecrets(original.replace(/<form\b(?=[^>]*\bid=["'](?:add_purchase_form|add_purchase_requisition_form)["'])[^>]*>[\s\S]*?<\/form>/i, () => clone.outerHTML)).replace(/<html\b/i, '<html data-offline-product-page="true"');
    }
    async function save(form) {
        const route = page(), bundle = await config();
        if (!route || !bundle?.purchases?.[route.module]) throw new Error('Prepare this purchase form online first.');
        for (const field of form.querySelectorAll('input[type="file"]')) if (field.files?.length) throw new Error('Save attachments online. Your form has been retained.');
        const formData = new FormData(form);
        for (const field of form.querySelectorAll('input[type="file"]')) formData.delete(field.name);
        const values = offlinePos.parse(new URLSearchParams(formData).toString());
        const cfg = { ...bundle.settings, ...(bundle.purchaseCurrency || {}) };
        const number = value => Number(String(value ?? 0).split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.'));
        if (!values.location_id || (cfg.allowedLocations !== 'all' && !cfg.allowedLocations.map(String).includes(String(values.location_id)))) throw new Error('Select an assigned location.');
        let lines = Object.values(values.purchases || {});
        if (route.module === 'purchase-requisition') {
            lines = lines.filter(line => number(line.quantity) > 0);
            values.purchases = lines;
        }
        if (!lines.length || lines.length > 200 || lines.some(line => !Number.isFinite(number(line.quantity)) || number(line.quantity) <= 0)) throw new Error('Add products with valid positive quantities.');
        if (route.module !== 'purchase-requisition') {
            if (!(await records('purchase-suppliers')).some(row => String(row.id) === String(values.contact_id))) throw new Error('Select a downloaded supplier.');
            for (const line of lines) {
                const product = await productRecord(line.variation_id);
                if (!product?.locations?.[values.location_id] || String(product.product_id) !== String(line.product_id)) throw new Error('Prepare this product at the selected location online.');
            }
        }
        for (const payment of Object.values(values.payment || {})) {
            const settings = bundle.settings || {};
            const amount = Number(String(payment.amount || 0).split(settings.thousand || ',').join('').replace(settings.decimal || '.', '.'));
            if (!Number.isFinite(amount) || amount < 0 || amount > 999999999) throw new Error('Enter a valid payment amount.');
            if (amount > 0 && route.module !== 'purchases') throw new Error('Payments belong to purchase entries, not orders or requisitions.');
            if (payment.payment_id || Number(payment.is_return || 0)) throw new Error('Only new purchase payments can be saved here.');
            const methods = bundle.purchasePaymentMethods?.[values.location_id] || [...form.querySelectorAll('select[name$="[method]"] option')].map(option => option.value);
            if (amount > 0 && !methods.includes(payment.method)) throw new Error('Select an available payment method for this location.');
            for (const key of ['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name']) if (payment[key]) throw new Error('Card credentials cannot be stored offline.');
            if (amount > 0 && !payment.paid_on) payment.paid_on = values.transaction_date;
        }
        delete values._token;
        for (const name of ['purchase_order_ids', 'purchase_requisition_ids']) {
            if (Object.values(values[name] || {}).some(Boolean)) throw new Error('Linked orders and requisitions require an online save.');
            delete values[name];
        }
        const id = new URL(location.href).searchParams.get('offline_purchase') || form.dataset.offlineOperation;
        const previous = id && (await offlineStore.pending()).find(item => item.id === id);
        if (id && !previous) throw new Error('This entry has synchronized. Open a new purchase form.');
        if (previous && (previous.type !== 'purchase.create' || previous.payload.module !== route.module || (previous.attempts && previous.errorCode !== 'validation'))) throw new Error('This entry awaits server confirmation. Its saved data cannot be replaced.');
        const payload = { module: route.module, form: values, html: snapshot(form) };
        if (previous) { previous.payload = payload; previous.status = 'pending'; delete previous.error; delete previous.errorCode; delete previous.errors; await offlineStore.update(previous); return previous.id; }
        form.dataset.offlineOperation = await syncManager.enqueue('purchase.create', payload, String(values.location_id));
        return form.dataset.offlineOperation;
    }
    function submit(event) {
        const form = event.target;
        if (!page() || !formIds.includes(form.id) || !(local() || new URL(location.href).searchParams.has('offline_purchase'))) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (form.dataset.offlineSaving) return;
        form.dataset.offlineSaving = 'true';
        lock(() => save(form)).then(() => {
            notify('Purchase saved on this device for synchronization.');
            if (offlineApp.connected && navigator.onLine) syncManager.syncAll().catch(() => {});
            location.assign(new URL(page().module, base).href);
        }).catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; form.querySelectorAll('button').forEach(button => button.removeAttribute('disabled')); document.getElementById('submit_purchase_form')?.removeAttribute('disabled'); });
    }
    document.addEventListener('submit', submit, true);
    if (window.jQuery) jQuery(document).on('submit', 'form#add_purchase_form,form#add_purchase_requisition_form', submit);
    function kind(settings) {
        if (!page()) return null;
        const app = new URL(base), url = new URL(settings.url, base);
        if (url.origin !== app.origin) return null;
        const path = url.pathname.startsWith(app.pathname) ? url.pathname.slice(app.pathname.length) : url.pathname.replace(/^\//, '');
        if (['purchases', 'purchase-order', 'purchase-requisition'].includes(path) && String(settings.type || settings.method || 'GET').toUpperCase() === 'GET') return ['table', path];
        if (path === 'purchases/get_products') return ['products'];
        if (path === 'purchases/get_suppliers') return ['suppliers'];
        if (path === 'purchases/get_purchase_entry_row') return ['row'];
        if (path === 'purchases/check_ref_number') return ['reference'];
        if (path === 'get-requisition-products') return ['requisitions'];
        if (/^get-purchase-(orders|requisitions)\//.test(path)) return ['linked'];
        return null;
    }
    async function read(type, settings) {
        const p = offlinePos.parameters(settings);
        if (type[0] === 'reference') return true; // Uniqueness is checked again by the server.
        if (type[0] === 'linked') return [];
        if (type[0] === 'products') {
            const term = (p.get('term') || '').toLowerCase();
            const products = [...await records('purchase-products'), ...await records('purchase-local-products')];
            if (!products.length) throw new Error('Purchase products are not downloaded yet. Connect on this Purchase page and wait for offline data preparation to finish.');
            const matches = products.filter(row => row.locations?.[p.get('location_id')] && [row.name, row.sub_sku, row.variation].some(value => String(value).toLowerCase().includes(term))).slice(0, 50);
            if (!matches.length && Object.hasOwn((await offlineStore.get('workspace', 'progress'))?.data.cursors || {}, 'purchase-data/products')) throw new Error('Purchase products are still downloading. Connect on this page and finish preparation before searching offline.');
            return matches.map(row => ({ id: row.variation_id, text: escape(row.name + ' ' + (row.variation === 'DUMMY' ? '' : row.variation) + ' - ' + row.sub_sku), product_id: row.product_id, variation_id: row.variation_id }));
        }
        if (type[0] === 'suppliers') {
            const term = (p.get('q') || '').toLowerCase();
            return (await records('purchase-suppliers')).filter(row => [row.name, row.contact_id, row.business_name].some(value => String(value || '').toLowerCase().includes(term))).slice(0, 50).map(row => ({ ...row, text: escape(row.text), business_name: escape(row.business_name), contact_id: escape(row.contact_id) }));
        }
        if (type[0] === 'row') {
            const product = await productRecord(p.get('variation_id'));
            const html = product?.locations?.[p.get('location_id')]?.[p.has('is_purchase_order') ? 'order' : 'entry'];
            if (!html || String(product.product_id) !== p.get('product_id')) throw new Error('This purchase product row has not been prepared.');
            return html.replace(/987654321/g, () => String(Number(p.get('row_count')) || 0));
        }
        if (type[0] === 'requisitions') {
            const record = (await offlineStore.get('purchase-requisitions', p.get('location_id')))?.data.record;
            if (!record) throw new Error('Prepare requisition products for this location online first.');
            const doc = new DOMParser().parseFromString(record.html, 'text/html');
            const brands = p.getAll('brand_id[]'), categories = p.getAll('category_id[]');
            for (const row of doc.querySelectorAll('tr[data-variation_id]')) {
                if ((brands.length && !brands.includes(row.dataset.brandId)) || (categories.length && !categories.includes(row.dataset.categoryId))) row.remove();
            }
            return doc.body.innerHTML;
        }
        const rows = (await records('purchase-records')).filter(record => record.module === type[1]).map(record => ({ ...record.row, _filters: record.filters || {}, action: '' }));
        const data = offlinePos.parse(p.toString()), columns = Object.values(data.columns || {});
        for (const saved of await offlineStore.list('purchase-results')) {
            const result = saved.data;
            if (result.module !== type[1] || rows.some(row => String(row.id) === String(result.record.id) || (row.ref_no && row.ref_no === result.record.ref_no))) continue;
            const row = Object.fromEntries(columns.map(column => [column.data, '']));
            Object.assign(row, { location_id: result.form.location_id, contact_id: result.form.contact_id, transaction_date: escape(result.form.transaction_date), final_total: escape(result.form.final_total), id: result.record.id, ref_no: escape(result.record.ref_no), status: escape(result.record.status), payment_status: escape(result.record.payment_status), action: '' });
            rows.unshift(row);
        }
        for (const item of await offlineStore.pending()) if (item.type === 'purchase.create' && item.payload.module === type[1]) {
            const values = item.payload.form, row = Object.fromEntries(columns.map(column => [column.data, '']));
            Object.assign(row, { location_id: values.location_id, contact_id: values.contact_id, transaction_date: escape(values.transaction_date), final_total: escape(values.final_total), id: item.id, ref_no: escape(values.ref_no || 'Pending sync'), status: 'Pending sync', payment_status: 'Pending sync', action: '<a href="' + escape(new URL(type[1] + '/create?offline_purchase=' + encodeURIComponent(item.id), base).href) + '">View / edit</a>' });
            rows.unshift(row);
        }
        const filtered = rows.filter(row => ['location_id', 'contact_id', 'status', 'payment_status'].every(key => !(p.get(key) || (key === 'contact_id' && p.get('supplier_id'))) || String(row._filters?.[key] ?? row[key]) === (p.get(key) || p.get('supplier_id')))).filter(row => !p.get('search[value]') || JSON.stringify(row).toLowerCase().includes(p.get('search[value]').toLowerCase()));
        const start = Number(p.get('start')) || 0, length = Number(p.get('length')) || 25;
        return { draw: Number(p.get('draw')) || 1, recordsTotal: rows.length, recordsFiltered: filtered.length, data: filtered.slice(start, length < 0 ? undefined : start + length) };
    }
    if (window.jQuery) jQuery.ajaxTransport('+*', settings => {
        const type = kind(settings); if (!type || !local()) return;
        let cancelled = false;
        return { send(headers, complete) { read(type, settings).then(result => { if (!cancelled) complete(200, 'OK', typeof result === 'string' ? { text: result } : { json: result }, 'Content-Type: ' + (typeof result === 'string' ? 'text/html' : 'application/json')); }).catch(error => { notify(error.message, true); if (!cancelled) complete(422, 'Offline validation', { json: { message: error.message } }, 'Content-Type: application/json'); }); }, abort() { cancelled = true; } };
    });
    async function send(item, owner) {
        const form = structuredClone(item.payload.form);
        for (const line of Object.values(form.purchases || {})) if (String(line.product_id).startsWith('local-')) {
            const product = await productRecord(line.variation_id);
            const confirmed = product && (await offlineStore.get('catalogue-created', product.pendingProduct))?.data;
            const variation = confirmed?.record?.variations?.[0];
            if (confirmed?.type !== 'product.create' || !Number.isInteger(confirmed.record?.id) || !Number.isInteger(variation?.id)) return { accepted: false, errorCode: 'dependency', message: 'New inventory must synchronize first. This purchase remains saved on this device.' };
            line.product_id = confirmed.record.id; line.variation_id = variation.id;
        }
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 25000);
        let response, result;
        try {
            response = await fetch(new URL('offline/purchases/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, module: item.payload.module, form }) });
            result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), message: result.message || 'Purchase remains saved on this device.', errors: result.errors };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id <= 0) return { accepted: false, message: 'A matching purchase confirmation is required.' };
        await offlineStore.put('purchase-results', item.id, { ...result, module: item.payload.module, form: item.payload.form }, 'business', owner.scope);
        return result;
    }
    syncManager.register('purchase.create', send);
    window.offlinePurchases = { save, send, read, snapshot, addQuickProduct, onPage: page, handlesForm: form => Boolean(page() && (local() || new URL(location.href).searchParams.has('offline_purchase')) && formIds.includes(form.id)), canRead: settings => Boolean(local() && kind(settings)) };
})();

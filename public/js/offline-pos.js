/* Offline adapters for existing POS forms, modals and AJAX calls. No additional UI. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href, data = offlinePosData;
    const onPage = () => document.getElementById('offline_quotation_record') ? null : offlineDashboardPolicy.posRoute(location.href, base);
    const local = () => !navigator.onLine || window.offlineApp?.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    let initialPage = null;
    function captureOriginalPage() {
        if (onPage() && document.documentElement.dataset.offlineProductPage !== 'true' && typeof document.documentElement.outerHTML === 'string') {
            initialPage = data.stripSecrets(document.documentElement.outerHTML.replace(/<(?:meta|input)\b(?=[^>]*name=["'](?:csrf-token|_token)["'])[^>]*>/gi, tag => tag.replace(/(?:content|value)=["'][^"']*["']/i, match => match.split('=')[0] + '=""')).replace(/<html\b/i, '<html data-offline-product-page="true"'));
        }
    }
    // Capture after the page's remaining scripts are parsed, before ready callbacks decorate forms.
    if (document.readyState === 'loading') document.addEventListener?.('DOMContentLoaded', captureOriginalPage, { once: true }); else captureOriginalPage();
    let capturedEditPage = false;
    const notify = (message, error = false) => window.toastr?.[error ? 'error' : 'success'](message);
    function target(value) { const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base); }
    function parameters(settings) {
        // jQuery moves GET data into the URL before selecting a transport.
        const params = new URLSearchParams(target(settings.url).search);
        for (const [key, value] of new URLSearchParams(settings.data || {})) params.set(key, value);
        return params;
    }
    async function config() {
        const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
        const element = document.getElementById('offline_pos_config'); let current = {};
        if (element) current = JSON.parse(element.textContent);
        return { ...bundle?.pos, ...current, permissions: current.permissions || bundle?.pos?.permissions || {}, bundle };
    }
    async function customerRecord(id, cfg) {
        const owner = await offlineStore.identity(), key = String(id || '');
        if (!key) return null;
        const saved = (await offlineStore.get('pos-customers', key))?.data.record;
        if (saved) return saved;
        let record = cfg.defaultCustomer && String(cfg.defaultCustomer.id) === key ? cfg.defaultCustomer : null;
        // Existing prepared POS pages already contain the server's default customer.
        // Recover only that exact ID, never an arbitrary option typed by the user.
        if (!record && document.getElementById('default_customer_id')?.value === key) {
            const name = document.getElementById('default_customer_name')?.value;
            if (name) record = { id: Number(key), business_id: owner.businessId, name, is_default: 1, type: 'customer', contact_status: 'active',
                balance: document.getElementById('default_customer_balance')?.value || 0, shipping_address: document.getElementById('default_customer_address')?.value || '' };
        }
        if (!record) record = (await offlineStore.get('party-records', key))?.data.record;
        if (!record || (record.business_id && String(record.business_id) !== owner.businessId) ||
            (record.type && !['customer', 'both'].includes(record.type)) || (record.contact_status && record.contact_status !== 'active')) return null;
        record = { ...record, name: record.name || record.text, text: record.text || record.name };
        await offlineStore.put('pos-customers', key, { record }, 'business', owner.scope);
        return record;
    }
    async function storeSelectedProduct(record, cfg) {
        const owner = await offlineStore.identity();
        if (!record || String(record.business_id) !== owner.businessId || !Number.isInteger(Number(record.product_id)) || Number(record.product_id) <= 0 ||
            !Number.isInteger(Number(record.variation_id)) || Number(record.variation_id) <= 0 || !Number.isInteger(Number(record.location_id)) || Number(record.location_id) <= 0 ||
            !Number.isFinite(Number(record.qty_available)) || ![0, 1].includes(Number(record.enable_stock)) ||
            (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(record.location_id)))) return null;
        const key = record.variation_id + ':' + record.location_id, previous = (await offlineStore.get('pos-products', key))?.data.record;
        const merged = { ...previous, ...record, id: key, rows: previous?.rows || {} };
        if (previous?.stockVerifiedAt > (record.stockVerifiedAt || 0)) { merged.qty_available = previous.qty_available; merged.stockVerifiedAt = previous.stockVerifiedAt; }
        await offlineStore.put('pos-products', key, { record: merged }, 'business', owner.scope); return merged;
    }
    async function selectedProduct(line, locationId, cfg) {
        const matches = record => record && String(record.product_id) === String(line.product_id) && String(record.variation_id) === String(line.variation_id) && String(record.location_id) === String(locationId);
        const saved = (await offlineStore.get('pos-products', line.variation_id + ':' + locationId))?.data.record;
        if (matches(saved)) return saved;
        // An online-added cart can outlive the connection before its workspace batch finishes.
        for (const row of document.querySelectorAll?.('[data-offline-pos-product]') || []) {
            let record;
            try { record = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(row.getAttribute('data-offline-pos-product')), c => c.charCodeAt(0)))); } catch (error) { continue; }
            if (matches(record)) { const stored = await storeSelectedProduct(record, cfg); if (stored) return stored; }
        }
        for (const entry of await offlineStore.list('product_rows')) {
            const record = entry.data?.offline_meta;
            if (matches(record)) { const stored = await storeSelectedProduct(record, cfg); if (stored) return stored; }
        }
        return null;
    }
    const number = (value, cfg) => Number(String(value ?? '').split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.'));
    const money = (value, cfg) => String(value).replace('.', cfg.decimal || '.');
    const editable = item => !item.attempts || item.errorCode === 'validation' || item.errorCode === 'dependency';
    async function lock(work) { if (!navigator.locks) throw new Error('This browser does not support safe offline synchronization.'); return navigator.locks.request('innfusion-offline-sync', work); }
    async function registerOpen(cfg) {
        if ((await offlineStore.pending()).some(row => row.type === 'posRegister.close' && Number(row.payload.registerId) === Number(cfg.registerId)) ||
            (await offlineStore.list('pos-register-results')).some(row => Number(row.data.record.id) === Number(cfg.registerId))) throw new Error('This register is closing or closed. Connect and open a register online before saving another sale or expense.');
    }
    async function seedEditRecord(entityId, cfg) {
        const node = document.getElementById('offline_pos_record');
        if (!node || !/^\d+$/.test(String(entityId)) || capturedEditPage) return;
        const record = JSON.parse(node.textContent), owner = await offlineStore.identity();
        if (String(record.id) !== String(entityId) || String(record.business_id) !== owner.businessId || !/^[a-f0-9]{64}$/.test(record.version || '') ||
            (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(record.location_id)))) throw new Error('This sale does not match the current offline account or location.');
        const pending = (await offlineStore.pending()).some(item => item.type.startsWith('pos.') && (String(item.payload.targetId) === String(entityId) || item.payload.entityId === String(entityId)));
        if (!pending) {
            const previous = (await offlineStore.get('pos-records', String(entityId)))?.data.record;
            const page = (await offlineStore.get('pos-pages', target(location.href).href))?.data.html;
            await offlineStore.put('pos-records', String(entityId), { record: { ...previous, ...record, edit_html: initialPage || page || previous?.edit_html } }, 'business', owner.scope);
        }
        if (record.customer) await customerRecord(record.customer.id, { ...cfg, defaultCustomer: record.customer });
        capturedEditPage = true;
    }
    function parse(serialized) {
        const form = {}, paths = new Set();
        for (const [name, value] of new URLSearchParams(serialized)) {
            if (['_token', '_method'].includes(name)) continue;
            const parts = name.match(/[^\[\]]+/g); if (!parts || parts.some(part => ['__proto__', 'constructor', 'prototype'].includes(part))) throw new Error('Invalid POS form field.');
            if (paths.has(name) && !['status'].includes(name) && !name.endsWith('[]')) throw new Error('Duplicate POS form values. Reload the page before saving.'); paths.add(name);
            let object = form;
            for (let index = 0; index < parts.length - 1; index++) object = object[parts[index]] ||= {};
            if (name.endsWith('[]')) (object[parts.at(-1)] ||= []).push(value); else object[parts.at(-1)] = value;
        }
        return form;
    }
    async function productRow(path, params, options = {}) {
        await offlineStore.identity(); const cfg = options.config || await config(), collection = options.collection || 'pos-products', url = target(path); let match = url.pathname.match(/get_product_row\/(\d+|null|local-[a-f0-9-]+)\/(\d+)$/);
        if (!match) throw new Error('Invalid offline product lookup.');
        if (match[1] === 'null') {
            const scale = cfg.scale, barcode = String(params.weighing_scale_barcode || '');
            if (!scale || !barcode.startsWith(scale.label_prefix || '')) throw new Error('The weighing barcode prefix does not match.');
            const code = barcode.slice(String(scale.label_prefix || '').length), skuLength = Number(scale.product_sku_length) + 1, qtyLength = Number(scale.qty_length) + 1, decimalLength = Number(scale.qty_length_decimal) + 1;
            const sku = code.slice(0, skuLength).replace(/^0+/, ''), integer = code.slice(skuLength, skuLength + qtyLength), fraction = code.slice(skuLength + qtyLength, skuLength + qtyLength + decimalLength);
            if (!/^\d+$/.test(integer) || !/^\d+$/.test(fraction)) throw new Error('Invalid weighing barcode quantity.');
            const product = (await offlineStore.list(collection)).map(row => row.data.record).find(row => String(row.location_id) === match[2] && String(row.sub_sku) === sku);
            if (!product) throw new Error('This barcode product is not downloaded at this location.');
            match[1] = String(product.variation_id); params = { ...params, quantity: Number(integer) + Number('0.' + fraction) };
        }
        const item = (await offlineStore.get(collection, match[1] + ':' + match[2]))?.data.record;
        if (!item || (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(match[2])))) throw new Error('This location product is not downloaded for offline POS.');
        const group = String(params.price_group || 0), template = item.rows?.[group] || (item.pendingProduct ? item.rows?.[0] : null); if (!template) throw new Error('This selling-price group has not been downloaded.');
        const quantity = Number(params.quantity || 1); if (!Number.isFinite(quantity) || quantity <= 0) throw new Error('Enter a positive quantity.');
        let html = template.html_content.replace(/__POS_ROW__/g, String(Number(params.product_row || 0) + 1));
        const customer = await customerRecord(params.customer_id, cfg), customerGroup = cfg.groups?.[customer?.customer_group_id];
        if (customerGroup?.price_calculation_type === 'percentage' && Number(customerGroup.amount) && (group === '0' || !item.group_prices?.[group])) {
            if (/name=["'][^"']*\[discount_id\]["'][^>]*value=["'][^"']+["']/.test(html)) throw new Error('This customer group with a product promotion requires an online price calculation.');
            html = html.replace(/<input\b[^>]*>/gi, tag => {
                if (!/name=["'][^"']*\[(unit_price|unit_price_inc_tax)\]["']/.test(tag) && !/class=["'][^"']*hidden_base_unit_sell_price/.test(tag)) return tag;
                return tag.replace(/\bvalue=["']([^"']*)["']/i, (_, value) => 'value="' + money(number(value, cfg) * (1 + Number(customerGroup.amount) / 100), cfg) + '"');
            });
        }
        html = html.replace(/<input\b[^>]*\bclass=["'][^"']*\bpos_quantity\b[^"']*["'][^>]*>/gi, tag => tag.replace(/\bvalue=["'][^"']*["']/, 'value="' + money(quantity, cfg) + '"'));
        return { ...template, html_content: html, html_modifier: template.html_modifier?.replace(/__POS_ROW__/g, String(Number(params.product_row || 0) + 1)) };
    }
    async function snapshot(form, cfg, record) {
        const original = initialPage || (await offlineStore.get('pos-pages', target(location.href).href))?.data.html || record?.edit_html || (form.id !== 'edit_pos_sell_form' ? cfg.bundle?.pages?.['pos/create'] : null);
        if (!original) throw new Error('Open POS online once before saving entries offline.');
        const clone = form.cloneNode(true), live = form.querySelectorAll('input,select,textarea'), copies = clone.querySelectorAll('input,select,textarea');
        live.forEach((field, index) => { const copy = copies[index]; if (field.tagName === 'SELECT') [...copy.options].forEach((option, n) => { option.selected = field.options[n].selected; if (option.selected) option.setAttribute('selected', 'selected'); else option.removeAttribute('selected'); });
            else if (field.tagName === 'TEXTAREA') copy.textContent = field.value;
            else { copy.setAttribute('value', field.type === 'file' || field.type === 'password' || field.name === '_token' ? '' : field.value); if (field.checked) copy.setAttribute('checked', 'checked'); else copy.removeAttribute('checked'); }
        });
        clone.querySelectorAll('.select2-container,.bootstrap-datetimepicker-widget,.ui-autocomplete').forEach(node => node.remove());
        clone.querySelectorAll('#pos-save,.pos-form-actions button').forEach(node => node.removeAttribute('disabled'));
        clone.querySelectorAll('select').forEach(node => { node.classList.remove('select2-hidden-accessible'); node.removeAttribute('data-select2-id'); node.removeAttribute('aria-hidden'); node.removeAttribute('tabindex'); });
        clone.querySelectorAll('[data-select2-id]').forEach(node => node.removeAttribute('data-select2-id'));
        return data.stripSecrets(original.replace(/<form\b(?=[^>]*\bid=["'](?:add|edit)_pos_sell_form["'])[^>]*>[\s\S]*?<\/form>/i, () => clone.outerHTML));
    }
    async function save(serialized, entityId) {
        if (window.posRowsPending > 0) throw new Error('Products are still loading. Please wait before saving the sale.');
        const owner = await offlineStore.identity(), cfg = await config();
        if (entityId) await seedEditRecord(entityId, cfg);
        const state = await data.state(), record = entityId ? state.get(entityId) : null;
        if (!cfg.permissions[entityId ? 'update' : 'create']) throw new Error('You do not have permission to save this POS sale.');
        if (!cfg.registerId) throw new Error('Open your cash register online before using offline POS.');
        await registerOpen(cfg);
        if (entityId && !record) throw new Error('This POS sale is not downloaded.');
        const form = parse(serialized), products = Object.values(form.products || {});
        if (record && Number.isInteger(record.id) && Number(form.location_id) !== Number(record.location_id)) throw new Error('An existing POS sale must keep its original location.');
        const pageNode = document.getElementById('offline_pos_record'), pageRecord = pageNode ? JSON.parse(pageNode.textContent) : null;
        if (record && Number.isInteger(record.id) && pageRecord && String(pageRecord.id) === String(record.id) && !record.pending_operation && record.version !== pageRecord.version) throw new Error('This sale has synchronized or changed since this form opened. Reload the edit page before saving more changes.');
        if (!['final', 'draft', 'quotation', 'proforma'].includes(form.status) || !products.length || products.length > 200) throw new Error('Add products and select a valid sale status.');
        if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(form.location_id))) throw new Error('Select an assigned POS location.');
        const customer = await customerRecord(form.contact_id, cfg);
        if (!customer) throw new Error('This customer is not downloaded for offline POS. Reconnect and select this customer online once, or use the prepared Walk-In Customer. Your cart has not been cleared.');
        for (const field of ['is_direct_sale', 'is_recurring', 'sales_order_ids', 'sub_type']) if (form[field] && form[field] !== '0') throw new Error('This POS option requires an online save: ' + field + '.');
        for (const field of ['rp_redeemed', 'rp_redeemed_amount']) if (form[field] && number(form[field], cfg) !== 0) throw new Error('Reward redemption requires an online save.');
        for (const payment of Object.values(form.payment || {})) {
            const allowed = cfg.paymentMethods?.[form.location_id];
            if (allowed && !allowed.includes(payment.method)) throw new Error('This payment method is not enabled at the selected location. Select an available payment method before saving.');
            if (payment.method === 'advance') throw new Error('Advance-balance payments require an online save.');
            for (const secret of ['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name']) if (payment[secret]) throw new Error('Card credentials require an online save. Only a payment reference can be saved offline.');
            if (!Number.isFinite(number(payment.amount || 0, cfg)) || number(payment.amount || 0, cfg) < 0) throw new Error('Enter valid payment amounts.');
        }
        const needs = new Map();
        for (const line of products) {
            const item = await selectedProduct(line, form.location_id, cfg);
            if (!item) throw new Error('Product ' + line.product_id + ' (variation ' + line.variation_id + ') is not prepared for offline POS at location ' + form.location_id + '. Reconnect and add this product online once, then wait for offline preparation. Your cart has not been cleared.');
            if (!Number.isFinite(number(line.quantity, cfg)) || number(line.quantity, cfg) <= 0) throw new Error('Enter positive product quantities.');
            if (line.product_type === 'combo' || line.modifier || line.modifier_price) throw new Error('Combo products and modifier orders require an online save.');
            for (const field of ['unit_price', 'unit_price_inc_tax', 'item_tax', 'line_discount_amount']) if (!Number.isFinite(number(line[field] || 0, cfg)) || number(line[field] || 0, cfg) < 0) throw new Error('Enter valid product prices and discounts.');
            if (Number(item.enable_stock) === 1) needs.set(item.id, { item, qty: (needs.get(item.id)?.qty || 0) + number(line.quantity, cfg) * Number(line.base_unit_multiplier || 1) });
        }
        if (form.status === 'final' && !document.getElementById('is_overselling_allowed')) {
            const pending = [...state.records.values()].filter(row => row.pending_operation && String(row.id) !== String(record?.id) && row.status === 'final' && Number(row.location_id) === Number(form.location_id));
            for (const { item, qty } of needs.values()) {
                const originalQuantity = row => (row.stock_base_status ?? row.status) === 'final' ? (row.stock_base_lines ?? row.lines ?? []).filter(line => String(line.variation_id) === String(item.variation_id)).reduce((sum, line) => sum + Number(line.quantity || 0) - Number(line.quantity_returned || 0), 0) : 0;
                const reserved = pending.reduce((sum, row) => sum + Math.max(0, Object.values(row.form?.products || {}).filter(line => String(line.variation_id) === String(item.variation_id)).reduce((q, line) => q + number(line.quantity, cfg) * Number(line.base_unit_multiplier || 1), 0) - originalQuantity(row)), 0);
                const previous = record ? originalQuantity(record) : 0;
                const available = Number(item.qty_available) - reserved + previous;
                if (qty > available + 0.0000001) {
                    const quantity = value => String(Number(Number(value).toFixed(6)));
                    throw new Error('Downloaded stock is insufficient for ' + data.escape(item.name || item.sub_sku || item.variation_id) +
                        (item.sub_sku ? ' (SKU ' + data.escape(item.sub_sku) + ')' : '') + '. Required: ' + quantity(qty) +
                        ' base units; downloaded stock: ' + quantity(item.qty_available) + '; reserved by other pending sales: ' + quantity(reserved) +
                        '; available for this sale: ' + quantity(Math.max(0, available)) + '. Reduce quantity or reconnect to refresh stock. Your cart has not been cleared.');
                }
            }
        }
        const total = number(form.final_total, cfg); if (!Number.isFinite(total) || total < 0) throw new Error('Enter a valid sale total.');
        const domForm = document.getElementById('edit_pos_sell_form') || document.getElementById('add_pos_sell_form');
        if (domForm && [...domForm.querySelectorAll('input[type=file]')].some(input => input.files.length)) throw new Error('Sale attachments require an online save.');
        entityId ||= 'local-' + crypto.randomUUID();
        const earlier = state.operations.filter(item => item.payload.entityId === String(entityId) || (record && item.payload.targetId === record.id)).at(-1);
        const priorAction = record && (await offlineStore.pending()).filter(item => ['posShipping.update', 'posReturn.create', 'posInvoice.prepare', 'posNotification.send'].includes(item.type) && item.payload.targetId === record.id).at(-1);
        if (priorAction?.type === 'posReturn.create') throw new Error('This sale has a pending return. Synchronize and review the return before editing the sale.');
        if (earlier && priorAction) throw new Error('Synchronize the previous sale update and its pending actions before editing again.');
        if (earlier && (earlier.type === 'pos.delete' || !editable(earlier))) throw new Error('The previous sale save is awaiting server confirmation.');
        const payload = { entityId: String(entityId), targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null, registerId: cfg.registerId, dependsOn: priorAction?.id || null, form,
            display: { contact_name: customer.name, mobile: customer.mobile, customer: { id: customer.id, name: customer.name, balance: customer.balance, customer_group_id: customer.customer_group_id }, created_by: record?.created_by || Number(owner.userId), location_name: document.querySelector('#select_location_id option:checked')?.textContent || record?.location_name || '',
                transaction_date: record?.transaction_date || new Date().toISOString(), final_total: total, total_paid: Object.values(form.payment || {}).reduce((sum, p) => sum + number(p.amount || 0, cfg), 0) - number(form.change_return || 0, cfg), lines: record?.lines || [] }, editHtml: domForm ? await snapshot(domForm, cfg, record) : record?.edit_html };
        let id;
        if (earlier) { earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version, registerId: earlier.payload.registerId }; earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); id = earlier.id; }
        else id = await syncManager.enqueue(record ? 'pos.update' : 'pos.create', payload, String(form.location_id));
        return { success: 1, msg: 'POS sale saved on this device. Invoice, stock and payment records will be confirmed after synchronization.', receipt: { is_enabled: false }, operationId: id };
    }
    async function remove(id) {
        const cfg = await config(), state = await data.state(), record = state.get(id); if (!cfg.permissions.delete) throw new Error('You do not have permission to delete POS sales.');
        if (!record) throw new Error('This POS sale is not downloaded.');
        const previous = state.operations.filter(item => item.payload.entityId === String(id) || item.payload.targetId === record.id).at(-1);
        const priorAction = (await offlineStore.pending()).filter(item => ['posShipping.update', 'posReturn.create', 'posInvoice.prepare', 'posNotification.send'].includes(item.type) && item.payload.targetId === record.id).at(-1);
        if (priorAction?.type === 'posReturn.create') throw new Error('A sale with a pending return cannot be deleted. Synchronize and review it online.');
        if (previous && priorAction) throw new Error('Synchronize the previous sale update and pending actions before deleting.');
        if (previous) {
            if (!editable(previous)) throw new Error('The previous sale action is awaiting server confirmation.');
            if (previous.type === 'pos.create') { await offlineStore.update(previous, true); return { success: true, msg: 'Local sale removed.' }; }
            if (previous.type === 'pos.delete') return { success: true, msg: 'Sale deletion already saved locally.' };
            previous.type = 'pos.delete'; previous.payload.form = {}; delete previous.payload.editHtml; previous.status = 'pending'; delete previous.error; delete previous.errorCode; delete previous.errors; await offlineStore.update(previous);
        } else await syncManager.enqueue('pos.delete', { entityId: String(id), targetId: record.id, version: record.version, registerId: cfg.registerId, dependsOn: priorAction?.id || null, form: {} }, String(record.location_id));
        return { success: true, msg: 'Sale deletion saved locally. Stock and payments update after server confirmation.' };
    }
    async function createContact(serialized, cfg) {
        if (!cfg.customerCreate) throw new Error('You do not have permission to add customers.');
        return lock(async () => {
            const form = document.getElementById('quick_add_contact');
            if (!form || !window.offlineDirectory) throw new Error('The customer form is not ready offline.');
            const values = offlineDirectory.values(form, { module: 'party' });
            if (!['customer', 'both'].includes(values.type)) throw new Error('Select a customer contact type.');
            const entityId = form.dataset.offlineEntity || 'local-' + crypto.randomUUID(), name = [values.prefix, values.first_name, values.middle_name, values.last_name].filter(Boolean).join(' ') || values.supplier_business_name;
            form.dataset.offlineEntity = entityId;
            const previous = (await offlineStore.pending()).find(row => row.type === 'party.create' && row.payload.entityId === entityId);
            if (!previous) await syncManager.enqueue('party.create', { entityId, targetId: null, version: null, kind: 'customer', form: values }, 'business');
            const record = { ...values, id: entityId, name, text: name, due: '', balance: 0 };
            await offlineStore.put('pos-customers', entityId, { record });
            return { success: true, msg: 'Customer saved on this device. It will synchronize before its sale.', data: record };
        });
    }
    async function addQuickProduct(operationId) {
        if (!onPage()) return;
        const operation = (await offlineStore.pending()).find(row => row.id === operationId && row.type === 'product.create');
        if (!operation) return;
        const cfg = await config(), values = operation.payload, template = cfg.quickProductRows?.[values.unit_id];
        if (!template) throw new Error('Product is saved locally. Prepare the new POS templates online before adding it to a sale.');
        const id = 'local-' + operationId, form = document.getElementById('quick_add_product_form');
        const taxSelect = form?.elements.namedItem('tax'), rate = Number(taxSelect?.selectedOptions[0]?.dataset.rate || 0), price = Number(values.selling_price), exclusive = price / (1 + rate / 100);
        let html = template.replace(/__POS_(PRODUCT|VARIATION|NAME|SKU)__/g, (_, key) => data.escape(({ PRODUCT: id, VARIATION: id, NAME: values.name, SKU: values.sku || 'LOCAL' })[key]));
        const doc = new DOMParser().parseFromString('<table><tbody>' + html + '</tbody></table>', 'text/html');
        for (const [name, value] of Object.entries({ unit_price: exclusive, unit_price_inc_tax: price, item_tax: price - exclusive, enable_stock: values.enable_stock ? 1 : 0 })) {
            doc.querySelectorAll('input[name$="[' + name + ']"]').forEach(node => node.setAttribute('value', money(value, cfg)));
        }
        doc.querySelectorAll('input.hidden_base_unit_sell_price').forEach(node => node.setAttribute('value', money(exclusive, cfg)));
        doc.querySelectorAll('select.tax_id option').forEach(node => { node.removeAttribute('selected'); if (node.value === String(values.tax_id || '')) node.setAttribute('selected', 'selected'); });
        html = doc.querySelector('tbody').innerHTML;
        const record = { id: id + ':' + operation.locationId, variation_id: id, product_id: id, location_id: Number(operation.locationId), name: values.name, sub_sku: values.sku || 'LOCAL', variation: 'DUMMY',
            type: 'single', unit_id: values.unit_id, category_id: values.category_id, sub_category_id: values.sub_category_id, brand_id: values.brand_id, enable_stock: values.enable_stock,
            qty_available: 0, selling_price: price, pendingProduct: operationId, rows: { 0: { success: true, html_content: html } },
            suggestion: '<div class="col-md-3 col-xs-4 product_list no-print"><div class="product_box" data-variation_id="' + id + '"><div class="text_div">' + data.escape(values.name) + '<br>' + data.escape(values.sku || 'LOCAL') + '</div></div></div>' };
        await offlineStore.put('pos-products', record.id, { record });
        window.pos_product_row?.(id);
    }
    async function inventory(type, settings, params, cfg) {
        if (!window.offlineInventoryRequests) throw new Error('Inventory data is not prepared offline.');
        if (type[0] === 'inventory-create') {
            const form = document.getElementById('pos_inventory_request_form');
            const id = await lock(() => offlineInventoryRequests.save(form)); delete form.dataset.offlineEntity;
            return { success: true, msg: 'Inventory request saved on this device for synchronization.', operationId: id };
        }
        if (type[0] === 'inventory-accept') {
            const id = await lock(() => offlineInventoryRequests.action(type[1], 'accept'));
            return { success: true, msg: 'Stock acceptance saved locally. Stock updates after server confirmation.', operationId: id };
        }
        const state = await offlineInventoryRequests.state(), locationId = params.get('location_id');
        const records = [...state.records.values()].filter(row => ['Approved', 'Partially Approved'].includes(row.status) && (!locationId || String(row.destination_location_id) === locationId));
        if (type[0] === 'inventory-count') return { count: records.length };
        const term = (params.get('search[value]') || '').toLowerCase(), filtered = records.filter(row => [row.request_number, row.source_name, row.requester_name].some(value => String(value || '').toLowerCase().includes(term)));
        const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 10), escape = data.escape;
        return { draw: Number(params.get('draw')) || 0, recordsTotal: records.length, recordsFiltered: filtered.length, data: (length === -1 ? filtered.slice(start) : filtered.slice(start, start + length)).map(row => ({
            request_number: escape(row.request_number), source_location: escape(row.source_name), requested_by: escape(row.requester_name), created_at: escape(row.created_at), status: escape(row.status),
            products: (row.lines || []).map(line => escape(line.name) + ' × ' + escape(line.quantity_approved || 0)).join('<br>'),
            action: row.pending_accept ? 'Pending synchronization' : cfg.inventoryAccept ? '<button type="button" class="btn btn-success btn-xs accept-pending-request" data-href="' + escape(new URL('inventory-requests/' + row.id + '/accept', base).href) + '">Accept</button>' : ''
        })) };
    }
    function kind(settings) {
        if (!onPage()) return null; const url = target(settings.url), app = new URL(base); if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
        const path = url.pathname.slice(app.pathname.length), method = String(settings.type || settings.method || 'GET').toUpperCase();
        const route = offlineDashboardPolicy.posRoute(url.href, base);
        if (method === 'DELETE' && route?.id) return ['delete', route.id];
        if (['POST', 'PUT', 'PATCH'].includes(method) && (path === 'pos' || route?.kind === 'edit' || route?.kind === 'record')) return ['save', route?.id];
        if (path === 'products/list') return ['search'];
        if (path === 'contacts/customers') return ['customers'];
        if (/^get-contact-due\/(\d+|local-[a-f0-9-]+)$/.test(path)) return ['due', path.split('/')[1]];
        if (path === 'sells' && onPage().kind === 'list') return ['table'];
        if (/^sells\/\w[\w-]*$/.test(path)) return ['detail', path.split('/')[1]];
        if (/get_product_row\//.test(path)) return ['row'];
        if (path === 'sells/pos/get_payment_row') return ['payment'];
        if (path === 'sells/pos/get-recent-transactions') return ['recent'];
        if (path === 'sells/pos/get-product-suggestion' || path.startsWith('sells/pos/get-featured-products/')) return ['suggestions'];
        if (path === 'sales/validate-referral-code') return ['referral'];
        if (path === 'expenses/create' && method === 'GET') return ['expense-form'];
        if (path === 'expenses' && method === 'POST') return ['expense-create'];
        if (path === 'cash-register/register-details' && method === 'GET') return ['register'];
        if (/^cash-register\/close-register(?:\/\d+)?$/.test(path)) return [method === 'POST' ? 'register-close' : 'register-close-form'];
        if (path === 'sells' && parameters(settings).get('suspended') === '1') return ['suspended'];
        if (path === 'sells/pos/get-types-of-service-details') return ['service'];
        if (path === 'sells/pos/get-reward-details') return ['rewards'];
        if (path === 'contacts' && method === 'POST') return ['contact-create'];
        if (['contacts/check-contacts-id', 'check-mobile'].includes(path)) return ['contact-check', path];
        if (path === 'inventory-requests/pending-count') return ['inventory-count'];
        if (path === 'inventory-requests/pending-acceptance') return ['inventory-incoming'];
        if (path === 'pos/inventory-request' && method === 'POST') return ['inventory-create'];
        if (/^inventory-requests\/(\d+|local-[a-f0-9-]+)\/accept$/.test(path) && method === 'POST') return ['inventory-accept', path.split('/')[1]];
        return null;
    }
    async function read(type, settings) {
        const params = parameters(settings), cfg = await config();
        if (type[0] === 'expense-form') {
            const html = cfg.modals?.['expense:' + params.get('location_id')];
            if (!cfg.expenseCreate || !html) throw new Error('The expense form is not prepared at this location.'); return html;
        }
        if (type[0] === 'expense-create') return lock(async () => {
            if (!cfg.expenseCreate || !cfg.registerId) throw new Error('An open register and expense permission are required.');
            await registerOpen(cfg);
            const form = parse(settings.data), total = number(form.final_total, cfg);
            if (!Number.isFinite(total) || total <= 0) throw new Error('Enter a positive expense amount.');
            if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(form.location_id))) throw new Error('Select an assigned location.');
            if (cfg.registerLocation && Number(cfg.registerLocation) !== Number(form.location_id)) throw new Error('Select the original register location.');
            let paid = 0;
            for (const payment of Object.values(form.payment || {})) {
                const amount = number(payment.amount || 0, cfg); if (!Number.isFinite(amount) || amount < 0) throw new Error('Enter valid payment amounts.'); paid += amount;
                if (payment.method === 'advance') throw new Error('Advance-balance payments require an online save.');
                for (const secret of ['card_number', 'card_security', 'card_month', 'card_year', 'card_holder_name']) if (payment[secret]) throw new Error('Card credentials require an online save.');
            }
            if (paid > total + 0.0001) throw new Error('Expense payments cannot exceed the expense amount.');
            const dom = document.getElementById('add_expense_modal_form'), earlier = dom?.dataset.offlineOperation && (await offlineStore.pending()).find(row => row.id === dom.dataset.offlineOperation);
            if (earlier) {
                if (JSON.stringify(earlier.payload.form) !== JSON.stringify(form)) throw new Error('This expense is already saved. Synchronize it before making changes.');
                return { success: true, msg: 'Expense already saved on this device.', operationId: earlier.id };
            }
            const operationId = await syncManager.enqueue('posExpense.create', { registerId: cfg.registerId, form }, String(form.location_id));
            if (dom) dom.dataset.offlineOperation = operationId;
            return { success: true, msg: 'Expense saved on this device for synchronization.', operationId };
        });
        if (type[0] === 'register-close-form') {
            await registerOpen(cfg);
            if (!cfg.modals?.closeRegister) throw new Error('The register closing form has not been prepared offline.');
            return cfg.modals.closeRegister.replace(/(<div\b[^>]*class=["'][^"']*modal-body[^"']*["'][^>]*>)/i, '$1<p class="alert alert-info">Last downloaded totals. Enter the cash counted on this device. Closing will synchronize after all saved sales and expenses are confirmed.</p>');
        }
        if (type[0] === 'register-close') return lock(async () => {
            if (!cfg.modals?.closeRegister || !cfg.registerId) throw new Error('The register closing form is not prepared.');
            await registerOpen(cfg);
            const form = parse(settings.data), amount = number(form.closing_amount, cfg);
            if (!Number.isFinite(amount) || amount < 0) throw new Error('Enter a valid closing amount.');
            const operationId = await syncManager.enqueue('posRegister.close', { registerId: cfg.registerId, form }, String(cfg.registerLocation || 'business'));
            return { success: true, msg: 'Register closing saved. Reconnect to synchronize saved sales and expenses before this register closes.', operationId };
        });
        if (type[0] === 'register') {
            if (!cfg.modals?.register) throw new Error('Register details were not prepared offline.');
            return cfg.modals.register.replace(/(<div\b[^>]*class=["'][^"']*modal-body[^"']*["'][^>]*>)/i, '$1<p class="alert alert-info">Last downloaded register details. Pending offline sales and expenses are confirmed after synchronization.</p>');
        }
        if (type[0] === 'suspended') {
            const records = [...(await data.state()).records.values()].filter(row => Number(row.is_suspend) === 1);
            return '<div class="modal-dialog modal-lg"><div class="modal-content"><div class="modal-header"><button type="button" class="close" data-dismiss="modal">×</button><h4 class="modal-title">Suspended sales</h4></div><div class="modal-body">' + records.map(row => '<div class="well"><strong>' + data.escape(row.invoice_no) + '</strong> ' + data.escape(row.contact_name) + ' — ' + data.escape(row.final_total) + (cfg.permissions.update ? ' <a class="btn btn-primary" href="' + data.escape(new URL('pos/' + row.id + '/edit', base).href) + '">Edit sale</a>' : '') + (cfg.permissions.delete ? ' <a class="btn btn-danger delete-sale is_suspended" href="' + data.escape(new URL('pos/' + row.id, base).href) + '">Delete</a>' : '') + '</div>').join('') + (!records.length ? '<p>No saved suspended sales.</p>' : '') + '</div></div></div>';
        }
        if (type[0] === 'referral') {
            const clean = value => String(value || '').toUpperCase().replace(/[ :\-]/g, ''), code = clean(params.get('code'));
            const person = code && cfg.referrals?.find(row => clean(row.code) === code || clean(row.code) === 'REF' + code);
            return person ? { is_valid: true, user_id: person.id, name: person.name, referral_code: person.code, msg: data.escape('Staff Verified: ' + person.name + ' (' + person.code + ')') } : { is_valid: false, msg: 'Referral code is not in the downloaded staff data. Verify online after reconnecting.' };
        }
        if (type[0] === 'service') {
            const service = cfg.services?.[params.get('location_id') + ':' + params.get('types_of_service_id')];
            if (!service) throw new Error('This service is not downloaded at this location.'); return service;
        }
        if (type[0] === 'rewards') {
            const customer = (await offlineStore.get('pos-customers', params.get('customer_id')))?.data.record;
            return customer?.rewards || { points: 0 };
        }
        if (type[0] === 'contact-create') return createContact(settings.data, cfg);
        if (type[0] === 'contact-check') {
            const rows = (await offlineStore.list('pos-customers')).map(row => row.data.record);
            const exists = rows.some(row => type[1] === 'check-mobile' ? row.mobile && row.mobile === params.get('mobile_number') : row.contact_id && row.contact_id === params.get('contact_id'));
            return type[1] === 'check-mobile' ? { is_mobile_exists: exists } : !exists;
        }
        if (type[0].startsWith('inventory-')) return inventory(type, settings, params, cfg);
        if (type[0] === 'row') return productRow(settings.url, Object.fromEntries(params));
        if (type[0] === 'due') return (await customerRecord(type[1], cfg))?.due || '';
        if (type[0] === 'customers') return (await offlineStore.list('pos-customers')).map(item => item.data.record).filter(row => [row.text, row.mobile].some(value => String(value || '').toLowerCase().includes((params.get('q') || '').toLowerCase()))).slice(0, 50).map(row => ({ ...row, ...(cfg.groups?.[row.customer_group_id] || {}), id: row.id, text: data.escape(row.text), mobile: data.escape(row.mobile), supplier_business_name: data.escape(row.supplier_business_name), discount_percent: cfg.groups?.[row.customer_group_id]?.amount || 0 }));
        if (['search', 'suggestions'].includes(type[0])) {
            const locationId = params.get('location_id') || target(settings.url).pathname.split('get-featured-products/')[1], term = (params.get('term') || '').toLowerCase();
            const rows = (await offlineStore.list('pos-products')).map(item => item.data.record).filter(row => Number(row.location_id) === Number(locationId) && [row.name, row.sub_sku, row.variation].some(value => String(value || '').toLowerCase().includes(term)) && (!params.get('category_id') || params.get('category_id') === 'all' || [row.category_id, row.sub_category_id].map(String).includes(params.get('category_id'))) && (!params.get('brand_id') || params.get('brand_id') === 'all' || String(row.brand_id) === params.get('brand_id')));
            if (type[0] === 'search') return rows.slice(0, 50).map(row => ({ ...row, variation_group_price: row.group_prices?.[params.get('price_group')], name: data.escape(row.name), variation: data.escape(row.variation), sub_sku: data.escape(row.sub_sku), rows: undefined, suggestion: undefined }));
            if (target(settings.url).pathname.includes('get-featured-products/')) return rows.map(row => row.featured || '').join('');
            const start = Math.max(0, Number(params.get('page') || 1) - 1) * 20; return rows.slice(start, start + 20).map(row => row.suggestion).join('') || '<input type="hidden" id="no_products_found" value="1">';
        }
        if (type[0] === 'payment') {
            const html = cfg.payments?.[params.get('location_id')]; if (!html) throw new Error('Payment options for this location are not downloaded.');
            return html.replace(/__POS_PAYMENT__/g, String(Math.max(0, Number(params.get('row_index')) || 0)));
        }
        const state = await data.state();
        if (type[0] === 'detail') { const record = state.get(type[1]); if (!record?.detail_html || record.pending_operation) throw new Error('Open the saved sale with Edit to inspect pending local changes.'); return record.detail_html; }
        const records = [...state.records.values()];
        if (type[0] === 'recent') return records.filter(row => Number(row.created_by) === Number(window.OfflineConfig.userId) && (params.get('status') === 'quotation' ? row.sub_status === 'quotation' : params.get('status') === 'draft' ? row.status === 'draft' && !row.sub_status : row.status === params.get('status'))).sort((a, b) => String(b.transaction_date).localeCompare(String(a.transaction_date))).slice(0, 10).map(row => data.recent(cfg.recentRow || '', row)).join('');
        const term = (params.get('search[value]') || '').toLowerCase();
        const rows = records.filter(row => ['location_id', 'payment_status', 'created_by', 'shipping_status'].every(field => !params.get(field) || String(row[field]) === params.get(field)) && (!params.get('customer_id') || String(row.contact_id) === params.get('customer_id')) &&
            (!params.get('start_date') || String(row.transaction_date).slice(0, 10) >= params.get('start_date')) && (!params.get('end_date') || String(row.transaction_date).slice(0, 10) <= params.get('end_date')) && [row.invoice_no, row.contact_name, row.mobile, row.location_name].some(value => String(value || '').toLowerCase().includes(term)));
        const column = params.get('columns[' + (params.get('order[0][column]') || 1) + '][data]') || 'transaction_date'; rows.sort((a, b) => String(a[column] || '').localeCompare(String(b[column] || ''), undefined, { numeric: true }) * (params.get('order[0][dir]') === 'asc' ? 1 : -1));
        const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
        const currency = n => '<span class="display_currency" data-currency_symbol="true" data-orig-value="' + Number(n || 0) + '">' + Number(n || 0) + '</span>';
        return { draw: Number(params.get('draw')) || 0, recordsTotal: records.length, recordsFiltered: rows.length, data: (length === -1 ? rows.slice(start) : rows.slice(start, start + length)).map(row => {
            const saved = { ...row.row }, id = row.id, edit = new URL('pos/' + id + '/edit', base).href;
            if (row.pending_shipping || Object.hasOwn(row, 'shipping_status')) {
                const label = data.escape(cfg.shippingStatuses?.[row.shipping_status] || row.shipping_status || '');
                saved.shipping_status = !label ? '' : saved.shipping_status?.includes('<span')
                    ? saved.shipping_status.replace(/(<span\b[^>]*>)[\s\S]*?(<\/span>)/i, (_, open, close) => open + label + close) : label;
            }
            const action = saved.action || '<div class="btn-group"><button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline  tw-dw-btn-info tw-w-max dropdown-toggle" data-toggle="dropdown" aria-expanded="false">' + data.escape(window.LANG?.actions || 'Actions') + '<span class="caret"></span><span class="sr-only">Toggle Dropdown</span></button><ul class="dropdown-menu dropdown-menu-left" role="menu">' +
                (cfg.permissions.update ? '<li><a target="_blank" href="' + edit + '"><i class="fas fa-edit"></i> ' + data.escape(window.LANG?.edit || 'Edit') + '</a></li>' : '') +
                (cfg.permissions.delete ? '<li><a class="delete-sale" href="' + new URL('pos/' + id, base).href + '"><i class="fas fa-trash"></i> ' + data.escape(window.LANG?.delete || 'Delete') + '</a></li>' : '') + '</ul></div>';
            return { ...saved, action,
                transaction_date: data.escape(typeof window.moment === 'function' ? window.moment(row.transaction_date).format(window.moment_date_format + ' ' + window.moment_time_format) : row.transaction_date), invoice_no: data.escape(row.invoice_no),
                conatct_name: data.escape(row.contact_name), mobile: data.escape(row.mobile), business_location: data.escape(row.location_name), final_total: currency(row.final_total), total_paid: currency(row.total_paid), total_remaining: currency(Number(row.final_total) - Number(row.total_paid || 0)),
                payment_status: row.pending_operation ? data.escape('Pending synchronization') : saved.payment_status || data.escape(row.payment_status), payment_methods: saved.payment_methods || '', return_due: saved.return_due || currency(0), shipping_status: saved.shipping_status || '', total_items: saved.total_items || Object.keys(row.form?.products || {}).length,
                types_of_service_name: saved.types_of_service_name || '', service_custom_field_1: saved.service_custom_field_1 || '', added_by: saved.added_by || '', additional_notes: data.escape(row.additional_notes), staff_note: data.escape(row.staff_note), shipping_details: data.escape(row.shipping_details), table_name: saved.table_name || '', waiter: saved.waiter || '' };
        }) };
    }
    if (window.jQuery) jQuery.ajaxTransport('+*', settings => {
        const type = kind(settings), hasLocalReferences = type?.[0] === 'save' && [...new URLSearchParams(settings.data || {}).values()].some(value => /^local-[a-f0-9-]+$/.test(value));
        if (!type || (!local() && !type[1]?.startsWith('local-') && !hasLocalReferences)) return; let cancelled = false;
        return { send(headers, complete) { (async () => {
            await offlineStore.identity(); const result = type[0] === 'save' ? await lock(() => save(settings.data, type[1])) : type[0] === 'delete' ? await lock(() => remove(type[1])) : await read(type, settings);
            if (['save', 'delete'].includes(type[0]) && navigator.onLine && offlineApp.connected) syncManager.syncAll().catch(error => notify(error.message, true));
            if (!cancelled) complete(200, 'OK', typeof result === 'string' ? { text: result } : { json: result }, 'Content-Type: ' + (typeof result === 'string' ? 'text/html' : 'application/json'));
        })().catch(error => { notify(error.message, true); window.enable_pos_form_actions?.(); if (!cancelled) complete(422, 'Offline validation', { json: { success: false, msg: error.message } }, 'Content-Type: application/json'); }); }, abort() { cancelled = true; } };
    });
    async function send(item, owner) {
        const { entityId, display, editHtml, ...payload } = structuredClone(item.payload);
        if (payload.dependsOn) {
            const accepted = (await offlineStore.get('pos-action-results', payload.dependsOn))?.data || (await offlineStore.get('pos-results', payload.dependsOn))?.data;
            if (!accepted?.record || accepted.record.deleted) return { accepted: false, errorCode: 'dependency', message: 'The previous sale action must synchronize first.' };
            payload.version = accepted.record.version;
        }
        delete payload.dependsOn;
        if (String(payload.form?.contact_id).startsWith('local-')) {
            const accepted = (await offlineStore.list('party-results')).find(row => row.data.entityId === payload.form.contact_id && !row.data.record.deleted);
            if (!accepted) return { accepted: false, errorCode: 'dependency', message: 'The customer must synchronize first. This sale remains saved.' };
            payload.form.contact_id = accepted.data.record.id;
        }
        for (const line of Object.values(payload.form?.products || {})) {
            if (!String(line.product_id).startsWith('local-')) continue;
            const result = (await offlineStore.get('catalogue-created', String(line.product_id).slice(6), String(payload.form.location_id)))?.data;
            if (!result || result.type !== 'product.create' || !result.record?.variations?.[0]?.id) return { accepted: false, errorCode: 'dependency', message: 'The new product must synchronize first. This sale remains saved.' };
            line.product_id = result.record.id; line.variation_id = result.record.variations[0].id;
        }
        const abort = new AbortController(), timer = setTimeout(() => abort.abort(), 25000); let response, result;
        try { response = await fetch(new URL('offline/pos/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: abort.signal,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) }); result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {}; }
        finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : result.errorCode || String(response.status), errors: result.errors, message: result.message || 'POS synchronization failed. Your sale remains saved.' };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id < 1 || (payload.targetId && payload.targetId !== result.record.id) ||
            (item.type === 'pos.delete' ? result.record.deleted !== true : !/^[a-f0-9]{64}$/.test(result.record.version || ''))) return { accepted: false, message: 'A matching sale confirmation is required. Your entry remains saved.' };
        if (result.record.deleted) await offlineStore.put('pos-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope);
        else await offlineStore.put('pos-records', String(result.record.id), { record: { ...result.record, form: data.confirmedForm(payload.form, result.record, await config()), edit_html: editHtml } }, 'business', owner.scope);
        for (const stock of result.stocks || []) {
            const saved = await offlineStore.get('pos-products', stock.id);
            if (saved && Number.isFinite(stock.quantity) && (!saved.data.record.stockVerifiedAt || saved.data.record.stockVerifiedAt <= result.stockVerifiedAt)) await offlineStore.put('pos-products', stock.id, { record: { ...saved.data.record, qty_available: stock.quantity, stockVerifiedAt: result.stockVerifiedAt } }, 'business', owner.scope);
        }
        await offlineStore.put('pos-results', item.id, { record: result.record, entityId }, 'business', owner.scope); return result;
    }
    for (const name of ['create', 'update', 'delete']) syncManager.register('pos.' + name, send);
    async function sendSupport(item, owner) {
        const closing = item.type === 'posRegister.close';
        if (closing && (await offlineStore.pending()).some(row => row.id !== item.id && ['pos.create', 'pos.update', 'pos.delete', 'posExpense.create'].includes(row.type) && Number(row.payload.registerId) === Number(item.payload.registerId))) return { accepted: false, errorCode: 'dependency', message: 'Synchronize or resolve all saved sales and expenses before closing this register.' };
        const abort = new AbortController(), timer = setTimeout(() => abort.abort(), 25000); let response, result;
        try {
            response = await fetch(new URL(closing ? 'offline/pos/register/close' : 'offline/pos/expenses/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: abort.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...item.payload }) });
            result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors, message: result.message || 'Expense synchronization failed. The expense remains saved.' };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id < 1 || (closing && (result.record.id !== Number(item.payload.registerId) || result.record.closed !== true))) return { accepted: false, message: 'A matching server confirmation is required.' };
        await offlineStore.put(closing ? 'pos-register-results' : 'pos-expense-results', item.id, result, 'business', owner.scope); return result;
    }
    syncManager.register('posExpense.create', sendSupport);
    syncManager.register('posRegister.close', sendSupport);
    document.addEventListener?.('reset', event => {
        if (event.target.id === 'quick_add_contact') delete event.target.dataset.offlineEntity;
    }, true);
    document.addEventListener?.('submit', event => {
        const form = event.target;
        if (!onPage() || !local() || !form.action || target(form.action).href !== new URL('cash-register/close-register', base).href) return;
        event.preventDefault(); event.stopImmediatePropagation();
        const serialized = new URLSearchParams(new FormData(form)).toString();
        read(['register-close'], { url: form.action, data: serialized }).then(result => { notify(result.msg); if (window.jQuery) jQuery(form).closest('.modal').modal('hide'); }).catch(error => notify(error.message, true));
    }, true);
    const reported = new Map();
    async function recoverPaymentFailures() {
        if (!onPage() || !navigator.onLine || !offlineApp.connected) return;
        const cfg = await config(), owner = await offlineStore.identity(); let recovered = false;
        await lock(async () => {
            for (const item of await offlineStore.pending()) {
                if (item.type !== 'pos.create' && item.type !== 'pos.update') continue;
                if (item.status !== 'conflict' || item.errorCode !== 'validation' ||
                    !Object.values(item.errors || {}).flat().includes('Select an available payment method.')) continue;
                const allowed = cfg.paymentMethods?.[item.payload.form?.location_id], payments = Object.values(item.payload.form?.payment || {});
                if (!allowed || !payments.length || payments.some(payment => !allowed.includes(payment.method))) continue;
                // A confirmed 422 wrote no sale. Retry the identical operation once for this fix.
                if (await offlineStore.get('pos-payment-recovery', item.id)) continue;
                item.status = 'pending'; delete item.error; delete item.errorCode; delete item.errors;
                await offlineStore.update(item);
                await offlineStore.put('pos-payment-recovery', item.id, { version: 29 }, 'business', owner.scope); recovered = true;
            }
        });
        if (recovered) { await offlineApp.render?.(); await syncManager.syncAll(); }
    }
    async function report() {
        if (!onPage()) return;
        try { for (const item of (await offlineStore.pending()).filter(row => row.type.startsWith('pos.') || row.type.startsWith('posExpense.') || row.type.startsWith('posRegister.'))) {
            if (item.error && reported.get(item.id) !== item.error) {
                reported.set(item.id, item.error);
                const signature = JSON.stringify([item.error, item.errors || {}]), previous = await offlineStore.get('pos-notices', item.id);
                if (previous?.data.signature !== signature) {
                    notify([...new Set(Object.values(item.errors || {}).flat())].join(' ') || item.error, true);
                    await offlineStore.put('pos-notices', item.id, { signature });
                }
            }
            else if (!reported.has(item.id)) reported.set(item.id, 'pending');
        } for (const item of await offlineStore.list('pos-results')) { if (reported.has(item.key) && reported.get(item.key) !== 'accepted') notify('POS action synchronized: ' + item.data.record.invoice_no); reported.set(item.key, 'accepted'); }
        for (const collection of ['pos-expense-results', 'pos-register-results']) for (const item of await offlineStore.list(collection)) {
            if (reported.has(item.key) && reported.get(item.key) !== 'accepted') notify(collection === 'pos-register-results' ? 'Register closing synchronized.' : 'Expense synchronized: ' + item.data.record.ref_no);
            reported.set(item.key, 'accepted');
        } } catch (error) { /* Locked or expired account. */ }
    }
    window.addEventListener('offline:changed', report);
    window.addEventListener('offline:connected', () => recoverPaymentFailures().catch(error => notify(error.message, true)));
    async function capture() {
        if (!onPage() || local() || document.documentElement.dataset.offlineProductPage === 'true') return;
        try {
            const cfg = await config();
            await customerRecord(cfg.defaultCustomer?.id || document.getElementById('default_customer_id')?.value, cfg);
            await seedEditRecord(onPage()?.id, cfg);
            if (initialPage) {
                const owner = await offlineStore.identity();
                await offlineStore.put('pos-pages', target(location.href).href, { html: initialPage }, 'business', owner.scope);
            }
        } catch (error) { /* A locked account must not persist this form. */ }
    }
    if (window.jQuery) jQuery(document)?.ajaxSuccess?.(async (event, xhr, settings, response) => {
        const type = kind(settings)?.[0];
        if (!onPage() || !['customers', 'row'].includes(type)) return;
        try {
            const owner = await offlineStore.identity();
            if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
            if (type === 'row') { if (response?.success && response.offline_meta) await storeSelectedProduct(response.offline_meta, await config()); return; }
            if (!Array.isArray(response)) return;
            for (const record of response) {
                if (!Number.isInteger(Number(record.id)) || Number(record.id) <= 0 || String(record.business_id) !== owner.businessId ||
                    !['customer', 'both'].includes(record.type) || record.contact_status !== 'active') continue;
                await offlineStore.put('pos-customers', String(record.id), { record }, 'business', owner.scope);
            }
        } catch (error) { /* A failed local write must preserve the online customer lookup. */ }
    });
    if (window.jQuery) jQuery(capture); window.addEventListener('offline:connected', capture);
    window.offlinePos = { isLocal: local, productRow, parse, parameters, addQuickProduct, recoverPaymentFailures, save: (serialized, id) => lock(() => save(serialized, id)), remove: id => lock(() => remove(String(id))), state: data.state,
        handlesForm: form => Boolean(onPage() && local() && ['add_pos_sell_form', 'edit_pos_sell_form', 'quick_add_contact', 'add_expense_modal_form', 'pos_inventory_request_form', 'quick_add_product_form'].includes(form.id)),
        canRead: settings => Boolean(kind(settings) && local()) };
})();

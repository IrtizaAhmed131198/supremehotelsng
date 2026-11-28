/* Shared POS state for the original pages and the service worker. */
(function (root) {
    'use strict';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const stripSecrets = html => html.replace(/<input\b[^>]*>/gi, tag => /(?:name|id)=["'](?:[^"']*\[)?(?:card_number|card_security|card_month|card_year|card_holder_name)(?:\]|_\w+)?["']/i.test(tag) || /name=["']_token["']/i.test(tag) ? tag.replace(/value=["'][^"']*["']/i, 'value=""') : tag);
    async function state() {
        const records = new Map((await offlineStore.list('pos-records')).map(item => [String(item.data.record.id), item.data.record]));
        const results = await offlineStore.list('pos-results'), aliases = new Map(results.map(item => [String(item.data.entityId), String(item.data.record.id)])), accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('pos.'));
        for (const item of operations) {
            if (accepted.has(item.id) || (item.status === 'conflict' && item.type !== 'pos.create')) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type === 'pos.delete') { records.delete(key); continue; }
            const old = records.get(key) || {}, form = item.payload.form;
            records.set(key, { ...old, ...item.payload.display, id: old.id || item.payload.targetId || key, version: old.version || item.payload.version,
                stock_base_status: old.stock_base_status ?? old.status ?? null, stock_base_lines: old.stock_base_lines ?? old.lines ?? [],
                invoice_no: old.invoice_no || 'LOCAL-' + item.id.slice(0, 8), location_id: Number(form.location_id), contact_id: String(form.contact_id).startsWith('local-') ? form.contact_id : Number(form.contact_id),
                status: ['quotation', 'proforma'].includes(form.status) ? 'draft' : form.status, sub_status: ['quotation', 'proforma'].includes(form.status) ? form.status : null,
                is_suspend: Number(form.is_suspend || 0), form, edit_html: item.payload.editHtml, pending_operation: item.id });
        }
        for (const item of await offlineStore.list('pos-deletions')) records.delete(String(item.data.id));
        const confirmedActions = new Set((await offlineStore.list('pos-action-results')).map(item => item.key));
        for (const item of (await offlineStore.pending()).filter(item => ['posShipping.update', 'posReturn.create', 'posInvoice.prepare', 'posNotification.send'].includes(item.type))) {
            if (confirmedActions.has(item.id) || item.status === 'conflict') continue;
            const previous = records.get(String(item.payload.targetId)); if (!previous) continue;
            const record = { ...previous }; records.set(String(item.payload.targetId), record);
            record.pending_action = item.id;
            if (item.type === 'posShipping.update') { Object.assign(record, item.payload.form); record.pending_shipping = true; }
            if (item.type === 'posReturn.create') record.pending_return_form = item.payload.form;
        }
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    function edit(record, base) {
        if (!record?.edit_html) throw new Error('This sale edit form is not prepared for offline use.');
        let html = stripSecrets(record.edit_html);
        const form = { ...record.form };
        if (record.pending_shipping) for (const name of ['shipping_details', 'shipping_address', 'shipping_status', 'delivered_to', 'delivery_person', 'shipping_custom_field_1', 'shipping_custom_field_2', 'shipping_custom_field_3', 'shipping_custom_field_4', 'shipping_custom_field_5']) if (Object.hasOwn(record, name)) form[name] = record[name];
        html = offlineWorkspaceRender.fill(html, form, { default_customer_id: record.contact_id, default_customer_name: record.contact_name,
            default_customer_balance: record.customer?.balance ?? 0 });
        // New rows have no database IDs until the first synchronization confirms them.
        for (const [group, field, anchor] of [['products', 'transaction_sell_lines_id', 'product_id'], ['payment', 'payment_id', 'amount']]) {
            const pattern = new RegExp('<input\\b[^>]*\\bname=["\']' + group + '\\[([^\\]]+)\\]\\[' + anchor + '\\]["\'][^>]*>', 'gi');
            html = html.replace(pattern, (tag, index) => {
                const id = record.form?.[group]?.[index]?.[field], name = group + '[' + index + '][' + field + ']';
                if (!Number.isInteger(Number(id)) || Number(id) <= 0 || html.includes('name="' + name + '"') || html.includes("name='" + name + "'")) return tag;
                return tag + '<input type="hidden" name="' + escape(name) + '" value="' + Number(id) + '">';
            });
        }
        if (Number(record.form?.change_return_id) > 0 && !/name=["']change_return_id["']/.test(html)) {
            html = html.replace(/<\/form>/i, '<input type="hidden" name="change_return_id" value="' + Number(record.form.change_return_id) + '"></form>');
        }
        html = html.replace(/<form\b[^>]*\bid=["'](?:add|edit)_pos_sell_form["'][^>]*>/i, tag => tag.replace(/\bid=["'][^"']*["']/, 'id="edit_pos_sell_form"').replace(/\baction=["'][^"']*["']/, 'action="' + escape(new URL('pos/' + record.id, base).href) + '"'));
        // Native framework POST handlers already use the edit form's action; the offline transport reads its ID.
        html = html.replace(/<script\b[^>]*\bid=["']offline_pos_record["'][^>]*>[\s\S]*?<\/script>/i, '');
        return html.replace(/<\/body>/i, () => '<script type="application/json" id="offline_pos_record">' + JSON.stringify({ ...record, edit_html: undefined, detail_html: undefined, form: undefined }).replace(/</g, '\\u003c') + '</script></body>');
    }
    function recent(template, record) {
        return template.replace(/__POS_(ID|INVOICE|TOTAL|CUSTOMER)__/g, (_, field) => escape(({ ID: record.id, INVOICE: record.invoice_no, TOTAL: record.final_total || 0, CUSTOMER: record.contact_name || '' })[field]));
    }
    function confirmedForm(source, record, cfg = {}) {
        const form = structuredClone(source), usedLines = new Set(), usedPayments = new Set();
        const number = value => Number(String(value ?? 0).split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.'));
        if (Array.isArray(record.lines)) for (const line of Object.values(form.products || {})) {
            const candidates = record.lines.filter(saved => !usedLines.has(saved.id) && String(saved.product_id) === String(line.product_id) && String(saved.variation_id) === String(line.variation_id));
            const saved = candidates.find(saved => String(saved.id) === String(line.transaction_sell_lines_id)) || candidates[0];
            if (saved) { line.transaction_sell_lines_id = saved.id; usedLines.add(saved.id); } else delete line.transaction_sell_lines_id;
        }
        if (Array.isArray(record.payments)) for (const payment of Object.values(form.payment || {})) {
            const candidates = record.payments.filter(saved => !usedPayments.has(saved.id) && !Number(saved.is_return) && (saved.method || 'cash') === (payment.method || 'cash'));
            const saved = candidates.find(saved => String(saved.id) === String(payment.payment_id)) || candidates.find(saved => Math.abs(Number(saved.amount) - number(payment.amount)) < 0.0001);
            if (saved) { payment.payment_id = saved.id; usedPayments.add(saved.id); } else delete payment.payment_id;
        }
        if (Array.isArray(record.payments)) {
            const change = record.payments.find(payment => Number(payment.is_return));
            if (change) form.change_return_id = change.id; else delete form.change_return_id;
        }
        return form;
    }
    function returnPage(record) {
        const html = record?.action_views?.return;
        if (!html) throw new Error('This return form has not been prepared offline. Open the sale list online first.');
        return offlineWorkspaceRender.fill(stripSecrets(html), record.pending_return_form || {});
    }
    root.offlinePosData = { state, edit, returnPage, confirmedForm, recent, escape, stripSecrets };
})(globalThis);

/* Shared order overlays and native form hydration, also used by the worker. */
(function (root) {
    'use strict';
    async function state() {
        const records = new Map((await offlineStore.list('sales-order-records')).map(row => [String(row.data.record.id), row.data.record]));
        const results = await offlineStore.list('sales-order-results'), aliases = new Map(results.map(row => [row.data.entityId, String(row.data.record.id)]));
        const accepted = new Set(results.map(row => row.key));
        const operations = (await offlineStore.pending()).filter(row => row.type.startsWith('salesOrder.'));
        for (const item of operations) {
            if (accepted.has(item.id)) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId, old = records.get(key) || {};
            if (item.type === 'salesOrder.delete') { records.delete(key); continue; }
            const form = item.payload.form || {};
            records.set(key, { ...old, ...item.payload.display, ...form, form: item.type === 'salesOrder.status' ? { ...old.form, status: form.status } : form,
                id: old.id || item.payload.targetId || key, version: old.version || item.payload.version,
                invoice_no: old.invoice_no || 'LOCAL-' + item.id.slice(0, 8), edit_html: item.payload.editHtml || old.edit_html, pending_operation: item.id });
        }
        for (const row of await offlineStore.list('sales-order-deletions')) records.delete(String(row.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    function edit(record, base) {
        if (!record?.edit_html) throw new Error('This order edit form has not been downloaded.');
        let html = offlineWorkspaceRender.fill(offlinePosData.stripSecrets(record.edit_html), record.form || {}, {
            default_customer_id: record.contact_id, default_customer_name: record.contact_name, default_customer_balance: record.customer?.balance || 0
        });
        html = html.replace(/<form\b[^>]*\bid=["'](?:add|edit)_sell_form["'][^>]*>/i, tag => tag.replace(/\bid=["'][^"']*["']/i, 'id="edit_sell_form"').replace(/\baction=["'][^"']*["']/i, 'action="' + offlinePosData.escape(new URL('pos/' + record.id, base).href) + '"'));
        // A local create becomes an edit after its first acknowledgement; preserve native line identities.
        html = html.replace(/<input\b[^>]*\bname=["']products\[([^\]]+)\]\[product_id\]["'][^>]*>/gi, (tag, index) => {
            const id = record.form?.products?.[index]?.transaction_sell_lines_id, name = 'products[' + index + '][transaction_sell_lines_id]';
            return Number(id) > 0 && !html.includes('name="' + name + '"') ? tag + '<input type="hidden" name="' + name + '" value="' + Number(id) + '">' : tag;
        });
        html = html.replace(/<script\b[^>]*\bid=["']offline_sales_order_record["'][^>]*>[\s\S]*?<\/script>/i, '');
        return html.replace(/<\/body>/i, () => '<script type="application/json" id="offline_sales_order_record">' + JSON.stringify({ ...record, edit_html: undefined, detail_html: undefined, form: undefined }).replace(/</g, '\\u003c') + '</script></body>');
    }
    root.offlineSalesOrdersData = { state, edit };
})(globalThis);

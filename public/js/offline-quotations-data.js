/* Scoped quotation records shared by native pages and the service worker. */
(function (root) {
    'use strict';
    async function state() {
        const records = new Map((await offlineStore.list('quotation-records')).map(row => [String(row.data.record.id), row.data.record]));
        const results = await offlineStore.list('draft-results'), aliases = new Map();
        for (const row of results) if (row.data.record?.id) aliases.set('local-' + row.key, String(row.data.record.id));
        for (const item of await offlineStore.pending()) {
            if (!item.type.startsWith('quotation.') || await offlineStore.get('draft-results', item.id)) continue;
            const id = String(item.payload.targetId || item.payload.entityId || 'local-' + item.id), old = records.get(id) || {};
            if (item.type === 'quotation.delete') { records.delete(id); continue; }
            const form = item.payload.form || old.form;
            records.set(id, { ...old, ...form, ...item.payload.display, id: old.id || id, version: old.version || item.payload.version, form, status: 'draft', sub_status: item.type === 'quotation.convert' || item.payload.convertToProforma ? 'proforma' : 'quotation', is_quotation: 1,
                invoice_no: old.invoice_no || form?.invoice_no || '', total_items: form?.products ? Object.keys(form.products).length : old.total_items,
                edit_html: item.payload.editHtml || old.edit_html, pending_operation: item.id, transaction_date: item.payload.display?.date || old.transaction_date || form?.transaction_date || new Date(item.createdAt || Date.now()).toISOString() });
        }
        for (const row of await offlineStore.list('quotation-deletions')) records.delete(String(row.data.id));
        return { records, get: id => records.get(aliases.get(String(id)) || String(id)), aliases };
    }
    function edit(record, base) {
        if (!record?.edit_html) throw new Error('This quotation edit page is not downloaded. Open it online first.');
        // Native direct-sale edit form hydration is identical to the shared order form.
        const clean = { ...record, edit_html: record.edit_html.replace(/<script\b[^>]*\bid=["']offline_quotation_record["'][^>]*>[\s\S]*?<\/script>/i, '') };
        if (/id=["']edit_pos_sell_form["']/.test(clean.edit_html)) {
            return offlinePosData.edit(clean, base).replace(/offline_pos_record/g, 'offline_quotation_record');
        }
        let html = offlineSalesOrdersData.edit(clean, base).replace(/offline_sales_order_record/g, 'offline_quotation_record');
        return html;
    }
    root.offlineQuotationsData = { state, edit };
})(globalThis);

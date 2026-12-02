(function (root) {
    'use strict';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
    async function state() {
        const records = new Map((await offlineStore.list('transfer-records')).map(row => [String(row.data.record.id), row.data.record]));
        for (const item of await offlineStore.list('transfer-deletions')) records.delete(String(item.data.id));
        const operations = (await offlineStore.pending()).filter(row => row.type.startsWith('transfer.'));
        for (const item of operations) {
            if (item.type === 'transfer.create') records.set(item.payload.entityId, { ...item.payload.display, ...item.payload.form, shipping_charges: item.payload.display.shipping_charges ?? item.payload.form.shipping_charges, id: item.payload.entityId, pending: true, pending_operation: item.id });
            else if (item.status !== 'conflict') records.delete(String(item.payload.targetId));
        }
        const aliases = new Map((await offlineStore.list('transfer-results')).filter(row => row.data.entityId && !row.data.record?.deleted).map(row => [row.data.entityId, String(row.data.record.id)]));
        return { records, operations, get: id => records.get(String(id)) || records.get(aliases.get(String(id))) };
    }
    function detail(record, cfg) {
        if (!record) throw new Error('This stock transfer is not downloaded or was deleted.');
        if (record.detail_html && !record.pending) return record.detail_html;
        if (!cfg.detail) throw new Error('Prepare stock transfer views online first.');
        const values = { ...record, ref_no: record.ref_no || 'Pending sync', net_total: Number(record.final_total) - Number(record.shipping_charges), status_label: (record.pending ? 'Pending sync · ' : '') + (cfg.statuses?.[record.status === 'completed' ? 'final' : record.status] || record.status) };
        let html = cfg.detail.replace(/<(span|strong|p)\b([^>]*data-offline-transfer=["']([^"']+)["'][^>]*)>[\s\S]*?<\/\1>/gi, (tag, name, attrs, field) => Object.hasOwn(values, field) ? '<' + name + attrs + '>' + escape(values[field]) + '</' + name + '>' : tag);
        const lines = (record.lines || []).map((line, index) => '<tr><td>' + (index + 1) + '</td><td>' + escape(line.name) + '</td><td>' + escape(line.quantity) + ' ' + escape(line.unit) + '</td><td' + (cfg.viewPrices ? '' : ' class="show_price_with_permission no-print"') + '><span class="display_currency" data-currency_symbol="true">' + escape(line.subtotal) + '</span></td></tr>').join('');
        html = html.replace(/(<tbody\b[^>]*data-offline-transfer-lines[^>]*>)[\s\S]*?<\/tbody>/i, (match, open) => open + lines + '</tbody>');
        return html.replace(/<img\b[^>]*>/gi, '');
    }
    async function applyStock(result, owner) {
        for (const stock of result.stock || []) for (const collection of ['transfer-products', 'adjustment-products']) {
            const saved = await offlineStore.get(collection, String(stock.variation_id)), product = saved?.data.record, location = product?.locations?.[stock.location_id];
            if (!location || (location.confirmedAt || 0) > result.confirmedAt) continue;
            location.stock = Number(stock.qty_available); location.confirmedAt = result.confirmedAt;
            if (location.row) {
                const doc = new DOMParser().parseFromString('<table><tbody>' + location.row + '</tbody></table>', 'text/html');
                for (const field of doc.querySelectorAll('input.product_quantity')) { field.setAttribute('data-qty_available', location.stock); field.setAttribute('data-rule-max-value', location.stock); }
                for (const field of doc.querySelectorAll('.qty_available_text')) field.textContent = String(location.stock);
                location.row = doc.querySelector('tbody').innerHTML;
            }
            await offlineStore.put(collection, String(stock.variation_id), { record: product }, 'business', owner.scope);
        }
    }
    root.offlineStockTransfersData = { state, detail, escape, applyStock };
})(globalThis);

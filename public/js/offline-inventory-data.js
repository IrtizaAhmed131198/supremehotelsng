/* Inventory-request records and reusable original-page rendering; also loaded in the worker. */
(function (root) {
    'use strict';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    async function state() {
        const records = new Map((await offlineStore.list('inventory-records')).map(item => [String(item.data.record.id), item.data.record]));
        const results = await offlineStore.list('inventory-results'), aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)])), accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith('inventory.'));
        for (const item of operations) {
            if (accepted.has(item.id) || (item.status === 'conflict' && item.type !== 'inventory.create')) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId, previous = records.get(key) || {}, form = item.payload.form || {};
            if (item.type === 'inventory.delete') { records.delete(key); continue; }
            const record = { ...previous, ...(item.payload.display || {}), id: previous.id || item.payload.targetId || key, version: previous.version || item.payload.version, pending_operation: item.id };
            if (['inventory.create', 'inventory.update'].includes(item.type)) {
                Object.assign(record, form); record.status = 'Pending Approval'; record.request_number ||= 'LOCAL-' + item.id.slice(0, 8); record.created_at ||= new Date(item.createdAt || Date.now()).toISOString();
                record.lines = (form.products || []).map((line, index) => ({ ...(item.payload.display?.lines?.[index] || {}), id: 'local-line-' + line.variation_id, ...line, quantity_requested: line.quantity, quantity_approved: 0, quantity_received: 0,
                    name: item.payload.display?.lines?.[index]?.name || previous.lines?.find(row => Number(row.variation_id) === Number(line.variation_id))?.name || String(line.product_id) }));
            } else if (item.type === 'inventory.approve') {
                record.lines = (record.lines || []).map(line => ({ ...line, quantity_approved: Number(form.approved_lines?.[line.variation_id] || 0) }));
                record.status = form.status === 'Rejected' ? 'Rejected' : record.lines.some(line => line.quantity_approved < Number(line.quantity_requested)) ? 'Partially Approved' : 'Approved';
                record.rejection_reason = form.rejection_reason;
            } else if (item.type === 'inventory.accept') record.pending_accept = true;
            records.set(key, record);
        }
        for (const item of await offlineStore.list('inventory-deletions')) records.delete(String(item.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    function render(html, kind, record, settings = {}) {
        const quantity = value => {
            const parts = Number(value || 0).toFixed(Math.min(6, Math.max(0, Number(settings.quantityPrecision ?? 2)))).split('.');
            parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, settings.thousand ?? ','); return parts.join(settings.decimal || '.');
        };
        const tokens = { NUMBER: record.request_number, SOURCE: record.source_name, DEST: record.destination_name, STATUS: record.status, REQUESTER: record.requester_name, NOTES: record.notes, REASON: record.rejection_reason };
        html = html.replace(/__IR_(NUMBER|SOURCE|DEST|STATUS|REQUESTER|NOTES|REASON)__/g, (match, name) => escape(tokens[name]));
        const rows = (record.lines || []).map(line => {
            const requested = Number(line.quantity_requested || 0), available = Number(line.available_qty || 0);
            return '<tr><td>' + escape(line.name) + '</td><td>' + escape(quantity(requested)) + '</td>' + (kind === 'edit'
                ? '<td><span class="label bg-blue">' + escape(quantity(available)) + '</span></td><td><input type="number" name="approved_lines[' + escape(line.id) + ']" class="form-control" value="' + Math.max(0, Math.min(requested, available)) + '" step="any" max="' + Math.max(0, available) + '" min="0" required></td>'
                : '<td>' + escape(quantity(line.quantity_approved)) + '</td><td>' + escape(quantity(line.quantity_received)) + '</td>') + '</tr>';
        }).join('');
        html = html.replace(/<!-- offline-inventory-lines:start -->[\s\S]*?<!-- offline-inventory-lines:end -->/, () => rows);
        if (!record.notes) html = html.replace(/<!-- offline-inventory-notes:start -->[\s\S]*?<!-- offline-inventory-notes:end -->/, '');
        if (!record.rejection_reason) html = html.replace(/<!-- offline-inventory-reason:start -->[\s\S]*?<!-- offline-inventory-reason:end -->/, '');
        if (kind === 'edit') {
            html = html.replace(/(<form\b[^>]*action=["'])[^"']*(["'])/i, (match, open, close) => open + escape(new URL('inventory-requests/' + record.id + '/approve', settings.base).href) + close);
            html = offlineWorkspaceRender.fill(html, {}, { offline_inventory_version: record.version || '' });
        }
        return html;
    }
    root.offlineInventoryData = { state, render, escape };
})(globalThis);

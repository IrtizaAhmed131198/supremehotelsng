/* Offline adapters for the existing POS action menu, forms and modals. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const types = ['posShipping.update', 'posReturn.create', 'posInvoice.prepare', 'posNotification.send'];
    const local = () => window.offlinePos?.isLocal();
    const onPage = () => Boolean(offlineDashboardPolicy.posRoute(location.href, base));
    const key = type => ({ 'posShipping.update': 'shipping', 'posReturn.create': 'return', 'posInvoice.prepare': 'invoice', 'posNotification.send': 'notification' })[type];
    function url(value) { const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base); }
    const params = settings => offlinePos.parameters(settings);
    async function config() {
        const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
        const node = document.getElementById('offline_pos_config'), current = node ? JSON.parse(node.textContent) : {};
        return { ...bundle?.pos, ...current, actions: current.actions || bundle?.pos?.actions || {} };
    }
    const editable = operation => !operation.attempts || operation.errorCode === 'validation';
    let notificationButtonLabel;
    function enableButtons() {
        for (const button of document.querySelectorAll?.('#edit_shipping_form button[type="submit"],#sell_return_form button[type="submit"],#send_notification_btn') || []) button.disabled = false;
        const button = document.getElementById('send_notification_btn'); if (button && notificationButtonLabel) button.innerHTML = notificationButtonLabel;
    }
    async function lock(work) { if (!navigator.locks) throw new Error('This browser cannot safely save offline actions.'); return navigator.locks.request('innfusion-offline-sync', work); }
    function route(settings) {
        if (!onPage()) return null;
        const target = url(settings.url), app = new URL(base); if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const path = target.pathname.slice(app.pathname.length), method = String(settings.type || settings.method || 'GET').toUpperCase(); let match;
        if (method === 'GET') {
            for (const [pattern, kind] of [[/^sells\/(\d+)$/, 'view'], [/^sells\/edit-shipping\/(\d+)$/, 'shipping'], [/^payments\/(\d+)$/, 'payments'],
                [/^payments\/view-payment\/(\d+)$/, 'payment'], [/^sells\/invoice-url\/(\d+)$/, 'invoice'], [/^notification\/get-template\/(\d+)\/new_sale$/, 'notification']]) {
                match = path.match(pattern); if (match) return { kind, id: match[1] };
            }
        }
        if (['POST', 'PUT', 'PATCH'].includes(method)) {
            match = path.match(/^sells\/update-shipping\/(\d+)$/); if (match) return { kind: 'save', type: 'posShipping.update', id: match[1] };
            if (path === 'sell-return') return { kind: 'save', type: 'posReturn.create', id: params(settings).get('transaction_id') };
            if (path === 'notification/send') return { kind: 'save', type: 'posNotification.send', id: params(settings).get('transaction_id') };
        }
        return null;
    }
    async function recordFor(id) {
        const record = (await offlinePosData.state()).get(id);
        if (!record || !Number.isInteger(record.id)) throw new Error('This sale must synchronize or finish downloading before using this action.');
        return record;
    }
    function number(value, cfg) { return Number(String(value ?? 0).split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.')); }
    async function save(type, id, serialized) {
        const owner = await offlineStore.identity(), cfg = await config(), record = await recordFor(id), form = typeof serialized === 'string' ? offlinePos.parse(serialized) : structuredClone(serialized);
        if (!cfg.actions[key(type)]) throw new Error('You do not have permission for this sale action.');
        if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(record.location_id))) throw new Error('This sale location is not assigned to you.');
        if (type === 'posReturn.create') {
            if (record.status !== 'final') throw new Error('Only finalized sales can be returned.');
            const seen = new Set(); let positive = false;
            for (const line of Object.values(form.products || {})) {
                const original = record.lines?.find(saved => Number(saved.id) === Number(line.sell_line_id)), quantity = number(line.quantity, cfg);
                const multiplier = Number(original?.base_unit_multiplier || 1);
                if (!original || seen.has(String(line.sell_line_id)) || !Number.isFinite(quantity) || quantity < 0 || quantity * multiplier > Number(original.quantity) + 0.000001) throw new Error('Return each original sale line once, within its sold quantity.');
                seen.add(String(line.sell_line_id)); positive ||= quantity > 0;
            }
            if (seen.size !== record.lines?.length) throw new Error('The return form is incomplete. Reopen the prepared return form.');
            if (!positive) throw new Error('Enter at least one return quantity.');
            const discount = number(form.discount_amount, cfg);
            if (!Number.isFinite(discount) || discount < 0 || (form.discount_type === 'percentage' && discount > 100)) throw new Error('Enter a valid return discount.');
        }
        if (type === 'posNotification.send') {
            if (!form.notification_type?.length) throw new Error('Select email or SMS for the notification.');
            if (form.notification_type.some(channel => !['email', 'sms'].includes(channel))) throw new Error('Email and SMS can be queued offline. Open WhatsApp while connected to send its message.');
            if (form.notification_type.includes('email') && String(form.to_email || '').split(',').some(address => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(address.trim()))) throw new Error('Enter valid notification recipients.');
            if (form.notification_type.includes('sms') && !String(form.mobile_number || '').trim()) throw new Error('Enter an SMS recipient.');
        }
        if (type === 'posShipping.update' && form.shipping_status && cfg.shippingStatuses && !Object.hasOwn(cfg.shippingStatuses, form.shipping_status)) throw new Error('Select an available shipping status.');
        if (type === 'posShipping.update' && window.Dropzone) {
            let dropzone; try { dropzone = Dropzone.forElement('#shipping_documents_dropzone'); } catch (error) { /* No shipping uploader on this form. */ }
            if (dropzone?.getQueuedFiles().length) throw new Error('Upload shipping documents online. The entered shipping details have not been cleared.');
        }
        const pending = (await offlineStore.pending()).filter(item => String(item.payload?.targetId) === String(record.id) || item.payload?.entityId === String(record.id));
        const last = pending.at(-1), earlier = last?.type === type ? last : null;
        if (last?.type === 'pos.delete') throw new Error('This sale has a pending deletion.');
        if (earlier && !editable(earlier)) throw new Error('The previous action is awaiting confirmation. Review it online before sending again.');
        const payload = { targetId: record.id, version: earlier?.payload.version || record.version, returnVersion: earlier?.payload.returnVersion || record.return_version,
            form, dependsOn: earlier ? earlier.payload.dependsOn : last?.id || null };
        let operationId;
        if (earlier) {
            earlier.payload = payload; earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); operationId = earlier.id;
        } else operationId = await syncManager.enqueue(type, payload, String(record.location_id));
        return { success: true, msg: type === 'posNotification.send' ? 'Notification saved on this device. Delivery will be attempted after reconnection.' : 'Sale action saved on this device for synchronization.',
            receipt: { is_enabled: false }, operationId };
    }
    async function read(action) {
        const cfg = await config(); let record;
        if (action.kind === 'payment') {
            record = [...(await offlinePosData.state()).records.values()].find(row => row.action_views?.['payment:' + action.id]);
            if (!cfg.actions.payments || !record) throw new Error('This payment view is not downloaded for this account.');
            if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(record.location_id))) throw new Error('This sale location is not assigned to you.');
            return record.action_views['payment:' + action.id];
        }
        record = await recordFor(action.id);
        if (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(record.location_id))) throw new Error('This sale location is not assigned to you.');
        if (action.kind === 'view' && cfg.permissions?.view === false) throw new Error('You do not have permission to view this sale.');
        if (action.kind !== 'view' && !cfg.actions[action.kind]) throw new Error('You do not have permission for this sale action.');
        let html = action.kind === 'view' ? record.detail_html : record.action_views?.[action.kind];
        if (!html) throw new Error(record.action_errors?.[action.kind] || 'This action has not been prepared offline. Open the sale list online and let preparation finish.');
        if (action.kind === 'notification') notificationButtonLabel = html.match(/<button\b[^>]*id=["']send_notification_btn["'][^>]*>([\s\S]*?)<\/button>/i)?.[1];
        if (action.kind === 'invoice' && html.includes('__OFFLINE_INVOICE_TOKEN__')) {
            const previous = (await offlineStore.pending()).find(item => item.type === 'posInvoice.prepare' && Number(item.payload.targetId) === record.id);
            const token = previous?.payload.form.token || crypto.randomUUID();
            if (!previous) await lock(() => save('posInvoice.prepare', record.id, { token }));
            html = html.replace(/__OFFLINE_INVOICE_TOKEN__/g, token);
            window.toastr?.info('Invoice link saved on this device. It becomes active after synchronization.');
        }
        if (action.kind === 'shipping') {
            const pending = (await offlineStore.pending()).filter(item => item.type === 'posShipping.update' && Number(item.payload.targetId) === record.id).at(-1);
            html = offlineWorkspaceRender.fill(html, pending?.payload.form || record);
        }
        if (['view', 'payments', 'payment'].includes(action.kind) && (record.pending_operation || record.pending_action)) window.toastr?.info('Showing the last downloaded server details. Local changes are pending synchronization.');
        return html;
    }
    async function send(item, owner) {
        const payload = structuredClone(item.payload), dependency = payload.dependsOn; delete payload.dependsOn;
        if (dependency) {
            const accepted = (await offlineStore.get('pos-action-results', dependency))?.data || (await offlineStore.get('pos-results', dependency))?.data;
            if (!accepted?.record || accepted.record.deleted) return { accepted: false, errorCode: 'dependency', message: 'The previous sale action must synchronize first.' };
            payload.version = accepted.record.version;
            if (accepted.record.return_version) payload.returnVersion = accepted.record.return_version;
        }
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 30000); let response, result;
        try {
            response = await fetch(new URL('offline/pos/actions/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
            result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors, message: result.message || 'This sale action remains saved for review.' };
        if (result.accepted !== true || result.operationId !== item.id || result.record?.id !== payload.targetId || !/^[a-f0-9]{64}$/.test(result.record.version || '')) return { accepted: false, message: 'A matching server confirmation is required.' };
        const previous = (await offlineStore.get('pos-records', String(result.record.id)))?.data.record;
        const record = { ...previous, ...result.record };
        if (previous?.form) {
            record.form = offlinePosData.confirmedForm(previous.form, result.record, await config());
            if (item.type === 'posShipping.update') Object.assign(record.form, payload.form);
        }
        await offlineStore.put('pos-records', String(record.id), { record }, 'business', owner.scope);
        for (const stock of result.stocks || []) {
            const saved = (await offlineStore.get('pos-products', stock.id))?.data.record;
            if (saved && Number.isFinite(stock.quantity) && (!saved.stockVerifiedAt || saved.stockVerifiedAt <= result.stockVerifiedAt)) await offlineStore.put('pos-products', stock.id, { record: { ...saved, qty_available: stock.quantity, stockVerifiedAt: result.stockVerifiedAt } }, 'business', owner.scope);
        }
        await offlineStore.put('pos-action-results', item.id, { record: result.record, type: item.type }, 'business', owner.scope); return result;
    }
    for (const type of types) syncManager.register(type, send);
    if (window.jQuery) jQuery.ajaxTransport('+*', settings => {
        const action = route(settings); if (!action || !local()) return; let cancelled = false, finished = false;
        return { send(headers, complete) { (async () => {
            await offlineStore.identity(); const result = action.kind === 'save' ? await lock(() => save(action.type, action.id, settings.data)) : await read(action);
            if (!cancelled) { finished = true; complete(200, 'OK', typeof result === 'string' ? { text: result } : { json: result }, 'Content-Type: ' + (typeof result === 'string' ? 'text/html' : 'application/json')); }
        })().catch(error => { if (finished) return; window.toastr?.error(error.message); if (!cancelled) complete(422, 'Offline validation', { json: { success: false, msg: error.message } }, 'Content-Type: application/json'); }).finally(enableButtons); }, abort() { cancelled = true; } };
    });
    const watched = new Set();
    async function report() {
        if (!onPage()) return;
        try { for (const item of (await offlineStore.pending()).filter(item => types.includes(item.type))) {
            watched.add(item.id); if (!item.error) continue;
            const signature = JSON.stringify([item.error, item.errors]), previous = await offlineStore.get('pos-action-notices', item.id);
            if (previous?.data.signature === signature) continue;
            window.toastr?.error(Object.values(item.errors || {}).flat().join(' ') || item.error);
            await offlineStore.put('pos-action-notices', item.id, { signature });
        }
        let refreshed = false;
        for (const item of await offlineStore.list('pos-action-results')) if (watched.delete(item.key)) { window.toastr?.success?.('Sale action synchronized.'); refreshed = true; }
        if (refreshed) window.sell_table?.ajax?.reload?.(null, false);
        } catch (error) { /* The signed-in scope may be locked. */ }
    }
    window.addEventListener('offline:changed', report);
    let originalReturnPage;
    async function captureReturnPage() {
        if (!onPage() || local() || document.documentElement.dataset.offlineProductPage === 'true') return;
        const node = document.getElementById('offline_return_record'); if (!node) return;
        originalReturnPage ||= offlinePosData.stripSecrets(document.documentElement.outerHTML.replace(/<html\b/i, '<html data-offline-product-page="true"').replace(/<meta\b(?=[^>]*name=["']csrf-token["'])[^>]*>/gi, tag => tag.replace(/content=["'][^"']*["']/i, 'content=""')));
        try {
            const owner = await offlineStore.identity(), record = JSON.parse(node.textContent);
            if (String(record.business_id) !== owner.businessId) return;
            const old = (await offlineStore.get('pos-records', String(record.id)))?.data.record;
            if ((await offlineStore.pending()).some(item => item.payload?.targetId === record.id)) return;
            const html = originalReturnPage;
            await offlineStore.put('pos-records', String(record.id), { record: { ...old, ...record, action_views: { ...old?.action_views, return: html } } }, 'business', owner.scope);
        } catch (error) { /* Preserve native online return behavior when storage is locked. */ }
    }
    if (document.readyState === 'loading') document.addEventListener?.('DOMContentLoaded', captureReturnPage, { once: true });
    else captureReturnPage();
    window.addEventListener('offline:connected', captureReturnPage);
    if (window.jQuery) jQuery(report);
    window.offlinePosActions = { canRead: settings => Boolean(local() && route(settings)), handlesForm: form => Boolean(onPage() && local() && ['edit_shipping_form', 'send_notification_form', 'sell_return_form'].includes(form.id)),
        save: (type, id, form) => lock(() => save(type, id, form)), read, send, route };
})();

/* Offline adapter for the original HRM Sales Targets table and modal. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const onPage = () => offlineDashboardPolicy.hrmSalesTargetRoute(location.href, base);
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const notify = (text, error = false) => { if (window.toastr) toastr[error ? 'error' : 'info'](text); };
    const escape = text => String(text ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    let pendingUsers = new Set();
    function target(value) {
        const app = new URL(base);
        return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base);
    }
    function kind(settings) {
        if (!onPage() || !['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const url = target(settings.url), app = new URL(base);
        if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
        const path = url.pathname.slice(app.pathname.length);
        const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
        if (path === 'hrm/sales-target' && (settings.dataType === 'json' || params.has('draw'))) return { type: 'table' };
        const match = path.match(/^hrm\/set-sales-target\/(\d+)$/);
        return match ? { type: 'modal', id: match[1] } : null;
    }
    function embedded() {
        const node = document.getElementById('offline_hrm_sales_targets');
        if (!node) throw new Error('Open Sales Targets online once to prepare this device.');
        return JSON.parse(node.textContent);
    }
    async function state() {
        const snapshot = await offlineStore.get('hrm-sales-target-data', 'snapshot');
        const config = snapshot?.data || embedded();
        const records = new Map(config.records.map(record => [String(record.id), record]));
        const results = await offlineStore.list('hrm-sales-target-results');
        for (const item of results.sort((a, b) => a.updatedAt - b.updatedAt)) {
            if (!snapshot || item.updatedAt > snapshot.updatedAt) records.set(String(item.data.record.id), item.data.record);
        }
        const accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type === 'hrm-sales-target.save' && !accepted.has(item.id));
        for (const item of operations) {
            const record = records.get(String(item.payload.targetId));
            if (record) records.set(String(record.id), { ...record, modal: item.payload.preview, pending: true });
        }
        return { records, operations, currency: config.currency, get: id => records.get(String(id)) };
    }
    async function read(settings) {
        await offlineStore.identity();
        const route = kind(settings), current = await state();
        if (route.type === 'modal') {
            const record = current.get(route.id);
            if (!record) throw new Error('This user is not saved on this device.');
            const doc = new DOMParser().parseFromString(record.modal, 'text/html');
            const form = doc.querySelector('form'); form.dataset.offlineSalesTarget = 'true';
            form.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || '');
            return doc.body.innerHTML;
        }
        const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
        for (const [key, value] of target(settings.url).searchParams) params.set(key, value);
        const term = (params.get('search[value]') || '').toLowerCase();
        const all = [...current.records.values()], rows = all.filter(row => [row.full_name, row.username, row.email].some(value => String(value || '').toLowerCase().includes(term)));
        if (params.get('order[0][column]') !== '1') rows.sort((a, b) => a.full_name.localeCompare(b.full_name) * (params.get('order[0][dir]') === 'desc' ? -1 : 1));
        const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
        return { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: rows.length,
            data: (length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length))).map(row => ({ full_name: escape(row.full_name), action: row.action })) };
    }
    function formValues(form) {
        const values = { edit_target: {}, sales_amount_start: [], sales_amount_end: [], commission: [] };
        for (const [name, value] of new FormData(form)) {
            const edit = name.match(/^edit_target\[(\d+)\]\[(target_start|target_end|commission_percent)\]$/);
            if (edit) (values.edit_target[edit[1]] ||= {})[edit[2]] = value;
            else if (['sales_amount_start[]', 'sales_amount_end[]', 'commission[]'].includes(name)) values[name.slice(0, -2)].push(value);
        }
        return values;
    }
    async function save(form) {
        const current = await state(), id = Number(new FormData(form).get('user_id')), record = current.get(id);
        if (!record) throw new Error('This user is not saved on this device.');
        const previous = current.operations.find(item => item.payload.targetId === id);
        if (previous && previous.attempts > 0 && previous.errorCode !== 'validation') throw new Error(previous.error || 'The previous save is awaiting confirmation. Synchronize it before changing targets again.');
        const root = form.closest('.modal-dialog').cloneNode(true);
        const original = form.closest('.modal-dialog').querySelectorAll('input');
        root.querySelectorAll('input').forEach((input, index) => input.setAttribute('value', input.name === '_token' ? '' : original[index].value));
        root.querySelectorAll('button[type="submit"]').forEach(button => button.removeAttribute('disabled'));
        delete root.querySelector('form').dataset.saving;
        const payload = { targetId: id, version: previous?.payload.version || record.version, currency: current.currency,
            form: formValues(form), preview: root.outerHTML };
        if (previous) {
            previous.payload = payload; previous.status = 'pending'; delete previous.error; delete previous.errorCode; delete previous.errors;
            await offlineStore.update(previous);
            return previous.id;
        }
        pendingUsers.add(id);
        return syncManager.enqueue('hrm-sales-target.save', payload, 'business');
    }
    let prepared = false, starting = false, initialized = false;
    async function start() {
        if (!onPage() || starting || initialized || !document.getElementById('offline_hrm_sales_targets')) return;
        starting = true;
        try {
            await offlineStore.identity();
            if (document.documentElement.dataset.offlineProductPage !== 'true') await offlineStore.put('hrm-sales-target-data', 'snapshot', embedded(), 'business');
            initialized = true;
            pendingUsers = new Set((await state()).operations.map(item => item.payload.targetId));
            if (!local()) prepare().catch(() => {});
        } catch (error) { /* Wait for the authenticated offline session. */ } finally { starting = false; }
    }
    async function prepare() {
        if (!onPage() || prepared || local() || !navigator.serviceWorker) return;
        prepared = true;
        const owner = await offlineStore.identity(), registration = await navigator.serviceWorker.ready;
        const assets = [...new Set([...document.querySelectorAll('script[src],link[rel="stylesheet"][href]')].map(node => node.src || node.href).filter(value => offlineDashboardPolicy.isAsset(value, base)))];
        registration.active?.postMessage({ type: 'PREPARE_SALES_TARGETS', scope: owner.scope, assets });
    }
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!onPage() || !form.closest('#set_sales_target_modal') || (!local() && !form.dataset.offlineSalesTarget)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (form.dataset.saving) return; form.dataset.saving = 'true';
        const button = form.querySelector('[type="submit"]'); if (button) button.disabled = true;
        (async () => {
            if (!navigator.locks) throw new Error('This browser does not support safe offline saving.');
            await navigator.locks.request('innfusion-offline-sync', () => save(form));
            jQuery('#set_sales_target_modal').modal('hide');
            notify('Sales targets saved on this device. They will synchronize when connected.');
            await syncManager.syncAll();
        })().catch(error => notify(error.message, true)).finally(() => { delete form.dataset.saving; if (button) button.disabled = false; });
    }, true);
    if (window.jQuery) jQuery.ajaxTransport('+*', settings => {
        const route = kind(settings); if (!route) return;
        if (!local() && !(route.type === 'modal' && pendingUsers.has(Number(route.id)))) return;
        let cancelled = false;
        return { send(headers, complete) {
            read(settings).then(data => { if (!cancelled) complete(200, 'OK', route.type === 'table' ? { json: data } : { text: data }, 'Content-Type: ' + (route.type === 'table' ? 'application/json' : 'text/html')); })
                .catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); });
        }, abort() { cancelled = true; } };
    });
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const { preview, ...payload } = item.payload;
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000); let response;
        try {
            response = await fetch(new URL('offline/hrm-sales-targets/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) });
        } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: data.errors,
            message: data.message || 'Sales target synchronization failed. The saved change remains on this device.' };
        if (data.accepted !== true || data.operationId !== item.id || data.record?.id !== payload.targetId || !/^[a-f0-9]{64}$/.test(data.record.version || '') || typeof data.record.modal !== 'string') {
            return { accepted: false, message: 'A matching server confirmation is required. The targets remain saved.' };
        }
        await offlineStore.put('hrm-sales-target-results', item.id, { record: data.record }, 'business', owner.scope);
        return data;
    }
    syncManager.register('hrm-sales-target.save', send);
    const reported = new Map();
    async function report() {
        if (!onPage() || !initialized) return;
        try {
            const current = await state(); pendingUsers = new Set(current.operations.map(item => item.payload.targetId));
            for (const item of current.operations) {
                if (item.error && reported.get(item.id) !== item.error) { reported.set(item.id, item.error); notify(item.error, true); }
            }
        } catch (error) { /* Locked or expired account. */ }
    }
    window.offlineHrmSalesTargets = { read, save, state, send, canRead: settings => Boolean(kind(settings) && local()) };
    window.addEventListener('offline:connected', () => { start(); if (initialized) prepare().catch(() => {}); });
    window.addEventListener('offline:changed', () => { start(); report(); });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true }); else start();
})();

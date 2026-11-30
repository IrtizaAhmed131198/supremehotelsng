/* Existing Discounts table, modals and actions backed by scoped offline records. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const onPage = () => offlineDashboardPolicy.discountRoute(location.href, base);
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const escape = value => offlineWorkspaceRender.escape(value);
    const url = value => { const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base); };
    const editable = item => !item.attempts || item.errorCode === 'validation';
    const lock = work => navigator.locks.request('innfusion-offline-sync', work);
    const notify = (message, error = false) => window.toastr?.[error ? 'error' : 'success'](message);
    let forceLocal = false, refreshing = false, batchSaving = false, retryTimer;
    async function config() {
        const node = document.getElementById('offline_discount_markup');
        return node ? JSON.parse(node.textContent) : (await offlineStore.get('workspace', 'templates'))?.data.discounts;
    }
    function parameters(settings) {
        const p = new URLSearchParams(url(settings.url).search);
        for (const [key, value] of new URLSearchParams(settings.data || {})) p.append(key, value);
        return p;
    }
    function kind(settings) {
        if (!onPage()) return null;
        const target = url(settings.url), app = new URL(base); if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const path = target.pathname.slice(app.pathname.length), p = parameters(settings), method = String(p.get('_method') || settings.type || settings.method || 'GET').toUpperCase(); let match;
        if (method === 'GET' || method === 'HEAD') {
            if (path === 'discount' && (p.has('draw') || settings.dataType === 'json')) return ['table'];
            if (path === 'discount/create') return ['create'];
            if ((match = path.match(/^discount\/(\d+|local-[a-f0-9-]+)\/edit$/))) return ['edit', match[1]];
            if ((match = path.match(/^discount\/activate\/(\d+|local-[a-f0-9-]+)$/))) return ['status', match[1]];
            if (path === 'purchases/get_products') return ['products'];
        }
        if (method === 'POST' && path === 'discount') return ['save'];
        if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method) && (match = path.match(/^discount\/(\d+|local-[a-f0-9-]+)$/))) return [method === 'DELETE' ? 'delete' : 'save', match[1]];
        return null;
    }
    async function state() {
        const records = new Map((await offlineStore.list('discount-records')).map(row => [String(row.data.record.id), row.data.record]));
        const results = await offlineStore.list('discount-results'), aliases = new Map(results.map(row => [row.data.entityId, String(row.data.record.id)])), accepted = new Set(results.map(row => row.key));
        const operations = (await offlineStore.pending()).filter(row => row.type.startsWith('discount.'));
        for (const item of operations) {
            if (accepted.has(item.id)) continue;
            const id = aliases.get(item.payload.entityId) || item.payload.entityId, old = records.get(id) || {};
            if (item.type === 'discount.delete') { if (item.status !== 'conflict') records.delete(id); continue; }
            const form = item.payload.form || { ...old.form, is_active: item.payload.is_active };
            records.set(id, { ...old, ...item.payload.display, ...form, form, id: old.id || item.payload.targetId || id, version: old.version || item.payload.version, pending_operation: item.id });
        }
        for (const row of await offlineStore.list('discount-deletions')) records.delete(String(row.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    async function formHtml(record) {
        const cfg = await config(); if (!cfg?.allowed) throw new Error('Prepare Discounts online first.');
        let html = cfg[record ? 'edit' : 'create']; if (!html) throw new Error('This discount form is not prepared.');
        const doc = new DOMParser().parseFromString(html, 'text/html'), form = doc.querySelector('#discount_form');
        form.dataset.offlineEntity = record ? String(record.id) : 'local-' + crypto.randomUUID();
        if (record) {
            form.setAttribute('action', new URL('discount/' + record.id, base).href);
            const select = form.querySelector('[name="variation_ids[]"]');
            for (const [id, name] of Object.entries(record.variation_names || {})) { const option = doc.createElement('option'); option.value = id; option.textContent = name; select.append(option); }
            html = offlineWorkspaceRender.fill(doc.body.innerHTML, record.form || record);
        } else html = doc.body.innerHTML;
        return offlinePosData.stripSecrets(html);
    }
    async function enqueue(entityId, type, payload) {
        const cfg = await config(); if (!cfg?.allowed) throw new Error('Discount permission is required.');
        const current = await state(), record = current.get(entityId);
        const earlier = current.operations.find(row => row.id === record?.pending_operation);
        if (earlier) {
            if (!editable(earlier)) throw new Error('The previous discount action is awaiting server confirmation.');
            if (type === 'discount.delete' && earlier.type === 'discount.create') { await offlineStore.update(earlier, true); return; }
            if (earlier.type === 'discount.delete') throw new Error('This discount already has a pending deletion.');
            if (type === 'discount.status' && ['discount.create', 'discount.update'].includes(earlier.type)) earlier.payload.form.is_active = payload.is_active;
            else { earlier.type = earlier.type === 'discount.create' ? 'discount.create' : type; earlier.payload = { ...earlier.payload, ...payload }; }
            earlier.status = 'pending'; delete earlier.error; delete earlier.errorCode; delete earlier.errors;
            await offlineStore.update(earlier); forceLocal = true; return earlier.id;
        }
        if (type !== 'discount.create' && !record) throw new Error('This discount is not downloaded.');
        forceLocal = true;
        return syncManager.enqueue(type, { entityId: record ? String(record.id) : entityId, targetId: Number.isInteger(Number(record?.id)) ? Number(record.id) : null, version: record?.version || null, ...payload }, String(record?.location_id || payload.form?.location_id || 'business'));
    }
    async function save(settings, id) {
        const cfg = await config(), p = parameters(settings), form = {};
        for (const field of ['name', 'brand_id', 'category_id', 'location_id', 'priority', 'discount_type', 'discount_amount', 'starts_at', 'ends_at', 'spg']) form[field] = p.get(field) || '';
        form.name = form.name.trim(); form.variation_ids = [...new Set(p.getAll('variation_ids[]').map(String))];
        if (form.variation_ids.length > 1000) throw new Error('Select no more than 1000 discount products.');
        form.is_active = p.has('is_active'); form.applicable_in_cg = p.has('applicable_in_cg');
        if (!form.name || form.name.length > 191) throw new Error('Enter a discount name of up to 191 characters.');
        if (!/^\d+$/.test(form.priority) || Number(form.priority) > 2147483647) throw new Error('Enter a valid discount priority.');
        const normalized = form.discount_amount.split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.');
        const amount = Number(normalized); if (!/^(?:\d+(?:\.\d*)?|\.\d+)$/.test(normalized) || !Number.isFinite(amount) || amount < 0 || amount > (form.discount_type === 'percentage' ? 100 : 999999999) || !['fixed', 'percentage'].includes(form.discount_type)) throw new Error('Enter a valid discount amount.');
        if (!form.starts_at || !form.ends_at) throw new Error('Select discount start and end dates.');
        if (window.moment) {
            const format = (window.moment_date_format || 'DD/MM/YYYY') + ' ' + (window.moment_time_format || 'HH:mm'), start = moment(form.starts_at, format, true), end = moment(form.ends_at, format, true);
            if (!start.isValid() || !end.isValid() || end.isBefore(start)) throw new Error('The discount end date must be after its start date.');
        }
        if (!/^\d+$/.test(form.location_id) || Number(form.location_id) < 1 || (cfg.allowedLocations !== 'all' && !cfg.allowedLocations?.map(Number).includes(Number(form.location_id)))) throw new Error('Select an assigned discount location.');
        const dom = document.getElementById('discount_form'), current = await state(), record = current.get(id || dom?.dataset.offlineEntity);
        if (id && !record) throw new Error('This discount is not downloaded.');
        const products = new Map((await offlineStore.list('discount-products')).map(row => [String(row.data.record.id), row.data.record.text]));
        const names = {};
        for (const variation of form.variation_ids) {
            const name = products.get(variation) || record?.variation_names?.[variation];
            if (!name || !/^\d+$/.test(variation)) throw new Error('This discount product is not downloaded.'); names[variation] = name;
        }
        if (form.variation_ids.length) { form.brand_id = ''; form.category_id = ''; }
        const label = name => dom?.querySelector('[name="' + name + '"] option:checked')?.textContent || '';
        const display = { variation_names: names, brand: form.brand_id ? label('brand_id') : '', category: form.category_id ? label('category_id') : '', location: label('location_id') || record?.location || '' };
        const entityId = record ? String(record.id) : dom?.dataset.offlineEntity || 'local-' + crypto.randomUUID();
        if (dom) dom.dataset.offlineEntity = entityId;
        return enqueue(entityId, record && Number.isInteger(Number(record.id)) ? 'discount.update' : 'discount.create', { form, display });
    }
    async function read(type, settings) {
        const cfg = await config(); if (!cfg?.allowed) throw new Error('Prepare Discounts online first.');
        if (['save', 'delete', 'status'].includes(type[0])) {
            await lock(() => type[0] === 'save' ? save(settings, type[1]) : enqueue(type[1], type[0] === 'delete' ? 'discount.delete' : 'discount.status', type[0] === 'status' ? { is_active: true } : {}));
            if (navigator.onLine && offlineApp.connected) syncManager.syncAll().catch(error => notify(error.message, true));
            return { success: true, msg: 'Discount change saved on this device. It will synchronize when connected.' };
        }
        const current = await state(), p = parameters(settings);
        if (type[0] === 'create') return formHtml(null);
        if (type[0] === 'edit') { const record = current.get(type[1]); if (!record) throw new Error('This discount is not downloaded.'); return formHtml(record); }
        if (type[0] === 'products') {
            const term = (p.get('term') || p.get('q') || '').toLowerCase();
            return (await offlineStore.list('discount-products')).map(row => row.data.record).filter(row => [row.text, row.name, row.sub_sku].some(value => String(value || '').toLowerCase().includes(term))).slice(0, 50).map(row => ({ id: row.id, variation_id: row.variation_id, product_id: row.product_id, text: row.text }));
        }
        const all = [...current.records.values()], term = (p.get('search[value]') || '').toLowerCase();
        const rows = all.filter(row => [row.name, row.brand, row.category, row.location, ...Object.values(row.variation_names || {})].some(value => String(value || '').toLowerCase().includes(term)));
        const column = ['id', 'name', 'starts_at', 'ends_at', 'discount_amount', 'priority', 'brand', 'category', 'products', 'location'][Number(p.get('order[0][column]') || 1)] || 'name', direction = p.get('order[0][dir]') === 'desc' ? -1 : 1;
        const sortValue = row => {
            const value = row.form?.[column] ?? row[column] ?? '';
            if (column === 'discount_amount') return Number(String(value).split(cfg.thousand || ',').join('').replace(cfg.decimal || '.', '.'));
            if (column === 'priority') return Number(value);
            if (['starts_at','ends_at'].includes(column) && window.moment) {
                const parsed = moment(value, (window.moment_date_format || 'DD/MM/YYYY') + ' ' + (window.moment_time_format || 'HH:mm'), true);
                return parsed.isValid() ? parsed.valueOf() : 0;
            }
            return String(value);
        };
        rows.sort((a,b) => { const left = sortValue(a), right = sortValue(b); return (typeof left === 'number' ? left - right : left.localeCompare(right, undefined, { numeric: true })) * direction; });
        const start = Math.max(0, Number(p.get('start')) || 0), length = Number(p.get('length') || 25), visible = length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length));
        return { draw: Number(p.get('draw') || 0), recordsTotal: all.length, recordsFiltered: rows.length, data: visible.map(row => ({
            row_select: '<input type="checkbox" class="row-select" value="' + escape(row.id) + '">', name: escape(row.name) + (!Number(row.is_active) ? ' <span class="label bg-yellow">' + escape(window.LANG?.inactive || 'Inactive') + '</span>' : ''),
            starts_at: escape(row.form?.starts_at || ''), ends_at: escape(row.form?.ends_at || ''), discount_amount: escape(row.form?.discount_amount ?? row.discount_amount) + (row.discount_type === 'percentage' ? ' %' : ''), priority: escape(row.priority),
            brand: escape(row.brand), category: escape(row.category), location: escape(row.location), products: '<span class="label bg-primary">' + Object.values(row.variation_names || {}).map(escape).join('</span>, <span class="label bg-primary">') + '</span>',
            action: cfg.actions[Number(Boolean(Number(row.is_active)))].replace(/OFFLINE_ID/g, escape(row.id))
        })) };
    }
    async function deactivate(ids) {
        const current = await state();
        for (const id of ids) {
            const record = current.get(id); if (!record) throw new Error('A selected discount is not downloaded.');
            const pending = current.operations.find(row => row.id === record.pending_operation); if (pending && !editable(pending)) throw new Error('A selected discount is awaiting confirmation.');
        }
        batchSaving = true;
        try { for (const id of ids) await enqueue(id, 'discount.status', { is_active: false }); }
        finally { batchSaving = false; }
    }
    async function massSubmit(event) {
        if (event.target.id !== 'mass_deactivate_form' || !onPage() || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        try { const ids = [...new Set(String(document.getElementById('selected_discounts')?.value || '').split(',').filter(Boolean))]; if (!ids.length) return; await lock(() => deactivate(ids)); notify('Selected discounts deactivated on this device.'); refresh(); }
        catch (error) { notify(error.message, true); }
        finally { event.target.querySelectorAll('[type=submit]').forEach(button => button.removeAttribute('disabled')); }
    }
    document.addEventListener('submit', massSubmit, true);
    function refresh() {
        if (!onPage() || refreshing || !window.jQuery?.fn?.dataTable?.isDataTable('#discounts_table')) return;
        refreshing = true; jQuery('#discounts_table').DataTable().ajax.reload(() => { refreshing = false; }, false);
    }
    if (window.jQuery) {
        jQuery(document).on('submit', '#mass_deactivate_form', massSubmit);
        jQuery.ajaxTransport('+*', settings => {
            const type = kind(settings), offlineForm = Boolean(document.getElementById('discount_form')?.dataset.offlineEntity);
            if (!type || (!local() && !type[1]?.startsWith('local-') && !(type[0] === 'save' && offlineForm) && !(type[0] === 'table' && forceLocal))) return;
            let cancelled = false;
            return { send(headers, complete) { read(type, settings).then(value => { if (!cancelled) complete(200, 'OK', typeof value === 'string' ? { text: value } : { json: value }, 'Content-Type: ' + (typeof value === 'string' ? 'text/html' : 'application/json')); }).catch(error => { notify(error.message, true); if (!cancelled) complete(422, 'Offline validation', { json: { success: false, msg: error.message } }, 'Content-Type: application/json'); }).finally(() => document.querySelectorAll('#discount_form [type=submit]').forEach(button => button.removeAttribute('disabled'))); }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            const type = kind(settings)?.[0]; if (!['table', 'products'].includes(type) || local()) return;
            try {
                const owner = await offlineStore.identity(); if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                if (type === 'table') {
                    const cfg = await config();
                    for (const row of response.data || []) { const raw = row.offline_meta, record = typeof raw === 'string' ? JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), c => c.charCodeAt(0)))) : raw; if (record?.id && record.version && (!record.location_id || cfg.allowedLocations === 'all' || cfg.allowedLocations?.map(Number).includes(Number(record.location_id)))) await offlineStore.put('discount-records', String(record.id), { record }, 'business', owner.scope); }
                } else for (const row of response || []) if (Number.isInteger(Number(row.variation_id)) && Number(row.variation_id) > 0) await offlineStore.put('discount-products', String(row.variation_id), { record: { ...row, id: Number(row.variation_id) } }, 'business', owner.scope);
            } catch (error) { /* Online behavior remains available when local storage is locked. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const resume = until => { clearTimeout(retryTimer); retryTimer = setTimeout(() => { if (navigator.onLine && offlineApp.connected) syncManager.syncAll().catch(() => {}); }, Math.max(1, until - Date.now())); };
        const cooldown = (await offlineStore.get('discount-sync', 'cooldown'))?.data.until;
        if (cooldown > Date.now()) { resume(cooldown); throw new Error('Discount synchronization is waiting for the server request limit.'); }
        const { entityId, display, ...payload } = item.payload;
        const abort = new AbortController(), timer = setTimeout(() => abort.abort(), 25000); let response, result;
        try { response = await fetch(new URL('offline/discount/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: abort.signal, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) }); result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {}; } finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        if (response.status === 429) {
            const header = response.headers.get('Retry-After'), until = Date.now() + Math.max(60000, /^\d+$/.test(header || '') ? Number(header) * 1000 : Date.parse(header || '') - Date.now() || 0);
            await offlineStore.put('discount-sync', 'cooldown', { until }, 'business', owner.scope); resume(until);
            throw new Error('The server request limit was reached. Saved discount changes will retry later.');
        }
        if (!response.ok) return { accepted: false, conflict: [403,404,409,422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors, message: result.message || 'Discount sync failed. Your change remains saved.' };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id < 1 || (payload.targetId && result.record.id !== payload.targetId) || (item.type === 'discount.delete' ? result.record.deleted !== true : !/^[a-f0-9]{64}$/.test(result.record.version || '') || !result.record.form)) return { accepted: false, message: 'A matching discount confirmation is required.' };
        if (item.type === 'discount.delete') { await offlineStore.put('discount-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope); await offlineStore.remove('discount-records', String(result.record.id), owner.scope); }
        else await offlineStore.put('discount-records', String(result.record.id), { record: result.record }, 'business', owner.scope);
        await offlineStore.put('discount-results', item.id, { entityId, record: result.record }, 'business', owner.scope); return result;
    }
    for (const action of ['create','update','delete','status']) syncManager.register('discount.' + action, send);
    window.addEventListener('offline:changed', async () => { if (!onPage() || batchSaving) return; try { forceLocal = local() || (await offlineStore.pending()).some(row => row.type.startsWith('discount.')); refresh(); } catch (error) { /* Account locked. */ } });
    window.offlineDiscounts = { read, state, enqueue, save, deactivate, send, handlesForm: form => Boolean(onPage() && local() && ['discount_form','mass_deactivate_form'].includes(form.id)), canRead: settings => Boolean(kind(settings) && (local() || forceLocal || kind(settings)[1]?.startsWith('local-') || document.getElementById('discount_form')?.dataset.offlineEntity)) };
})();

/* Offline logic for the original contact and customer-group tables and modals. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    const onPage = () => offlineDashboardPolicy.directoryRoute(window.location?.href || document.baseURI, base);
    const config = () => { const node = document.getElementById('offline_directory_markup'); if (!node) throw new Error('Open this list online once after the update.'); return JSON.parse(node.textContent); };
    const notify = (message, error = false) => { if (window.toastr) toastr[error ? 'error' : 'info'](message); };
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    function url(value) { const app = new URL(base); return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base); }
    function read(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const target = url(settings.url), app = new URL(base); if (target.origin !== app.origin || !target.pathname.startsWith(app.pathname)) return null;
        const path = target.pathname.slice(app.pathname.length), module = path.startsWith('customer-group') ? 'customerGroup' : 'party';
        const root = module === 'party' ? 'contacts' : 'customer-group';
        if (path === root && (settings.dataType === 'json' || String(settings.data || '').includes('draw'))) return { module, kind: 'table' };
        if (path === root + '/create' && !target.searchParams.has('quick_add')) return { module, kind: 'create' };
        if (new RegExp('^' + root + '/(?:\\d+|local-[a-f0-9-]+)/edit$').test(path)) return { module, kind: 'edit' };
        return null;
    }
    async function state(module = config().module) {
        const records = new Map((await offlineStore.list(module + '-records')).map(item => [String(item.data.record.id), item.data.record]));
        const results = await offlineStore.list(module + '-results'), aliases = new Map(results.map(item => [item.data.entityId, String(item.data.record.id)])), accepted = new Set(results.map(item => item.key));
        const operations = (await offlineStore.pending()).filter(item => item.type.startsWith(module + '.'));
        for (const item of operations) {
            if (accepted.has(item.id) || (item.status === 'conflict' && item.type !== module + '.create')) continue;
            const key = aliases.get(item.payload.entityId) || item.payload.entityId;
            if (item.type.endsWith('.delete')) records.delete(key);
            else records.set(key, { ...(records.get(key) || {}), ...item.payload.form, id: item.payload.targetId || key, version: records.get(key)?.version || item.payload.version });
        }
        for (const item of await offlineStore.list(module + '-deletions')) records.delete(String(item.data.id));
        return { records, operations, get: id => records.get(aliases.get(String(id)) || String(id)) };
    }
    const number = value => {
        const thousand = document.getElementById('__thousand')?.value || ',', decimal = document.getElementById('__decimal')?.value || '.';
        const raw = String(value ?? '').trim().split(thousand).join('').replace(decimal, '.');
        if (raw && !/^-?(?:\d+(?:\.\d*)?|\.\d+)$/.test(raw)) throw new Error('Enter a valid number.'); return raw === '' ? null : Number(raw);
    };
    const formatted = value => { const thousand = document.getElementById('__thousand')?.value || ',', decimal = document.getElementById('__decimal')?.value || '.'; const parts = String(value ?? '').split('.'); parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousand); return parts.join(decimal); };
    async function formHtml(record = null) {
        const cfg = config(), doc = new DOMParser().parseFromString(cfg[record ? 'edit' : 'create'], 'text/html');
        const form = doc.querySelector('form'); form.dataset.offlineEntity = record ? String(record.id) : 'local-' + crypto.randomUUID();
        if (record) form.setAttribute('action', new URL((cfg.module === 'party' ? 'contacts/' : 'customer-group/') + record.id, base).href);
        const values = record || (cfg.module === 'party' ? { type: cfg.kind, contact_type_radio: 'individual', opening_balance: 0 } : {});
        if (cfg.module === 'party') {
            const groups = await state('customerGroup'), select = form.querySelector('[name="customer_group_id"]');
            if (select) for (const group of groups.records.values()) {
                let option = [...select.options].find(option => option.value === String(group.id));
                if (!option) { option = doc.createElement('option'); option.value = String(group.id); select.appendChild(option); } option.textContent = group.name;
            }
        }
        for (const input of form.querySelectorAll('[name]')) {
            const name = input.name; if (['_token', '_method'].includes(name)) continue;
            let value = values[name.replace(/\[\]$/, '')];
            const nested = name.match(/^shipping_custom_field_details\[([^\]]+)\]$/); if (nested) value = values.shipping_custom_field_details?.[nested[1]];
            if (value === undefined) continue;
            if (['opening_balance', 'credit_limit', 'amount'].includes(name)) value = formatted(value);
            if (name === 'dob' && value && window.moment) value = window.moment(value, 'YYYY-MM-DD').format(window.moment_date_format || 'DD/MM/YYYY');
            if (input.tagName === 'SELECT') {
                for (const option of input.options) { option.removeAttribute('selected'); if ((Array.isArray(value) ? value.map(String) : [String(value ?? '')]).includes(option.value)) option.setAttribute('selected', 'selected'); }
            } else if (['checkbox', 'radio'].includes(input.type)) {
                input.removeAttribute('checked'); if (input.type === 'checkbox' ? Boolean(Number(value)) : String(value) === input.value) input.setAttribute('checked', 'checked');
            } else if (input.tagName === 'TEXTAREA') input.textContent = value ?? '';
            else input.setAttribute('value', value ?? '');
        }
        form.querySelector('#hidden_id')?.setAttribute('value', record?.id || '');
        form.querySelector('[name="_token"]')?.setAttribute('value', offlineApp.csrfToken || '');
        if (cfg.module === 'customerGroup') for (const div of form.querySelectorAll('.percentage-field, .selling_price_group-field')) {
            const visible = div.classList.contains((values.price_calculation_type || 'percentage') + '-field'); div.classList.toggle('hide', !visible); div.style.display = visible ? '' : 'none';
        }
        if (cfg.module === 'party') for (const div of form.querySelectorAll('div.individual, div.business')) div.style.display = div.classList.contains(values.contact_type_radio || 'individual') ? '' : 'none';
        return doc.body.innerHTML;
    }
    function values(form, cfg) {
        const data = {}; for (const [key, value] of new FormData(form).entries()) {
            if (['_token', '_method', 'hidden_id'].includes(key)) continue;
            if (typeof value !== 'string') { if (value.size) throw new Error('Save attachments online after this contact synchronizes.'); continue; }
            if (key === 'assigned_to_users[]') { (data.assigned_to_users ||= []).push(Number(value)); continue; }
            const nested = key.match(/^shipping_custom_field_details\[([^\]]+)\]$/);
            if (nested) { (data.shipping_custom_field_details ||= {})[nested[1]] = value; continue; }
            data[key] = value === '' ? null : value;
        }
        if (cfg.module === 'customerGroup') {
            data.amount = data.price_calculation_type === 'selling_price_group' ? 0 : number(data.amount);
            if (!data.name?.trim() || data.name.length > 191) throw new Error('Enter a customer group name of up to 191 characters.');
            if (!['percentage', 'selling_price_group'].includes(data.price_calculation_type)) throw new Error('Select a price calculation type.');
            if (data.amount === null || data.amount < -100 || data.amount > 1000000) throw new Error('Enter a valid price percentage.');
            if (data.price_calculation_type === 'selling_price_group' && !data.selling_price_group_id) throw new Error('Select a selling price group.');
            if (data.price_calculation_type !== 'selling_price_group') data.selling_price_group_id = null;
        } else {
            if (form.querySelector('[name="assigned_to_users[]"]')) data.assigned_to_users ||= [];
            data.is_export = form.querySelector('[name="is_export"]')?.checked ? 1 : 0;
            for (const field of ['opening_balance', 'credit_limit', 'pay_term_number']) data[field] = number(data[field]); data.opening_balance ??= 0;
            if (!['supplier', 'customer', 'both'].includes(data.type)) throw new Error('Select a contact type.');
            if (!['individual', 'business'].includes(data.contact_type_radio)) throw new Error('Select individual or business.');
            if (!(data.contact_type_radio === 'individual' ? data.first_name : data.supplier_business_name)?.trim()) throw new Error('Enter the contact name.');
            if (!data.mobile?.trim()) throw new Error('Enter a mobile number.');
            if (data.credit_limit !== null && data.credit_limit < 0) throw new Error('Credit limit cannot be negative.');
            if (data.pay_term_number !== null && (!Number.isInteger(data.pay_term_number) || data.pay_term_number < 0)) throw new Error('Enter whole-number payment terms.');
            if (data.dob) { const date = window.moment?.(data.dob, window.moment_date_format || 'DD/MM/YYYY', true); if (!date?.isValid()) throw new Error('Enter a valid date of birth.'); data.dob = date.format('YYYY-MM-DD'); }
            data.name = [data.prefix, data.first_name, data.middle_name, data.last_name].filter(Boolean).join(' ') || data.supplier_business_name;
            // name is derived by the server, never sent as an extra module field.
            delete data.name;
        }
        return data;
    }
    const editable = item => !item.attempts || ['validation', 'dependency'].includes(item.errorCode);
    async function save(form) {
        const cfg = config(), edit = String(new FormData(form).get('_method') || '').toUpperCase() === 'PUT';
        if (!cfg.permissions[edit ? 'update' : 'create']) throw new Error('You do not have permission for this action.');
        const data = values(form, cfg), current = await state(); let entityId = form.dataset.offlineEntity;
        if (!entityId) entityId = edit ? url(form.action).pathname.split('/').at(-1) : 'local-' + crypto.randomUUID(); form.dataset.offlineEntity = entityId;
        const record = current.get(entityId); if (edit && !record) throw new Error('This record is not saved on this device. Open its list online first.');
        const payload = { entityId, kind: cfg.kind, targetId: record && Number.isInteger(record.id) ? record.id : null, version: record?.version || null, form: data };
        const earlier = current.operations.find(item => item.payload.entityId === entityId || (record && item.payload.targetId === record.id));
        if (earlier) {
            if (earlier.type.endsWith('.delete')) throw new Error('This record has a pending deletion.');
            if (!editable(earlier)) throw new Error('The previous save is awaiting confirmation. Synchronize it before making changes.');
            earlier.payload = { ...payload, targetId: earlier.payload.targetId, version: earlier.payload.version }; earlier.status = 'pending';
            delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue(cfg.module + (edit ? '.update' : '.create'), payload, 'business');
    }
    async function remove(entityId) {
        const cfg = config(); if (!cfg.permissions.delete) throw new Error('You do not have permission to delete this record.');
        const current = await state(), record = current.get(entityId), earlier = current.operations.find(item => item.payload.entityId === String(entityId) || item.payload.targetId === Number(entityId));
        if (earlier?.type.endsWith('.delete')) { if (earlier.status === 'conflict') throw new Error(earlier.error); return earlier.id; }
        if (!record) throw new Error('This record is not saved on this device.');
        if (cfg.module === 'party' && Number(record.is_default) === 1) throw new Error('The default contact cannot be deleted.');
        if (earlier) {
            if (!editable(earlier)) throw new Error('The previous save is awaiting confirmation. Synchronize it before deleting.');
            if (earlier.type.endsWith('.create')) { await offlineStore.update(earlier, true); return null; }
            earlier.type = cfg.module + '.delete'; const { form, ...payload } = earlier.payload; earlier.payload = payload; earlier.status = 'pending';
            delete earlier.error; delete earlier.errorCode; delete earlier.errors; await offlineStore.update(earlier); return earlier.id;
        }
        return syncManager.enqueue(cfg.module + '.delete', { entityId: String(record.id), kind: cfg.kind, targetId: record.id, version: record.version }, 'business');
    }
    let refreshingLocal = false;
    function refresh() { if (onPage() && window.jQuery && jQuery.fn.dataTable.isDataTable('#' + config().table)) { refreshingLocal = true; jQuery('#' + config().table).DataTable().ajax.reload(() => { refreshingLocal = false; }, false); } }
    async function locked(work) { if (!navigator.locks) throw new Error('This browser does not support safe offline saving.'); return navigator.locks.request('innfusion-offline-sync', work); }
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!onPage() || !['contact_add_form', 'contact_edit_form', 'customer_group_add_form', 'customer_group_edit_form'].includes(form.id) || (!local() && !form.dataset.offlineEntity)) return;
        event.preventDefault(); event.stopImmediatePropagation(); if (form.dataset.offlineSaving) return; form.dataset.offlineSaving = 'true';
        locked(() => save(form)).then(async () => { notify('Saved on this device. It will synchronize when connected.'); jQuery(config().modal).modal('hide'); refresh(); if (!local() && offlineApp.connected) await syncManager.syncAll(); })
            .catch(error => notify(error.message, true)).finally(() => { delete form.dataset.offlineSaving; });
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('.delete_contact_button, .delete_customer_group_button');
        if (!onPage() || !button || (!local() && !String(button.dataset.href || button.getAttribute('href')).includes('/local-'))) return;
        event.preventDefault(); event.stopImmediatePropagation();
        (async () => { if (!await swal({ title: LANG.sure, icon: 'warning', buttons: true, dangerMode: true })) return;
            const target = url(button.dataset.href || button.getAttribute('href')), cfg = config(), root = new URL(cfg.module === 'party' ? 'contacts/' : 'customer-group/', base);
            const id = target.origin === root.origin && target.pathname.startsWith(root.pathname) ? target.pathname.slice(root.pathname.length) : '';
            if (!/^(?:\d+|local-[a-f0-9-]+)$/.test(id)) throw new Error('Invalid delete action.'); const operation = await locked(() => remove(id));
            notify(operation ? 'Deletion saved locally. The server will verify it during synchronization.' : 'Locally created record removed.'); refresh();
        })().catch(error => notify(error.message, true));
    }, true);
    function tableRow(record, cfg) {
        const doc = new DOMParser().parseFromString(cfg.actions.replace(/OFFLINE_ID/g, escape(record.id)), 'text/html');
        if (!cfg.permissions.update) doc.querySelector('.edit_contact_button, .edit_customer_group_button')?.remove();
        if (!cfg.permissions.delete) doc.querySelector('.delete_contact_button, .delete_customer_group_button')?.remove();
        const action = doc.body.innerHTML;
        if (cfg.module === 'customerGroup') return [escape(record.name), escape(record.price_calculation_type === 'percentage' ? record.amount : '--'), escape(record.price_calculation_type === 'selling_price_group' ? cfg.price_groups?.[record.selling_price_group_id] || '' : '--'), action, record];
        const cached = record._rows ? record._rows[cfg.kind] : record._row;
        const row = { ...(cached || {}), action: cached?.action || action };
        const changed = (...fields) => !cached || !record._snapshot || fields.some(field => String(record[field] ?? '') !== String(record._snapshot[field] ?? ''));
        const fields = ['contact_id', 'supplier_business_name', 'email', 'tax_number', 'mobile', 'created_at', ...Array.from({ length: 10 }, (_, i) => 'custom_field' + (i + 1))];
        for (const field of fields) if (changed(field) || row[field] === undefined) row[field] = escape(record[field]);
        if (row.name === undefined || changed('prefix', 'first_name', 'middle_name', 'last_name', 'name', 'supplier_business_name')) row.name = escape([record.prefix, record.first_name, record.middle_name, record.last_name].filter(Boolean).join(' ') || record.name || record.supplier_business_name);
        if (changed('address_line_1', 'address_line_2', 'city', 'state', 'country', 'zip_code')) row.address = escape([record.address_line_1, record.address_line_2, record.city, record.state, record.country, record.zip_code].filter(Boolean).join(', '));
        if (changed('pay_term_number', 'pay_term_type')) row.pay_term = escape([record.pay_term_number, record.pay_term_type].filter(Boolean).join(' '));
        if (changed('credit_limit')) row.credit_limit = escape(record.credit_limit);
        if (changed('customer_group_id') || row.customer_group === undefined) row.customer_group = escape(cfg.groups?.[record.customer_group_id] || '');
        for (const field of ['balance', 'due', 'return_due', 'total_rp', 'total_purchase', 'total_sell', 'opening_balance']) row[field] ??= Number.isInteger(record.id) ? '--' : '0';
        if (changed('opening_balance')) row.opening_balance = '<span data-orig-value="' + Number(record.opening_balance || 0) + '">' + escape(formatted(record.opening_balance || 0)) + '</span>';
        row.offline_meta = record; return row;
    }
    const numeric = html => { const match = String(html || '').match(/data-orig-value=["'](-?[\d.]+)/); return match ? Number(match[1]) : Number(html) || 0; };
    function filtered(record, params, cfg) {
        if (cfg.module !== 'party') return true;
        if (![cfg.kind, 'both'].includes(record.type)) return false;
        for (const field of ['customer_group_id', 'contact_status']) if (params.get(field) && String(record[field]) !== params.get(field)) return false;
        if (params.get('assigned_to') && !(record.assigned_to_users || []).map(String).includes(params.get('assigned_to'))) return false;
        if (params.get('has_opening_balance') && !(Number(record.opening_balance) > 0)) return false;
        if (params.get('has_advance_balance') && !(Number(record.balance) > 0)) return false;
        const cached = record._rows ? record._rows[cfg.kind] : record._row;
        for (const [filter, field] of [['has_sell_due', 'due'], ['has_purchase_due', 'due'], ['has_sell_return', 'return_due'], ['has_purchase_return', 'return_due']]) if (params.get(filter) && !(numeric(cached?.[field]) > 0)) return false;
        // A cached last-sale timestamp is required for inactivity filters; never invent a sale history.
        if (params.get('has_no_sell_from') && record._inactivity !== params.get('has_no_sell_from')) return false;
        return true;
    }
    if (window.jQuery) {
        if (jQuery.validator?.methods.remote) { const original = jQuery.validator.methods.remote; jQuery.validator.methods.remote = function (value, element, ...args) { if (onPage() && local() && ['contact_add_form', 'contact_edit_form'].includes(element.form?.id)) return true; return original.call(this, value, element, ...args); }; }
        jQuery.ajaxTransport('+*', settings => {
            const route = read(settings), alias = route?.kind === 'edit' && url(settings.url).pathname.includes('/local-');
            if (!onPage() || !route || route.module !== config().module || (!local() && !alias && !(route.kind === 'table' && refreshingLocal))) return; refreshingLocal = false; let cancelled = false;
            return { send(headers, complete) { (async () => {
                await offlineStore.identity(); const current = await state();
                if (route.kind !== 'table') { const record = route.kind === 'edit' ? current.get(url(settings.url).pathname.split('/').at(-2)) : null;
                    if (route.kind === 'edit' && !record) throw new Error('This record is not saved on this device. Open its list online first.');
                    const html = await formHtml(record); if (!cancelled) complete(200, 'OK', { text: html }, 'Content-Type: text/html'); return;
                }
                const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {}); for (const [key, value] of url(settings.url).searchParams) params.set(key, value);
                const cfg = config(), all = [...current.records.values()].filter(record => cfg.module !== 'party' || [cfg.kind, 'both'].includes(record.type)), term = (params.get('search[value]') || '').toLowerCase();
                if (cfg.module === 'party') for (const group of (await state('customerGroup')).records.values()) (cfg.groups ||= {})[group.id] = group.name;
                const rows = all.filter(record => filtered(record, params, cfg)).map(record => tableRow(record, cfg)).filter(row => Object.values(row).some(value => typeof value !== 'object' && String(value).replace(/<[^>]*>/g, '').toLowerCase().includes(term)));
                const col = params.get('order[0][column]') || '0', key = cfg.module === 'party' ? params.get('columns[' + col + '][data]') || 'name' : Number(col);
                rows.sort((a, b) => String(a[key] ?? '').replace(/<[^>]*>/g, '').localeCompare(String(b[key] ?? '').replace(/<[^>]*>/g, ''), undefined, { numeric: true }) * (params.get('order[0][dir]') === 'desc' ? -1 : 1));
                const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
                if (!cancelled) complete(200, 'OK', { json: { draw: Number(params.get('draw')) || 0, recordsTotal: all.length, recordsFiltered: rows.length, data: length === -1 ? rows.slice(start) : rows.slice(start, start + Math.max(0, length)) } }, 'Content-Type: application/json');
            })().catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); }); }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            const route = read(settings); if (route?.kind !== 'table' || local() || !Array.isArray(response?.data)) return;
            try {
                const owner = await offlineStore.identity(); if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                const params = new URLSearchParams(settings.data || '');
                for (const row of response.data) {
                    const raw = Array.isArray(row) ? row[4] : row.offline_meta, record = typeof raw === 'string' ? JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(raw), c => c.charCodeAt(0)))) : raw;
                    if (record?.id && record.version) {
                        const previous = await offlineStore.get(route.module + '-records', String(record.id));
                        const listKind = params.get('type') || url(settings.url).searchParams.get('type') || (onPage() ? config().kind : null);
                        await offlineStore.put(route.module + '-records', String(record.id), { record: { ...record, _snapshot: record, _row: row,
                            _rows: { ...previous?.data.record._rows, [listKind]: row }, _inactivity: params.get('has_no_sell_from') || '' } }, 'business', owner.scope);
                    }
                }
            } catch (error) { /* A storage failure must not change the original online workflow. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.'); const { entityId, ...source } = item.payload, payload = structuredClone(source), module = item.type.split('.')[0];
        if (module === 'party' && String(payload.form?.customer_group_id || '').startsWith('local-')) {
            const match = (await offlineStore.list('customerGroup-results')).find(result => result.data.entityId === payload.form.customer_group_id && !result.data.record.deleted);
            if (!match) return { accepted: false, conflict: false, errorCode: 'dependency', message: 'The selected customer group must synchronize first. This contact remains saved.' };
            payload.form.customer_group_id = match.data.record.id;
        }
        const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000); let response;
        try { response = await fetch(new URL('offline/parties/sync', base), { method: 'POST', cache: 'no-store', redirect: 'error', credentials: 'same-origin', signal: controller.signal,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: JSON.stringify({ operationId: item.id, type: item.type, ...payload }) }); }
        finally { clearTimeout(timer); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.'); if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status), errorCode: response.status === 422 ? 'validation' : String(response.status), errors: data.errors, message: data.message || 'Synchronization failed. Your request remains saved.' };
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id < 1 || (payload.targetId && data.record.id !== payload.targetId) || (item.type.endsWith('.delete') ? data.record.deleted !== true : !/^[a-f0-9]{64}$/.test(data.record.version || ''))) return { accepted: false, message: 'A matching server confirmation is required. Your request remains saved.' };
        if (item.type.endsWith('.delete')) await offlineStore.put(module + '-deletions', String(data.record.id), { id: data.record.id }, 'business', owner.scope);
        else { const previous = await offlineStore.get(module + '-records', String(data.record.id)); await offlineStore.put(module + '-records', String(data.record.id), { record: { ...previous?.data.record, ...data.record } }, 'business', owner.scope); }
        await offlineStore.put(module + '-results', item.id, { record: data.record, entityId }, 'business', owner.scope); return data;
    }
    for (const module of ['party', 'customerGroup']) for (const action of ['create', 'update', 'delete']) syncManager.register(module + '.' + action, send);
    const reported = new Map(); let reporting = false;
    async function report() {
        if (!onPage() || reporting) return; reporting = true;
        try { const module = config().module;
            for (const item of (await offlineStore.pending()).filter(item => item.type.startsWith(module + '.'))) {
                if (!reported.has(item.id)) reported.set(item.id, 'pending');
                if (item.error && reported.get(item.id) !== item.error) { reported.set(item.id, item.error); const errors = [...new Set(Object.values(item.errors || {}).flat())]; notify(errors.length ? errors.join(' ') : item.error, true); refresh(); }
            }
            for (const item of await offlineStore.list(module + '-results')) { if (reported.has(item.key) && reported.get(item.key) !== 'accepted') { notify('Synchronized: ' + item.data.record.name); refresh(); } reported.set(item.key, 'accepted'); }
        } catch (error) { /* Local access is locked or expired. */ } finally { reporting = false; }
    }
    window.offlineDirectory = { canRead: settings => Boolean(onPage() && read(settings) && (local() || url(settings.url).pathname.includes('/local-'))), state, save, remove, send, values, tableRow, filtered };
    window.addEventListener('offline:changed', report); if (window.jQuery) jQuery(report);
})();

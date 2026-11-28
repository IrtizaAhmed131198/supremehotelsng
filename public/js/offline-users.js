/* Offline logic for the existing Manage Users screens. No controls or layout are added. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' ||
        (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    function absolute(value) {
        const app = new URL(base);
        return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base);
    }
    function read(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const url = absolute(settings.url), app = new URL(base);
        if (url.origin !== app.origin || !url.pathname.startsWith(app.pathname)) return null;
        const path = url.pathname.slice(app.pathname.length);
        if (path === 'users' && (settings.dataType === 'json' || String(settings.data || '').includes('draw'))) return 'table';
        if (/^reports\/staff-referral-bonus-details\/\d+$/.test(path)) return 'bonus';
        return null;
    }
    function key(settings) { const url = absolute(settings.url); url.searchParams.delete('_'); url.searchParams.sort(); return url.href; }
    function notify(message, error = false) { if (window.toastr) toastr[error ? 'error' : 'info'](message); }
    const b64 = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)));
    const bytes = value => Uint8Array.from(atob(value), char => char.charCodeAt(0));
    async function encrypt(data, pem) {
        if (!crypto.subtle || !pem) throw new Error('Open this form online once to prepare encrypted offline saving.');
        const publicKey = await crypto.subtle.importKey('spki', bytes(pem.replace(/-----[^-]+-----|\s/g, '')),
            { name: 'RSA-OAEP', hash: 'SHA-1' }, false, ['encrypt']);
        const aes = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt']);
        const iv = crypto.getRandomValues(new Uint8Array(12));
        return { key: b64(await crypto.subtle.encrypt('RSA-OAEP', publicKey, await crypto.subtle.exportKey('raw', aes))),
            iv: b64(iv), body: b64(await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, aes, new TextEncoder().encode(JSON.stringify(data)))) };
    }
    function formData(form) {
        const data = {};
        for (const [name, value] of new FormData(form)) {
            if (['_token', '_method'].includes(name)) continue;
            if (typeof value !== 'string') { if (value.size) throw new Error('User attachments require an online save.'); continue; }
            if (name.endsWith('[]')) (data[name.slice(0, -2)] ||= []).push(value);
            else if (/^bank_details\[\w+\]$/.test(name)) (data.bank_details ||= {})[name.slice(13, -1)] = value;
            else data[name] = value;
        }
        if (!data.first_name?.trim()) throw new Error('First name is required.');
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email || '')) throw new Error('Enter a valid email address.');
        if (!data.role) throw new Error('Select an available role.');
        if (data.allow_login && form.id === 'user_add_form' && !data.password) throw new Error('Password is required for a login-enabled user.');
        if (data.password && data.password.length < 5) throw new Error('Password should be at least 5 characters.');
        if ((data.password || '') !== (data.confirm_password || '')) throw new Error('Password confirmation must match.');
        if (data.is_enable_service_staff_pin && !data.service_staff_pin && form.id === 'user_add_form') throw new Error('Enter the service staff PIN.');
        const selectedRole = form.elements.namedItem('role');
        if (selectedRole && ![...selectedRole.options].some(option => option.value === data.role)) throw new Error('Select an available role.');
        return data;
    }
    async function save(form) {
        const data = formData(form);
        const edit = form.id === 'user_edit_form';
        const match = edit && absolute(form.action).pathname.match(/\/users\/(\d+)$/);
        if (edit && !match) throw new Error('Invalid Edit User action.');
        const targetId = edit ? Number(match[1]) : null;
        const type = edit ? 'user.update' : 'user.create';
        const pending = await offlineStore.pending();
        const earlier = pending.find(item => edit ? item.type.startsWith('user.') && item.payload.targetId === targetId : item.id === form.dataset.offlineOperation);
        if (earlier?.type === 'user.delete') throw new Error('This user has a pending deletion. Synchronize that request before editing.');
        const serialized = JSON.stringify(data);
        // Reuse the ciphertext while this form is unchanged; passwords never enter persistent storage as plain text.
        if (form.offlinePlain !== serialized) {
            form.offlineEncrypted = await encrypt(data, document.getElementById('offline_user_public_key')?.value);
            form.offlinePlain = serialized;
        }
        const payload = { targetId, version: edit ? document.getElementById('offline_user_version')?.value : null,
            form: form.offlineEncrypted };
        if (edit && !/^[a-f0-9]{64}$/.test(payload.version || '')) throw new Error('Reopen this Edit User form online once.');
        if (earlier) {
            if (earlier.errorCode === 'validation') await syncManager.retry(earlier.id, payload);
            else if (JSON.stringify(earlier.payload) !== JSON.stringify(payload)) throw new Error('This user has pending changes awaiting confirmation. Synchronize them before saving more changes.');
            form.dataset.offlineOperation = earlier.id;
        } else form.dataset.offlineOperation = await syncManager.enqueue(type, payload, 'business');
        window.onbeforeunload = null;
        notify('User changes saved on this device. Username, email, role and permission checks will run during synchronization.');
        if (offlineApp.connected && navigator.onLine) await syncManager.syncAll();
        return form.dataset.offlineOperation;
    }
    async function handleSave(form) {
        if (form.dataset.offlineSaving) return;
        form.dataset.offlineSaving = 'true';
        try {
            if (!navigator.locks) throw new Error('This browser does not support safe offline user saving.');
            await navigator.locks.request('innfusion-user-drafts', () => save(form));
        } catch (error) { notify(error.message, true); }
        finally { delete form.dataset.offlineSaving; }
    }
    document.addEventListener('click', event => {
        const button = event.target.closest('#submit_user_button');
        const form = button?.closest('form');
        if (!form || !['user_add_form', 'user_edit_form'].includes(form.id) || (!local() && !form.dataset.offlineOperation)) return;
        event.preventDefault(); event.stopImmediatePropagation(); handleSave(form);
    }, true);
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!['user_add_form', 'user_edit_form'].includes(form.id) || (!local() && !form.dataset.offlineOperation)) return;
        event.preventDefault(); event.stopImmediatePropagation(); handleSave(form);
    }, true);
    async function queueDelete(id) {
        if (!Number.isSafeInteger(id) || id <= 0) throw new Error('Invalid user.');
        const earlier = (await offlineStore.pending()).find(item => item.type.startsWith('user.') && item.payload.targetId === id);
        if (earlier) {
            if (earlier.type === 'user.delete' && earlier.status !== 'conflict') return earlier.id;
            throw new Error(earlier.error || 'This user already has pending changes. Synchronize them first.');
        }
        if (String(id) === String(window.OfflineConfig?.userId)) throw new Error('You cannot delete your own signed-in account.');
        const rows = (await offlineStore.list('user-table')).sort((a, b) => b.updatedAt - a.updatedAt);
        const row = rows.find(item => item.data.row.offline_meta?.id === id)?.data.row;
        if (!row?.offline_meta?.version) throw new Error('Open the users list online once before deleting offline.');
        return syncManager.enqueue('user.delete', { targetId: id, version: row.offline_meta.version }, 'business');
    }
    let refreshLocally = false;
    function refresh() {
        if (window.jQuery && jQuery.fn.dataTable.isDataTable('#users_table')) {
            refreshLocally = true;
            jQuery('#users_table').DataTable().ajax.reload(() => { refreshLocally = false; }, false);
        }
    }
    document.addEventListener('click', event => {
        const button = event.target.closest('.delete_user_button');
        if (!button || !local()) return;
        event.preventDefault(); event.stopImmediatePropagation();
        (async () => {
            const url = absolute(button.dataset.href), route = offlineDashboardPolicy.userRoute(url.href, base);
            if (!route?.id || route.kind !== 'detail') throw new Error('Invalid user delete action.');
            if (!await swal({ title: LANG.sure, text: LANG.confirm_delete_user, icon: 'warning', buttons: true, dangerMode: true })) return;
            if (!navigator.locks) throw new Error('This browser does not support safe offline deletion.');
            await navigator.locks.request('innfusion-user-drafts', () => queueDelete(Number(route.id)));
            notify('User deletion request saved locally. The server will verify it when connected.'); refresh();
        })().catch(error => notify(error.message, true));
    }, true);
    if (window.jQuery) {
        if (jQuery.validator?.methods.remote) {
            const remote = jQuery.validator.methods.remote;
            jQuery.validator.methods.remote = function (value, element, ...args) {
                if (local() && ['user_add_form', 'user_edit_form'].includes(element.form?.id)) return true;
                return remote.call(this, value, element, ...args);
            };
        }
        jQuery.ajaxTransport('+*', settings => {
            const type = read(settings);
            if (!type || (!local() && !(type === 'table' && refreshLocally))) return;
            refreshLocally = false;
            let cancelled = false;
            return { send(headers, complete) {
                (async () => {
                    await offlineStore.identity();
                    if (type === 'bonus') {
                        const id = absolute(settings.url).pathname.split('/').at(-1);
                        if (await offlineStore.get('user-deletions', id)) throw new Error('This user was deleted.');
                        const cached = await offlineStore.get('user-reads', key(settings));
                        if (!cached) throw new Error('Open this user\'s Bonus history online once before viewing offline.');
                        notify('Showing the last saved Bonus history. New sales and payments require an online refresh.');
                        if (!cancelled) complete(200, 'OK', { text: cached.data.html }, 'Content-Type: text/html');
                    } else {
                        const pending = (await offlineStore.pending()).filter(item => item.type === 'user.delete' && item.status !== 'conflict').map(item => item.payload.targetId);
                        const deleted = (await offlineStore.list('user-deletions')).map(item => item.data.id);
                        const hidden = new Set([...pending, ...deleted]);
                        const rows = (await offlineStore.list('user-table')).map(item => item.data.row).filter(row => !hidden.has(row.offline_meta?.id));
                        const params = new URLSearchParams(typeof settings.data === 'string' ? settings.data : settings.data || {});
                        const url = absolute(settings.url); for (const [name, value] of url.searchParams) params.set(name, value);
                        const term = (params.get('search[value]') || '').toLowerCase();
                        const text = value => String(value || '').replace(/<[^>]*>/g, ' ').toLowerCase();
                        const filtered = rows.filter(row => ['username', 'full_name', 'role', 'email', 'referral_code'].some(name => text(row[name]).includes(term)));
                        const column = params.get('columns[' + (params.get('order[0][column]') || 0) + '][data]') || 'username';
                        const direction = params.get('order[0][dir]') === 'desc' ? -1 : 1;
                        filtered.sort((a, b) => text(a[column]).localeCompare(text(b[column]), undefined, { numeric: true }) * direction);
                        const start = Math.max(0, Number(params.get('start')) || 0), length = Number(params.get('length') || 25);
                        if (!rows.length) notify('No users are saved on this device. Open the users list online first.');
                        if (!cancelled) complete(200, 'OK', { json: { draw: Number(params.get('draw')) || 0,
                            recordsTotal: rows.length, recordsFiltered: filtered.length, data: length === -1 ? filtered.slice(start) : filtered.slice(start, start + Math.max(0, length)) } }, 'Content-Type: application/json');
                    }
                })().catch(error => { notify(error.message, true); if (!cancelled) complete(503, 'Offline', { text: '' }); });
            }, abort() { cancelled = true; } };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            const type = read(settings); if (!type || local()) return;
            try {
                const owner = await offlineStore.identity();
                if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                if (type === 'table' && Array.isArray(response?.data)) {
                    for (const row of response.data) if (row.offline_meta?.id) await offlineStore.put('user-table', String(row.offline_meta.id), { row }, 'business', owner.scope);
                } else if (type === 'bonus' && typeof response === 'string') {
                    const html = response.replace(/<(?:meta|input)\b(?=[^>]*name=["'](?:csrf-token|_token)["'])[^>]*>/gi, '');
                    await offlineStore.put('user-reads', key(settings), { html }, 'business', owner.scope);
                }
            } catch (error) { /* Normal online screens keep working if storage is unavailable. */ }
        });
    }
    async function send(item, owner) {
        if (item.scope !== owner.scope) throw new Error('The active account changed.');
        const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 15000);
        let response;
        try {
            response = await fetch(new URL('offline/users/sync', base), { method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '',
                    'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId },
                body: JSON.stringify({ operationId: item.id, type: item.type, ...item.payload }) });
        } finally { clearTimeout(timeout); }
        if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
        if (response.status === 401) { await offlineStore.lock(); throw new Error('Sign in online again.'); }
        const result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if (!response.ok) return { accepted: false, conflict: [403, 404, 409, 422].includes(response.status),
            errorCode: response.status === 422 ? 'validation' : String(response.status), errors: result.errors,
            message: result.message || 'User synchronization failed. The request remains saved.' };
        if (result.accepted !== true || result.operationId !== item.id || !Number.isInteger(result.record?.id) || result.record.id <= 0 ||
            (item.payload.targetId && result.record.id !== item.payload.targetId) || (item.type === 'user.delete' && result.record.deleted !== true)) {
            return { accepted: false, message: 'A matching server confirmation is required. The request remains saved.' };
        }
        if (item.type === 'user.delete') await offlineStore.put('user-deletions', String(result.record.id), { id: result.record.id }, 'business', owner.scope);
        if (result.record.form) {
            await offlineStore.put('workspace-users', String(result.record.id), { id: result.record.id, version: result.record.version, form: result.record.form }, 'business', owner.scope);
            const saved = await offlineStore.get('user-table', String(result.record.id));
            if (saved) { saved.data.row.offline_meta.version = result.record.version; await offlineStore.put('user-table', saved.key, saved.data, 'business', owner.scope); }
        }
        await offlineStore.put('user-results', item.id, { type: item.type, record: result.record }, 'business', owner.scope);
        return result;
    }
    for (const type of ['user.create', 'user.update', 'user.delete']) syncManager.register(type, send);
    const reported = new Map();
    let reporting = false;
    async function report() {
        // User validation belongs to Manage Users, not every page that loads the shared adapters.
        if (reporting || !offlineDashboardPolicy.userRoute(window.location?.href || document.baseURI, base)) return;
        reporting = true;
        try {
            const pending = (await offlineStore.pending()).filter(item => item.type.startsWith('user.'));
            for (const item of pending) if (!reported.has(item.id)) reported.set(item.id, 'pending');
            for (const item of pending) if (item.error && reported.get(item.id) !== item.error) {
                const fields = Object.entries(item.errors || {}).map(([field, messages]) =>
                    field + ': ' + [...new Set([messages].flat())].join(' '));
                reported.set(item.id, item.error);
                notify(fields.length ? fields.join(' ') : item.error, true);
                if (item.type === 'user.delete') refresh();
            }
            for (const entry of await offlineStore.list('user-results')) {
                if (reported.get(entry.key) === 'accepted') continue;
                if (!reported.has(entry.key) && !['user_add_form', 'user_edit_form'].some(id => document.getElementById(id)?.dataset.offlineOperation === entry.key)) {
                    reported.set(entry.key, 'accepted'); continue;
                }
                notify('User operation synchronized: ' + entry.data.record.name); reported.set(entry.key, 'accepted');
                for (const id of ['user_add_form', 'user_edit_form']) {
                    const form = document.getElementById(id);
                    if (form?.dataset.offlineOperation === entry.key) {
                        delete form.dataset.offlineOperation; delete form.offlineEncrypted; delete form.offlinePlain;
                        const version = document.getElementById('offline_user_version');
                        if (version && entry.data.record.version) version.value = entry.data.record.version;
                    }
                }
            }
        } catch (error) { /* Logout or expiry blocks access to stored user data. */ }
        finally { reporting = false; }
    }
    window.offlineUsers = { local, canRead: settings => Boolean(read(settings) && local()), encrypt, formData, save, queueDelete };
    window.addEventListener('offline:changed', report);
    if (window.jQuery) jQuery(report);
})();

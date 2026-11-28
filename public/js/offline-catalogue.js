/* Products and contacts use explicit downloads and idempotent server operations. */
(function () {
    'use strict';
    const config = window.OfflineConfig || {};
    const base = config.baseUrl || new URL('./', document.baseURI).href;
    const endpoint = path => new URL('offline/catalogue/' + path, base).href;
    const workspace = document.getElementById('catalogue-workspace');
    let references;
    let busy = false;
    let loadingReferences = false;
    let pageSize = 40;
    let editing;

    function search(records, term) {
        const value = term.trim().toLocaleLowerCase();
        return records.filter(record => [record.name, record.sku, record.contact_id, record.mobile,
            record.email, record.supplier_business_name, ...(record.variations || []).map(item => item.sku)]
            .some(field => String(field || '').toLocaleLowerCase().includes(value)));
    }

    async function request(path, options = {}) {
        const active = await offlineStore.identity();
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        let response;
        try {
            response = await fetch(endpoint(path), {
                ...options, credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: {
                    Accept: 'application/json', 'Content-Type': 'application/json',
                    'X-Offline-User': active.userId, 'X-Offline-Business': active.businessId,
                    'X-CSRF-TOKEN': window.offlineApp?.csrfToken || '',
                    ...options.headers
                }
            });
        } catch (error) {
            offlineApp.connected = false;
            offlineApp.networkState = 'offline';
            throw new Error('The server could not be reached. Saved entries remain on this device.');
        } finally { clearTimeout(timeout); }
        if (response.status === 401) {
            offlineApp.connected = false;
            await offlineStore.lock();
            throw new Error('Sign in online again. Your saved entries are retained.');
        }
        const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : {};
        if ((await offlineStore.identity()).scope !== active.scope) throw new Error('The active account changed. Reload the workspace.');
        return { response, data, scope: active.scope };
    }

    async function send(item, active) {
        if (item.scope !== active.scope) throw new Error('The queued entry belongs to another account.');
        const { response, data } = await request('sync', {
            method: 'POST', body: JSON.stringify({ operationId: item.id, type: item.type,
                locationId: item.locationId, payload: item.payload })
        });
        if (!response.ok) {
            return {
                accepted: false, conflict: [403, 409, 422].includes(response.status) || (item.type === 'product.delete' && response.status === 404),
                message: data.message || 'The server could not accept this entry. It remains on this device.',
                errorCode: response.status === 422 ? 'validation' : String(response.status), errors: data.errors
            };
        }
        if (data.accepted !== true || data.operationId !== item.id || !Number.isInteger(data.record?.id) || data.record.id <= 0) {
            return { accepted: false, message: 'A valid server confirmation is still required. This entry remains saved.' };
        }
        if (['product.update', 'product.delete'].includes(item.type) && data.record.id !== item.payload.product_id) {
            return { accepted: false, message: 'The product confirmation did not match this request. It remains saved.' };
        }
        // Persist the local-to-server mapping before removing the outbox entry.
        if (item.type === 'product.delete') {
            if (data.record.deleted !== true) return { accepted: false, message: 'Deletion confirmation required. The request remains saved.' };
            await offlineStore.put('product-deletions', String(data.record.id), { id: data.record.id }, 'business', active.scope);
        }
        if (data.record.form && item.type.startsWith('product.')) {
            await offlineStore.put('workspace-products', String(data.record.id), { id: data.record.id, version: data.record.version, form: data.record.form }, 'business', active.scope);
            for (const saved of await offlineStore.list('product-table')) if (Number(saved.data.row.id) === data.record.id) {
                saved.data.row.offline_meta = { ...saved.data.row.offline_meta, version: data.record.version };
                await offlineStore.put('product-table', saved.key, saved.data, 'business', active.scope);
            }
        }
        await offlineStore.put('catalogue-created', item.id, {
            type: item.type, payload: item.payload, record: data.record, createdAt: item.createdAt
        }, item.locationId, active.scope);
        return data;
    }
    syncManager.register('product.create', send);
    syncManager.register('product.update', send);
    syncManager.register('product.delete', send);
    syncManager.register('contact.create', send);
    window.offlineCatalogue = { search, request };
    if (!workspace) return;

    const element = id => document.getElementById('catalogue-' + id);
    const productForm = element('product-form');
    const contactForm = element('contact-form');
    function feedback(message) { element('feedback').textContent = message; }
    function field(form, name) { return form.elements.namedItem(name); }
    function options(select, rows, label, optional = false) {
        const previous = select.value;
        select.replaceChildren();
        if (optional || !rows.length) select.add(new Option(optional ? 'None' : 'No available options', ''));
        rows.forEach(row => select.add(new Option(label(row), row.id)));
        if ([...select.options].some(item => item.value === previous)) select.value = previous;
    }
    function resetEdit() {
        editing = undefined;
        productForm.reset(); contactForm.reset();
        workspace.querySelectorAll('.catalogue-cancel-edit').forEach(button => { button.hidden = true; });
    }
    function configure() {
        const permissions = references?.permissions || {};
        options(element('location'), references?.locations || [], row => row.name);
        options(field(productForm, 'unit_id'), references?.units || [], row => row.actual_name + ' (' + row.short_name + ')');
        options(field(productForm, 'brand_id'), references?.brands || [], row => row.name, true);
        const categories = (references?.categories || []).filter(row => !row.business_location ||
            (Array.isArray(row.business_location) ? row.business_location : [row.business_location]).length === 0 ||
            (Array.isArray(row.business_location) ? row.business_location : [row.business_location]).map(String).includes(element('location').value));
        options(field(productForm, 'category_id'), categories, row => row.name, true);
        options(field(productForm, 'tax_id'), references?.taxes || [], row => row.name + ' (' + row.amount + '%)', true);
        options(field(contactForm, 'customer_group_id'), references?.groups || [], row => row.name, true);
        options(field(contactForm, 'type'), [
            ...(permissions.createCustomer ? [{ id: 'customer', name: 'Customer' }] : []),
            ...(permissions.createSupplier ? [{ id: 'supplier', name: 'Supplier' }] : [])
        ], row => row.name);
        element('product-panel').hidden = !permissions.createProduct;
        element('contact-panel').hidden = !permissions.createCustomer && !permissions.createSupplier;
    }

    async function loadReferences() {
        if (loadingReferences || !offlineApp.connected) return;
        loadingReferences = true;
        try {
            const { response, data, scope } = await request('references');
            if (!response.ok) throw new Error(data.message || 'Could not load branch settings.');
            await offlineStore.put('catalogue', 'references', data, 'business', scope);
            references = data;
            configure();
            await render();
        } catch (error) { feedback(error.message); }
        finally { loadingReferences = false; }
    }

    async function pages(kind, location, type, owner) {
        let after = 0;
        let upper;
        const records = [];
        for (;;) {
            const query = new URLSearchParams({ location_id: location, after });
            if (upper !== undefined) query.set('upper', upper);
            if (type) query.set('contact_type', type);
            const { response, data } = await request(kind + '?' + query);
            if (!response.ok) throw new Error(data.message || 'Download failed. The previous download is retained.');
            if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
            if (!Array.isArray(data.records) || (data.hasMore && data.next <= after)) throw new Error('Invalid download response.');
            records.push(...data.records);
            feedback('Downloading ' + (type || kind) + ': ' + records.length + ' records…');
            if (records.length > 50000) throw new Error('This branch exceeds the 50,000-record device download limit. The previous download is retained.');
            if (!data.hasMore) return records;
            after = data.next; upper = data.upper;
        }
    }

    async function download() {
        if (busy) return;
        busy = true;
        try {
            await offlineApp.check();
            if (!offlineApp.connected) throw new Error('Connect and sign in before downloading data.');
            await loadReferences();
            const location = element('location').value;
            if (!location) throw new Error('No branch is available to this account.');
            const owner = await offlineStore.identity();
            const permissions = references.permissions;
            await render();
            const products = permissions.products ? await pages('products', location, null, owner) : [];
            const customers = permissions.customers ? await pages('contacts', location, 'customer', owner) : [];
            const suppliers = permissions.suppliers ? await pages('contacts', location, 'supplier', owner) : [];
            const contacts = [...new Map([...customers, ...suppliers].map(record => [record.id, record])).values()];
            if ((await offlineStore.identity()).scope !== owner.scope) throw new Error('The active account changed.');
            // Replace the branch snapshot only after every page has arrived successfully.
            await offlineStore.put('catalogue', 'snapshot', { products, contacts, downloadedAt: Date.now() }, location, owner.scope);
            feedback(`Downloaded ${products.length} products and ${contacts.length} contacts. Ready for offline search.`);
        } catch (error) { feedback(error.message); }
        finally { busy = false; await render(); }
    }

    function card(title, lines) {
        const article = document.createElement('article');
        article.className = 'offline-card';
        const heading = document.createElement('strong');
        heading.textContent = title;
        article.append(heading);
        lines.filter(Boolean).forEach(line => {
            const paragraph = document.createElement('p'); paragraph.textContent = line; article.append(paragraph);
        });
        return article;
    }

    async function render() {
        let active;
        try { active = await offlineStore.identity(); } catch (error) {
            workspace.querySelectorAll('button, input, select').forEach(control => { control.disabled = true; });
            element('results').replaceChildren(); element('pending').replaceChildren();
            references = undefined;
            element('updated').textContent = 'Offline access is locked. Connect and sign in again.';
            return;
        }
        const saved = await offlineStore.get('catalogue', 'references');
        references = saved?.data;
        configure();
        const location = element('location').value;
        workspace.querySelectorAll('button, input, select').forEach(control => { control.disabled = busy || !references || !location; });
        element('download').disabled = busy || !offlineApp.connected || !location;
        element('location').disabled = busy || !references;
        element('sync').disabled = busy || !offlineApp.connected || !navigator.locks;
        const permissions = references?.permissions || {};
        const snapshot = location && await offlineStore.get('catalogue', 'snapshot', location);
        const data = snapshot?.data || { products: [], contacts: [] };
        element('updated').textContent = snapshot ? 'Data downloaded: ' + new Date(data.downloadedAt).toLocaleString() +
            '. Prices and stock are snapshots; other devices may have changed them.' : 'No data downloaded for this branch.';
        const created = location ? await offlineStore.list('catalogue-created', location) : [];
        const kind = element('kind').value;
        let records = kind === 'products' ? data.products : data.contacts;
        const additions = created.filter(entry => (entry.data.type === 'product.create') === (kind === 'products'))
            .map(entry => ({ ...entry.data.payload, ...entry.data.record, syncedLocally: true }));
        records = [...new Map([...additions, ...records].map(record => [record.id, record])).values()];
        if (kind === 'products' && !permissions.products) records = [];
        if (kind === 'contacts') records = records.filter(record =>
            (permissions.customers && ['customer', 'both'].includes(record.type)) ||
            (permissions.suppliers && ['supplier', 'both'].includes(record.type)));
        const found = search(records, element('search').value);
        element('count').textContent = `${found.length} matching ${kind}. Showing ${Math.min(pageSize, found.length)}.`;
        const result = element('results'); result.replaceChildren();
        found.slice(0, pageSize).forEach(record => {
            const lines = kind === 'products' ? [
                'SKU: ' + record.sku,
                ...(record.variations || []).map(variation => `${variation.name === 'DUMMY' ? 'Price' : variation.name}: ${variation.price}; stock snapshot: ${variation.stock}; code: ${variation.sku}`),
                record.description
            ] : [record.type, 'Contact ID: ' + record.contact_id, record.mobile, record.email, record.supplier_business_name, record.address_line_1, record.city];
            if (record.syncedLocally) lines.push('Synchronized. Refresh the download for full details.');
            result.append(card(record.name || [record.first_name, record.last_name].filter(Boolean).join(' '), lines));
        });
        element('more').hidden = found.length <= pageSize;
        const pending = (await offlineStore.pending()).filter(item => ['product.create', 'contact.create'].includes(item.type));
        const list = element('pending'); list.replaceChildren();
        if (!pending.length) list.append(card('No saved entries waiting to synchronize.', []));
        pending.forEach(item => {
            const row = card(item.payload.name || [item.payload.first_name, item.payload.last_name].filter(Boolean).join(' '), [
                `${item.type === 'product.create' ? 'Product' : 'Contact'} · Branch ${item.locationId} · ${item.status}`,
                item.error, ...Object.values(item.errors || {}).flat()
            ]);
            const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = 'Retry';
            retry.disabled = busy || !navigator.locks || syncManager.syncing;
            retry.addEventListener('click', async () => {
                try { await syncManager.retry(item.id); await offlineApp.check(); await syncManager.syncAll(); }
                catch (error) { feedback(error.message); }
            });
            row.append(retry);
            if (item.errorCode === 'validation') {
                const edit = document.createElement('button'); edit.type = 'button'; edit.textContent = 'Correct entry';
                edit.disabled = busy || !navigator.locks || syncManager.syncing || !references?.locations.some(branch => String(branch.id) === item.locationId);
                edit.addEventListener('click', () => editEntry(item)); row.append(edit);
            }
            list.append(row);
        });
        if (!navigator.locks) feedback('Safe synchronization requires a browser with Web Locks support. Entries remain stored on this device.');
    }

    function editEntry(item) {
        resetEdit();
        element('location').value = item.locationId; configure();
        editing = item;
        const product = item.type === 'product.create';
        const form = product ? productForm : contactForm;
        Object.entries(item.payload).forEach(([name, value]) => {
            const input = field(form, name);
            if (input) { if (input.type === 'checkbox') input.checked = Boolean(value); else input.value = value ?? ''; }
        });
        form.querySelector('.catalogue-cancel-edit').hidden = false;
        element(product ? 'product-panel' : 'contact-panel').open = true;
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        feedback('Correct the rejected entry, then save it again.');
    }

    async function save(event, type) {
        event.preventDefault();
        if (busy) return;
        busy = true;
        const form = event.target;
        try {
            const payload = Object.fromEntries(new FormData(form));
            for (const key of Object.keys(payload)) {
                payload[key] = payload[key].trim();
                if (!payload[key]) payload[key] = null;
            }
            if (type === 'product.create') payload.enable_stock = field(form, 'enable_stock').checked;
            const location = element('location').value;
            if (!location) throw new Error('Choose a downloaded branch first.');
            if (editing) {
                if (editing.type !== type || editing.locationId !== location) throw new Error('Finish or cancel the current correction first.');
                await syncManager.retry(editing.id, payload);
            } else await syncManager.enqueue(type, payload, location);
            resetEdit();
            feedback('Saved on this device. Server validation and confirmation are still required.');
            if (offlineApp.connected) await syncManager.syncAll();
        } catch (error) { feedback(error.message); }
        finally { busy = false; await render(); }
    }

    element('download').addEventListener('click', download);
    element('sync').addEventListener('click', async () => {
        try { await offlineApp.check(); await syncManager.syncAll(); await render(); }
        catch (error) { feedback(error.message); }
    });
    element('location').addEventListener('change', () => { resetEdit(); configure(); pageSize = 40; render(); });
    ['search', 'kind'].forEach(id => element(id).addEventListener(id === 'search' ? 'input' : 'change', () => { pageSize = 40; render(); }));
    element('more').addEventListener('click', () => { pageSize += 40; render(); });
    productForm.addEventListener('submit', event => save(event, 'product.create'));
    contactForm.addEventListener('submit', event => save(event, 'contact.create'));
    workspace.querySelectorAll('.catalogue-cancel-edit').forEach(button => button.addEventListener('click', () => { resetEdit(); feedback('Correction cancelled. The saved entry is retained.'); }));
    window.addEventListener('offline:connected', loadReferences);
    window.addEventListener('offline:changed', () => render().catch(error => feedback(error.message)));
    window.addEventListener('offline', () => render().catch(() => {}));
    setInterval(() => render().catch(() => {}), 15000);
    render().then(loadReferences).catch(error => feedback(error.message));
})();

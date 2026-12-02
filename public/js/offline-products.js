/* Offline adapters for the original product table, detail modal and forms. No UI is added. */
(function () {
    'use strict';
    const config = window.OfflineConfig || {};
    const base = config.baseUrl || new URL('./', document.baseURI).href;
    const model = offlineProductsData;
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' ||
        (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    function absolute(value) {
        const app = new URL(base);
        return new URL(value.startsWith('/') && !value.startsWith(app.pathname) ? value.slice(1) : value, base);
    }
    function kind(settings) {
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const url = absolute(settings.url);
        const products = new URL('products', base);
        if (url.origin !== products.origin) return null;
        if (url.pathname === products.pathname && (settings.dataType === 'json' || model.parameters(settings, base).has('draw'))) return 'table';
        if (new RegExp('^' + products.pathname.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '/view/\\d+$').test(url.pathname)) return 'details';
        if (url.pathname === products.pathname + '/quick_add') return 'quick';
        return null;
    }
    function readKey(settings) {
        const url = absolute(settings.url); url.searchParams.delete('_'); url.searchParams.sort();
        if (kind(settings) === 'quick') url.searchParams.delete('product_name');
        return url.href;
    }
    function notify(message, error = false) {
        if (window.toastr) toastr[error ? 'error' : 'info'](message);
    }
    function definitions(form) {
        const values = name => [...(form.elements.namedItem(name)?.options || [])]
            .filter(option => option.value && option.value !== 'none').map(option => ({ id: option.value, name: option.textContent,
                amount: Number(option.dataset.rate || option.dataset.taxAmount || option.dataset.amount || 0) }));
        return { locations: values('product_locations[]'), units: values('unit_id'), taxes: values('tax') };
    }
    function originalEntries(form) {
        const entries = [];
        for (const input of form.elements) {
            if (!input.name || input.disabled || input.type === 'file' || ['submit', 'button'].includes(input.type)) continue;
            if (['checkbox', 'radio'].includes(input.type) && !input.defaultChecked) continue;
            if (input.tagName === 'SELECT') {
                let selected = [...input.options].filter(option => option.defaultSelected);
                if (!input.multiple && !selected.length) selected = [...input.options].slice(0, 1);
                for (const option of selected) entries.push([input.name, option.value]);
            } else entries.push([input.name, input.defaultValue]);
        }
        return entries;
    }
    async function queueQuickForm(form, action = 'submit') {
        if (!['submit', 'save_n_add_another', ''].includes(action)) throw new Error('Opening stock and additional selling-price setup require an online save.');
        const reference = definitions(form);
        if (form.id === 'product_add_form' && ['single_dpp', 'single_dsp'].some(name => !String(form.elements.namedItem(name)?.value || '').trim())) {
            throw new Error('Complete the purchase and selling-price fields before saving.');
        }
        if (window.tinymce?.get('product_description')) tinymce.get('product_description').save();
        const editId = form.id === 'product_add_form' && document.getElementById('product_id')?.value;
        const entries = [...new FormData(form).entries()];
        if (editId) for (const name of ['not_for_selling', 'enable_sr_no']) {
            if (form.elements.namedItem(name) && !entries.some(([key]) => key === name)) entries.push([name, '0']);
        }
        const separators = {
            thousand: document.getElementById('__thousand')?.value, decimal: document.getElementById('__decimal')?.value
        };
        const result = editId ? model.editPayload(entries, originalEntries(form), reference, separators, editId,
            document.getElementById('offline_product_version')?.value, form.elements.namedItem('type')?.value)
            : model.quickPayload(entries, reference, separators);
        const operationType = editId ? 'product.update' : 'product.create';
        const pending = await offlineStore.pending();
        if (editId && pending.some(item => item.type === 'product.delete' && item.payload.product_id === Number(editId))) {
            throw new Error('This product has a pending deletion. Synchronize and review that request before editing.');
        }
        if (editId && !form.dataset.offlineOperation) {
            const earlier = pending.find(item => item.type === operationType && item.payload.product_id === Number(editId));
            if (earlier) form.dataset.offlineOperation = earlier.id;
        }
        const previous = form.dataset.offlineOperation && pending.find(item => item.id === form.dataset.offlineOperation);
        let id;
        if (previous) {
            if (previous.errorCode === 'validation') await syncManager.retry(previous.id, result.payload);
            else if (JSON.stringify(previous.payload) !== JSON.stringify(result.payload)) throw new Error('This saved product is awaiting confirmation. Synchronize the pending changes before saving further edits.');
            id = previous.id;
        } else id = await syncManager.enqueue(operationType, result.payload, result.location);
        const owner = await offlineStore.identity();
        await offlineStore.put('product-drafts', id, {
            formId: form.id, productId: editId ? Number(editId) : null, entries: [...new FormData(form).entries()].filter(([, value]) => typeof value === 'string')
        }, 'business', owner.scope);
        form.dataset.offlineOperation = id;
        if (result.skippedImages && window.toastr) {
            toastr.warning('Product saved on this device without the selected image(s). Images cannot be uploaded offline and have not been stored for synchronization. After the product synchronizes, open Edit Product and select the images again.');
        }
        return id;
    }
    const deleting = new Map();
    function queueDelete(productId) {
        const id = Number(productId);
        if (!Number.isSafeInteger(id) || id <= 0) return Promise.reject(new Error('Invalid product.'));
        if (deleting.has(id)) return deleting.get(id);
        const task = (async () => {
            const pending = await offlineStore.pending();
            const existing = pending.find(item => item.payload.product_id === id && item.type.startsWith('product.'));
            if (existing?.type === 'product.delete') {
                if (existing.status === 'conflict') throw new Error(existing.error || 'Review the rejected deletion online before trying again.');
                return existing.id;
            }
            if (existing) throw new Error('Synchronize this product\'s pending edits before deleting it.');
            if (await offlineStore.get('product-deletions', String(id))) throw new Error('This product has already been deleted. Refresh the list online.');
            const rows = (await offlineStore.list('product-table')).sort((a, b) => b.updatedAt - a.updatedAt).map(record => record.data.row);
            const row = rows.find(row => Number(row?.id) === id && row.offline_meta?.location_id && row.offline_meta?.version);
            if (!row || !/^[a-f0-9]{64}$/.test(row.offline_meta.version)) throw new Error('Open the product list online once after this update before deleting offline.');
            return syncManager.enqueue('product.delete', { product_id: id, version: row.offline_meta.version,
                name: row.offline_meta.name || row.sku || 'Product' }, row.offline_meta.location_id);
        })();
        deleting.set(id, task);
        task.finally(() => deleting.delete(id)).catch(() => {});
        return task;
    }
    let localTableRefresh = false;
    function refreshLocalTable() {
        if (window.product_table?.ajax) {
            localTableRefresh = true;
            product_table.ajax.reload(() => { localTableRefresh = false; }, false);
        }
    }
    async function confirmDelete(ids) {
        if (!ids.length) { notify('Select at least one product.', true); return; }
        const confirmed = await swal({ title: window.LANG?.sure || 'Are you sure?', icon: 'warning', buttons: true, dangerMode: true });
        if (!confirmed) return;
        let count = 0;
        try {
            for (const id of new Set(ids)) { await queueDelete(id); count++; }
            notify('Deletion request saved on this device. The server will check permissions and product usage during synchronization.');
        } catch (error) { notify((count ? count + ' deletion request(s) saved. ' : '') + error.message, true); }
        finally { refreshLocalTable(); }
    }
    document.addEventListener('click', event => {
        if (!local()) return;
        const link = event.target.closest('a.delete-product');
        const bulk = event.target.closest('#delete-selected');
        if (!link && !bulk) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (link) {
            const url = absolute(link.href);
            const products = new URL('products/', base);
            const id = url.origin === products.origin && url.pathname.startsWith(products.pathname) ? url.pathname.slice(products.pathname.length) : '';
            if (!/^\d+$/.test(id)) { notify('Invalid product delete action.', true); return; }
            confirmDelete([id]).catch(error => notify(error.message, true));
        } else confirmDelete([...document.querySelectorAll('#product_table input.row-select:checked')].map(input => input.value))
            .catch(error => notify(error.message, true));
    }, true);
    window.offlineProducts = { queueQuickForm, queueDelete, canRead: settings => Boolean(kind(settings) && local()), local };

    if (window.jQuery) {
        jQuery.ajaxTransport('+*', function (settings) {
            const type = kind(settings);
            if (!type || (!local() && !(type === 'table' && localTableRefresh))) return;
            if (type === 'table') localTableRefresh = false;
            let cancelled = false;
            return {
                send(headers, complete) {
                    (async () => {
                        await offlineStore.identity();
                        if (type === 'table') {
                            const rows = (await offlineStore.list('product-table')).map(record => record.data);
                            const deletions = (await offlineStore.pending()).filter(item => item.type === 'product.delete' && item.status !== 'conflict').map(item => Number(item.payload.product_id));
                            const deleted = (await offlineStore.list('product-deletions')).map(item => Number(item.data.id));
                            const hidden = new Set([...deletions, ...deleted]);
                            const result = model.table(rows.filter(entry => !hidden.has(Number(entry.row.id))), model.parameters(settings, base));
                            if (!rows.length) notify('No products have been saved on this device yet. Open the product list online first.');
                            if (!cancelled) complete(200, 'OK', { json: result }, 'Content-Type: application/json');
                        } else {
                            if (type === 'details') {
                                const id = absolute(settings.url).pathname.match(/\/view\/(\d+)$/)[1];
                                if (await offlineStore.get('product-deletions', id)) throw new Error('This product has been deleted.');
                            }
                            let cached = await offlineStore.get('product-reads', readKey(settings));
                            if (!cached && type === 'quick') {
                                const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
                                if (bundle?.pages['products/quick_add']) cached = { data: { html: bundle.pages['products/quick_add'] } };
                            }
                            if (!cached) throw new Error('These product details were not saved on this device. Open them online once.');
                            let html = cached.data.html;
                            if (type === 'quick') {
                                const copy = new DOMParser().parseFromString(html, 'text/html');
                                const name = copy.querySelector('[name="name"]');
                                if (name) name.setAttribute('value', model.parameters(settings, base).get('product_name') || '');
                                html = copy.body.innerHTML;
                            }
                            if (!cancelled) complete(200, 'OK', { text: html }, 'Content-Type: text/html');
                        }
                    })().catch(error => {
                        notify(error.message, true);
                        if (!cancelled) complete(503, 'Offline', type === 'table'
                            ? { json: { draw: Number(model.parameters(settings, base).get('draw')) || 0, recordsTotal: 0, recordsFiltered: 0, data: [] } }
                            : { text: '' });
                    });
                },
                abort() { cancelled = true; }
            };
        });
        jQuery(document).ajaxSuccess(async (event, xhr, settings, response) => {
            const type = kind(settings);
            if (!type || local()) return;
            try {
                const owner = await offlineStore.identity();
                if (xhr.getResponseHeader('X-Offline-User') !== owner.userId || xhr.getResponseHeader('X-Offline-Business') !== owner.businessId) return;
                if (type === 'table' && Array.isArray(response?.data)) {
                    const params = model.parameters(settings, base);
                    await Promise.all(response.data.filter(row => row.id != null && row.offline_meta).map(row => offlineStore.put(
                        'product-table', JSON.stringify([row.id, row.offline_meta.location_id]),
                        { row, context: { repair_model_id: params.get('repair_model_id'), woocommerce_enabled: params.get('woocommerce_enabled') } }, 'business', owner.scope
                    )));
                } else if (typeof response === 'string') {
                    const html = response.replace(/<(?:meta|input)\b(?=[^>]*name=["'](?:csrf-token|_token)["'])[^>]*>/gi, '');
                    await offlineStore.put('product-reads', readKey(settings), { html }, 'business', owner.scope);
                }
            } catch (error) { /* A storage failure must not alter the original online screen. */ }
        });
    }

    async function submit(form, action) {
        if (form.dataset.offlineSaving === 'true') return;
        form.dataset.offlineSaving = 'true';
        try {
            const operationId = await queueQuickForm(form, action);
            if (form.id === 'quick_add_product_form' && window.offlinePos?.isLocal()) await offlinePos.addQuickProduct(operationId);
            if (form.id === 'quick_add_product_form' && window.offlinePurchases?.onPage()) await offlinePurchases.addQuickProduct(operationId);
            window.onbeforeunload = null;
            notify('Product saved on this device. SKU and other validation will occur during synchronization.');
            if (form.id === 'quick_add_product_form') { if (window.jQuery) jQuery(form).closest('.modal').modal('hide'); form.reset(); delete form.dataset.offlineOperation; }
            else if (action === 'save_n_add_another') {
                if (document.getElementById('product_id')) window.location.href = new URL('products/create', base).href;
                else { form.reset(); delete form.dataset.offlineOperation; }
            }
            if (offlineApp.connected && navigator.onLine) await syncManager.syncAll();
        } catch (error) { notify(error.message, true); }
        finally { form.dataset.offlineSaving = 'false'; }
    }
    // Capture the existing Save buttons before remote SKU validators or global offline guards run.
    document.addEventListener('click', event => {
        const button = event.target.closest('.submit_product_form');
        const form = button?.closest('#product_add_form');
        if (!form || (!local() && !form.dataset.offlineOperation)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        submit(form, button.value || 'submit');
    }, true);
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!['product_add_form', 'quick_add_product_form'].includes(form.id) || (!local() && !form.dataset.offlineOperation)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        submit(form, event.submitter?.value || 'submit');
    }, true);
    async function restoreRejected() {
        const form = document.getElementById('product_add_form');
        const editId = document.getElementById('product_id')?.value;
        if (!form || form.dataset.offlineOperation || (!editId && form.elements.namedItem('name')?.value)) return;
        try {
            const rejected = (await offlineStore.pending()).filter(item => editId
                ? item.type === 'product.update' && item.payload.product_id === Number(editId)
                : item.type === 'product.create' && item.errorCode === 'validation').at(-1);
            if (!rejected) return;
            const draft = await offlineStore.get('product-drafts', rejected.id);
            if (!draft || draft.data.formId !== form.id || (editId && draft.data.productId !== Number(editId))) return;
            if (editId && document.getElementById('offline_product_version')?.value !== rejected.payload.version) {
                notify('This product has pending offline changes from an older version. They remain saved; review the synchronization conflict before making further edits.', true);
                return;
            }
            form.querySelectorAll('input[type="checkbox"]').forEach(input => { input.checked = false; });
            form.querySelectorAll('select[multiple]').forEach(input => [...input.options].forEach(option => { option.selected = false; }));
            for (const [name, value] of draft.data.entries) {
                if (name === '_token') continue;
                const input = form.elements.namedItem(name);
                if (!input) continue;
                if (input.tagName === 'SELECT' && input.multiple) [...input.options].filter(option => option.value === value).forEach(option => { option.selected = true; });
                else if (input.type === 'checkbox') input.checked = true;
                else input.value = value;
                if (window.jQuery && input.tagName === 'SELECT') jQuery(input).trigger('change.select2');
            }
            form.dataset.offlineOperation = rejected.id;
            if (rejected.error) notify(rejected.error + ' ' + Object.values(rejected.errors || {}).flat().join(' '), true);
        } catch (error) { /* Keep the standard blank form when local access is locked. */ }
    }
    const results = new Map();
    async function reportResults() {
        try {
            const pending = (await offlineStore.pending()).filter(item => ['product.create', 'product.update', 'product.delete'].includes(item.type));
            for (const item of pending) {
                const signature = item.status + ':' + (item.error || '') + JSON.stringify(item.errors || {});
                if (item.error && results.get(item.id)?.signature !== signature) {
                    notify(item.payload.name + ': ' + item.error + ' ' + Object.values(item.errors || {}).flat().join(' '), true);
                    if (item.type === 'product.delete') refreshLocalTable();
                }
                results.set(item.id, { signature, location: item.locationId });
            }
            for (const [id, result] of results) {
                if (pending.some(item => item.id === id)) continue;
                const accepted = await offlineStore.get('catalogue-created', id, result.location);
                if (accepted) {
                    if (window.toastr) toastr.success((accepted.data.type === 'product.delete' ? 'Product deletion synchronized: ' : 'Product synchronized: ') + accepted.data.record.name);
                    const form = document.getElementById('product_add_form');
                    if (form?.dataset.offlineOperation === id) {
                        delete form.dataset.offlineOperation;
                        const version = document.getElementById('offline_product_version');
                        if (version && accepted.data.type === 'product.update') {
                            version.value = accepted.data.record.version;
                        }
                    }
                    results.delete(id);
                }
            }
            await restoreRejected();
        } catch (error) { /* Local access can be locked after logout. */ }
    }
    window.addEventListener('offline:connected', restoreRejected);
    window.addEventListener('offline:changed', reportResults);
    if (window.jQuery) jQuery(reportResults);
})();

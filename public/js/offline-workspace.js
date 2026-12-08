/* One template bundle per revision; bounded data reconciliation without polling. */
(function () {
    'use strict';
    const base = window.OfflineConfig?.baseUrl || new URL('./', document.baseURI).href;
    const MAX_REQUESTS = 4, DEADLINE = 60000;
    let running = false, reconnect = false, resumeTimer;
    const allowed = new Set(['expense-records', 'adjustment-records', 'adjustment-products', 'transfer-records', 'transfer-products', 'purchase-records', 'purchase-products', 'purchase-suppliers', 'purchase-requisitions', 'party-records', 'customerGroup-records', 'unit-records', 'brand-records', 'category-records', 'variation-records', 'price-group-records', 'warranty-records', 'product-table', 'user-table', 'inventory-records', 'inventory-products', 'pos-records', 'pos-products', 'pos-customers', 'sales-order-records', 'sales-order-products', 'draft-products', 'draft-records', 'quotation-records', 'discount-records', 'discount-products']);
    async function active(owner) { if (!navigator.onLine || !offlineApp.connected || (await offlineStore.identity()).scope !== owner.scope) throw new Error('Workspace preparation paused.'); }
    async function request(path, owner, data, deadline) {
        const slot = (await offlineStore.get('workspace', 'request-slot'))?.data;
        const wait = Math.max(0, (slot?.nextAt || 0) - Date.now());
        if (wait) await new Promise(resolve => setTimeout(resolve, wait));
        await active(owner);
        await offlineStore.put('workspace', 'request-slot', { nextAt: Date.now() + 7000 }, 'business', owner.scope);
        await active(owner); const time = Math.min(25000, deadline - Date.now()); if (time <= 0) throw new Error('Workspace preparation budget reached.');
        const abort = new AbortController(), timer = setTimeout(() => abort.abort(), time);
        try {
            const response = await fetch(new URL(path, base).href, { method: data ? 'POST' : 'GET', credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal: abort.signal,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': offlineApp.csrfToken || '', 'X-Offline-User': owner.userId, 'X-Offline-Business': owner.businessId }, body: data ? JSON.stringify(data) : undefined });
            if (response.status === 429) {
                const header = response.headers.get('Retry-After');
                const delay = Math.max(60000, /^\d+$/.test(header || '') ? Number(header) * 1000 : Date.parse(header || '') - Date.now() || 0);
                await offlineStore.put('workspace', 'request-slot', { nextAt: Date.now() + delay }, 'business', owner.scope);
                const error = new Error('Workspace rate limit reached; download will resume after the server cooldown.'); error.retryAfter = delay; throw error;
            }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Workspace download failed (' + response.status + ').');
            const result = await response.json(); await active(owner); return result;
        } finally { clearTimeout(timer); }
    }
    async function assets(bundle, owner, deadline) {
        const cache = await caches.open('innfusion-dashboard-assets-v16:' + new URL(base).pathname + ':' + encodeURIComponent(owner.scope)), urls = new Set();
        for (const html of [...Object.values(bundle.pages), ...Object.values(bundle.pos?.modals || {}), ...(bundle.expenses?.edit ? [bundle.expenses.edit] : [])]) {
            if (/\bid=["']email_body["']/.test(html)) for (const path of ['js/skins/ui/oxide/skin.min.css', 'js/skins/ui/oxide/content.min.css', 'js/skins/content/default/content.min.css', 'js/icons/default/icons.min.js']) urls.add(new URL(path, base).href);
            const doc = new DOMParser().parseFromString(html, 'text/html');
            for (const tag of doc.querySelectorAll('script[src], link[rel="stylesheet"][href], img[src]')) {
                // Product thumbnails are deliberately excluded from offline preparation.
                // Product identity, prices and stock remain available without consuming the quota.
                if (tag.tagName === 'IMG' && /(?:uploads|products|product|media|image)/i.test(tag.getAttribute('src') || '')) continue;
                const value = new URL(tag.getAttribute('src') || tag.getAttribute('href'), base).href;
                if (offlineDashboardPolicy.isAsset(value, base)) urls.add(value);
            }
            for (const tag of doc.querySelectorAll('[style]')) for (const match of (tag.getAttribute('style') || '').matchAll(/url\(\s*["']?([^"')\s]+)["']?\s*\)/gi)) {
                const value = new URL(match[1], base).href; if (offlineDashboardPolicy.isAsset(value, base)) urls.add(value);
            }
        }
        const work = async value => {
            await active(owner); if (Date.now() >= deadline) throw new Error('Asset download paused.');
            const sameOrigin = new URL(value).origin === new URL(base).origin;
            const required = sameOrigin && /\.(?:js|css)(?:\?|$)/i.test(value);
            let response = await cache.match(value);
            if (!response) {
                const abort = new AbortController(), timer = setTimeout(() => abort.abort(), Math.min(required ? 15000 : 2000, deadline - Date.now()));
                try {
                    response = await fetch(value, { credentials: sameOrigin ? 'same-origin' : 'omit', signal: abort.signal });
                    if (!response.ok) { if (required) throw new Error('A required application file is unavailable.'); return; }
                    await active(owner); await cache.put(value, response.clone());
                } catch (error) {
                    if (required) throw new Error('Offline application file unavailable: ' + new URL(value).pathname);
                    // A blocked remote font or missing product image must not prevent catalogue persistence.
                    return;
                } finally { clearTimeout(timer); }
            }
            if (response.headers.get('content-type')?.includes('text/css')) {
                for (const match of (await response.text()).matchAll(/url\(\s*["']?([^"')\s]+)["']?\s*\)|@import\s+["']([^"']+)["']/gi)) {
                    const target = new URL(match[1] || match[2], value); target.hash = '';
                    if (!urls.has(target.href) && offlineDashboardPolicy.isAsset(target.href, base)) urls.add(target.href);
                }
            }
        };
        let offset = 0;
        while (offset < urls.size) {
            if (urls.size > 512) throw new Error('Application asset limit reached.');
            const batch = [...urls].slice(offset, offset + 2); offset += batch.length;
            const results = await Promise.allSettled(batch.map(work)); const failure = results.find(result => result.status === 'rejected'); if (failure) throw failure.reason;
        }
    }
    async function persist(module, entry, owner) {
        const { row, record } = entry, collection = module.collection;
        if (!allowed.has(collection) || !entry.id || !/^[a-f0-9]{64}$/.test(entry.stamp || '') || !/^[a-f0-9]{64}$/.test(entry.version || '')) throw new Error('Incomplete offline data.');
        if (collection === 'product-table') await offlineStore.put(collection, JSON.stringify([row.id, record.location_id]), { row, context: { repair_model_id: null, woocommerce_enabled: null } }, 'business', owner.scope);
        else if (collection === 'user-table') await offlineStore.put(collection, String(entry.id), { row }, 'business', owner.scope);
        else if (collection === 'party-records') {
            const previous = await offlineStore.get(collection, String(entry.id)), kind = module.params.type;
            await offlineStore.put(collection, String(entry.id), { record: { ...record, _snapshot: record, _rows: { ...previous?.data.record._rows, [kind]: row }, _inactivity: '' } }, 'business', owner.scope);
        } else await offlineStore.put(collection, String(entry.id), { record }, 'business', owner.scope);
        if (entry.form) await offlineStore.put('workspace-' + (collection === 'product-table' ? 'products' : 'users'), String(entry.id), { id: Number(entry.id), version: entry.version, form: entry.form }, 'business', owner.scope);
        await offlineStore.put('workspace-stamps', JSON.stringify([module.path, entry.key]), { path: module.path, key: entry.key, stamp: entry.stamp }, 'business', owner.scope);
    }
    async function reconcile(bundle, progress, owner) {
        const pending = await offlineStore.pending();
        const posForm = document.getElementById?.('add_pos_sell_form') || document.getElementById?.('edit_pos_sell_form');
        const selectedIds = new Set([...(posForm?.querySelectorAll('input[name$="[product_id]"],select[name="contact_id"]') || [])].map(field => String(field.value)));
        const protectedIds = new Set(pending.map(item => String(item.payload?.targetId || item.payload?.product_id || '')));
        for (const collection of new Set(bundle.modules.map(module => module.collection))) {
            const modules = bundle.modules.filter(module => module.collection === collection);
            const ids = new Set(modules.flatMap(module => progress.seen[module.path] || []));
            for (const item of await offlineStore.list(collection)) {
                const record = item.data.record || item.data.row?.offline_meta, id = String(record?.id || item.data.row?.id || item.key);
                if ((collection === 'pos-products' && selectedIds.has(String(record?.product_id))) || (collection === 'pos-customers' && selectedIds.has(id))) continue;
                if (collection === 'pos-products' && record?.pendingProduct && pending.some(row => row.id === record.pendingProduct || Object.values(row.payload?.form?.products || {}).some(line => String(line.product_id) === String(record.product_id)))) continue;
                if (collection === 'pos-customers' && id.startsWith('local-') && pending.some(row => row.payload?.entityId === id || row.payload?.form?.contact_id === id)) continue;
                const key = collection === 'product-table' ? id + ':' + record?.location_id : id;
                if (!ids.has(key) && !protectedIds.has(id)) {
                    await offlineStore.remove(collection, item.key, owner.scope);
                    if (['user-table', 'product-table'].includes(collection) && ![...ids].some(key => collection === 'product-table' ? key.startsWith(id + ':') : key === id)) await offlineStore.remove('workspace-' + (collection === 'user-table' ? 'users' : 'products'), id, owner.scope);
                }
            }
        }
        for (const item of await offlineStore.list('workspace-stamps')) {
            if (progress.seen[item.data.path] && !progress.seen[item.data.path].includes(item.data.key)) await offlineStore.remove('workspace-stamps', item.key, owner.scope);
        }
    }
    async function start() {
        if (running || !navigator.onLine || !window.offlineApp?.connected || !offlineApp.workspaceRevision || !navigator.locks || !navigator.serviceWorker) return;
        clearTimeout(resumeTimer);
        running = true;
        offlineApp.workspacePreparing = true;
        offlineApp.workspaceError = '';
        let remaining = false, resumeDelay = 1500;
        try {
            await navigator.locks.request('innfusion-offline-workspace', { ifAvailable: true }, async lock => {
                if (!lock) { remaining = true; resumeDelay = 7000; return; }
                const owner = await offlineStore.identity(), deadline = Date.now() + DEADLINE;
                await navigator.serviceWorker.ready;
                let bundle = (await offlineStore.get('workspace', 'templates'))?.data;
                if (!bundle || bundle.revision !== offlineApp.workspaceRevision || Object.keys(bundle.errors || {}).length) {
                    offlineApp.workspaceStatus = 'Preparing reusable offline pages.'; await offlineApp.render();
                    bundle = await request('offline/workspace/templates', owner, null, deadline);
                    if (bundle.revision !== offlineApp.workspaceRevision || !Array.isArray(bundle.modules) || !bundle.pages) throw new Error('Offline template revision changed.');
                    await assets(bundle, owner, deadline);
                    await offlineStore.put('workspace', 'templates', bundle, 'business', owner.scope);
                }
                let progress = (await offlineStore.get('workspace', 'progress'))?.data;
                if (!progress || progress.revision !== bundle.revision || progress.login !== offlineApp.workspaceLogin || (progress.complete && reconnect)) progress = { revision: bundle.revision, login: offlineApp.workspaceLogin, cursors: Object.fromEntries(bundle.modules.map(module => [module.path, 0])), seen: {}, complete: false };
                reconnect = false;
                if (progress.complete) { offlineApp.workspaceStatus = bundle.pos?.errors?.length ? 'Some offline forms need an online refresh.' : 'Offline pages and saved data ready.'; return; }
                for (let round = 0; round < MAX_REQUESTS && Date.now() < deadline && Object.keys(progress.cursors).length; round++) {
                    const known = {};
                    for (const item of await offlineStore.list('workspace-stamps')) if (Object.hasOwn(progress.cursors, item.data.path)) (known[item.data.path] ||= {})[item.data.key] = item.data.stamp;
                    offlineApp.workspaceStatus = 'Synchronizing offline records (' + (round + 1) + '/' + MAX_REQUESTS + ').'; await offlineApp.render();
                    // Persist the POS catalogue before preparing unrelated sale actions/modules.
                    const draftPage = window.offlineDashboardPolicy?.draftRoute?.(window.location?.href || document.baseURI, base) || window.offlineDashboardPolicy?.quotationRoute?.(window.location?.href || document.baseURI, base);
                    const discountPage = window.offlineDashboardPolicy?.discountRoute?.(window.location?.href || document.baseURI, base);
                    const purchasePage = window.offlineDashboardPolicy?.purchaseRoute?.(window.location?.href || document.baseURI, base);
                    const transferPage = window.offlineDashboardPolicy?.transferRoute?.(window.location?.href || document.baseURI, base);
                    const adjustmentPage = window.offlineDashboardPolicy?.adjustmentRoute?.(window.location?.href || document.baseURI, base);
                    const expensePage = window.offlineDashboardPolicy?.expenseRoute?.(window.location?.href || document.baseURI, base);
                    const order = expensePage ? ['expenses'] : adjustmentPage ? ['stock-adjustments/products', 'stock-adjustments'] : transferPage ? ['stock-transfers/products', 'stock-transfers'] : purchasePage ? ['purchase-data/products', 'purchase-data/suppliers', 'purchase-data/requisitions', purchasePage.module] : discountPage ? ['discount', 'discount/products'] : draftPage ? ['drafts/products', 'drafts/customers', 'pos/products', 'pos/customers'] : ['pos/products', 'pos/customers', 'drafts/products', 'drafts/customers'];
                    const priority = order.find(path => Object.hasOwn(progress.cursors, path));
                    const cursors = priority ? { [priority]: progress.cursors[priority] } : progress.cursors;
                    const response = await request('offline/workspace/state', owner, { cursors, known }, deadline);
                    for (const [path, batch] of Object.entries(response.modules || {})) {
                        const module = bundle.modules.find(module => module.path === path);
                        if (!module || !Object.hasOwn(progress.cursors, path) || !Array.isArray(batch.entries) || !Array.isArray(batch.ids) || batch.next < progress.cursors[path]) throw new Error('Invalid offline data cursor.');
                        if (['pos-products', 'sales-order-products'].includes(module.collection)) await assets({ pages: Object.fromEntries(batch.entries.map(entry => [entry.id, (entry.record?.suggestion || '') + (entry.record?.featured || '')])) }, owner, deadline);
                        if (module.collection === 'sales-order-records') await assets({ pages: Object.fromEntries(batch.entries.map(entry => [entry.id, (entry.record?.edit_html || '') + (entry.record?.detail_html || '') + (entry.record?.status_html || '')])) }, owner, deadline);
                        if (module.collection === 'pos-records') await assets({ pages: Object.fromEntries(batch.entries.flatMap(entry => Object.entries(entry.record?.action_views || {}).map(([key, html]) => [entry.id + ':' + key, html]))) }, owner, deadline);
                    }
                    // Network requests and asset preparation must not hold up local sale saves.
                    await navigator.locks.request('innfusion-offline-sync', async () => {
                        await active(owner);
                        for (const [path, batch] of Object.entries(response.modules || {})) {
                            const module = bundle.modules.find(module => module.path === path);
                            if (batch.options) await offlineStore.put('workspace-options', path, batch.options, 'business', owner.scope);
                            for (const entry of batch.entries) await persist(module, entry, owner);
                            progress.seen[path] = [...new Set([...(progress.seen[path] || []), ...batch.ids])];
                            if (batch.complete) delete progress.cursors[path]; else { if (batch.next === progress.cursors[path]) throw new Error('Offline cursor did not advance.'); progress.cursors[path] = batch.next; }
                        }
                        await offlineStore.put('workspace', 'progress', progress, 'business', owner.scope);
                    });
                }
                if (!Object.keys(progress.cursors).length) {
                    await reconcile(bundle, progress, owner); progress.complete = true; await offlineStore.put('workspace', 'progress', progress, 'business', owner.scope);
                }
                remaining = !progress.complete;
                offlineApp.workspaceStatus = Object.keys(bundle.errors || {}).length || bundle.pos?.errors?.length ? 'Some offline forms need an online refresh.' : progress.complete ? 'Offline pages and saved data ready.' : 'Offline pages ready; downloading remaining records.';
            });
        } catch (error) { offlineApp.workspaceStatus = error.retryAfter ? 'Offline download paused for rate limit; it will resume automatically.' : 'Offline preparation paused; next online visit resumes it.'; offlineApp.workspaceError = error.message; if (error.retryAfter) { remaining = true; resumeDelay = error.retryAfter; } }
        finally {
            running = false; offlineApp.workspacePreparing = false;
            if (window.offlineApp) await offlineApp.render();
            // Yield between bounded batches, then finish preparing this visit's data.
            if (remaining && navigator.onLine && offlineApp.connected) resumeTimer = setTimeout(start, resumeDelay);
        }
    }
    const local = () => !navigator.onLine || offlineApp.networkState === 'offline' || (document.documentElement.dataset.offlineProductPage === 'true' && !offlineApp.connected);
    function reference(settings) {
        if (!document.getElementById('product_add_form') && !document.getElementById('quick_add_product_form')) return null;
        if (!['GET', 'HEAD'].includes(String(settings.type || settings.method || 'GET').toUpperCase())) return null;
        const target = new URL(settings.url.startsWith('/') && !settings.url.startsWith(new URL(base).pathname) ? settings.url.slice(1) : settings.url, base);
        if (target.origin !== new URL(base).origin) return null;
        return ['get_sub_categories', 'get_sub_units'].find(path => target.pathname === new URL('products/' + path, base).pathname) || null;
    }
    if (window.jQuery) jQuery.ajaxTransport('+*', settings => {
        const type = reference(settings); if (!type || !local()) return; let cancelled = false;
        return { send(headers, complete) { (async () => {
            const maps = (await offlineStore.get('workspace-options', 'products'))?.data; if (!maps) throw new Error('Product reference data is not ready offline.');
            const params = new URLSearchParams(new URL(settings.url, base).search), categories = type === 'get_sub_categories';
            for (const [key, value] of new URLSearchParams(settings.data || {})) params.set(key, value);
            const labels = categories ? maps.sub_category_id : maps['sub_unit_ids[]'], parents = categories ? maps._categoryParents : maps._unitParents, selected = params.get(categories ? 'cat_id' : 'unit_id');
            const html = (categories ? '<option value="">--</option>' : '') + Object.entries(labels || {}).filter(([id]) => selected && (String(parents?.[id]) === String(selected) || (!categories && id === selected)))
                .map(([id, label]) => '<option value="' + offlineWorkspaceRender.escape(id) + '">' + offlineWorkspaceRender.escape(label) + '</option>').join('');
            if (!cancelled) complete(200, 'OK', categories ? { json: { html } } : { text: html }, 'Content-Type: ' + (categories ? 'application/json' : 'text/html'));
        })().catch(() => { if (!cancelled) complete(503, 'Offline', { text: '' }); }); }, abort() { cancelled = true; } };
    });
    window.offlineWorkspace = { start, persist, canRead: settings => Boolean(local() && reference(settings)) };
    window.addEventListener('online', () => { reconnect = true; });
    window.addEventListener('offline:connected', start);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true }); else start();
})();

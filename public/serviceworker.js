/* Canonical worker; all legacy entry points load this implementation. */
'use strict';
const APP_BASE = new URL(self.location.pathname.includes('/vendor/') ? '../' : './', self.location.href);
self.OfflineConfig = { baseUrl: APP_BASE.href };
importScripts(new URL('js/offline-store.js', APP_BASE).href);
importScripts(new URL('js/offline-dashboard-policy.js', APP_BASE).href);
importScripts(new URL('js/offline-workspace-render.js', APP_BASE).href);
importScripts(new URL('js/offline-inventory-data.js', APP_BASE).href);
importScripts(new URL('js/offline-pos-data.js', APP_BASE).href);
importScripts(new URL('js/offline-expenses-data.js', APP_BASE).href);
importScripts(new URL('js/offline-accounts-data.js', APP_BASE).href);
importScripts(new URL('js/offline-stock-adjustments-data.js', APP_BASE).href);
importScripts(new URL('js/offline-stock-transfers-data.js', APP_BASE).href);
importScripts(new URL('js/offline-sales-orders-data.js', APP_BASE).href);
importScripts(new URL('js/offline-quotations-data.js', APP_BASE).href);
const CACHE = 'innfusion-shell-v91:' + APP_BASE.pathname;
const SHELL = ['js/offline-hrm-sales-targets.js', 'js/offline-designations.js', 'js/offline-departments.js', 'js/offline-expenses-data.js', 'js/offline-expenses.js', 'js/offline-stock-adjustments-data.js', 'js/offline-stock-adjustments.js', 'js/offline-stock-transfers-data.js', 'js/offline-stock-transfers.js', 'js/offline-purchases.js', 'js/offline-discounts.js', 'offline.html', 'css/offline.css', 'js/offline-store.js', 'js/offline-drafts.js', 'js/offline-quotations-data.js', 'js/offline-sales-orders-data.js', 'js/offline-sales-orders.js',
    'js/sync-manager.js', 'js/offline-handler.js', 'js/offline-catalogue.js', 'js/guest-folio-pos.js',
    'js/offline-dashboard.js', 'js/offline-dashboard-policy.js', 'js/offline-dashboard-data.js',
    'js/offline-dashboard-filters.js', 'js/offline-products-data.js', 'js/offline-products.js', 'js/offline-users.js', 'js/offline-variations.js', 'js/offline-price-groups.js', 'js/offline-units.js', 'js/offline-categories.js', 'js/offline-brands.js', 'js/offline-warranties.js', 'js/offline-directory.js', 'js/offline-workspace-render.js', 'js/offline-workspace.js', 'js/offline-inventory-data.js', 'js/offline-inventory.js', 'js/offline-pos-data.js', 'js/offline-pos.js', 'js/offline-pos-actions.js', 'js/offline-account-reports.js', 'js/offline-profit-loss.js'].map(path => new URL(path, APP_BASE).href);

function dashboardCache(active) {
    return 'innfusion-dashboard-assets-v18:' + APP_BASE.pathname + ':' + encodeURIComponent(active.scope);
}

function productPageKey(value) {
    const url = new URL(value); url.searchParams.delete('_'); url.searchParams.sort();
    return url.href;
}

async function saveOriginalProductPage(request, response) {
    if (!response.ok || response.redirected || !response.headers.get('Content-Type')?.includes('text/html')) return;
    const owner = await offlineStore.identity();
    if (response.headers.get('X-Offline-User') !== owner.userId || response.headers.get('X-Offline-Business') !== owner.businessId) return;
    let html = await response.text();
    // Preserve the original layout/scripts; only remove session-specific CSRF values.
    html = html.replace(/<(?:meta|input)\b(?=[^>]*name=["'](?:csrf-token|_token)["'])[^>]*>/gi, tag =>
        tag.replace(/(?:content|value)=["'][^"']*["']/i, match => match.split('=')[0] + '=""'));
    html = html.replace(/<html\b/i, '<html data-offline-product-page="true"');
    if (offlineDashboardPolicy.posRoute(request.url, APP_BASE.href) || offlineDashboardPolicy.salesOrderRoute(request.url, APP_BASE.href) || (offlineDashboardPolicy.draftRoute(request.url, APP_BASE.href) || offlineDashboardPolicy.quotationRoute(request.url, APP_BASE.href))) html = offlinePosData.stripSecrets(html);
    const collection = offlineDashboardPolicy.discountRoute(request.url, APP_BASE.href) ? 'discount-pages' : (offlineDashboardPolicy.draftRoute(request.url, APP_BASE.href) || offlineDashboardPolicy.quotationRoute(request.url, APP_BASE.href)) ? 'draft-pages' : offlineDashboardPolicy.posRoute(request.url, APP_BASE.href) ? 'pos-pages' : offlineDashboardPolicy.inventoryRoute(request.url, APP_BASE.href) ? 'inventory-pages'
        : offlineDashboardPolicy.directoryRoute(request.url, APP_BASE.href) ? 'directory-pages'
        : offlineDashboardPolicy.warrantyRoute(request.url, APP_BASE.href) ? 'warranty-pages'
        : offlineDashboardPolicy.brandRoute(request.url, APP_BASE.href) ? 'brand-pages'
        : offlineDashboardPolicy.departmentRoute(request.url, APP_BASE.href) ? 'department-pages'
        : offlineDashboardPolicy.designationRoute(request.url, APP_BASE.href) ? 'designation-pages'
        : offlineDashboardPolicy.hrmSalesTargetRoute(request.url, APP_BASE.href) ? 'hrm-sales-target-pages'
        : offlineDashboardPolicy.categoryRoute(request.url, APP_BASE.href) ? 'category-pages'
        : offlineDashboardPolicy.unitRoute(request.url, APP_BASE.href) ? 'unit-pages'
        : offlineDashboardPolicy.priceGroupRoute(request.url, APP_BASE.href) ? 'price-group-pages'
        : offlineDashboardPolicy.variationRoute(request.url, APP_BASE.href) ? 'variation-pages'
        : offlineDashboardPolicy.userRoute(request.url, APP_BASE.href) ? 'user-pages' : 'product-pages';
    await offlineStore.put(collection, productPageKey(request.url), { html }, 'business', owner.scope);
    if (['department-pages', 'designation-pages', 'hrm-sales-target-pages'].includes(collection)) {
        // HRM list/create/edit routes share their taxonomy shell; scoped records fill the forms.
        await offlineStore.put(collection, 'shell', { html }, 'business', owner.scope);
    }
}

self.addEventListener('message', event => {
    if (['PREPARE_DEPARTMENTS', 'PREPARE_DESIGNATIONS', 'PREPARE_SALES_TARGETS'].includes(event.data?.type)) {
        event.waitUntil((async () => {
            try {
                const owner = await offlineStore.identity();
                const designation = event.data.type === 'PREPARE_DESIGNATIONS';
                const salesTargets = event.data.type === 'PREPARE_SALES_TARGETS';
                const sourceRoute = event.source && (salesTargets ? offlineDashboardPolicy.hrmSalesTargetRoute(event.source.url, APP_BASE.href) : designation ? offlineDashboardPolicy.designationRoute(event.source.url, APP_BASE.href) : offlineDashboardPolicy.departmentRoute(event.source.url, APP_BASE.href));
                if (!sourceRoute || event.data.scope !== owner.scope) return;
                const assets = event.data.assets;
                if (!Array.isArray(assets) || assets.length > 256 || assets.some(value => !offlineDashboardPolicy.isAsset(value, APP_BASE.href))) return;
                const page = salesTargets ? 'hrm/sales-target' : 'taxonomies?type=' + (designation ? 'hrm_designation' : 'hrm_department');
                const request = new Request(new URL(page, APP_BASE), { credentials: 'same-origin', cache: 'no-store' });
                const response = await fetch(request);
                await saveOriginalProductPage(request, response);
                const cache = await caches.open(dashboardCache(owner));
                await Promise.all(assets.map(async value => {
                    const response = await fetch(value, { mode: new URL(value).origin === self.location.origin ? 'same-origin' : 'no-cors' });
                    if (!response.ok && response.type !== 'opaque') throw new Error('A department asset could not be prepared.');
                    await cache.put(value, response);
                }));
                event.ports[0]?.postMessage({ ready: true });
            } catch (error) { event.ports[0]?.postMessage({ ready: false }); }
        })());
        return;
    }
    if (event.data?.type !== 'SAVE_HOME') return;
    event.waitUntil((async () => {
        try {
            const active = await offlineStore.identity();
            const sourceAllowed = event.source && offlineDashboardPolicy.isHome(event.source.url, APP_BASE.href);
            if (!sourceAllowed || event.data.scope !== active.scope) {
                throw new Error('Dashboard session changed. Reload while connected.');
            }
            const { html, assets, required } = event.data;
            if (typeof html !== 'string' || html.length > 20000000 || !html.includes('data-offline-dashboard="true"') ||
                !Array.isArray(assets) || assets.length > 256 || !Array.isArray(required) ||
                assets.some(url => !offlineDashboardPolicy.isAsset(url, APP_BASE.href)) || required.some(url => !assets.includes(url))) {
                throw new Error('Dashboard data or assets could not be prepared.');
            }
            const cache = await caches.open(dashboardCache(active));
            await Promise.allSettled(assets.map(async url => {
                if (await cache.match(url)) return;
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 12000);
                try {
                    const response = await fetch(url, { signal: controller.signal,
                        mode: new URL(url).origin === self.location.origin ? 'same-origin' : 'no-cors' });
                    if (response.ok || response.type === 'opaque') await cache.put(url, response);
                } finally { clearTimeout(timeout); }
            }));
            for (const url of required) {
                if (!await cache.match(url)) throw new Error('A dashboard stylesheet could not be downloaded. Keep the connection and reload.');
            }
            if ((await offlineStore.identity()).scope !== active.scope) throw new Error('Dashboard account changed.');
            const savedAt = Date.now();
            await offlineStore.put('dashboard', 'page', { html, savedAt }, 'business', active.scope);
            event.ports[0]?.postMessage({ ready: true, savedAt });
        } catch (error) { event.ports[0]?.postMessage({ ready: false, message: error.message }); }
    })());
});

self.addEventListener('install', event => {
    event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) {
            if (name.startsWith('pwa-') || (name.startsWith('innfusion-shell-') && name.endsWith(':' + APP_BASE.pathname) && name !== CACHE)) {
                await caches.delete(name);
            }
        }
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);
    // Room readiness must always come from the server, including older saved room snapshots.
    const relativePath = url.pathname.startsWith(APP_BASE.pathname) ? url.pathname.slice(APP_BASE.pathname.length) : '';
    if (relativePath === 'hms/room_status' || relativePath.startsWith('hms/housekeeping') || relativePath === 'hms/pool' || relativePath.startsWith('hms/pool/') || relativePath === 'hms/photography' || relativePath.startsWith('hms/photography/')) return;
    if (url.origin !== self.location.origin && !offlineDashboardPolicy.isAsset(url.href, APP_BASE.href)) return;
    // A successful logout locks local access even when it originates outside the app UI.
    if (url.href === new URL('logout', APP_BASE).href) {
        event.respondWith((async () => {
            const response = await fetch(request);
            if (response.ok || response.type === 'opaqueredirect') await offlineStore.lock();
            return response;
        })());
        return;
    }
    if (request.method !== 'GET') return;
    const assetUrl = new URL(url.href);
    assetUrl.search = '';
    if (SHELL.includes(assetUrl.href)) {
        event.respondWith(caches.open(CACHE).then(async cache => {
            return (await cache.match(assetUrl.href)) || fetch(request);
        }));
    } else if (request.mode === 'navigate') {
        // Login and other online-only pages use the browser's normal network behavior.
        const invoiceRoute = url.pathname.startsWith(APP_BASE.pathname) ? url.pathname.slice(APP_BASE.pathname.length).match(/^(?:invoice|quote)\/([^/]+)$/) : null;
        if (!offlineDashboardPolicy.isHome(url.href, APP_BASE.href) && !offlineDashboardPolicy.moduleRoute(url.href, APP_BASE.href) && !invoiceRoute) return;
        event.respondWith((async () => {
            let networkResponse;
            try {
                if (offlineDashboardPolicy.departmentRoute(url.href, APP_BASE.href)?.id?.startsWith('local-')) throw new Error('Use the saved local department.');
                if (offlineDashboardPolicy.designationRoute(url.href, APP_BASE.href)?.id?.startsWith('local-')) throw new Error('Use the saved local designation.');
                if (offlineDashboardPolicy.purchaseRoute(url.href, APP_BASE.href) && url.searchParams.has('offline_purchase')) throw new Error('Preserve the saved local purchase.');
                const expensePayment=offlineDashboardPolicy.expensePaymentRoute(url.href,APP_BASE.href);
                let preparedExpensePayment=false;if(expensePayment){try{preparedExpensePayment=Boolean((await offlineExpensesData.state()).get(expensePayment.id));}catch(error){/* Online verification remains reachable when local identity expired. */}}
                if(preparedExpensePayment)throw new Error('Use the scoped expense payment page.');
                const expenseRoute = offlineDashboardPolicy.expenseRoute(url.href, APP_BASE.href);
                if (expenseRoute?.id && (expenseRoute.id.startsWith('local-') || (await offlineStore.get('workspace', 'templates'))?.data.expenses)) throw new Error('Use the scoped expense page and preserve pending edits.');
                const adjustmentRoute = offlineDashboardPolicy.adjustmentRoute(url.href, APP_BASE.href);
                if (adjustmentRoute?.kind === 'view' && (adjustmentRoute.id.startsWith('local-') || (await offlineStore.get('workspace', 'templates'))?.data.stockAdjustments)) throw new Error('Use the scoped prepared adjustment view.');
                const transferRoute = offlineDashboardPolicy.transferRoute(url.href, APP_BASE.href);
                if (transferRoute?.kind === 'view' && (transferRoute.id.startsWith('local-') || (await offlineStore.get('workspace', 'templates'))?.data.stockTransfers)) throw new Error('Use the scoped prepared transfer view.');
                const orderRoute = offlineDashboardPolicy.salesOrderRoute(url.href, APP_BASE.href);
                if (orderRoute?.id) {
                    if ((await offlineQuotationsData.state()).get(orderRoute.id)?.pending_operation) throw new Error('Preserve local quotation changes.');
                    const order = (await offlineSalesOrdersData.state()).get(orderRoute.id);
                    if (orderRoute.id.startsWith('local-') || order?.pending_operation) throw new Error('Preserve the local sales order.');
                }
                if (offlineDashboardPolicy.inventoryRoute(url.href, APP_BASE.href)?.id?.startsWith('local-')) throw new Error('Use the local inventory record.');
                if (offlineDashboardPolicy.posRoute(url.href, APP_BASE.href)?.id?.startsWith('local-')) throw new Error('Use the local POS sale.');
                const posEdit = offlineDashboardPolicy.posRoute(url.href, APP_BASE.href);
                if (posEdit?.kind === 'edit' && (await offlineQuotationsData.state()).get(posEdit.id)?.pending_operation) throw new Error('Preserve the pending quotation edit.');
                let pendingEdit = false;
                if (posEdit?.id && ['edit', 'return'].includes(posEdit.kind)) {
                    try {
                        const record = (await offlinePosData.state()).get(posEdit.id);
                        pendingEdit = posEdit.kind === 'return' ? Boolean(record?.pending_return_form) : Boolean(record?.pending_operation || record?.pending_action);
                    } catch (error) { /* An online sign-in must still be reachable. */ }
                }
                if (pendingEdit) throw new Error('Preserve the pending local POS edit.');
                const response = await fetch(request);
                networkResponse = response;
                if ([401, 403].includes(response.status) || (response.redirected &&
                    new URL(response.url).pathname === new URL('login', APP_BASE).pathname)) {
                    try { await offlineStore.lock(); } catch (error) { /* Storage must not replace a valid server response. */ }
                }
                if (offlineDashboardPolicy.moduleRoute(url.href, APP_BASE.href)) {
                    event.waitUntil(saveOriginalProductPage(request, response.clone()).catch(() => {}));
                }
                if (response.status < 500) return response;
            } catch (error) { /* Try only an authorized snapshot of the requested dashboard. */ }
            if (offlineDashboardPolicy.hrmSalesTargetRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('hrm-sales-target-pages', 'shell');
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                } catch (error) { /* Require the active account's authorized Sales Targets snapshot. */ }
            }
            try {
                if (invoiceRoute) {
                    const record = [...(await offlinePosData.state()).records.values()].find(row => row.invoice_token === decodeURIComponent(invoiceRoute[1]));
                    if (record?.action_views?.invoice_page) return new Response(record.action_views.invoice_page, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    throw new Error('This invoice page has not been prepared for offline use.');
                }
                const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
                if (bundle) {
                    const locationRoute = offlineDashboardPolicy.businessLocationRoute(url.href, APP_BASE.href);
                    if (locationRoute) {
                        const key = locationRoute.kind === 'list' ? 'business-location' : 'business-location/create';
                        return new Response(bundle.pages[key] || '<h1>Business locations are not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const invoiceSchemeRoute = offlineDashboardPolicy.invoiceSchemeRoute(url.href, APP_BASE.href);
                    if (invoiceSchemeRoute) {
                        const key = invoiceSchemeRoute.kind === 'list' ? 'invoice-schemes' : 'invoice-schemes/create';
                        return new Response(bundle.pages[key] || '<h1>Invoice schemes are not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const resourceRoute = offlineDashboardPolicy.resourceRoute(url.href, APP_BASE.href);
                    if (resourceRoute) {
                        const key = resourceRoute.resource + (resourceRoute.kind === 'create' ? '/create' : '');
                        return new Response(bundle.pages[key] || '<h1>This page is not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const businessSettingsRoute = offlineDashboardPolicy.businessSettingsRoute(url.href, APP_BASE.href);
                    if (businessSettingsRoute) return new Response(bundle.pages['business/settings'] || '<h1>Business settings are not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    const leaveRoute = offlineDashboardPolicy.leaveRoute(url.href, APP_BASE.href);
                    if (leaveRoute) { const key = leaveRoute.kind === 'list' ? 'hrm/leave' : 'hrm/leave/create'; return new Response(bundle.pages[key] || '<h1>Leaves are not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } }); }
                    const hrmResource = offlineDashboardPolicy.hrmResourceRoute(url.href, APP_BASE.href);
                    if (hrmResource) return new Response(bundle.pages[hrmResource.key] || '<h1>HRM page is not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    const essentialsRoute = offlineDashboardPolicy.essentialsRoute(url.href, APP_BASE.href);
                    if (essentialsRoute) return new Response(bundle.pages[essentialsRoute.key] || '<h1>Essentials page is not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    const bookingRoute = offlineDashboardPolicy.bookingRoute(url.href, APP_BASE.href);
                    if (bookingRoute) { const key = bookingRoute.kind === 'list' ? 'bookings' : 'bookings/create'; return new Response(bundle.pages[key] || '<h1>Room reservations are not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } }); }
                    const accountingRoute = offlineDashboardPolicy.accountingRoute(url.href, APP_BASE.href);
                    if (accountingRoute) return new Response(bundle.pages['accounting/dashboard'] || '<h1>Accounting dashboard is not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    const reportRoute = offlineDashboardPolicy.reportRoute(url.href, APP_BASE.href);
                    if (reportRoute) return new Response(bundle.pages['reports/' + reportRoute.kind] || '<h1>This report is not prepared offline.</h1>', { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    const accountRoute = offlineDashboardPolicy.accountRoute(url.href, APP_BASE.href);
                    if (accountRoute) {
                        if (!bundle.accounts?.permissions?.view) return new Response('Account access is not prepared offline.', { status: 403 });
                        if (accountRoute.kind === 'edit') {
                            const record = (await offlineAccountsData.state()).get(accountRoute.id);
                            if (!record) return new Response('This account is not downloaded.', { status: 404 });
                            return new Response(offlineAccountsData.edit(record, bundle.accounts), { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                        }
                        if (accountRoute.kind === 'book') { const record=(await offlineAccountsData.state()).get(accountRoute.id); if(!record)return new Response('This account is not downloaded.',{status:404}); return new Response(offlineAccountsData.book(record),{headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}}); }
                        const report = ['balance-sheet','trial-balance','cash-flow','payment-account-report'].includes(accountRoute.kind);
                        return new Response(bundle.pages[report ? 'account/' + accountRoute.kind : 'account/account'] || bundle.pages['account/create'], { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const payment=offlineDashboardPolicy.expensePaymentRoute(url.href,APP_BASE.href);
                    if(payment){const record=(await offlineExpensesData.state()).get(payment.id),config=bundle.expenses;
                        if(!record)return new Response('This expense is unavailable or deleted on this device.',{status:404});
                        if(!config?.permissions.view||(payment.kind==='addPayment'&&!config.permissions.payment))return new Response('Expense payment permission is required.',{status:403});
                        if(config.allowedLocations!=='all'&&!config.allowedLocations.map(String).includes(String(record.location_id)))return new Response('Expense location is not assigned.',{status:403});
                        if(!bundle.pages.expenses)throw new Error('Prepare the expense list online first.');
                        return new Response(bundle.pages.expenses,{headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}});
                    }
                    const expense=offlineDashboardPolicy.expenseRoute(url.href,APP_BASE.href);
                    if(expense){
                        const config=bundle.expenses;if(!config?.permissions.view||(expense.kind==='create'&&!config.permissions.create))return new Response('Expense permission is required.',{status:403});
                        let html;
                        if(expense.id){const record=(await offlineExpensesData.state()).get(expense.id);if(!record)return new Response('This expense is unavailable or deleted on this device.',{status:404});
                            if(config.allowedLocations!=='all'&&!config.allowedLocations.map(String).includes(String(record.location_id)))return new Response('Expense location is not assigned.',{status:403});
                            if(expense.kind==='edit'){if(!(String(record.id).startsWith('local-')?config.permissions.create:config.permissions.update))return new Response('Expense edit permission is required.',{status:403});html=offlineExpensesData.edit(record,config,bundle,APP_BASE.href);}
                        }
                        html=html||bundle.pages['expenses'+(expense.kind==='create'?'/create':'')];if(!html)throw new Error('Prepare expense pages online first.');
                        return new Response(html,{headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}});
                    }
                    const adjustment = offlineDashboardPolicy.adjustmentRoute(url.href, APP_BASE.href);
                    if (adjustment) {
                        const config=bundle.stockAdjustments;
                        if(!config?.permissions.view||(adjustment.kind==='create'&&!config.permissions.create))return new Response('Stock adjustment permission is required.',{status:403});
                        if(adjustment.kind==='view'){
                            const record=(await offlineStockAdjustmentsData.state()).get(adjustment.id);
                            if(!record)return new Response('This adjustment is unavailable or deleted on this device.',{status:404});
                            if(config.allowedLocations!=='all'&&!config.allowedLocations.map(String).includes(String(record.location_id)))return new Response('Adjustment location is not assigned.',{status:403});
                        }
                        const html=bundle.pages['stock-adjustments'+(adjustment.kind==='create'?'/create':'')];if(!html)throw new Error('Prepare stock adjustment pages online first.');
                        return new Response(html,{headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}});
                    }
                    const transfer = offlineDashboardPolicy.transferRoute(url.href, APP_BASE.href);
                    if (transfer) {
                        const config = bundle.stockTransfers;
                        if (!config?.permissions.view || (transfer.kind === 'create' && !config.permissions.create)) return new Response('Stock transfer permission is required.', { status: 403 });
                        if (transfer.kind === 'view') {
                            const record = (await offlineStockTransfersData.state()).get(transfer.id);
                            if (!record) return new Response('This stock transfer is unavailable or deleted on this device.', { status: 404 });
                            if (config.allowedLocations !== 'all' && ![record.location_id, record.transfer_location_id].every(id => config.allowedLocations.map(String).includes(String(id)))) return new Response('Transfer locations are not assigned.', { status: 403 });
                        }
                        const html = bundle.pages['stock-transfers' + (transfer.kind === 'create' ? '/create' : '')];
                        if (!html) throw new Error('Prepare stock transfer pages online first.');
                        return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const purchase = offlineDashboardPolicy.purchaseRoute(url.href, APP_BASE.href);
                    if (purchase) {
                        const pendingId = url.searchParams.get('offline_purchase');
                        if (pendingId) {
                            const item = (await offlineStore.pending()).find(row => row.id === pendingId && row.type === 'purchase.create' && row.payload.module === purchase.module);
                            if (!bundle.purchases?.[purchase.module] || !item?.payload.html) throw new Error('This saved purchase is unavailable.');
                            return new Response(item.payload.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                        }
                        const key = purchase.module + (purchase.kind === 'create' ? '/create' : '');
                        if (!bundle.purchases?.[purchase.module] || !bundle.pages[key]) throw new Error('Prepare purchase pages online first.');
                        return new Response(bundle.pages[key], { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    if (offlineDashboardPolicy.discountRoute(url.href, APP_BASE.href)) {
                        if (!bundle.discounts?.allowed || !bundle.pages.discount) throw new Error('Prepare Discounts online first.');
                        return new Response(bundle.pages.discount, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const quoteId = offlineDashboardPolicy.salesOrderRoute(url.href, APP_BASE.href)?.id || offlineDashboardPolicy.posRoute(url.href, APP_BASE.href)?.id;
                    if (quoteId && (await offlineStore.get('quotation-deletions', quoteId) || (await offlineStore.pending()).some(item => item.type === 'quotation.delete' && String(item.payload.targetId) === String(quoteId)))) return new Response('This quotation is deleted on this device.', { status: 410 });
                    if (offlineDashboardPolicy.draftListRoute(url.href, APP_BASE.href)) {
                        const html = bundle.pages['sells/drafts'];
                        if (!bundle.drafts?.permissions?.view || !html) throw new Error('Prepare the draft list online first.');
                        return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    if (offlineDashboardPolicy.quotationListRoute(url.href, APP_BASE.href)) {
                        const html = bundle.pages['sells/quotations'];
                        if (!bundle.quotations?.permissions?.view || !html) throw new Error('Prepare the quotation list online first.');
                        return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    if (offlineDashboardPolicy.draftRoute(url.href, APP_BASE.href) || offlineDashboardPolicy.quotationRoute(url.href, APP_BASE.href)) {
                        const html = bundle.pages['sells/create?status=' + (offlineDashboardPolicy.quotationRoute(url.href, APP_BASE.href) ? 'quotation' : 'draft')];
                        if (!bundle.drafts?.allowed || !html) throw new Error('Prepare the draft form online first.');
                        return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                    }
                    const expenseRoute = offlineDashboardPolicy.expenseRoute(url.href, APP_BASE.href);
                if (expenseRoute?.id && (expenseRoute.id.startsWith('local-') || (await offlineStore.get('workspace', 'templates'))?.data.expenses)) throw new Error('Use the scoped expense page and preserve pending edits.');
                const adjustmentRoute = offlineDashboardPolicy.adjustmentRoute(url.href, APP_BASE.href);
                if (adjustmentRoute?.kind === 'view' && (adjustmentRoute.id.startsWith('local-') || (await offlineStore.get('workspace', 'templates'))?.data.stockAdjustments)) throw new Error('Use the scoped prepared adjustment view.');
                const transferRoute = offlineDashboardPolicy.transferRoute(url.href, APP_BASE.href);
                if (transferRoute?.kind === 'view' && (transferRoute.id.startsWith('local-') || (await offlineStore.get('workspace', 'templates'))?.data.stockTransfers)) throw new Error('Use the scoped prepared transfer view.');
                const orderRoute = offlineDashboardPolicy.salesOrderRoute(url.href, APP_BASE.href);
                    if (orderRoute?.id) {
                        const quote = (await offlineQuotationsData.state()).get(orderRoute.id);
                        if (quote) {
                            if (quote.sub_status !== 'quotation') return new Response('This quotation has been converted to proforma.', { status: 409 });
                            if (!bundle.quotations?.permissions?.view || (orderRoute.kind === 'edit' && !bundle.quotations.permissions.update)) return new Response('Quotation permission is required.', { status: 403 });
                            if (Array.isArray(bundle.quotations.allowedLocations) && !bundle.quotations.allowedLocations.map(Number).includes(Number(quote.location_id))) return new Response('This location is not assigned.', { status: 403 });
                            const html = offlineQuotationsData.edit(quote, APP_BASE.href);
                            return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                        }
                    }
                    if (orderRoute) {
                        const allowed = orderRoute.kind === 'list' ? bundle.salesOrders?.permissions?.view || bundle.salesOrders?.permissions?.create : bundle.salesOrders?.permissions?.[orderRoute.kind === 'create' ? 'create' : orderRoute.kind === 'edit' ? 'update' : 'view'];
                        if (!allowed) return new Response('This Sales Order screen is not available with your current permissions.', { status: 403 });
                        let html;
                        if (orderRoute.id) {
                            const record = (await offlineSalesOrdersData.state()).get(orderRoute.id);
                            if (!record) throw new Error('This sales order is not downloaded.');
                            if (Array.isArray(bundle.salesOrders.allowedLocations) && !bundle.salesOrders.allowedLocations.map(Number).includes(Number(record.location_id))) return new Response('This order location is not available.', { status: 403 });
                            html = offlineSalesOrdersData.edit(record, APP_BASE.href);
                        } else html = bundle.pages[orderRoute.kind === 'create' ? 'sells/create?sale_type=sales_order' : 'sales-order'];
                        if (!html) throw new Error('Prepare Sales Orders online first.');
                        return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Sales-Order': 'template' } });
                    }
                    const pos = offlineDashboardPolicy.posRoute(url.href, APP_BASE.href);
                    if (pos?.kind === 'edit') {
                        const quote = (await offlineQuotationsData.state()).get(pos.id);
                        if (quote) {
                            if (quote.sub_status !== 'quotation') return new Response('This quotation has been converted to proforma.', { status: 409 });
                            if (!bundle.quotations?.permissions?.view || !bundle.quotations.permissions.update) return new Response('Quotation permission is required.', { status: 403 });
                            if (Array.isArray(bundle.quotations.allowedLocations) && !bundle.quotations.allowedLocations.map(Number).includes(Number(quote.location_id))) return new Response('This location is not assigned.', { status: 403 });
                            return new Response(offlineQuotationsData.edit(quote, APP_BASE.href), { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                        }
                    }
                    if (pos) {
                        const allowed = pos.kind === 'return' ? bundle.pos?.actions?.return : bundle.pos?.permissions?.[pos.id ? 'update' : pos.kind === 'create' ? 'create' : 'view'];
                        if (allowed === false) return new Response('This POS screen is not available with your current permissions.', { status: 403 });
                        if (pos.id) {
                            const record = (await offlinePosData.state()).get(pos.id);
                            if (!record) throw new Error('This sale is not downloaded.');
                            if (Array.isArray(bundle.pos?.allowedLocations) && !bundle.pos.allowedLocations.map(Number).includes(Number(record.location_id))) return new Response('This POS location is not available.', { status: 403 });
                            if (pos.kind === 'return') return new Response(offlinePosData.returnPage(record), { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-POS': 'return' } });
                            return new Response(offlinePosData.edit(record, APP_BASE.href), { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-POS': 'template' } });
                        }
                    }
                    const inventory = offlineDashboardPolicy.inventoryRoute(url.href, APP_BASE.href);
                    if (inventory && bundle.permissions?.['inventory_request.' + (inventory.kind === 'edit' ? 'approve' : inventory.kind === 'create' ? 'create' : 'view')] === false) return new Response('This screen is not available with your current offline permissions.', { status: 403, headers: { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' } });
                    if (inventory?.id) {
                        const record = (await offlineInventoryData.state()).get(inventory.id);
                        const html = bundle.pages['inventory-requests/__record__' + (inventory.kind === 'edit' ? '/edit' : '')];
                        if (!record || !html) throw new Error('Inventory request is not downloaded.');
                        const allowed = bundle.settings?.allowedLocations;
                        if (Array.isArray(allowed) && !(inventory.kind === 'edit' ? [record.source_location_id] : [record.source_location_id, record.destination_location_id]).some(id => allowed.map(Number).includes(Number(id)))) return new Response('This inventory location is not available offline.', { status: 403, headers: { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' } });
                        return new Response(offlineInventoryData.render(html, inventory.kind, record, { ...bundle.settings, base: APP_BASE.href }), { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Inventory': 'template' } });
                    }
                    const product = offlineDashboardPolicy.productRoute(url.href, APP_BASE.href), user = offlineDashboardPolicy.userRoute(url.href, APP_BASE.href);
                    const route = product || user, domain = product ? 'product' : 'user';
                    const action = route?.kind === 'detail' ? 'view' : route?.kind === 'edit' ? 'update' : route?.kind === 'create' ? 'create' : null;
                    if (action && bundle.permissions?.[domain + '.' + action] === false) return new Response('This screen is not available with your current offline permissions.', { status: 403, headers: { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' } });
                    const edit = product?.kind === 'edit' ? ['products', product.id] : user?.kind === 'edit' ? ['users', user.id] : null;
                    let path = url.pathname.slice(APP_BASE.pathname.length).replace(/\/$/, '');
                    if (['contacts', 'taxonomies'].includes(path)) path += '?type=' + (url.searchParams.get('type') || (path === 'taxonomies' ? 'product' : ''));
                    let html = bundle.pages[edit ? edit[0] + '/__record__/edit' : path];
                    let viewOptions;
                    if (html) {
                        const options = (await offlineStore.get('workspace-options', edit ? edit[0] : path.split('/')[0]))?.data; viewOptions = options;
                        if (options) html = offlineWorkspaceRender.options(html, options);
                    }
                    if (html && edit) {
                        if (await offlineStore.get(edit[0] === 'products' ? 'product-deletions' : 'user-deletions', edit[1])) throw new Error('Deleted record');
                        const record = (await offlineStore.get('workspace-' + edit[0], edit[1]))?.data;
                        if (!record?.form) throw new Error('Record not downloaded.');
                        html = offlineWorkspaceRender.edit(html, edit[0], record, { ...bundle.settings, base: APP_BASE.href, options: viewOptions });
                    }
                    if (html) return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Workspace': 'template' } });
                }
            } catch (error) { /* Keep existing authorized snapshots available for older records. */ }
            if (offlineDashboardPolicy.discountRoute(url.href, APP_BASE.href)) {
                try {
                    const page = await offlineStore.get('discount-pages', productPageKey(url.href));
                    if (page) return new Response(page.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                } catch (error) { /* Require an owned, unexpired account. */ }
            }
            if (offlineDashboardPolicy.draftRoute(url.href, APP_BASE.href) || offlineDashboardPolicy.quotationRoute(url.href, APP_BASE.href)) {
                try {
                    const page = await offlineStore.get('draft-pages', productPageKey(url.href));
                    if (page) return new Response(page.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                } catch (error) { /* Require the same authorized, unexpired account. */ }
            }
            if (offlineDashboardPolicy.posRoute(url.href, APP_BASE.href)) {
                try {
                    const route = offlineDashboardPolicy.posRoute(url.href, APP_BASE.href);
                    if (route.id) throw new Error('An owned sale record is required.');
                    const page = await offlineStore.get('pos-pages', productPageKey(url.href));
                    if (page) return new Response(page.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-POS': 'snapshot' } });
                } catch (error) { /* Require an owned, unexpired POS page. */ }
            }
            if (offlineDashboardPolicy.inventoryRoute(url.href, APP_BASE.href)) {
                try {
                    const route = offlineDashboardPolicy.inventoryRoute(url.href, APP_BASE.href);
                    if (route.id && await offlineStore.get('inventory-deletions', route.id)) throw new Error('Deleted request');
                    const page = await offlineStore.get('inventory-pages', productPageKey(url.href));
                    if (page) return new Response(page.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Inventory': 'snapshot' } });
                } catch (error) { /* Require an owned, unexpired snapshot. */ }
            }
            if (offlineDashboardPolicy.isHome(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('dashboard', 'page');
                    if (snapshot) return new Response(snapshot.data.html, {
                        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Dashboard': 'snapshot' }
                    });
                } catch (error) { /* Locked, expired, or never prepared. */ }
            }
            if (offlineDashboardPolicy.productRoute(url.href, APP_BASE.href)) {
                try {
                    const route = offlineDashboardPolicy.productRoute(url.href, APP_BASE.href);
                    if (route.kind === 'stock-history') {
                        const snapshot = await offlineStore.get('product-pages', productPageKey(request.url));
                        if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                        return new Response('<h1>Stock history is unavailable offline</h1><p>Reconnect once to download this product history.</p>', { status: 404, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
                    }
                    if (route.id && await offlineStore.get('product-deletions', String(route.id))) throw new Error('Deleted product');
                    const snapshot = await offlineStore.get('product-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, {
                        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Products': 'snapshot' }
                    });
                } catch (error) { /* Locked, expired, or not prepared on this device. */ }
            }
            if (offlineDashboardPolicy.directoryRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('directory-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Directory': 'snapshot' } });
                } catch (error) { /* Require a saved page and valid account scope. */ }
            }
            const userRoute = offlineDashboardPolicy.userRoute(url.href, APP_BASE.href);
            if (userRoute) {
                try {
                    if (userRoute.id && await offlineStore.get('user-deletions', userRoute.id)) throw new Error('Deleted user');
                    const snapshot = await offlineStore.get('user-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8',
                        'Cache-Control': 'no-store', 'X-Offline-Users': 'snapshot' } });
                } catch (error) { /* Require a saved page and valid account scope. */ }
            }
            if (offlineDashboardPolicy.variationRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('variation-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8',
                        'Cache-Control': 'no-store', 'X-Offline-Variations': 'snapshot' } });
                } catch (error) { /* Require an authorized, unexpired snapshot. */ }
            }
            if (offlineDashboardPolicy.priceGroupRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('price-group-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8',
                        'Cache-Control': 'no-store', 'X-Offline-Price-Groups': 'snapshot' } });
                } catch (error) { /* Require an authorized, unexpired snapshot. */ }
            }
            if (offlineDashboardPolicy.unitRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('unit-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8',
                        'Cache-Control': 'no-store', 'X-Offline-Units': 'snapshot' } });
                } catch (error) { /* Require an authorized, unexpired snapshot. */ }
            }
            if (offlineDashboardPolicy.departmentRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('department-pages', 'shell');
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                } catch (error) { /* Require an authorized, unexpired department snapshot. */ }
            }
            if (offlineDashboardPolicy.designationRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('designation-pages', 'shell');
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
                } catch (error) { /* Require an authorized, unexpired designation snapshot. */ }
            }
            if (offlineDashboardPolicy.categoryRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('category-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Categories': 'snapshot' } });
                } catch (error) { /* Require an authorized, unexpired snapshot. */ }
            }
            if (offlineDashboardPolicy.brandRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('brand-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Brands': 'snapshot' } });
                } catch (error) { /* Require an authorized, unexpired snapshot. */ }
            }
            if (offlineDashboardPolicy.warrantyRoute(url.href, APP_BASE.href)) {
                try {
                    const snapshot = await offlineStore.get('warranty-pages', productPageKey(request.url));
                    if (snapshot) return new Response(snapshot.data.html, { headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'X-Offline-Warranties': 'snapshot' } });
                } catch (error) { /* Require an authorized, unexpired snapshot. */ }
            }
            // A server failure is different from a disconnected browser; preserve its response.
            if (networkResponse) return networkResponse;
            const home = new URL('home', APP_BASE).href.replace(/"/g, '&quot;');
            return new Response('<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title></head>' +
                '<body style="font:16px/1.6 system-ui;padding:32px"><h1>You are offline</h1>' +
                '<p>This screen has not been downloaded for offline access, or offline access has expired. Reconnect and open your dashboard first.</p>' +
                '<a href="' + home + '">Open dashboard</a></body></html>', {
                status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' }
            });
        })());
    } else if (offlineDashboardPolicy.isAsset(url.href, APP_BASE.href)) {
        event.respondWith((async () => {
            try {
                const response = await fetch(request);
                const assetCopy = response.ok || response.type === 'opaque' ? response.clone() : null;
                event.waitUntil((async () => {
                    if (assetCopy) {
                        const active = await offlineStore.identity();
                        await (await caches.open(dashboardCache(active))).put(request, assetCopy);
                    }
                })().catch(() => {}));
                return response;
            } catch (error) {
                try {
                    const active = await offlineStore.identity();
                    const cached = await (await caches.open(dashboardCache(active))).match(request);
                    if (cached) return cached;
                } catch (failure) { /* Local access has expired or the asset was not loaded before. */ }
                return Response.error();
            }
        })());
    }
});

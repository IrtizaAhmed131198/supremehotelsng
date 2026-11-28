/* Save the user's rendered /home, including loaded totals/tables/charts, in its original layout. */
(function () {
    'use strict';
    const config = window.OfflineConfig || {};
    const base = config.baseUrl || new URL('./', document.baseURI).href;
    if (!offlineDashboardPolicy.isHome(location.href, base) || config.anonymous) return;
    const frozen = document.documentElement.dataset.offlineDashboard === 'true';
    document.documentElement.dataset.offlineDashboardPage = 'true';
    let timer;
    let saving = false;
    let previousMarkup;
    let savedTime;
    let note = frozen ? 'Offline dashboard: showing saved figures.' : 'Preparing this dashboard for offline access…';

    function notice(message) {
        note = message;
        let banner = document.getElementById('dashboard-offline-notice');
        if (!banner) {
            banner = document.createElement('div');
            banner.id = 'dashboard-offline-notice'; banner.className = 'offline-status no-print';
            banner.setAttribute('role', 'status'); banner.setAttribute('aria-live', 'polite');
            banner.append(document.createElement('span'));
            if (frozen) {
                const button = document.createElement('button'); button.type = 'button';
                button.textContent = 'Reconnect / reload dashboard'; button.onclick = () => location.reload();
                banner.append(button);
                const lock = document.createElement('button'); lock.type = 'button'; lock.textContent = 'Lock offline access';
                lock.onclick = async () => { await offlineStore.lock(); await verifyFrozen(); };
                banner.append(lock);
            }
            document.body.append(banner);
        }
        banner.firstElementChild.textContent = message;
    }

    async function verifyFrozen() {
        if (!frozen) return;
        const content = document.getElementById('offline-dashboard-content');
        try {
            await offlineStore.identity();
            content.hidden = false;
            const saved = Number(document.documentElement.dataset.offlineSavedAt);
            notice((offlineApp.connected ? 'Connection restored — reload for current data. ' : 'Offline dashboard — ') +
                'saved ' + new Date(saved).toLocaleString() + '. Location/date filters use downloaded summary totals. Charts and tables retain their saved view; transactions require a connection.');
        } catch (error) {
            content.hidden = true;
            notice('Offline access is locked or expired. Reconnect and sign in again.');
        }
    }

    function markup(active) {
        const copy = document.documentElement.cloneNode(true);
        const liveCanvases = [...document.querySelectorAll('canvas')];
        [...copy.querySelectorAll('canvas')].forEach((canvas, index) => {
            try {
                const image = document.createElement('img');
                image.src = liveCanvases[index].toDataURL('image/png');
                image.alt = 'Downloaded dashboard chart'; image.style.cssText = 'max-width:100%;height:auto';
                canvas.replaceWith(image);
            } catch (error) { canvas.replaceWith(document.createTextNode('Chart requires a connection.')); }
        });
        copy.querySelectorAll('script, meta[name="csrf-token"], input[name="_token"], #offline-status, #dashboard-offline-notice, #offline-dashboard-date-panel, #offline-dashboard-filter-status, .daterangepicker, .select2-dropdown, iframe').forEach(node => node.remove());
        copy.querySelectorAll('*').forEach(node => {
            [...node.attributes].filter(attribute => /^on/i.test(attribute.name)).forEach(attribute => node.removeAttribute(attribute.name));
        });
        copy.querySelectorAll('input, select, textarea, button').forEach(node => { node.disabled = true; });
        copy.querySelectorAll('form').forEach(form => { form.removeAttribute('action'); });
        copy.dataset.offlineDashboard = 'true';
        copy.dataset.offlineSavedAt = String(Date.now());
        const picker = window.jQuery && jQuery('#dashboard_date_filter').data('daterangepicker');
        if (picker) copy.dataset.offlineDashboardRange = JSON.stringify({ start: picker.startDate.format('YYYY-MM-DD'), end: picker.endDate.format('YYYY-MM-DD') });
        for (const id of ['dashboard_location']) {
            const selectedLocation = document.getElementById(id)?.value;
            if (selectedLocation !== undefined) copy.querySelectorAll('#' + id + ' option').forEach(option => {
                if (option.value === selectedLocation) option.setAttribute('selected', 'selected'); else option.removeAttribute('selected');
            });
        }
        const body = copy.querySelector('body');
        const wrapper = document.createElement('div'); wrapper.id = 'offline-dashboard-content';
        // Start hidden until the saved user's local access period is checked.
        wrapper.hidden = true;
        while (body.firstChild) wrapper.append(body.firstChild);
        body.append(wrapper);
        const setup = document.createElement('script');
        setup.textContent = 'window.OfflineConfig=' + JSON.stringify({
            userId: active.userId, businessId: active.businessId, baseUrl: base,
            sessionUrl: new URL('offline/session', base).href, anonymous: false,
            dashboardAllLocations: Boolean(config.dashboardAllLocations)
        }).replace(/</g, '\\u003c') + ';';
        body.append(setup);
        ['offline-dashboard-policy.js', 'offline-dashboard-data.js', 'offline-store.js', 'sync-manager.js', 'offline-handler.js', 'offline-catalogue.js', 'offline-products-data.js', 'offline-dashboard.js', 'offline-dashboard-filters.js', 'offline-products.js', 'offline-users.js', 'offline-variations.js', 'offline-price-groups.js', 'offline-units.js', 'offline-categories.js', 'offline-brands.js', 'offline-warranties.js', 'offline-directory.js', 'offline-workspace-render.js', 'offline-workspace.js', 'offline-inventory-data.js', 'offline-inventory.js', 'offline-pos-data.js', 'offline-pos.js'].forEach(file => {
            const script = document.createElement('script'); script.src = new URL('js/' + file, base).href; body.append(script);
        });
        const style = document.createElement('link'); style.rel = 'stylesheet'; style.href = new URL('css/offline.css', base).href;
        copy.querySelector('head').append(style);
        return '<!doctype html>\n' + copy.outerHTML;
    }

    async function save() {
        if (frozen || saving || !offlineApp.connected || !navigator.onLine) return;
        if (window.jQuery && jQuery.active) { schedule(); return; }
        if (document.querySelector('.total_sell .fa-spin, .total_purchase .fa-spin')) return;
        saving = true;
        try {
            const active = await offlineStore.identity();
            const registration = await navigator.serviceWorker.ready;
            const required = [...document.querySelectorAll('link[rel="stylesheet"][href]')]
                .map(link => link.href).filter(url => offlineDashboardPolicy.isAsset(url, base));
            required.push(new URL('css/offline.css', base).href);
            const assets = [...new Set([...required,
                ...[...document.images].map(image => image.currentSrc || image.src),
                ...performance.getEntriesByType('resource').map(entry => entry.name)
            ].filter(url => offlineDashboardPolicy.isAsset(url, base)))];
            const html = markup(active);
            // Ignore the capture timestamp when comparing otherwise unchanged dashboards.
            const signature = html.replace(/data-offline-saved-at="\d+"/, '');
            if (signature === previousMarkup) return true;
            const channel = new MessageChannel();
            const result = await new Promise((resolve, reject) => {
                const timeout = setTimeout(() => reject(new Error('Dashboard preparation timed out. Reconnect and reload this page.')), 30000);
                channel.port1.onmessage = event => { clearTimeout(timeout); resolve(event.data); channel.port1.close(); };
                registration.active.postMessage({ type: 'SAVE_HOME', scope: active.scope, html, assets, required }, [channel.port2]);
            });
            if (!result.ready) throw new Error(result.message || 'Dashboard is not downloaded yet. Keep the connection and reload.');
            previousMarkup = signature;
            savedTime = result.savedAt;
            notice('This dashboard is saved for offline access. Last saved: ' + new Date(result.savedAt).toLocaleTimeString());
            return true;
        } catch (error) { notice(error.message); }
        finally { saving = false; }
    }

    function schedule() { clearTimeout(timer); timer = setTimeout(save, 1800); }
    if (frozen) {
        document.addEventListener('submit', event => event.preventDefault(), true);
        document.addEventListener('click', event => {
            if (!event.target.closest('#offline-dashboard-content')) return;
            const link = event.target.closest('a');
            if (!link) return;
            event.preventDefault();
            const target = link.getAttribute('href');
            if (link.dataset.toggle === 'tab' && target?.startsWith('#')) {
                const pane = document.getElementById(target.slice(1));
                if (pane) {
                    [...pane.parentElement.children].forEach(sibling => sibling.classList.remove('active', 'in'));
                    pane.classList.add('active', 'in');
                    const tabs = link.closest('ul');
                    tabs?.querySelectorAll('li').forEach(item => item.classList.remove('active'));
                    link.closest('li')?.classList.add('active');
                }
            } else if (link.parentElement.classList.contains('treeview')) {
                const menu = link.parentElement.querySelector('.treeview-menu');
                if (menu) { menu.hidden = !menu.hidden && getComputedStyle(menu).display !== 'none'; menu.style.display = menu.hidden ? 'none' : 'block'; }
            } else if (link.dataset.toggle === 'push-menu' || link.classList.contains('sidebar-toggle')) {
                document.body.classList.toggle('sidebar-open'); document.body.classList.toggle('sidebar-collapse');
            } else if (offlineDashboardPolicy.isHome(link.href, base) || offlineDashboardPolicy.moduleRoute(link.href, base)) {
                location.assign(link.href);
            } else notice('This action or module needs a connection.');
        }, true);
        window.addEventListener('offline:changed', verifyFrozen);
        window.addEventListener('offline:connected', verifyFrozen);
        verifyFrozen(); setInterval(verifyFrozen, 15000);
    } else if ('serviceWorker' in navigator) {
        notice(note);
        window.addEventListener('load', schedule);
        window.addEventListener('offline:connected', () => {
            notice(previousMarkup ? 'Connected. Dashboard last saved: ' + new Date(savedTime).toLocaleTimeString() : 'Preparing this dashboard for offline access…');
            schedule();
        });
        window.addEventListener('offline', () => notice(previousMarkup
            ? 'Offline — showing the loaded dashboard. Last saved: ' + new Date(savedTime).toLocaleTimeString()
            : 'Offline — this dashboard has not finished downloading. Reconnect before reloading.'));
        navigator.serviceWorker.addEventListener('controllerchange', () => { previousMarkup = null; schedule(); });
        if (window.jQuery) jQuery(document).ajaxStop(schedule);
        schedule();
    }
})();

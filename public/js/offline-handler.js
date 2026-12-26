/* Connection checks and offline UI; business workflows are enabled by later modules. */
(function () {
    'use strict';
    const config = window.OfflineConfig || {};
    const center = document.getElementById('offline-center');
    let checking = false;
    let signingOut = false;
    let storageError = '';
    const app = window.offlineApp = {
        connected: false, authorized: false, networkState: 'unknown', check, render
    };

    function makeStatusMovable(badge, header) {
        const key = 'offline-status-position';
        let position = null, drag = null;
        try {
            const saved = JSON.parse(sessionStorage.getItem(key));
            if (saved && Number.isFinite(saved.x) && Number.isFinite(saved.y)) position = saved;
        } catch (error) { /* Storage disabled or old position invalid. */ }
        function place(x, y) {
            const rect = badge.getBoundingClientRect();
            if (!rect.width || !rect.height) return;
            const maxX = Math.max(0, window.innerWidth - rect.width - 8);
            const maxY = Math.max(0, window.innerHeight - rect.height - 8);
            position = {x: Math.max(Math.min(8, maxX), Math.min(x, maxX)), y: Math.max(Math.min(8, maxY), Math.min(y, maxY))};
            Object.assign(badge.style, {left: position.x + 'px', top: position.y + 'px', right: 'auto', bottom: 'auto'});
        }
        function save() {
            if (position) try { sessionStorage.setItem(key, JSON.stringify(position)); } catch (error) { /* Storage disabled. */ }
        }
        function constrain() { if (position) place(position.x, position.y); }
        header.tabIndex = 0;
        header.title = 'Drag to move. When focused, use arrow keys to move.';
        header.setAttribute('aria-label', 'Move offline status: drag or use arrow keys');
        header.addEventListener('pointerdown', event => {
            if (event.button !== 0 || event.isPrimary === false || event.target.closest('button, a, input, select, textarea')) return;
            const rect = badge.getBoundingClientRect();
            drag = {id: event.pointerId, x: event.clientX, y: event.clientY, left: rect.left, top: rect.top};
            header.setPointerCapture(event.pointerId);
            badge.classList.add('is-dragging');
            event.preventDefault();
        });
        header.addEventListener('pointermove', event => {
            if (!drag || drag.id !== event.pointerId) return;
            place(drag.left + event.clientX - drag.x, drag.top + event.clientY - drag.y);
            event.preventDefault();
        });
        function finish(event) {
            if (!drag || drag.id !== event.pointerId) return;
            const id = drag.id; drag = null;
            badge.classList.remove('is-dragging');
            if (header.hasPointerCapture(id)) header.releasePointerCapture(id);
            save();
        }
        ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(type => header.addEventListener(type, finish));
        header.addEventListener('keydown', event => {
            if (event.target !== header) return;
            const directions = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]};
            const direction = directions[event.key];
            if (!direction) return;
            const rect = badge.getBoundingClientRect(), step = event.shiftKey ? 40 : 10;
            place(rect.left + direction[0] * step, rect.top + direction[1] * step);
            save(); event.preventDefault();
        });
        window.addEventListener('resize', constrain);
        if (window.ResizeObserver) new window.ResizeObserver(constrain).observe(badge);
        return constrain;
    }

    async function render() {
        let active;
        let queue = [];
        try {
            active = await offlineStore.identity();
            queue = await offlineStore.pending();
            app.authorized = true;
            app.expiresAt = active.persistentAccess === true ? Infinity : active.expiresAt;
        } catch (error) {
            app.authorized = false;
            app.expiresAt = 0;
        }
        app.ready = false;
        try {
            const base = config.baseUrl || new URL('./', document.baseURI).href;
            if ('caches' in window) {
                const suffix = ':' + new URL(base).pathname;
                for (const name of (await caches.keys()).filter(name => name.startsWith('innfusion-shell-v') && name.endsWith(suffix))) {
                    const cache = await caches.open(name);
                    if (await cache.match(new URL('offline.html', base).href)) { app.ready = true; break; }
                }
            }
        } catch (error) { /* Cache storage may be unavailable in this browser. */ }
        const state = !app.authorized ? 'locked' : app.connected ? 'online' : 'offline';
        let workspaceState = 'pending';
        if (app.authorized) {
            try {
                const bundle = (await offlineStore.get('workspace', 'templates'))?.data;
                const progress = (await offlineStore.get('workspace', 'progress'))?.data;
                const current = bundle && (!app.workspaceRevision || bundle.revision === app.workspaceRevision);
                if (current && progress?.revision === bundle.revision && progress.complete &&
                    (!app.connected || progress.login === app.workspaceLogin) &&
                    !Object.keys(bundle.errors || {}).length && !bundle.pos?.errors?.length) workspaceState = 'ready';
                else if (bundle) workspaceState = 'partial';
            } catch (error) { /* Keep readiness unconfirmed when local storage cannot be read. */ }
        }
        if (app.workspaceError) workspaceState = 'failed';
        else if (app.workspacePreparing) workspaceState = 'preparing';
        app.workspaceState = workspaceState;
        const readiness = {
            pending: 'Offline pages are not ready. Stay connected to prepare this device.',
            preparing: 'Preparing offline pages and data. Keep this page open and stay connected until ready.',
            partial: 'Offline setup is incomplete. Only previously downloaded pages and data may work without internet.',
            failed: 'Offline preparation paused or failed. Some pages may be unavailable without internet. Reconnect and retry.',
            ready: 'Offline pages and saved data are ready on this device.'
        };
        let message = (app.connected ? 'Connected to server. ' : 'Server unavailable. ') + readiness[workspaceState];
        if (!app.ready) message += ' The offline start screen has not been prepared on this device.';
        if (!app.authorized) message = 'Offline access locked. Connect and sign in to prepare this device.';
        if (storageError) message = storageError;
        if (app.connected && app.workspaceStatus) message += ' ' + app.workspaceStatus;
        if (queue.length) message += ` ${queue.length} saved entries pending confirmation.`;
        let badge = document.getElementById('offline-status');
        if (!badge && !center && !config.anonymous) {
            badge = document.createElement('div');
            badge.id = 'offline-status';
            badge.className = 'offline-status no-print';
            badge.setAttribute('role', 'status');
            badge.setAttribute('aria-live', 'polite');
            const header = document.createElement('div');
            header.className = 'offline-status-header';
            const label = document.createElement('span');
            label.id = 'offline-status-label';
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'offline-status-toggle';
            toggle.setAttribute('aria-controls', 'offline-status-details');
            // Detailed offline-preparation content is hidden from the floating badge.
            // header.append(label, toggle);
            header.append(label);
            const details = document.createElement('div');
            details.id = 'offline-status-details';
            const setMinimized = minimized => {
                details.hidden = minimized;
                badge.classList.toggle('is-minimized', minimized);
                toggle.textContent = minimized ? '+' : '\u2212';
                toggle.setAttribute('aria-expanded', String(!minimized));
                toggle.setAttribute('aria-label', minimized ? 'Expand offline status' : 'Minimize offline status');
                toggle.title = minimized ? 'Expand' : 'Minimize';
            };
            let minimized = false;
            try { minimized = sessionStorage.getItem('offline-status-minimized') === 'true'; } catch (error) { /* Storage disabled. */ }
            setMinimized(minimized);
            toggle.addEventListener('click', () => {
                setMinimized(!details.hidden);
                badge.repositionOfflineStatus?.();
                try { sessionStorage.setItem('offline-status-minimized', String(details.hidden)); } catch (error) { /* Storage disabled. */ }
            });
            const text = document.createElement('span');
            text.id = 'offline-status-text';
            details.append(text);
            const link = document.createElement('a');
            link.href = config.offlineUrl || new URL('offline.html', document.baseURI).href;
            link.textContent = 'Offline workspace';
            details.append(link);
            const retry = document.createElement('button');
            retry.id = 'offline-workspace-retry';
            retry.type = 'button';
            retry.className = 'offline-workspace-retry';
            retry.textContent = 'Retry offline setup';
            retry.addEventListener('click', async () => {
                retry.disabled = true;
                try {
                    if (!app.connected) await check();
                    if (app.connected) await window.offlineWorkspace?.start();
                } finally { await render(); }
            });
            details.append(retry);
            // badge.append(header, details);
            badge.append(header);
            document.body.append(badge);
            badge.repositionOfflineStatus = makeStatusMovable(badge, header);
        }
        if (badge) {
            badge.dataset.state = state;
            badge.dataset.workspace = workspaceState;
            document.getElementById('offline-status-label').textContent = state === 'locked'
                ? 'Offline access locked' : ({ pending: 'Offline setup pending', preparing: 'Preparing offline access',
                    partial: 'Offline access limited', failed: 'Offline setup needs attention', ready: 'Offline access ready' })[workspaceState];
            // Floating preparation details are intentionally not mounted above.
            const statusText = document.getElementById('offline-status-text');
            if (statusText) statusText.textContent = message;
            badge.repositionOfflineStatus?.();
            const retry = document.getElementById('offline-workspace-retry');
            if (retry) {
                retry.hidden = !app.authorized || workspaceState === 'ready' || workspaceState === 'preparing';
                retry.disabled = !navigator.onLine;
            }
        }
        if (center) {
            document.getElementById('offline-message').textContent = message;
            document.getElementById('offline-verified').textContent = active
                ? 'Last verified: ' + new Date(active.verifiedAt).toLocaleString() +
                  (active.persistentAccess === true ? '. Offline access stays available until sign out.' : '. Offline access expires: ' + new Date(active.expiresAt).toLocaleString() + '.') : '';
            const list = document.getElementById('offline-queue');
            list.replaceChildren();
            queue.forEach(item => {
                const row = document.createElement('li');
                row.textContent = `${item.type}: ${item.status} — ${new Date(item.createdAt).toLocaleString()}`;
                list.append(row);
            });
        }
    }

    async function check() {
        if (checking || signingOut || config.anonymous) return;
        checking = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 5000);
        let reachedServer = false;
        try {
            if (!navigator.onLine) throw new Error('Offline');
            const response = await fetch(config.sessionUrl || new URL('offline/session', document.baseURI).href, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            });
            // An HTTP response proves the server is reachable even if login has expired.
            reachedServer = true;
            app.networkState = 'online';
            if (signingOut) return;
            if (response.status === 401 || response.status === 403) {
                await offlineStore.lock();
                throw new Error('Session expired');
            }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Server unavailable');
            }
            const session = await response.json();
            if (config.userId && (String(session.userId) !== String(config.userId) ||
                String(session.businessId) !== String(config.businessId))) {
                await offlineStore.lock();
                throw new Error('Session changed');
            }
            if (signingOut) return;
            await offlineStore.establish(session);
            app.csrfToken = session.csrfToken;
            const csrf = document.querySelector('meta[name="csrf-token"]');
            if (csrf) csrf.content = session.csrfToken;
            document.querySelectorAll('input[name="_token"]').forEach(input => { input.value = session.csrfToken; });
            if (window.jQuery) jQuery.ajaxSetup({ headers: { 'X-CSRF-TOKEN': session.csrfToken } });
            app.connected = true;
            app.workspaceRevision = session.workspaceRevision;
            app.workspaceLogin = session.workspaceLogin;
            window.dispatchEvent(new CustomEvent('offline:connected'));
        } catch (error) {
            app.connected = false;
            app.networkState = reachedServer && navigator.onLine ? 'online' : 'offline';
        } finally {
            clearTimeout(timeout);
            checking = false;
            await render();
        }
        if (app.connected) syncManager.syncAll().catch(() => render());
    }

    // Preserve pending work on logout; only the same user/business can unlock it after online login.
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.action !== config.logoutUrl) return;
        event.preventDefault();
        let count = 0;
        try { count = await syncManager.getQueueSize(); } catch (error) { /* Already locked. */ }
        if (count && !window.confirm(`${count} entries remain on this device. Sign out and lock them until you sign in again?`)) return;
        signingOut = true;
        app.connected = false;
        app.csrfToken = null;
        try { await offlineStore.lock(); } catch (error) { /* Allow server logout if storage is unavailable. */ }
        HTMLFormElement.prototype.submit.call(form);
    }, true);

    window.addEventListener('offline', () => {
        app.connected = false;
        app.networkState = 'offline';
        render();
    });
    window.addEventListener('online', () => { app.networkState = 'unknown'; check(); });
    window.addEventListener('offline:changed', render);
    if ('serviceWorker' in navigator) navigator.serviceWorker.ready.then(render).catch(() => {});
    if (center) document.getElementById('offline-retry').addEventListener('click', check);
    setInterval(render, 15000);

    (async () => {
        try {
            await offlineStore.open();
            // The old unscoped cache cannot safely be assigned to a business or user.
            try { localStorage.removeItem('posApiCache_v1'); } catch (error) { /* Storage disabled. */ }
            if (config.anonymous) { await offlineStore.lock(); return; }
            await render();
            await check();
        } catch (error) {
            storageError = 'Offline storage unavailable. Use the application online.';
            await render();
        }
    })();
})();

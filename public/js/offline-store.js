/* Shared native IndexedDB storage. No private server pages are cached. */
(function (root) {
    'use strict';
    let opening;
    const context = root.OfflineConfig || {};
    const base = context.baseUrl || (root.document ? new URL('./', document.baseURI).href : root.location.href);
    const databaseName = 'innfusion-offline:' + new URL(base).pathname;
    const expectedScope = context.userId && context.businessId
        ? JSON.stringify([String(context.businessId), String(context.userId)]) : null;

    function open() {
        if (!root.indexedDB) return Promise.reject(new Error('Browser storage is unavailable.'));
        if (!opening) opening = new Promise((resolve, reject) => {
            const request = indexedDB.open(databaseName, 2);
            request.onupgradeneeded = () => {
                const db = request.result;
                if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta', { keyPath: 'id' });
                const records = db.objectStoreNames.contains('records')
                    ? request.transaction.objectStore('records') : db.createObjectStore('records', { keyPath: 'id' });
                if (!records.indexNames.contains('scope')) records.createIndex('scope', 'scope');
                if (!records.indexNames.contains('scopeCollectionLocation')) {
                    records.createIndex('scopeCollectionLocation', ['scope', 'collection', 'locationId']);
                }
                if (!db.objectStoreNames.contains('queue')) {
                    const queue = db.createObjectStore('queue', { keyPath: 'id' });
                    queue.createIndex('scope', 'scope');
                }
            };
            request.onsuccess = () => {
                request.result.onversionchange = () => { request.result.close(); opening = null; };
                resolve(request.result);
            };
            request.onerror = () => { opening = null; reject(request.error); };
            request.onblocked = () => reject(new Error('Close older application tabs to enable offline storage.'));
        });
        return opening;
    }

    async function operation(store, mode, action) {
        const db = await open();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(store, mode);
            let request;
            try { request = action(tx.objectStore(store)); } catch (error) { reject(error); return; }
            tx.oncomplete = () => resolve(request && request.result);
            tx.onerror = () => reject(tx.error || new Error('Unable to save browser data.'));
            tx.onabort = () => reject(tx.error || new Error('Browser storage transaction aborted.'));
        });
    }

    function expired(active) {
        if (active.persistentAccess === true && active.expiresAt === null) return false;
        return !Number.isFinite(active.expiresAt) || active.expiresAt <= Date.now();
    }

    async function identity() {
        const active = await operation('meta', 'readonly', store => store.get('active'));
        if (!active || active.locked || expired(active) || !Number.isFinite(active.verifiedAt) || active.verifiedAt > Date.now() + 60000 ||
            (expectedScope && active.scope !== expectedScope)) {
            throw new Error('Offline access is locked or expired. Connect and sign in again.');
        }
        return active;
    }

    async function establish(session) {
        const scope = JSON.stringify([String(session.businessId), String(session.userId)]);
        if (!session.userId || !session.businessId || (expectedScope && scope !== expectedScope) || expired(session) ||
            !Number.isFinite(session.verifiedAt)) {
            throw new Error('The server session does not match this page. Reload after signing in.');
        }
        // Do not persist credentials, session cookies or CSRF tokens.
        await operation('meta', 'readwrite', store => store.put({
            id: 'active', scope, userId: String(session.userId), businessId: String(session.businessId),
            expiresAt: session.expiresAt, persistentAccess: session.persistentAccess === true && session.expiresAt === null,
            verifiedAt: session.verifiedAt, locked: false
        }));
        return identity();
    }

    async function lock() {
        await operation('meta', 'readwrite', store => store.put({ id: 'active', locked: true }));
        if (root.dispatchEvent && root.CustomEvent) root.dispatchEvent(new CustomEvent('offline:changed'));
    }

    async function put(collection, key, data, locationId = 'business', ownerScope) {
        const active = await identity();
        if (ownerScope && ownerScope !== active.scope) throw new Error('The active account changed before saving.');
        const id = JSON.stringify([active.scope, String(locationId), collection, key]);
        const record = {
            id, scope: active.scope, locationId: String(locationId), collection, key, data, updatedAt: Date.now()
        };
        // Check the owner and commit the record in one transaction so switching
        // accounts in another tab cannot put the previous user's data in a new scope.
        const db = await open();
        await new Promise((resolve, reject) => {
            const tx = db.transaction(['meta', 'records'], 'readwrite');
            let failure;
            const request = tx.objectStore('meta').get('active');
            request.onsuccess = () => {
                const current = request.result;
                if (!current || current.locked || current.scope !== active.scope || expired(current)) {
                    failure = new Error('The active account changed before saving.'); tx.abort(); return;
                }
                tx.objectStore('records').put(record);
            };
            tx.oncomplete = resolve;
            tx.onerror = () => reject(tx.error || failure || new Error('Unable to save browser data.'));
            tx.onabort = () => reject(failure || tx.error || new Error('Browser storage transaction aborted.'));
        });
    }

    async function get(collection, key, locationId = 'business') {
        const active = await identity();
        return operation('records', 'readonly', store => store.get(
            JSON.stringify([active.scope, String(locationId), collection, key])
        ));
    }

    async function list(collection, locationId = 'business') {
        const active = await identity();
        return operation('records', 'readonly', store => store.index('scopeCollectionLocation').getAll([active.scope, collection, String(locationId)]));
    }

    async function clear(collection, locationId = 'business') {
        for (const record of await list(collection, locationId)) {
            await identity();
            await operation('records', 'readwrite', store => store.delete(record.id));
        }
    }

    async function queue(type, payload, locationId = 'business') {
        const active = await identity();
        const item = {
            id: crypto.randomUUID(), scope: active.scope, locationId: String(locationId),
            type, payload, createdAt: Date.now(), attempts: 0, status: 'pending'
        };
        await operation('queue', 'readwrite', store => store.add(item));
        return item;
    }

    async function pending() {
        const active = await identity();
        const items = await operation('queue', 'readonly', store => store.index('scope').getAll(active.scope));
        return items.sort((left, right) => left.createdAt - right.createdAt || left.id.localeCompare(right.id));
    }

    async function update(item, remove = false) {
        const active = await identity();
        const existing = await operation('queue', 'readonly', store => store.get(item.id));
        if (!existing || existing.scope !== active.scope || item.scope !== active.scope) {
            throw new Error('Queue item does not belong to the active session.');
        }
        return operation('queue', 'readwrite', store => remove ? store.delete(item.id) : store.put(item));
    }

    async function remove(collection, key, ownerScope) {
        const active = await identity(); if (ownerScope && active.scope !== ownerScope) throw new Error('The active account changed.');
        return operation('records', 'readwrite', store => store.delete(JSON.stringify([active.scope, 'business', collection, key])));
    }
    root.offlineStore = { open, identity, establish, lock, put, get, list, clear, remove, queue, pending, update };
})(globalThis);

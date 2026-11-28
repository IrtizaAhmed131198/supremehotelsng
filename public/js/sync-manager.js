/* Only module adapters with a server idempotency contract may replay writes. */
(function () {
    'use strict';
    const adapters = new Map();
    let syncing = false;
    function changed() { window.dispatchEvent(new CustomEvent('offline:changed')); }
    window.syncManager = {
        register(type, send) { adapters.set(type, send); },
        async enqueue(type, payload, locationId) {
            if (!adapters.has(type)) throw new Error('Offline saving for this module is not enabled yet.');
            const item = await offlineStore.queue(type, payload, locationId);
            changed();
            return item.id;
        },
        // Legacy forms cannot replay arbitrary POST requests without duplicate prevention.
        async queueRequest() { throw new Error('Offline saving for this module is not enabled yet.'); },
        getQueue() { return offlineStore.pending(); },
        async getQueueSize() { return (await offlineStore.pending()).length; },
        async retry(id, payload) {
            if (!navigator.locks) throw new Error('This browser does not support safe synchronization across tabs.');
            await navigator.locks.request('innfusion-offline-sync', async () => {
                const item = (await offlineStore.pending()).find(entry => entry.id === id);
                if (!item) throw new Error('This entry has already been synchronized.');
                if (payload !== undefined) {
                    if (item.errorCode !== 'validation') throw new Error('Confirm the previous result before changing this entry.');
                    item.payload = payload;
                }
                item.status = 'pending';
                delete item.error;
                delete item.errorCode;
                delete item.errors;
                await offlineStore.update(item);
            });
            changed();
        },
        async syncAll() {
            if (syncing || !navigator.onLine || !window.offlineApp || !offlineApp.connected) return;
            if (!navigator.locks) return;
            // Preparation uses this same lock. Wait for it instead of silently skipping reconnect sync.
            return navigator.locks.request('innfusion-offline-sync', {}, async () => {
                syncing = true;
                changed();
                try {
                    for (const item of await offlineStore.pending()) {
                        const send = adapters.get(item.type);
                        if (!send || item.status === 'conflict') continue;
                        const active = await offlineStore.identity();
                        if (!offlineApp.connected) break;
                        item.attempts++;
                        try {
                            // Persist before sending: an interrupted attempt must never look unsent after reload.
                            await offlineStore.update(item);
                            // Adapter rechecks permissions and uses item.id as the server idempotency key.
                            const result = await send(item, active);
                            if (result && result.accepted === true && result.operationId === item.id) {
                                await offlineStore.update(item, true);
                            } else {
                                item.status = result && result.conflict ? 'conflict' : 'failed';
                                item.error = result && result.message || 'Server confirmation required.';
                                item.errorCode = result && result.errorCode;
                                item.errors = result && result.errors;
                                await offlineStore.update(item);
                            }
                        } catch (error) {
                            item.status = 'failed';
                            item.error = 'Synchronization failed. The saved entry remains on this device.';
                            await offlineStore.update(item);
                            break;
                        }
                    }
                } finally { syncing = false; changed(); }
            });
        },
        get syncing() { return syncing; }
    };
})();

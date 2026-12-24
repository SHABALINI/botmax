export function deckCache(accountId) {
    const database = new Promise((resolve) => {
        try {
            const request = indexedDB.open('flashnotes', 1);
            request.onupgradeneeded = () => request.result.createObjectStore('workspace');
            request.onsuccess = () => {
                request.result.onversionchange = () => request.result.close();
                resolve(request.result);
            };
            request.onerror = request.onblocked = () => resolve(null);
        } catch {
            resolve(null);
        }
    });

    async function run(mode, operation) {
        try {
            const db = await database;
            if (!db) {
                return undefined;
            }
            return await new Promise((resolve) => {
                const transaction = db.transaction('workspace', mode);
                const request = operation(transaction.objectStore('workspace'));
                transaction.oncomplete = () => resolve(request.result);
                transaction.onabort = () => resolve(undefined);
            });
        } catch {
            return undefined;
        }
    }

    return {
        get: (key) => run('readonly', (store) => store.get([accountId, key])),
        put: (key, value) => run('readwrite', (store) => store.put(value, [accountId, key])),
        remove: (key) => run('readwrite', (store) => store.delete([accountId, key])),
    };
}

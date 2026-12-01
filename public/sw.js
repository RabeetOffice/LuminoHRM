// Lumino HRM's service worker. It shows our own "You are offline" page when a page cannot be reached,
// and lets the browser offer "Install app". It keeps no copy of the app's pages, data or files: salaries
// and records never stay on a shared computer, and every deploy is used at once.
const CACHE = 'hrm-offline-v1';
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE)
            .then((cache) =>
                cache.add(new Request(OFFLINE, { cache: 'reload' })),
            )
            .catch(() => {})
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            for (const name of await caches.keys()) {
                if (name.startsWith('hrm-offline-') && name !== CACHE) {
                    await caches.delete(name);
                }
            }

            if (self.registration.navigationPreload) {
                await self.registration.navigationPreload.enable();
            }

            await self.clients.claim();
        })(),
    );
});

// Only opening a page goes through here, straight to the server.
self.addEventListener('fetch', (event) => {
    const { request } = event;

    if (request.mode !== 'navigate' || request.method !== 'GET') {
        return;
    }

    event.respondWith(
        (async () => {
            try {
                return (await event.preloadResponse) ?? (await fetch(request));
            } catch {
                return (await caches.match(OFFLINE)) ?? Response.error();
            }
        })(),
    );
});

/**
 * Puntino service worker: makes the app installable, caches nothing.
 *
 * Served at /puntino/sw.js (the root .htaccess maps it into public/), so its
 * scope covers the whole app. Every request goes straight to the network: no
 * Cache Storage, no offline pages. Racing data must always be live.
 */
self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', event => {
    // Drop any cache a future or earlier version might have left behind, then take control
    event.waitUntil(
        caches.keys()
            .then(keys => Promise.all(keys.map(key => caches.delete(key))))
            .then(() => self.clients.claim())
    );
});

// Network only. Some browsers still look for a fetch handler before offering "Install".
self.addEventListener('fetch', event => {
    if (event.request.method !== 'GET') return; // POSTs (forms, AJAX) go through untouched
    event.respondWith(fetch(event.request));
});

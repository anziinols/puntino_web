/**
 * Puntino service worker: makes the app installable and shows its notifications, caches nothing.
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

// A message from the server (app/Libraries/TicketNotifier.php). The browser wakes this worker for it, also when the app is closed.
self.addEventListener('push', event => {
    const m     = event.data.json();
    const start = m.start ? `Starts ${new Date(m.start).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}\n` : '';
    const icons = `${self.registration.scope}public/images/icons/`;
    event.waitUntil(self.registration.showNotification(m.title, {
        body: start + m.body,
        tag: m.tag,        // a later message about the same race replaces the earlier one…
        renotify: true,    // …and still makes a sound
        icon: `${icons}icon-192.png`,
        badge: `${icons}badge-96.png`,
        vibrate: [200, 100, 200],
        data: { url: new URL(m.url, self.registration.scope).href },
    }));
});

// Go to the Tickets page (the dashboard): the one that is open, or a new one
self.addEventListener('notificationclick', event => {
    event.notification.close();
    const { url } = event.notification.data;
    event.waitUntil((async () => {
        const open = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).find(c => new URL(c.url).pathname === new URL(url).pathname);
        if (!open) return self.clients.openWindow(url);
        await open.focus();
        if (open.url !== url) await open.navigate(url).catch(() => {}); // refused when this worker does not control the page yet
    })());
});

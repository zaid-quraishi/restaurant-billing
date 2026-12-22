// Minimal service worker for the PWA shell (see resources/js/pwa.js for
// registration + resources/views/partials/pwa-meta.blade.php for the manifest link).
//
// Strategy, deliberately simple:
//   - hashed Vite build assets + bundled /lib photos + /fonts: cache-first, refreshed
//     in the background (they're either content-hashed or effectively static).
//   - page shells: network-first, cached copy only when offline.
//   - /api/*, /shop/api/* and every page that renders customer or sales data on the
//     server: never cached, so nothing private stays on a shared till after sign-out.
//   - POST/PUT/PATCH/DELETE (orders, KOTs, settlement, etc.) are never intercepted —
//     they always hit the network untouched.
//   - offline + nothing cached yet: a tiny inline fallback page instead of the
//     browser's own dinosaur, only for full-page navigations.
//
// Bump CACHE_VERSION to drop everything from a previous deploy of this file.
const CACHE_VERSION = 'till-pwa-v2';

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE_VERSION).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

const OFFLINE_HTML = `<!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>
<style>body{font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;
justify-content:center;margin:0;background:#fdf8f2;color:#1c1714;text-align:center;padding:24px}
div{max-width:320px}h1{font-size:1.15rem;margin:0 0 6px}p{color:#78716c;margin:0;font-size:.9rem}</style>
</head><body><div><h1>You're offline</h1><p>Check your connection and try again.</p></div></body></html>`;

const PRIVATE_PATHS = ['/api/', '/shop/api/', '/admin', '/transactions/', '/orders/', '/kots/', '/storage/'];

function isStaticAsset(url) {
    return url.pathname.startsWith('/build/') || url.pathname.startsWith('/lib/') || url.pathname.startsWith('/fonts/');
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return; // never touch mutating requests

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return; // same-origin only
    if (PRIVATE_PATHS.some((prefix) => url.pathname.startsWith(prefix))) return;

    if (isStaticAsset(url)) {
        event.respondWith(
            caches.open(CACHE_VERSION).then(async (cache) => {
                const cached = await cache.match(request);
                const network = fetch(request)
                    .then((res) => { if (res.ok) cache.put(request, res.clone()); return res; })
                    .catch(() => cached);
                return cached || network;
            })
        );
        return;
    }

    event.respondWith(
        fetch(request)
            .then((res) => {
                if (res.ok) caches.open(CACHE_VERSION).then((cache) => cache.put(request, res.clone()));
                return res;
            })
            .catch(async () => {
                const cached = await caches.match(request);
                if (cached) return cached;
                if (request.mode === 'navigate') return new Response(OFFLINE_HTML, { headers: { 'Content-Type': 'text/html' } });
                return Response.error();
            })
    );
});

// ---- Web push (owner alerts) ------------------------------------------------
// Payload shape is produced by App\Notifications\Channels\WebPushDelivery:
// { title, body, url, critical, tag }. `tag` collapses repeats of the same
// alert category into one shade entry; `critical` alerts renotify (vibrate/
// sound again) even when replacing an existing one.
self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch { data = { body: event.data && event.data.text() }; }
    event.waitUntil(self.registration.showNotification(data.title || 'Restaurant alert', {
        body: data.body || '',
        tag: data.tag || 'owner-alert',
        renotify: !!data.critical,
        icon: '/app-icon/owner-192.png',
        badge: '/app-icon/owner-192.png',
        data: { url: data.url || '/admin' },
    }));
});

// Tapping the notification focuses an existing app window if one is open
// (navigating it to the alert's target), else opens a new one — the same
// behaviour a native app's notification tap has.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = (event.notification.data && event.notification.data.url) || '/admin';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
            for (const client of list) {
                if ('focus' in client) {
                    client.focus();
                    if ('navigate' in client) client.navigate(target);
                    return;
                }
            }
            return clients.openWindow(target);
        })
    );
});

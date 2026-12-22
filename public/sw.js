// Two stores, so signing out can drop everything the user opened and keep the
// app itself. forget-saved-mail.blade.php names the first one too.
const STATIC = 'zero-static-v3';
const PAGES = 'zero-pages-v3';

// Precache the installable shell so the icon/launch works offline. Kept small
// and same-origin — a failing precache entry would abort the whole install.
const PRECACHE = [
    '/manifest.json',
    '/icon-192.png',
    '/icon-512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(STATIC).then((cache) => cache.addAll(PRECACHE)).catch(() => {})
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => k !== STATIC && k !== PAGES).map((k) => caches.delete(k)))
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    // Signing out: the saved pages hold mail. The page that follows clears
    // them once more, for anything still being saved at this moment.
    if (request.method === 'POST' && url.origin === self.location.origin && url.pathname === '/logout') {
        event.waitUntil(caches.delete(PAGES));
        return;
    }

    // Cache-first for Vite-built assets (hashed filenames = immutable).
    if (url.origin === self.location.origin && url.pathname.startsWith('/build/')) {
        event.respondWith(
            caches.match(request).then((cached) => cached ?? fetch(request).then((res) => {
                const clone = res.clone();
                caches.open(STATIC).then((c) => c.put(request, clone));
                return res;
            }))
        );
        return;
    }

    // Network-first for everything else (HTML, API); fall back to cache offline.
    if (request.method === 'GET') {
        event.respondWith(
            fetch(request)
                .then((res) => {
                    // no-store: a sign-in this device was told not to keep.
                    const keep = ! (res.headers.get('Cache-Control') ?? '').includes('no-store');
                    if (res.ok && keep && url.origin === self.location.origin) {
                        const clone = res.clone();
                        caches.open(PAGES).then((c) => c.put(request, clone));
                    }
                    return res;
                })
                .catch(() => caches.match(request))
        );
    }
});

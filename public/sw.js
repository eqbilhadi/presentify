const CACHE_VERSION = 'v1';
const STATIC_CACHE = `presentify-static-${CACHE_VERSION}`;
const PAGE_CACHE = `presentify-pages-${CACHE_VERSION}`;

const PRECACHE_URLS = [
    '/manifest.webmanifest',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/icons/icon.svg',
    '/favicon.svg',
];

const STATIC_PATH_PREFIXES = ['/build/', '/vendor/mediapipe/', '/icons/'];

const STATIC_EXTENSIONS = [
    '.js',
    '.css',
    '.woff2',
    '.woff',
    '.png',
    '.svg',
    '.ico',
    '.wasm',
    '.task',
    '.webmanifest',
];

const NEVER_CACHE_PREFIXES = [
    '/attendance/offline-token',
    '/attendance/offline-sync',
    '/sso/',
    '/login',
    '/logout',
    '/api/',
];

const CACHED_PAGE_PATHS = ['/attendance/check-in', '/dashboard'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(STATIC_CACHE)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter(
                            (key) => key !== STATIC_CACHE && key !== PAGE_CACHE,
                        )
                        .map((key) => caches.delete(key)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});

function isStaticAsset(url) {
    if (
        STATIC_PATH_PREFIXES.some((prefix) => url.pathname.startsWith(prefix))
    ) {
        return true;
    }

    return STATIC_EXTENSIONS.some((ext) => url.pathname.endsWith(ext));
}

function shouldNeverCache(url) {
    return NEVER_CACHE_PREFIXES.some((prefix) =>
        url.pathname.startsWith(prefix),
    );
}

function buildInertiaCacheKey(url) {
    return new Request(`${url.origin}${url.pathname}?_sw_inertia=1`);
}

function buildHtmlCacheKey(url) {
    return new Request(`${url.origin}${url.pathname}`);
}

self.addEventListener('fetch', (event) => {
    const { request } = event;

    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    if (shouldNeverCache(url)) {
        return;
    }

    if (isStaticAsset(url)) {
        event.respondWith(
            caches.open(STATIC_CACHE).then(async (cache) => {
                const cached = await cache.match(request);
                if (cached) {
                    return cached;
                }

                const networkResponse = await fetch(request);
                if (networkResponse.ok) {
                    await cache.put(request, networkResponse.clone());
                }

                return networkResponse;
            }),
        );
        return;
    }

    const isInertiaGet = request.headers.get('X-Inertia') === 'true';
    const isDocumentNavigate = request.mode === 'navigate';

    if (!isInertiaGet && !isDocumentNavigate) {
        return;
    }

    if (!CACHED_PAGE_PATHS.some((path) => url.pathname === path)) {
        return;
    }

    const cacheKey = isInertiaGet
        ? buildInertiaCacheKey(url)
        : buildHtmlCacheKey(url);

    event.respondWith(
        caches.open(PAGE_CACHE).then(async (cache) => {
            try {
                const networkResponse = await fetch(request);
                if (networkResponse.ok && !networkResponse.redirected) {
                    await cache.put(cacheKey, networkResponse.clone());
                }

                return networkResponse;
            } catch {
                const cached = await cache.match(cacheKey);
                if (cached) {
                    return cached;
                }

                throw new Error('Halaman belum tersedia di cache offline.');
            }
        }),
    );
});

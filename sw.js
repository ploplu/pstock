// Service worker of the installable app (registered in lib/layout.php). It lives in the site root so it covers every page.
// Only the look of the site (assets/) and the offline page are cached: pages, item data and photos always come from
// the server and never stay on the phone. Bump CACHE when offline.html or this file's caching changes.
'use strict';
var CACHE = 'polstock-v1';
var base = new URL(self.registration.scope).pathname; // e.g. / or /PolStock/
var OFFLINE = base + 'offline.html';

self.addEventListener('install', function (e) {
    e.waitUntil(caches.open(CACHE)
        .then(function (c) { return c.addAll([OFFLINE, base + 'assets/style.css', base + 'assets/icons/icon-192.png']); })
        .then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (e) {
    e.waitUntil(caches.keys()
        .then(function (keys) { return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); })); })
        .then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (e) {
    var req = e.request;
    if (req.method !== 'GET') return;
    var url = new URL(req.url);
    if (url.origin !== location.origin) return;

    // Pages: always the server; the offline page when there is no connection
    if (req.mode === 'navigate') {
        e.respondWith(fetch(req).catch(offlinePage));
        return;
    }

    if (!url.pathname.startsWith(base + 'assets/')) return; // data, photos, manifest: not handled

    // Versioned files (…?v=<mtime>) never change: cache first. Others (style.css): network first, cache when offline.
    if (url.searchParams.has('v')) {
        e.respondWith(caches.match(req).then(function (hit) {
            return hit || fetch(req).then(function (res) { return store(req, res); });
        }));
    } else {
        e.respondWith(fetch(req).then(function (res) { return store(req, res); }).catch(function () { return caches.match(req); }));
    }
});

/** The offline page, shown at any URL (e.g. /item/5): its relative assets/ links are made absolute. */
function offlinePage() {
    return caches.match(OFFLINE).then(function (res) {
        if (!res) return Response.error();
        return res.text().then(function (html) {
            return new Response(html.replace(/="assets\//g, '="' + base + 'assets/'),
                { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
        });
    });
}

function store(req, res) {
    if (res.ok && res.type === 'basic') {
        var copy = res.clone();
        caches.open(CACHE).then(function (c) { c.put(req, copy); });
    }
    return res;
}

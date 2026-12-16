const CACHE_VERSION = 'koux-flexible-v6';
const CACHE_SHELL = CACHE_VERSION + '-shell';
const CACHE_MEDIA = CACHE_VERSION + '-media';
const CACHE_PAGES = CACHE_VERSION + '-pages';

// ─── App Shell: assets that rarely change ─────────────────────────────
const SHELL_ASSETS = [
  '/static/css/output.css?v=6',
  '/static/css/dark-mode.css?v=6',
  '/static/fontawesome/css/all.min.css',
  '/static/fontawesome/webfonts/fa-solid-900.woff2',
  '/static/fontawesome/webfonts/fa-regular-400.woff2',
  '/static/fontawesome/webfonts/fa-brands-400.woff2',
  '/static/fontawesome/webfonts/fa-v4compatibility.woff2',
  '/static/icons/icon-192.png',
  '/static/icons/icon-512.png',
];

// ─── Install: precache app shell, then activate immediately ───────────
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_SHELL).then(cache => {
      // Use addAll but don't fail the whole install if one asset fails
      return Promise.allSettled(
        SHELL_ASSETS.map(url =>
          cache.add(url).catch(err =>
            console.warn('[SW] Failed to precache:', url, err)
          )
        )
      );
    }).then(() => self.skipWaiting())
  );
});

// ─── Activate: clean old caches ───────────────────────────────────────
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(
        keys
          .filter(k => !k.startsWith(CACHE_VERSION))
          .map(k => caches.delete(k))
      )
    ).then(() => self.clients.claim())
  );
});

// ─── Helper: is a same-origin request? ────────────────────────────────
function isSameOrigin(url) {
  return url.origin === self.location.origin;
}

// ─── Helper: stale-while-revalidate pattern ───────────────────────────
function staleWhileRevalidate(request, cacheName) {
  return caches.open(cacheName).then(cache =>
    cache.match(request).then(cached => {
      const fetchPromise = fetch(request).then(networkResp => {
        if (networkResp && networkResp.status === 200) {
          cache.put(request, networkResp.clone());
        }
        return networkResp;
      }).catch(() => cached);
      return cached || fetchPromise;
    })
  );
}

// ─── Helper: cache-first pattern ──────────────────────────────────────
function cacheFirst(request, cacheName) {
  return caches.match(request).then(cached =>
    cached || fetch(request).then(networkResp => {
      if (networkResp && networkResp.status === 200) {
        const clone = networkResp.clone();
        caches.open(cacheName).then(c => c.put(request, clone));
      }
      return networkResp;
    })
  );
}

// ─── Helper: network-first with cache fallback ────────────────────────
function networkFirst(request, cacheName) {
  return fetch(request).then(networkResp => {
    if (networkResp && networkResp.status === 200) {
      const clone = networkResp.clone();
      caches.open(cacheName).then(c => c.put(request, clone));
    }
    return networkResp;
  }).catch(() => caches.match(request));
}

// ─── Fetch: routing based on request type ─────────────────────────────
self.addEventListener('fetch', event => {
  const { request } = event;

  // Skip non-GET and non-same-origin requests
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (!isSameOrigin(url)) return;

  // Skip Django admin, API-like paths, and staticfiles (served by WhiteNoise)
  if (url.pathname.startsWith('/admin/')) return;
  // Skip browser-sync / hot-reload requests
  if (url.pathname.includes('__webpack') || url.pathname.includes('__vite')) return;

  // ── 1. Navigation (HTML pages) → network-first ──────────────────────
  if (request.mode === 'navigate' || request.destination === 'document') {
    event.respondWith(networkFirst(request, CACHE_PAGES));
    return;
  }

  // ── 2. App Shell (CSS, fonts, icons) → cache-first ──────────────────
  if (request.destination === 'style' ||
      request.destination === 'font' ||
      (request.destination === 'image' &&
       (url.pathname.startsWith('/static/icons/') ||
        url.pathname.startsWith('/static/fontawesome/')))) {
    event.respondWith(cacheFirst(request, CACHE_SHELL));
    return;
  }

  // ── 3. Media: avatars, model images, user uploads → stale-while-revalidate
  if (request.destination === 'image' &&
      (url.pathname.startsWith('/media/') ||
       url.pathname.includes('/media/'))) {
    event.respondWith(staleWhileRevalidate(request, CACHE_MEDIA));
    return;
  }

  // ── 4. Other static assets (JS, misc) → stale-while-revalidate ──────
  if (request.destination === 'script' || request.destination === 'image') {
    event.respondWith(staleWhileRevalidate(request, CACHE_SHELL));
    return;
  }
});

// ─── Push Notifications ─────────────────────────────────────
self.addEventListener('push', event => {
  if (!event.data) return;

  const data = event.data.json();
  const options = {
    body: data.body || '',
    icon: data.icon || '/static/icons/icon-192.png',
    badge: data.badge || '/static/icons/icon-192.png',
    data: { url: data.url || '/' },
    vibrate: [200, 100, 200],
    tag: data.tag || 'koux-flexible',
    requireInteraction: data.requireInteraction || false,
  };

  event.waitUntil(
    self.registration.showNotification(data.title, options)
  );
});

self.addEventListener('notificationclick', event => {
  event.notification.close();

  const url = event.notification.data?.url || '/';

  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true })
      .then(windowClients => {
        for (const client of windowClients) {
          if (client.url.includes(self.location.origin) && 'focus' in client) {
            return client.navigate(url).then(() => client.focus());
          }
        }
        if (clients.openWindow) {
          return clients.openWindow(url);
        }
      })
  );
});

// ─── Message handler: allow clients to trigger cache cleanup ──────────
self.addEventListener('message', event => {
  if (event.data && event.data.action === 'skipWaiting') {
    self.skipWaiting();
  }
  if (event.data && event.data.action === 'clearCaches') {
    event.waitUntil(
      caches.keys().then(keys =>
        Promise.all(keys.map(k => caches.delete(k)))
      )
    );
  }
});

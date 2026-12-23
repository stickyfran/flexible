const CACHE_VERSION = 'koux-flexible-v9';
const CACHE_SHELL = CACHE_VERSION + '-shell';
const CACHE_MEDIA = CACHE_VERSION + '-media';
const CACHE_PAGES = CACHE_VERSION + '-pages';
const OFFLINE_URL = '/offline/';

// ─── App Shell: assets that rarely change ─────────────────────────────
const SHELL_ASSETS = [
  OFFLINE_URL,
  '/static/css/output.css?v=8',
  '/static/css/dark-mode.css?v=8',
  '/static/css/themes.css?v=2',
  '/static/css/motion.css?v=8',
  '/static/js/htmx.min.js?v=8',
  '/static/js/theme-registry.js?v=8',
  '/static/js/native-mobile.js?v=8',
  '/static/fontawesome/css/all.min.css?v=8',
  '/static/fontawesome/webfonts/fa-solid-900.woff2',
  '/static/fontawesome/webfonts/fa-regular-400.woff2',
  '/static/fontawesome/webfonts/fa-brands-400.woff2',
  '/static/fontawesome/webfonts/fa-v4compatibility.woff2',
  '/static/icons/icon-192.png?v=9',
  '/static/icons/icon-512.png?v=9',
  '/static/icons/apple-touch-icon.png?v=9',
];

// ─── Install: precache app shell, then activate immediately ───────────
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_SHELL).then(cache => {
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

function isSameOrigin(url) {
  return url.origin === self.location.origin;
}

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

function networkFirstWithFallback(request, cacheName, timeoutMs) {
  return new Promise((resolve) => {
    let settled = false;
    const timer = setTimeout(() => {
      if (settled) return;
      caches.match(request).then(cached => {
        if (!settled && cached) {
          settled = true;
          resolve(cached);
        }
      });
    }, timeoutMs);

    fetch(request).then(networkResp => {
      clearTimeout(timer);
      if (networkResp && networkResp.status === 200 && request.headers.get('HX-Request') !== 'true') {
        const clone = networkResp.clone();
        caches.open(cacheName).then(c => c.put(request, clone));
      }
      if (!settled) {
        settled = true;
        resolve(networkResp);
      }
    }).catch(() => {
      clearTimeout(timer);
      if (settled) return;
      caches.match(request)
        .then(cached => cached || caches.match(OFFLINE_URL))
        .then(fallback => {
          settled = true;
          resolve(fallback || new Response('Sin conexión', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } }));
        });
    });
  });
}

// ─── Fetch: routing based on request type ─────────────────────────────
self.addEventListener('fetch', event => {
  const { request } = event;

  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (!isSameOrigin(url)) return;

  // Never intercept SSE streams, API endpoints, webhooks, SW, or admin
  if (
    url.pathname === '/sw.js' ||
    url.pathname.startsWith('/chat/api/stream') ||
    url.pathname.startsWith('/api/') ||
    url.pathname.startsWith('/webhooks/') ||
    url.pathname.startsWith('/admin/') ||
    url.pathname.includes('__webpack') ||
    url.pathname.includes('__vite')
  ) {
    return;
  }

  // ── 1. Navigation (HTML pages) → network-first with 3.5s cache race + offline fallback
  if (request.mode === 'navigate' || request.destination === 'document') {
    event.respondWith(networkFirstWithFallback(request, CACHE_PAGES, 3500));
    return;
  }

  // ── 2. App Shell (CSS, fonts, icons) → cache-first ──────────────────
  if (
    request.destination === 'style' ||
    request.destination === 'font' ||
    (request.destination === 'image' &&
      (url.pathname.startsWith('/static/icons/') ||
       url.pathname.startsWith('/static/fontawesome/')))
  ) {
    event.respondWith(cacheFirst(request, CACHE_SHELL));
    return;
  }

  // ── 3. Media: avatars, model images, user uploads → stale-while-revalidate
  if (request.destination === 'image' && url.pathname.includes('/media/')) {
    event.respondWith(staleWhileRevalidate(request, CACHE_MEDIA));
    return;
  }

  // ── 4. Other static assets (JS, misc) → stale-while-revalidate ──────
  if (
    url.pathname.startsWith('/static/') &&
    (request.destination === 'script' || request.destination === 'image')
  ) {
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

  event.waitUntil(self.registration.showNotification(data.title, options));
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

// ─── Message handler ──────────────────────────────────────────────────
self.addEventListener('message', event => {
  if (event.data && event.data.action === 'skipWaiting') {
    self.skipWaiting();
  }
  if (event.data && event.data.action === 'clearCaches') {
    event.waitUntil(
      caches.keys().then(keys => Promise.all(keys.map(k => caches.delete(k))))
    );
  }
});

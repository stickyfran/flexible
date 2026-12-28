/* Koux Flexible — Reactive Client Cache + Real Prefetch
 * Conecta el ReactiveCache de Rust (epochs + ETag/304) con el navegador y la PWA.
 * - HIT fresco (epochs sin cambios): renderiza desde RAM en <5 ms, cero red.
 * - STALE (algún epoch cambió): Stale-While-Revalidate (pinta al instante y actualiza en fondo).
 * - Prefetch real en idle (rutas principales) y en hover/touchstart (cualquier link interno).
 * - Limpieza automática en /logout y cambio de operador por PIN.
 */
(function () {
  if (window.kouxReactiveCache) return;

  var PAGE_CACHE_NAME = 'koux-pages-v11';
  var MAX_RAM_ENTRIES = 45;
  var FALLBACK_TTL_MS = 15000;
  var OOB_IDS = [
    'app-header-title',
    'app-header-left',
    'app-header-filters',
    'app-header-actions',
    'koux-mobile-integ-bar'
  ];
  var IDLE_PREFETCH_ROUTES = ['/ventas', '/modelos', '/talleres', '/pedidos'];

  var ram = new Map(); // normalizedUrl -> { html, etag, epochs, ts }
  var inflight = new Map(); // normalizedUrl -> Promise<entry|null>
  var serverEpochs = {}; // tag -> epoch (actualizado por SSE)
  var epochsSynced = false;
  var isApplying = false;

  function normalizeUrl(raw) {
    try {
      var u = new URL(raw, window.location.origin);
      if (u.origin !== window.location.origin) return null;
      return u.pathname + u.search;
    } catch (e) {
      return null;
    }
  }

  function isCacheablePath(norm) {
    if (!norm || norm.charAt(0) !== '/') return false;
    var p = norm.split('?')[0].toLowerCase();
    if (
      p === '/' ||
      p.indexOf('/login') === 0 ||
      p.indexOf('/logout') === 0 ||
      p.indexOf('/api/') === 0 ||
      p === '/chat' ||
      p.indexOf('/chat/') === 0 ||
      p.indexOf('/webhooks/') === 0 ||
      p.indexOf('/partials/') === 0 ||
      p.indexOf('/static/') === 0 ||
      p.indexOf('/media/') === 0 ||
      p.indexOf('/sw.js') === 0 ||
      p.indexOf('/offline') === 0 ||
      p.indexOf('/imprimir') !== -1 ||
      p.indexOf('/etiqueta') !== -1 ||
      p.indexOf('/descargar') !== -1 ||
      p.indexOf('/exportar') !== -1 ||
      p.indexOf('/test-conexion') !== -1 ||
      p.indexOf('/prefill') !== -1
    ) {
      return false;
    }
    return true;
  }

  function parseEpochsHeader(hdr) {
    var out = {};
    if (!hdr) return out;
    hdr.split(',').forEach(function (pair) {
      var idx = pair.indexOf('=');
      if (idx <= 0) return;
      var k = pair.slice(0, idx).trim();
      var v = parseInt(pair.slice(idx + 1).trim(), 10);
      if (k && !isNaN(v)) out[k] = v;
    });
    return out;
  }

  function formatEpochsHeader(obj) {
    if (!obj) return '';
    return Object.keys(obj)
      .map(function (k) { return k + '=' + obj[k]; })
      .join(',');
  }

  function mergeEpochs(obj) {
    if (!obj) return;
    Object.keys(obj).forEach(function (k) {
      var v = Number(obj[k]);
      if (!isNaN(v)) serverEpochs[k] = v;
    });
  }

  function isEntryFresh(entry) {
    if (!entry || !entry.html) return false;
    var tags = Object.keys(entry.epochs || {});
    if (epochsSynced && tags.length > 0) {
      for (var i = 0; i < tags.length; i++) {
        var t = tags[i];
        if (typeof serverEpochs[t] === 'number' && serverEpochs[t] !== entry.epochs[t]) {
          return false;
        }
      }
      return true;
    }
    return (Date.now() - (entry.ts || 0)) < FALLBACK_TTL_MS;
  }

  function touchRam(key, entry) {
    if (ram.has(key)) ram.delete(key);
    ram.set(key, entry);
    while (ram.size > MAX_RAM_ENTRIES) {
      var oldest = ram.keys().next().value;
      if (oldest === undefined) break;
      ram.delete(oldest);
    }
  }

  function persistEntry(key, entry) {
    if (!('caches' in window) || !entry || !entry.html) return;
    try {
      caches.open(PAGE_CACHE_NAME).then(function (c) {
        var headers = new Headers({
          'Content-Type': 'text/html; charset=utf-8',
          'X-Koux-Epochs': formatEpochsHeader(entry.epochs),
          'X-Koux-Cached-At': String(entry.ts || Date.now())
        });
        if (entry.etag) headers.set('ETag', entry.etag);
        c.put(new Request(window.location.origin + key), new Response(entry.html, { status: 200, headers: headers }));
      }).catch(function () {});
    } catch (e) {}
  }

  function storeEntry(rawUrl, html, etag, epochsObj) {
    var key = normalizeUrl(rawUrl);
    if (!key || !isCacheablePath(key) || !html) return null;
    if (html.indexOf('id="app-page-slot"') === -1 && html.indexOf("id='app-page-slot'") === -1) {
      return null;
    }
    var ep = epochsObj || {};
    var entry = {
      html: html,
      etag: etag || '',
      epochs: ep,
      ts: Date.now()
    };
    touchRam(key, entry);
    persistEntry(key, entry);
    return entry;
  }

  function readFromCacheStorage(key) {
    if (!('caches' in window)) return Promise.resolve(null);
    return caches.open(PAGE_CACHE_NAME).then(function (c) {
      return c.match(new Request(window.location.origin + key));
    }).then(function (resp) {
      if (!resp || !resp.ok) return null;
      return resp.text().then(function (html) {
        var entry = {
          html: html,
          etag: resp.headers.get('ETag') || '',
          epochs: parseEpochsHeader(resp.headers.get('X-Koux-Epochs') || ''),
          ts: parseInt(resp.headers.get('X-Koux-Cached-At') || '0', 10) || 0
        };
        touchRam(key, entry);
        return entry;
      });
    }).catch(function () { return null; });
  }

  function fetchAndCache(rawUrl, opts) {
    var key = normalizeUrl(rawUrl);
    if (!key || !isCacheablePath(key)) return Promise.resolve(null);
    opts = opts || {};

    if (!opts.force && inflight.has(key)) return inflight.get(key);

    var existing = ram.get(key);
    var headers = { 'X-Koux-Prefetch': '1' };
    if (existing && existing.etag && !opts.skipEtag) {
      headers['If-None-Match'] = existing.etag;
    }

    var p = fetch(key, {
      credentials: 'same-origin',
      headers: headers,
      priority: opts.priority || 'low'
    })
      .then(function (resp) {
        if (resp.status === 304 && existing) {
          var ep304 = parseEpochsHeader(resp.headers.get('X-Koux-Epochs') || '');
          if (Object.keys(ep304).length) {
            existing.epochs = ep304;
            mergeEpochs(ep304);
          }
          existing.ts = Date.now();
          touchRam(key, existing);
          persistEntry(key, existing);
          return existing;
        }
        if (!resp.ok || resp.redirected) return null;
        var ct = resp.headers.get('Content-Type') || '';
        if (ct.indexOf('text/html') === -1) return null;
        var etag = resp.headers.get('ETag') || '';
        var ep = parseEpochsHeader(resp.headers.get('X-Koux-Epochs') || '');
        if (Object.keys(ep).length) mergeEpochs(ep);
        return resp.text().then(function (html) {
          return storeEntry(key, html, etag, ep);
        });
      })
      .catch(function () { return null; })
      .finally(function () { inflight.delete(key); });

    inflight.set(key, p);
    return p;
  }

  function executeScripts(container) {
    if (!container) return;
    var scripts = container.querySelectorAll('script');
    scripts.forEach(function (oldScript) {
      var type = (oldScript.getAttribute('type') || '').toLowerCase();
      if (type && type !== 'text/javascript' && type !== 'application/javascript' && type !== 'module') return;
      var s = document.createElement('script');
      for (var i = 0; i < oldScript.attributes.length; i++) {
        var attr = oldScript.attributes[i];
        s.setAttribute(attr.name, attr.value);
      }
      if (oldScript.textContent) s.textContent = oldScript.textContent;
      oldScript.parentNode.replaceChild(s, oldScript);
    });
  }

  function isUserEditing() {
    var el = document.activeElement;
    if (!el) return false;
    var tag = (el.tagName || '').toUpperCase();
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable;
  }

  function swapDomFromHtml(html, key, options) {
    options = options || {};
    var parser = new DOMParser();
    var doc = parser.parseFromString(html, 'text/html');
    var newSlot = doc.getElementById('app-page-slot');
    var curSlot = document.getElementById('app-page-slot');
    if (!newSlot || !curSlot) return false;

    function doSwap() {
      // Remove floating page-specific bars before swap (matches base.html behavior)
      document.querySelectorAll('body > #vrBottomBar, body > #pdBottomBar').forEach(function (el) {
        el.remove();
      });

      var imported = document.importNode(newSlot, true);
      curSlot.replaceWith(imported);

      OOB_IDS.forEach(function (id) {
        var newEl = doc.getElementById(id);
        var curEl = document.getElementById(id);
        if (newEl && curEl) {
          curEl.replaceWith(document.importNode(newEl, true));
        }
      });

      if (doc.title) document.title = doc.title;

      if (options.pushHistory && (window.location.pathname + window.location.search) !== key) {
        history.pushState({ kouxCache: true }, '', key);
      }

      if (options.resetScroll) {
        window.scrollTo(0, 0);
      }

      var activeSlot = document.getElementById('app-page-slot');
      executeScripts(activeSlot);

      var detail = { target: activeSlot, boosted: true, isHistoryRestore: false, fromReactiveCache: true };
      document.body.dispatchEvent(new CustomEvent('htmx:afterSwap', { bubbles: true, detail: detail }));
      document.body.dispatchEvent(new CustomEvent('htmx:afterSettle', { bubbles: true, detail: detail }));
    }

    var canVT = !options.silent &&
      document.startViewTransition &&
      !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    if (canVT) {
      document.startViewTransition(doSwap);
    } else {
      doSwap();
    }
    return true;
  }

  function navigateInstant(key, entry, isFresh) {
    if (isApplying) return false;
    isApplying = true;
    try {
      if (typeof window.kouxSaveScroll === 'function') window.kouxSaveScroll();
      if (typeof window.closeMobileSidebar === 'function') window.closeMobileSidebar();

      var cleanPath = key.split('?')[0];
      if (typeof window.kouxRouteDepth === 'function') {
        var curD = window.kouxRouteDepth(window.location.pathname || '/');
        var nextD = window.kouxRouteDepth(cleanPath);
        document.documentElement.dataset.navDir = nextD > curD ? 'push' : (nextD < curD ? 'pop' : 'fade');
      }
      if (typeof window.kouxHighlightNav === 'function') window.kouxHighlightNav(cleanPath);
      if (typeof window.kouxSyncHeaderState === 'function') window.kouxSyncHeaderState(cleanPath);

      var ok = swapDomFromHtml(entry.html, key, { pushHistory: true, resetScroll: true, silent: false });
      if (ok && !isFresh) {
        // Stale-While-Revalidate: refresca en segundo plano y actualiza solo si cambió
        var prevEtag = entry.etag;
        fetchAndCache(key, { priority: 'high', force: true }).then(function (fresh) {
          if (!fresh) return;
          if ((window.location.pathname + window.location.search) !== key) return;
          if (fresh.etag && prevEtag && fresh.etag === prevEtag) return;
          if (isUserEditing()) return;
          swapDomFromHtml(fresh.html, key, { pushHistory: false, resetScroll: false, silent: true });
        });
      }
      return ok;
    } finally {
      isApplying = false;
    }
  }

  function onSseEpochs(data) {
    if (!data || !data.epochs) return;
    if (data.full) {
      serverEpochs = {};
    }
    mergeEpochs(data.epochs);
    epochsSynced = true;
  }

  function clearAll() {
    ram.clear();
    inflight.clear();
    serverEpochs = {};
    epochsSynced = false;
    if ('caches' in window) {
      caches.delete(PAGE_CACHE_NAME).catch(function () {});
    }
  }

  // Capturar respuestas HTML normales de htmx para mantener RAM + CacheStorage calientes
  document.body.addEventListener('htmx:afterOnLoad', function (evt) {
    try {
      var d = evt.detail;
      if (!d || !d.xhr || !d.boosted) return;
      if (d.xhr.status !== 200) return;
      var ct = d.xhr.getResponseHeader('Content-Type') || '';
      if (ct.indexOf('text/html') === -1) return;
      var url = d.xhr.responseURL || (d.pathInfo && d.pathInfo.requestPath) || '';
      var key = normalizeUrl(url);
      if (!key || !isCacheablePath(key)) return;
      var etag = d.xhr.getResponseHeader('ETag') || '';
      var ep = parseEpochsHeader(d.xhr.getResponseHeader('X-Koux-Epochs') || '');
      if (Object.keys(ep).length) mergeEpochs(ep);
      storeEntry(key, d.xhr.responseText, etag, ep);
    } catch (e) {}
  });

  // Interceptar navegación boosted cuando existe en RAM (0 ms real).
  // Fase de captura (true) para correr antes de base.html/native-mobile.js y evitar progress bar o skeleton.
  document.body.addEventListener('htmx:beforeRequest', function (evt) {
    try {
      var d = evt.detail;
      if (!d || !d.boosted) return;
      var verb = (d.requestConfig && d.requestConfig.verb || 'get').toLowerCase();
      if (verb !== 'get') return;
      var reqPath = (d.pathInfo && d.pathInfo.requestPath) || '';
      var key = normalizeUrl(reqPath);
      if (!key || !isCacheablePath(key)) return;
      if (key === (window.location.pathname + window.location.search)) return;

      var entry = ram.get(key);
      if (entry && entry.html) {
        var fresh = isEntryFresh(entry);
        evt.preventDefault();
        navigateInstant(key, entry, fresh);
        return;
      }
      // Si no está en RAM, no bloqueamos a htmx; la próxima vez ya quedará cacheado.
      // Igual disparamos lookup en CacheStorage por si no había terminado el hydrate.
      readFromCacheStorage(key);
    } catch (e) {}
  }, true);

  // Prefetch real en hover (desktop) y touchstart (móvil) para cualquier link interno
  var _lastPrefetch = 0;
  function maybeRealPrefetch(evt) {
    var a = evt.target && evt.target.closest ? evt.target.closest('#sidebar a[href], #bottom-nav a[href], #app-main a[href]') : null;
    if (!a) return;
    if (a.getAttribute('hx-boost') === 'false' || a.hasAttribute('download') || a.target === '_blank') return;
    var href = a.getAttribute('href') || '';
    var key = normalizeUrl(href);
    if (!key || !isCacheablePath(key)) return;
    if (key === (window.location.pathname + window.location.search)) return;
    var existing = ram.get(key);
    if (existing && isEntryFresh(existing)) return;
    var now = Date.now();
    if (now - _lastPrefetch < 80) return;
    _lastPrefetch = now;
    fetchAndCache(key, { priority: 'low' });
  }
  document.addEventListener('mouseenter', maybeRealPrefetch, true);
  document.addEventListener('touchstart', maybeRealPrefetch, { passive: true, capture: true });

  // Limpiar caché en logout
  document.addEventListener('click', function (evt) {
    var a = evt.target && evt.target.closest ? evt.target.closest('a[href^="/logout"]') : null;
    if (a) clearAll();
  }, true);

  // Precarga silenciosa de secciones principales al quedar idle el navegador
  function shouldIdlePrefetch() {
    var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
    if (!conn) return true;
    if (conn.saveData) return false;
    if (conn.effectiveType && /^(slow-2g|2g)$/.test(conn.effectiveType)) return false;
    return true;
  }

  function warmCoreRoutes() {
    if (!shouldIdlePrefetch()) return;
    var cur = window.location.pathname + window.location.search;
    var idx = 0;
    function next() {
      if (idx >= IDLE_PREFETCH_ROUTES.length) return;
      var route = IDLE_PREFETCH_ROUTES[idx++];
      if (route === cur) {
        setTimeout(next, 50);
        return;
      }
      var existing = ram.get(route);
      if (existing && isEntryFresh(existing)) {
        setTimeout(next, 50);
        return;
      }
      fetchAndCache(route, { priority: 'low' }).finally(function () {
        setTimeout(next, 350);
      });
    }
    next();
  }

  function hydrateCoreFromStorage() {
    IDLE_PREFETCH_ROUTES.forEach(function (route) {
      readFromCacheStorage(route);
    });
  }

  window.kouxReady(function () {
    if ('caches' in window) {
      caches.delete('koux-pages-v10').catch(function () {});
    }
    hydrateCoreFromStorage();
    // Guardar también la página actual en caché después de cargar (no bloquea el render)
    setTimeout(function () {
      var curKey = normalizeUrl(window.location.href);
      if (curKey && isCacheablePath(curKey) && !ram.has(curKey)) {
        fetchAndCache(curKey, { priority: 'low', skipEtag: true });
      }
    }, 600);
    if (window.requestIdleCallback) {
      window.requestIdleCallback(warmCoreRoutes, { timeout: 3000 });
    } else {
      setTimeout(warmCoreRoutes, 1800);
    }
  });

  window.kouxReactiveCache = {
    onSseEpochs: onSseEpochs,
    prefetch: fetchAndCache,
    clear: clearAll,
    stats: function () {
      return {
        ramEntries: ram.size,
        epochsSynced: epochsSynced,
        epochs: serverEpochs
      };
    }
  };
})();

/* Koux Flexible — Native Mobile Experience Layer (Phase 3)
 * - Instant route-aware skeleton loader (>90ms)
 * - Edge swipe to open/close sidebar & swipe-back in /chat
 * - Mobile pull-to-refresh (replaces disabled browser overscroll)
 * - Drag-to-dismiss on bottom sheets (#koux-pin-modal, #koux-ch-drawer)
 * - Mobile header auto-hide on scroll down / reveal on scroll up
 * - Automatic lazy loading & async decoding for images
 */
(function () {
  if (window.__kouxNativeMobileInit) return;
  window.__kouxNativeMobileInit = true;

  var isMobileViewport = function () {
    return window.innerWidth < 768;
  };

  /* ── 1. Route-aware skeleton HTML ── */
  function buildSkeletonHtml(path) {
    var p = path || '';
    if (p.indexOf('/chat') === 0) {
      return (
        '<div class="koux-sk-wrap space-y-3 p-2" aria-busy="true" aria-label="Cargando chat">' +
        Array.from({ length: 7 })
          .map(function () {
            return (
              '<div class="flex items-center gap-3 p-2.5 rounded-xl bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800">' +
              '<div class="koux-sk w-11 h-11 rounded-full shrink-0"></div>' +
              '<div class="flex-1 space-y-2">' +
              '<div class="koux-sk h-3.5 w-2/5 rounded"></div>' +
              '<div class="koux-sk h-3 w-4/5 rounded"></div>' +
              '</div></div>'
            );
          })
          .join('') +
        '</div>'
      );
    }
    // Generic KPI cards + list rows (works great for /ventas, /pedidos, /modelos, /talleres)
    return (
      '<div class="koux-sk-wrap space-y-4" aria-busy="true" aria-label="Cargando vista">' +
      '<div class="grid grid-cols-2 sm:grid-cols-4 gap-3">' +
      '<div class="koux-sk h-20 rounded-2xl"></div>' +
      '<div class="koux-sk h-20 rounded-2xl"></div>' +
      '<div class="koux-sk h-20 rounded-2xl hidden sm:block"></div>' +
      '<div class="koux-sk h-20 rounded-2xl hidden sm:block"></div>' +
      '</div>' +
      '<div class="space-y-2.5">' +
      Array.from({ length: 6 })
        .map(function () {
          return (
            '<div class="p-3.5 rounded-xl bg-white dark:bg-slate-900 border border-slate-100 dark:border-slate-800 flex items-center justify-between gap-3">' +
            '<div class="flex-1 space-y-2">' +
            '<div class="koux-sk h-3.5 w-1/3 rounded"></div>' +
            '<div class="koux-sk h-3 w-2/3 rounded"></div>' +
            '</div>' +
            '<div class="koux-sk h-7 w-16 rounded-lg shrink-0"></div>' +
            '</div>'
          );
        })
        .join('') +
      '</div></div>'
    );
  }

  var _skTimer = null;
  document.body.addEventListener('htmx:beforeRequest', function (evt) {
    if (!evt.detail || !evt.detail.boosted || evt.defaultPrevented) return;
    clearTimeout(_skTimer);
    // Avoid overwriting current DOM with a skeleton when View Transitions API is animating
    if (document.startViewTransition && !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)) {
      return;
    }
    var reqPath = (evt.detail.pathInfo && evt.detail.pathInfo.requestPath) || '';
    var cleanPath = reqPath.split('?')[0];
    _skTimer = setTimeout(function () {
      var main = document.getElementById('main-content');
      if (!main || main.querySelector('.koux-sk-wrap')) return;
      main.innerHTML = buildSkeletonHtml(cleanPath);
    }, 110);
  });
  function clearSkeletonTimer() {
    clearTimeout(_skTimer);
  }
  document.body.addEventListener('htmx:beforeSwap', clearSkeletonTimer);
  document.body.addEventListener('htmx:afterSwap', clearSkeletonTimer);
  document.body.addEventListener('htmx:responseError', clearSkeletonTimer);
  document.body.addEventListener('htmx:sendError', clearSkeletonTimer);

  /* ── 2. Lazy images default across swapped content ── */
  function enhanceImages(scope) {
    var root = scope || document.getElementById('main-content') || document;
    root.querySelectorAll('img').forEach(function (img) {
      if (!img.hasAttribute('loading')) img.setAttribute('loading', 'lazy');
      if (!img.hasAttribute('decoding')) img.setAttribute('decoding', 'async');
    });
  }
  window.kouxReady(function () { enhanceImages(document.getElementById('main-content')); });
  document.body.addEventListener('htmx:afterSettle', function () { enhanceImages(document.getElementById('main-content')); });

  /* ── 3. Edge swipe for mobile sidebar & chat swipe-back ── */
  (function initSwipeGestures() {
    if (!('ontouchstart' in window) && !(navigator.maxTouchPoints > 0)) return;
    var startX = 0;
    var startY = 0;
    var tracking = false;
    var edgeMode = null; // 'open-sidebar' | 'close-sidebar' | 'chat-back'

    document.addEventListener(
      'touchstart',
      function (e) {
        if (!isMobileViewport() || e.touches.length !== 1) return;
        var t = e.touches[0];
        startX = t.clientX;
        startY = t.clientY;
        edgeMode = null;
        tracking = false;

        var sb = document.getElementById('sidebar');
        var sbOpen = sb && !sb.classList.contains('-translate-x-full');
        if (sbOpen) {
          edgeMode = 'close-sidebar';
          tracking = true;
          return;
        }
        // Left-edge swipe right
        if (startX <= 28) {
          var paneChat = document.getElementById('pane-chat');
          if (
            paneChat &&
            !paneChat.classList.contains('hidden') &&
            typeof window.volverAListaMobile === 'function'
          ) {
            edgeMode = 'chat-back';
            tracking = true;
          } else {
            edgeMode = 'open-sidebar';
            tracking = true;
          }
        }
      },
      { passive: true }
    );

    document.addEventListener(
      'touchend',
      function (e) {
        if (!tracking || !edgeMode || !e.changedTouches.length) return;
        var t = e.changedTouches[0];
        var dx = t.clientX - startX;
        var dy = Math.abs(t.clientY - startY);
        tracking = false;

        if (dy > 60 || Math.abs(dx) < 60) return;

        if (edgeMode === 'open-sidebar' && dx > 60) {
          var sb = document.getElementById('sidebar');
          var bd = document.getElementById('sidebar-overlay');
          if (sb && sb.classList.contains('-translate-x-full')) {
            sb.classList.remove('-translate-x-full');
            if (bd) bd.classList.remove('hidden');
          }
        } else if (edgeMode === 'close-sidebar' && dx < -60) {
          if (typeof window.closeMobileSidebar === 'function') window.closeMobileSidebar();
        } else if (edgeMode === 'chat-back' && dx > 60) {
          if (typeof window.volverAListaMobile === 'function') window.volverAListaMobile();
        }
        edgeMode = null;
      },
      { passive: true }
    );
  })();

  /* ── 4. Mobile Pull-to-Refresh ── */
  (function initPullToRefresh() {
    if (!('ontouchstart' in window) && !(navigator.maxTouchPoints > 0)) return;
    var ptr = null;
    var startY = 0;
    var pulling = false;
    var triggered = false;
    var THRESHOLD = 74;

    function ensureIndicator() {
      if (ptr) return ptr;
      ptr = document.createElement('div');
      ptr.id = 'koux-ptr-indicator';
      ptr.innerHTML = '<i class="fas fa-arrow-down text-xs"></i>';
      document.body.appendChild(ptr);
      return ptr;
    }

    function canPull() {
      if (!isMobileViewport()) return false;
      var p = window.location.pathname || '';
      if (p.indexOf('/chat') === 0 || p.indexOf('/ventas/nuevo-pedido') === 0) return false;
      var sb = document.getElementById('sidebar');
      if (sb && !sb.classList.contains('-translate-x-full')) return false;
      var pin = document.getElementById('koux-pin-modal');
      if (pin && pin.style.display === 'flex') return false;
      return (window.scrollY || 0) <= 0;
    }

    document.addEventListener(
      'touchstart',
      function (e) {
        if (!canPull() || e.touches.length !== 1) return;
        startY = e.touches[0].clientY;
        pulling = true;
        triggered = false;
      },
      { passive: true }
    );

    document.addEventListener(
      'touchmove',
      function (e) {
        if (!pulling || !canPull() || e.touches.length !== 1) return;
        var dy = e.touches[0].clientY - startY;
        if (dy <= 10) return;
        var dist = Math.min(dy * 0.5, 92);
        var el = ensureIndicator();
        el.style.transform = 'translate(-50%, ' + (dist - 48) + 'px)';
        el.style.opacity = String(Math.min(dist / 50, 1));
        triggered = dist >= THRESHOLD * 0.65;
        el.classList.toggle('ready', triggered);
      },
      { passive: true }
    );

    document.addEventListener(
      'touchend',
      function () {
        if (!pulling) return;
        pulling = false;
        if (!ptr) return;
        if (triggered) {
          ptr.classList.add('loading');
          ptr.innerHTML = '<i class="fas fa-circle-notch fa-spin text-xs"></i>';
          ptr.style.transform = 'translate(-50%, 14px)';
          ptr.style.opacity = '1';
          var finish = function () {
            if (!ptr) return;
            ptr.classList.remove('loading', 'ready');
            ptr.innerHTML = '<i class="fas fa-arrow-down text-xs"></i>';
            ptr.style.transform = 'translate(-50%, -60px)';
            ptr.style.opacity = '0';
          };
          if (typeof htmx !== 'undefined') {
            htmx.ajax('GET', window.location.pathname + window.location.search, {
              target: '#app-page-slot',
              select: '#app-page-slot',
              swap: 'outerHTML',
            }).finally(function () { setTimeout(finish, 180); });
          } else {
            window.location.reload();
          }
        } else {
          ptr.style.transform = 'translate(-50%, -60px)';
          ptr.style.opacity = '0';
          ptr.classList.remove('ready');
        }
        triggered = false;
      },
      { passive: true }
    );
  })();

  /* ── 5. Mobile header auto-hide on scroll down / reveal on scroll up ── */
  (function initHeaderAutoHide() {
    var lastY = window.scrollY || 0;
    var ticking = false;
    window.addEventListener(
      'scroll',
      function () {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(function () {
          ticking = false;
          var hdr = document.getElementById('app-header');
          if (!hdr) return;
          if (!isMobileViewport() || (window.location.pathname || '').indexOf('/chat') === 0 || hdr.classList.contains('koux-hide-header')) {
            hdr.classList.remove('koux-header-scrolled-away');
            return;
          }
          var y = window.scrollY || 0;
          if (y > 96 && y - lastY > 10) {
            hdr.classList.add('koux-header-scrolled-away');
          } else if (lastY - y > 8 || y <= 40) {
            hdr.classList.remove('koux-header-scrolled-away');
          }
          lastY = y;
        });
      },
      { passive: true }
    );
    document.body.addEventListener('htmx:afterSwap', function () {
      var hdr = document.getElementById('app-header');
      if (hdr) hdr.classList.remove('koux-header-scrolled-away');
      lastY = 0;
    });
  })();

  /* ── 6. Drag-to-dismiss on mobile bottom sheets ── */
  function attachSheetDrag(modalId, closeFn) {
    var startY = 0;
    var currentDy = 0;
    var dragging = false;
    document.addEventListener('touchstart', function (e) {
      if (!isMobileViewport() || e.touches.length !== 1) return;
      var modal = document.getElementById(modalId);
      if (!modal || modal.classList.contains('hidden') || modal.style.display === 'none') return;
      var handle = e.target.closest('.koux-sheet-handle');
      if (!handle || !modal.contains(handle)) return;
      startY = e.touches[0].clientY;
      currentDy = 0;
      dragging = true;
    }, { passive: true });
    function getPanel(modal) {
      return modal.classList.contains('koux-sheet-panel') ? modal : modal.querySelector('.koux-sheet-panel');
    }
    document.addEventListener('touchmove', function (e) {
      if (!dragging || e.touches.length !== 1) return;
      var modal = document.getElementById(modalId);
      if (!modal) return;
      var dy = Math.max(0, e.touches[0].clientY - startY);
      currentDy = dy;
      var panel = getPanel(modal);
      if (panel) panel.style.transform = 'translateY(' + dy + 'px)';
    }, { passive: true });
    document.addEventListener('touchend', function () {
      if (!dragging) return;
      dragging = false;
      var modal = document.getElementById(modalId);
      if (modal) {
        var panel = getPanel(modal);
        if (panel) panel.style.transform = '';
      }
      if (currentDy > 90 && typeof closeFn === 'function') closeFn();
    }, { passive: true });
  }
  window.kouxReady(function () {
    attachSheetDrag('koux-pin-modal', function () {
      if (window.kouxPinSwitch) window.kouxPinSwitch.close();
    });
    attachSheetDrag('koux-ch-drawer', function () {
      if (window.kouxChatHeads) window.kouxChatHeads.closeDrawer();
    });
  });

  /* ── 7. Phase 5: Offline status pill & SW update toast ── */
  (function initConnectivityAndUpdates() {
    var pill = null;
    var hideTimer = null;

    function showToast(html, bg, autoHideMs) {
      if (!pill) {
        pill = document.createElement('div');
        pill.id = 'koux-status-toast';
        pill.style.cssText =
          'position:fixed;left:50%;bottom:calc(68px + env(safe-area-inset-bottom, 0px));transform:translateX(-50%);' +
          'z-index:95;padding:8px 14px;border-radius:9999px;font-size:12px;font-weight:700;color:#fff;' +
          'box-shadow:0 8px 24px rgba(15,23,42,0.28);display:flex;align-items:center;gap:8px;white-space:nowrap;' +
          'transition:opacity 0.2s ease,transform 0.2s ease;';
        document.body.appendChild(pill);
      }
      clearTimeout(hideTimer);
      pill.style.backgroundColor = bg;
      pill.innerHTML = html;
      pill.style.opacity = '1';
      pill.style.pointerEvents = 'auto';
      if (autoHideMs) {
        hideTimer = setTimeout(function () {
          if (!pill) return;
          pill.style.opacity = '0';
          pill.style.pointerEvents = 'none';
        }, autoHideMs);
      }
    }

    window.addEventListener('offline', function () {
      showToast('<i class="fas fa-wifi-slash"></i> Sin conexión — modo caché', '#e11d48', 0);
    });
    window.addEventListener('online', function () {
      showToast('<i class="fas fa-check-circle"></i> Conexión restaurada', '#059669', 2600);
    });

    if ('serviceWorker' in navigator) {
      var hadController = !!navigator.serviceWorker.controller;
      navigator.serviceWorker.addEventListener('controllerchange', function () {
        if (!hadController) {
          hadController = true;
          return;
        }
        showToast(
          '<i class="fas fa-rotate"></i> Nueva versión lista ' +
            '<button type="button" onclick="window.location.reload()" style="background:rgba(255,255,255,0.22);border:none;color:#fff;padding:2px 8px;border-radius:9999px;font-weight:800;cursor:pointer;">Actualizar</button>',
          '#4f46e5',
          0
        );
      });
    }
  })();

  /* ── 8. Motion system: entry reveal, stagger, nav pills, morph, swipe-back, toasts ── */
  (function initMotionSystem() {
    var reducedMotion = function () {
      return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    };

    /* 8.1 First-load reveal (content only, shell stays fixed) */
    function triggerAppEnter() {
      if (reducedMotion()) return;
      var html = document.documentElement;
      html.classList.add('koux-app-entering');
      setTimeout(function () { html.classList.remove('koux-app-entering'); }, 450);
    }
    window.kouxReady(function () {
      if (document.fonts && document.fonts.ready) {
        var done = false;
        var run = function () { if (done) return; done = true; triggerAppEnter(); };
        document.fonts.ready.then(run).catch(run);
        setTimeout(run, 150);
      } else {
        triggerAppEnter();
      }
      applyStagger(document.getElementById('main-content'));
    });

    /* 8.2 Stagger first 6-8 visible cards/rows */
    function applyStagger(scope) {
      if (!scope || reducedMotion()) return;
      var candidates = scope.querySelectorAll('[data-koux-stagger], [id^="pedido-card-"]');
      var idx = 0;
      candidates.forEach(function (el) {
        if (idx >= 8 || el.offsetParent === null) return;
        el.style.setProperty('--i', String(idx));
        el.classList.add('koux-stagger-item');
        idx++;
      });
    }
    document.body.addEventListener('htmx:afterSettle', function () {
      applyStagger(document.getElementById('main-content'));
      clearMorphTags();
      syncNavPills();
    });

    /* 8.3 Animated active pills for sidebar & bottom-nav */
    function syncNavPills() {
      var sbNav = document.getElementById('sidebar-nav');
      var sbPill = document.getElementById('sidebar-active-pill');
      var sbActive = sbNav && sbNav.querySelector('.sb-link.sb-active');
      if (sbNav && sbPill && sbActive && sbActive.offsetParent !== null) {
        var c = sbActive.getAttribute('data-color') || '#2563eb';
        sbPill.style.setProperty('--sb-pill-bg', c);
        sbPill.style.height = sbActive.offsetHeight + 'px';
        sbPill.style.transform = 'translateY(' + sbActive.offsetTop + 'px)';
        sbPill.style.opacity = '1';
        sbNav.classList.add('has-active-pill');
      } else if (sbPill) {
        sbPill.style.opacity = '0';
        if (sbNav) sbNav.classList.remove('has-active-pill');
      }

      var bInner = document.querySelector('#bottom-nav .bottom-nav-inner');
      var bPill = document.getElementById('bottom-nav-pill');
      var bActive = bInner && bInner.querySelector('.bottom-nav-item.active');
      if (bInner && bPill && bActive && bActive.offsetParent !== null) {
        var bc = bActive.style.getPropertyValue('--btn-c') || '#4f46e5';
        bPill.style.setProperty('--bnav-pill-c', bc.trim());
        bPill.style.width = bActive.offsetWidth + 'px';
        bPill.style.transform = 'translateX(' + bActive.offsetLeft + 'px)';
        bPill.style.opacity = '1';
        bInner.classList.add('has-active-pill');
      } else if (bPill) {
        bPill.style.opacity = '0';
        if (bInner) bInner.classList.remove('has-active-pill');
      }
    }
    window.kouxSyncNavPills = syncNavPills;
    window.addEventListener('resize', syncNavPills, { passive: true });
    window.kouxReady(syncNavPills);

    /* 8.4 Dynamic shared-element morph (card/row → pedido detail) */
    function clearMorphTags() {
      document.querySelectorAll('[data-koux-morph-active]').forEach(function (el) {
        el.style.viewTransitionName = '';
        el.removeAttribute('data-koux-morph-active');
      });
    }
    document.addEventListener('click', function (e) {
      if (!document.startViewTransition || reducedMotion()) return;
      var a = e.target && e.target.closest ? e.target.closest('a[href^="/pedidos/"]') : null;
      if (!a) return;
      clearMorphTags();
      var card = a.closest('[id^="pedido-card-"], tr[onclick*="envio-row-"]');
      if (card) {
        card.style.viewTransitionName = 'pedido-morph';
        card.setAttribute('data-koux-morph-active', '1');
      }
    }, true);

    /* 8.5 Bottom-nav haptic feedback */
    document.addEventListener('click', function (e) {
      var bnav = e.target && e.target.closest ? e.target.closest('#bottom-nav a.bottom-nav-item') : null;
      if (!bnav) return;
      try { if (navigator.vibrate) navigator.vibrate(8); } catch (err) {}
    }, { passive: true });

    /* 8.6 Interactive swipe-back on mobile detail pages */
    (function initInteractiveSwipeBack() {
      var sx = 0, sy = 0, dx = 0, active = false, mainEl = null;
      function isDetailRoute() {
        var parts = (window.location.pathname || '/').split('/').filter(Boolean);
        return parts.length >= 2 && window.location.pathname.indexOf('/chat') !== 0;
      }
      document.addEventListener('touchstart', function (e) {
        if (!isMobileViewport() || !isDetailRoute() || e.touches.length !== 1 || reducedMotion()) return;
        var t = e.touches[0];
        if (t.clientX > 26 || window.history.length <= 1) return;
        var sb = document.getElementById('sidebar');
        if (sb && !sb.classList.contains('-translate-x-full')) return;
        mainEl = document.getElementById('app-main');
        if (!mainEl) return;
        sx = t.clientX; sy = t.clientY; dx = 0; active = true;
        mainEl.classList.remove('koux-swipe-settle');
        mainEl.classList.add('koux-swiping-back');
      }, { passive: true });

      document.addEventListener('touchmove', function (e) {
        if (!active || !mainEl || e.touches.length !== 1) return;
        var t = e.touches[0];
        var ddy = Math.abs(t.clientY - sy);
        var ddx = t.clientX - sx;
        if (ddy > 48 && Math.abs(ddx) < 24) {
          active = false;
          mainEl.style.transform = '';
          mainEl.classList.remove('koux-swiping-back');
          return;
        }
        if (ddx > 0) {
          dx = Math.min(ddx, window.innerWidth * 0.9);
          mainEl.style.transform = 'translateX(' + dx + 'px)';
        }
      }, { passive: true });

      document.addEventListener('touchend', function () {
        if (!active || !mainEl) return;
        active = false;
        mainEl.classList.remove('koux-swiping-back');
        if (dx > window.innerWidth * 0.35) {
          document.documentElement.dataset.navDir = 'pop';
          mainEl.style.transform = '';
          window.history.back();
        } else {
          mainEl.classList.add('koux-swipe-settle');
          mainEl.style.transform = 'translateX(0)';
          setTimeout(function () {
            if (!mainEl) return;
            mainEl.style.transform = '';
            mainEl.classList.remove('koux-swipe-settle');
          }, 260);
        }
        dx = 0;
      }, { passive: true });
    })();

    /* 8.7 Stackable global toast & count-up helpers */
    window.kouxToast = function (msg, opts) {
      opts = opts || {};
      var stack = document.getElementById('koux-toast-stack');
      if (!stack) {
        stack = document.createElement('div');
        stack.id = 'koux-toast-stack';
        document.body.appendChild(stack);
      }
      var el = document.createElement('div');
      el.className = 'koux-toast';
      el.style.backgroundColor = opts.bg || (opts.type === 'error' ? '#e11d48' : (opts.type === 'info' ? '#4f46e5' : '#059669'));
      el.innerHTML = msg;
      stack.appendChild(el);
      var dur = opts.duration !== undefined ? opts.duration : 2800;
      if (dur > 0) {
        setTimeout(function () {
          el.classList.add('is-leaving');
          setTimeout(function () { el.remove(); }, 200);
        }, dur);
      }
      return el;
    };

    window.kouxCountUp = function (el, toVal, fmtFn, durationMs) {
      if (!el) return;
      var dur = reducedMotion() ? 0 : (durationMs || 300);
      var fromVal = parseFloat(el.dataset.kouxNum || '0') || 0;
      el.dataset.kouxNum = String(toVal);
      if (dur <= 0 || fromVal === toVal) {
        el.textContent = fmtFn ? fmtFn(toVal) : String(Math.round(toVal));
        return;
      }
      var start = performance.now();
      function step(now) {
        var p = Math.min(1, (now - start) / dur);
        var eased = 1 - Math.pow(1 - p, 3);
        var cur = fromVal + (toVal - fromVal) * eased;
        el.textContent = fmtFn ? fmtFn(cur) : String(Math.round(cur));
        if (p < 1) requestAnimationFrame(step);
      }
      requestAnimationFrame(step);
    };
  })();
})();

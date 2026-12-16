/**
 * PronteraTheme — Navigation Bridge
 *
 * Sincroniza comportamiento de navegación entre las pills
 * del catálogo (SPA) y las páginas estáticas (navegación real).
 * En páginas estáticas, las pills son links <a> normales.
 * Agrega visual feedback y active state management.
 */
(function() {
    'use strict';

    const pills = document.querySelectorAll('#cb-categories .cb-cat-pill');
    if (!pills.length) return;

    // Scroll horizontal de pills para mostrar la activa
    const activePill = document.querySelector('#cb-categories .cb-cat-pill.active');
    if (activePill) {
        const nav = document.getElementById('cb-categories');
        if (nav) {
            requestAnimationFrame(() => {
                const navRect = nav.getBoundingClientRect();
                const pillRect = activePill.getBoundingClientRect();
                const scrollLeft = pillRect.left - navRect.left - (navRect.width / 2) + (pillRect.width / 2);
                nav.scrollBy({ left: scrollLeft, behavior: 'smooth' });
            });
        }
    }

    // Preload inteligente de páginas bajo demanda (intent-based prefetching)
    const prefetchedUrls = new Set();
    const prefetchUrl = (url) => {
        if (!url || prefetchedUrls.has(url)) return;
        prefetchedUrls.add(url);
        const link = document.createElement('link');
        link.rel = 'prefetch';
        link.href = url;
        document.head.appendChild(link);
    };

    pills.forEach(pill => {
        if (pill.tagName === 'A' && pill.href) {
            pill.addEventListener('pointerenter', () => prefetchUrl(pill.href), { passive: true, once: true });
            pill.addEventListener('touchstart', () => prefetchUrl(pill.href), { passive: true, once: true });
        }
    });
})();

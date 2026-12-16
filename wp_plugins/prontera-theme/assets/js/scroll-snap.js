/**
 * PronteraTheme — Scroll Snap Controller for Static Pages
 *
 * Maneja:
 * 1. IntersectionObserver para fade-in de secciones
 * 2. Header scroll state (is-scrolled class)
 * 3. Keyboard navigation (Arrow keys, PageUp/PageDown)
 */
(function() {
    'use strict';

    const catalog = document.getElementById('cb-catalog');
    const header  = document.getElementById('cb-header');
    if (!catalog || !catalog.classList.contains('cb-static-page')) return;

    // ─── 1. Section Fade-in Observer ───
    const sections = catalog.querySelectorAll('.cb-page-section');
    if (sections.length > 0) {
        const observer = new IntersectionObserver((entries, obs) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    obs.unobserve(entry.target);
                }
            });
        }, {
            root: catalog,
            threshold: 0.15,
            rootMargin: '0px 0px -10% 0px'
        });

        sections.forEach(section => observer.observe(section));

        // First section visible immediately
        if (sections[0]) {
            sections[0].classList.add('is-visible');
        }
    }

    // ─── 2. Header Scroll State ───
    let ticking = false;
    catalog.addEventListener('scroll', () => {
        if (!ticking) {
            requestAnimationFrame(() => {
                if (header) {
                    const scrolled = catalog.scrollTop > 50;
                    header.classList.toggle('is-scrolled', scrolled);
                    header.classList.toggle('cb-logo-merged', scrolled);
                }
                ticking = false;
            });
            ticking = true;
        }
    }, { passive: true });

    // ─── 3. Keyboard Navigation ───
    document.addEventListener('keydown', (e) => {
        if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;

        const sectionArray = Array.from(sections);
        const currentIdx = sectionArray.findIndex(s => {
            const rect = s.getBoundingClientRect();
            return rect.top >= -50 && rect.top < window.innerHeight / 2;
        });

        let targetIdx = -1;

        switch (e.key) {
            case 'ArrowDown':
            case 'PageDown':
                e.preventDefault();
                targetIdx = Math.min(currentIdx + 1, sectionArray.length - 1);
                break;
            case 'ArrowUp':
            case 'PageUp':
                e.preventDefault();
                targetIdx = Math.max(currentIdx - 1, 0);
                break;
            case 'Home':
                e.preventDefault();
                targetIdx = 0;
                break;
            case 'End':
                e.preventDefault();
                targetIdx = sectionArray.length - 1;
                break;
        }

        if (targetIdx >= 0 && sectionArray[targetIdx]) {
            sectionArray[targetIdx].scrollIntoView({ behavior: 'smooth' });
        }
    });
})();

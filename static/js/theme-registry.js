/**
 * ═══════════════════════════════════════════════════════════════════════════
 * KOUXINATOR THEME REGISTRY
 * Sistema centralizado de temas oficiales (DaisyUI), temas descargados
 * y acentos de color.
 * ═══════════════════════════════════════════════════════════════════════════
 */
(function(window) {
    'use strict';

    // 1. Temas base integrados en DaisyUI
    var OFFICIAL_THEMES = [
        // --- Claros ---
        { id: 'flexiblebeta', name: 'FlexibleBeta (Original)', isDark: false, bg: '#ffffff', primary: '#4f46e5', accent: '#7c3aed', desc: 'Índigo y violeta original de Koux' },
        { id: 'light', name: 'Light (Clásico)', isDark: false, bg: '#ffffff', primary: '#4f46e5', accent: '#10b981', desc: 'Blanco neutro y limpio' },
        { id: 'corporate', name: 'Corporate (Pro)', isDark: false, bg: '#f8fafc', primary: '#4b6bfb', accent: '#67cba0', desc: 'Azul corporativo formal' },
        { id: 'nord', name: 'Nord (Ártico)', isDark: false, bg: '#eceff4', primary: '#5e81ac', accent: '#88c0d0', desc: 'Pasteles nórdicos fríos' },
        { id: 'cupcake', name: 'Cupcake (Dulce)', isDark: false, bg: '#faf7f5', primary: '#65c3c8', accent: '#eeaf3a', desc: 'Tonos pasteles suaves' },
        { id: 'emerald', name: 'Emerald (Esmeralda)', isDark: false, bg: '#ffffff', primary: '#66cc8a', accent: '#f772a4', desc: 'Verdes vivos y naturales' },
        { id: 'retro', name: 'Retro (Vintage)', isDark: false, bg: '#ece3ca', primary: '#ef9995', accent: '#e8dc83', desc: 'Estética cálida años 80' },
        { id: 'cyberpunk', name: 'Cyberpunk', isDark: false, bg: '#ffee00', primary: '#ff7598', accent: '#2be4ea', desc: 'Amarillo neón vibrante' },
        { id: 'valentine', name: 'Valentine (Rosa)', isDark: false, bg: '#f0d6e8', primary: '#e96d7b', accent: '#e0a899', desc: 'Paleta romántica rosada' },
        { id: 'garden', name: 'Garden (Jardín)', isDark: false, bg: '#e9e7e7', primary: '#5c7f67', accent: '#ecf4e7', desc: 'Verde oliva y tierra' },
        { id: 'lofi', name: 'Lo-Fi (Monocromo)', isDark: false, bg: '#ffffff', primary: '#0d0d0d', accent: '#2b2b2b', desc: 'Minimalista blanco y negro' },
        { id: 'pastel', name: 'Pastel (Calmo)', isDark: false, bg: '#fdfbfb', primary: '#d1c1d7', accent: '#f6cbd1', desc: 'Lavanda y rosa tiza' },
        { id: 'winter', name: 'Winter (Invierno)', isDark: false, bg: '#ffffff', primary: '#047aff', accent: '#463aa2', desc: 'Azul hielo brillante' },
        { id: 'autumn', name: 'Autumn (Otoño)', isDark: false, bg: '#f1f1f1', primary: '#8c0327', accent: '#d85a1a', desc: 'Rojizo y dorado otoñal' },
        { id: 'silk', name: 'Silk (Seda)', isDark: false, bg: '#fbf9f4', primary: '#b37854', accent: '#727e69', desc: 'Textil cálido orgánico' },

        // --- Oscuros ---
        { id: 'dark', name: 'Dark (Estándar)', isDark: true, bg: '#1d232a', primary: '#6419e6', accent: '#1fb2a6', desc: 'Gris oscuro equilibrado' },
        { id: 'dracula', name: 'Dracula', isDark: true, bg: '#282a36', primary: '#ff79c6', accent: '#bd93f9', desc: 'Famoso púrpura vampírico' },
        { id: 'synthwave', name: 'Synthwave', isDark: true, bg: '#1a103c', primary: '#e779c1', accent: '#58c7f3', desc: 'Neones retro futuristas' },
        { id: 'sunset', name: 'Sunset (Atardecer)', isDark: true, bg: '#121c2b', primary: '#ff865b', accent: '#fd6f9c', desc: 'Naranjas y púrpuras crepusculares' },
        { id: 'coffee', name: 'Coffee (Café)', isDark: true, bg: '#20161f', primary: '#db924b', accent: '#120912', desc: 'Marrón y crema tostado' },
        { id: 'luxury', name: 'Luxury (Lujo)', isDark: true, bg: '#09090b', primary: '#ffffff', accent: '#f59e0b', desc: 'Negro obsidiana y dorado' },
        { id: 'dim', name: 'Dim (Grafito)', isDark: true, bg: '#2a303c', primary: '#9fe88d', accent: '#20d3ee', desc: 'Gris mate relajante' },
        { id: 'business', name: 'Business (Carbón)', isDark: true, bg: '#202020', primary: '#1c4f82', accent: '#e5c07b', desc: 'Carbón y azul sobrio' },
        { id: 'night', name: 'Night (Noche profunda)', isDark: true, bg: '#0f172a', primary: '#38bdf8', accent: '#818cf8', desc: 'Azul noche estelar' },
        { id: 'forest', name: 'Forest (Bosque)', isDark: true, bg: '#171212', primary: '#1eb854', accent: '#1db88e', desc: 'Verdes intensos en negro' },
        { id: 'black', name: 'Black (OLED)', isDark: true, bg: '#000000', primary: '#333333', accent: '#ffffff', desc: 'Negro puro para pantallas OLED' },
        { id: 'abyss', name: 'Abyss (Abismo)', isDark: true, bg: '#0b0f19', primary: '#5b8296', accent: '#82b4bb', desc: 'Azul abisal de baja fatiga visual' }
    ];

    // 2. Acentos disponibles
    var ACCENTS = [
        { id: 'indigo', name: 'Índigo', color: '#6366f1' },
        { id: 'esmeralda', name: 'Esmeralda', color: '#10b981' },
        { id: 'ambar', name: 'Ámbar', color: '#f59e0b' },
        { id: 'cielo', name: 'Cielo', color: '#0ea5e9' },
        { id: 'rosa', name: 'Rosa', color: '#ec4899' }
    ];

    // 3. Helper de custom themes en localStorage
    function getCustomThemes() {
        try {
            var raw = localStorage.getItem('koux-custom-themes');
            return raw ? JSON.parse(raw) : [];
        } catch(e) {
            return [];
        }
    }

    function saveCustomThemes(list) {
        try {
            localStorage.setItem('koux-custom-themes', JSON.stringify(list));
            injectCustomStyles();
        } catch(e) {}
    }

    function injectCustomStyles() {
        var customs = getCustomThemes();
        var styleEl = document.getElementById('koux-custom-themes-style');
        if (!styleEl) {
            styleEl = document.createElement('style');
            styleEl.id = 'koux-custom-themes-style';
            document.head.appendChild(styleEl);
        }
        var cssText = '';
        customs.forEach(function(t) {
            if (t.css) {
                cssText += '\n' + t.css;
            }
        });
        styleEl.textContent = cssText;
    }

    // Inicializar inyección de CSS de temas customizados
    injectCustomStyles();

    // 4. API pública
    var KouxThemeRegistry = {
        getAllThemes: function() {
            var customs = getCustomThemes();
            return OFFICIAL_THEMES.concat(customs);
        },

        getOfficialThemes: function() {
            return OFFICIAL_THEMES;
        },

        getCustomThemes: function() {
            return getCustomThemes();
        },

        getAccents: function() {
            return ACCENTS;
        },

        isDarkTheme: function(themeId) {
            var all = this.getAllThemes();
            for (var i = 0; i < all.length; i++) {
                if (all[i].id === themeId) return !!all[i].isDark;
            }
            // Fallback heurístico
            var darkNames = ['dark', 'dracula', 'synthwave', 'sunset', 'coffee', 'luxury', 'dim', 'business', 'night', 'forest', 'black', 'abyss'];
            return darkNames.indexOf(themeId) !== -1;
        },

        getThemeMeta: function(themeId) {
            var all = this.getAllThemes();
            for (var i = 0; i < all.length; i++) {
                if (all[i].id === themeId) return all[i];
            }
            return { id: themeId, name: themeId, isDark: this.isDarkTheme(themeId) };
        },

        applyTheme: function(themeId, isDark) {
            var html = document.documentElement;
            if (typeof isDark === 'undefined') {
                isDark = this.isDarkTheme(themeId);
            }

            html.classList.add('theme-transitioning');
            clearTimeout(window.__themeTransitionTimer);
            window.__themeTransitionTimer = setTimeout(function(){
                html.classList.remove('theme-transitioning');
            }, 280);

            html.classList.toggle('dark', isDark);
            html.setAttribute('data-theme', themeId);

            try {
                if (isDark) {
                    localStorage.setItem('koux-dark-theme', themeId);
                    localStorage.setItem('koux-theme', 'dark');
                } else {
                    localStorage.setItem('koux-light-theme', themeId);
                    localStorage.setItem('koux-theme', 'light');
                }
                localStorage.setItem('koux-daisytheme', themeId);

                var meta = document.querySelector('meta[name="theme-color"]');
                if (meta) {
                    var metaColor = isDark ? '#0a0f1f' : '#4f46e5';
                    var metaObj = this.getThemeMeta(themeId);
                    if (metaObj && metaObj.bg) metaColor = metaObj.bg;
                    meta.setAttribute('content', metaColor);
                }
            } catch(e) {}

            if (typeof window.updateThemeIcon === 'function') window.updateThemeIcon();
            if (typeof window.syncAjustesThemeUI === 'function') window.syncAjustesThemeUI();
        },

        applyAccent: function(accentId) {
            var html = document.documentElement;
            if (!accentId || accentId === 'indigo') {
                html.removeAttribute('data-accent');
                try { localStorage.removeItem('koux-accent'); } catch(e) {}
            } else {
                html.setAttribute('data-accent', accentId);
                try { localStorage.setItem('koux-accent', accentId); } catch(e) {}
            }
            if (typeof window.syncAjustesThemeUI === 'function') window.syncAjustesThemeUI();
        },

        getActiveAccent: function() {
            return document.documentElement.getAttribute('data-accent') || 'indigo';
        },

        registerCustomTheme: function(themeObj) {
            // themeObj: { id, name, isDark, bg, primary, accent, css, desc }
            if (!themeObj || !themeObj.id) return false;
            var customs = getCustomThemes();
            // Evitar duplicados
            customs = customs.filter(function(t) { return t.id !== themeObj.id; });
            customs.push(themeObj);
            saveCustomThemes(customs);
            return true;
        },

        deleteCustomTheme: function(themeId) {
            var customs = getCustomThemes();
            customs = customs.filter(function(t) { return t.id !== themeId; });
            saveCustomThemes(customs);
        }
    };

    // Restaurar acento guardado
    try {
        var savedAccent = localStorage.getItem('koux-accent');
        if (savedAccent) {
            document.documentElement.setAttribute('data-accent', savedAccent);
        }
    } catch(e) {}

    window.KouxThemeRegistry = KouxThemeRegistry;
})(window);

    // Variables de Estado de la Aplicación (Chat Center 2.0)
    var filtroActual = 'default';
    var canalActual = '';
    var tipoActual = '';
    var busquedaActual = '';
    var conversacionActivaId = null;
    var conversacionActivaData = null;
    var lastMessageId = 0;
    var nextBeforeId = null;
    var currentOrigenRespuesta = 'human';
    var autoOpenedOnce = false;
    var chatEventSource = null;
    var chatHubLoadedTabs = {};

    window.kouxReloadMlPubs = function(rootEl, qVal, estVal) {
        var box = (rootEl && rootEl.parentElement) || document.getElementById('chat-hub-panel-ml-pubs');
        if (!box) return;
        var qClean = qVal || '';
        var estClean = estVal || 'all';
        var params = new URLSearchParams({ q: qClean, estado: estClean });
        fetch('/partials/channels/ml-publicaciones?' + params.toString(), { credentials: 'same-origin' })
            .then(function(r) { return r.text(); })
            .then(function(html) {
                box.innerHTML = html;
                if (!qClean && estClean === 'all' && window.__kouxChannelsCache) {
                    window.__kouxChannelsCache.mlHtml = html;
                    window.__kouxChannelsCache.ts = Date.now();
                }
            })
            .catch(function() { box.innerHTML = '<div class="p-6 text-center text-xs text-rose-500">Error cargando publicaciones ML.</div>'; });
    };

    window.kouxReloadWooPubs = function(rootEl, qVal, estVal) {
        var box = (rootEl && rootEl.parentElement) || document.getElementById('chat-hub-panel-woo-pubs');
        if (!box) return;
        var qClean = qVal || '';
        var estClean = estVal || 'all';
        var params = new URLSearchParams({ q: qClean, estado: estClean });
        fetch('/partials/channels/woo-publicaciones?' + params.toString(), { credentials: 'same-origin' })
            .then(function(r) { return r.text(); })
            .then(function(html) {
                box.innerHTML = html;
                if (!qClean && estClean === 'all' && window.__kouxChannelsCache) {
                    window.__kouxChannelsCache.wooHtml = html;
                    window.__kouxChannelsCache.ts = Date.now();
                }
            })
            .catch(function() { box.innerHTML = '<div class="p-6 text-center text-xs text-rose-500">Error cargando publicaciones WooCommerce.</div>'; });
    };

    window.switchChatHubTab = function(tabKey) {
        document.querySelectorAll('.chat-hub-panel').forEach(function(p) {
            p.classList.toggle('hidden', p.id !== ('chat-hub-panel-' + tabKey));
        });
        var mBar = document.getElementById('mobile-non-bandeja-bar');
        var mTitle = document.getElementById('mobile-non-bandeja-title');
        if (mBar) {
            var titles = { 'meta-pubs': 'Meta Publicaciones', 'meta-ads': 'Meta Ads', 'ml-pubs': 'Publicaciones ML', 'woo-pubs': 'WordPress / Woo' };
            mBar.classList.toggle('hidden', tabKey === 'bandeja');
            mBar.classList.toggle('flex', tabKey !== 'bandeja');
            if (mTitle) mTitle.textContent = titles[tabKey] || '';
        }
        document.querySelectorAll('.chat-hub-tab-btn').forEach(function(btn) {
            var isAct = btn.getAttribute('data-hub-tab') === tabKey;
            if (isAct) {
                btn.className = 'chat-hub-tab-btn px-3.5 py-2 rounded-xl text-xs font-bold transition whitespace-nowrap inline-flex items-center gap-1.5 bg-indigo-600 text-white shadow-sm cursor-pointer';
            } else {
                btn.className = 'chat-hub-tab-btn px-3.5 py-2 rounded-xl text-xs font-semibold transition whitespace-nowrap inline-flex items-center gap-1.5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer';
            }
        });
        if (tabKey !== 'bandeja' && !chatHubLoadedTabs[tabKey]) {
            var panel = document.getElementById('chat-hub-panel-' + tabKey);
            var url = panel && panel.getAttribute('data-lazy-url');
            if (panel && url) {
                // Si es ML o Woo y ya está precargado en memoria global, mostrar en 0ms sin spinner
                var cache = window.__kouxChannelsCache;
                var instantHtml = cache && (tabKey === 'ml-pubs' ? cache.mlHtml : (tabKey === 'woo-pubs' ? cache.wooHtml : null));
                if (instantHtml) {
                    panel.innerHTML = instantHtml;
                    chatHubLoadedTabs[tabKey] = true;
                    return;
                }
                panel.innerHTML = '<div class="koux-card p-8 text-center text-xs text-slate-500"><i class="fas fa-spinner fa-spin text-indigo-500 text-lg mb-2"></i><div>Cargando…</div></div>';
                var loader = (window.kouxFetchChannelPartial && (tabKey === 'ml-pubs' || tabKey === 'woo-pubs'))
                    ? window.kouxFetchChannelPartial(tabKey, url, false)
                    : fetch(url, { credentials: 'same-origin' }).then(function(r) { return r.ok ? r.text() : Promise.reject(r.status); });
                loader
                    .then(function(html) {
                        panel.innerHTML = html;
                        chatHubLoadedTabs[tabKey] = true;
                    })
                    .catch(function() {
                        panel.innerHTML = '<div class="koux-card p-6 text-center text-xs text-rose-500">No se pudo cargar este panel.</div>';
                    });
            }
        }
    };
    var debounceTimer = null;

    function getKouxCsrfToken() {
        var m = document.cookie.match(/(?:^|;\s*)koux_csrf=([^;]+)/);
        if (m && m[1]) return decodeURIComponent(m[1]);
        return document.querySelector('input[name=csrfmiddlewaretoken]')?.value || '';
    }
    var csrfToken = getKouxCsrfToken();

    kouxReady(() => {
        if (window._chatPollingInterval) {
            clearInterval(window._chatPollingInterval);
            window._chatPollingInterval = null;
        }
        // Inicializar toggle Auto-visto (apagado por defecto)
        var chkAutoVisto = document.getElementById('toggle-auto-visto');
        if (chkAutoVisto) {
            chkAutoVisto.checked = isAutoVistoEnabled();
        }
        // Renderizado instantáneo (0ms) desde caché en memoria al re-entrar por hx-boost
        const cache = window.__kouxChatCache;
        if (cache && Array.isArray(cache.convs) && cache.convs.length > 0) {
            if (cache.filtro) { filtroActual = cache.filtro; actualizarBotonesFiltro(); }
            if (cache.canal) { canalActual = cache.canal; actualizarChipsCanal(); }
            if (cache.counts) {
                const elD = document.getElementById('badge-count-default');
                const elT = document.getElementById('badge-count-todos');
                const elN = document.getElementById('badge-count-no_leidos');
                const elE = document.getElementById('badge-count-en_curso');
                if (elD) elD.textContent = cache.counts.default || 0;
                if (elT) elT.textContent = `(${cache.counts.todos || 0})`;
                if (elN) elN.textContent = `(${cache.counts.no_leidos || 0})`;
                if (elE) elE.textContent = `(${cache.counts.en_curso || 0})`;
            }
            renderConversaciones(cache.convs);
            const isMobileView = window.innerWidth < 768;
            if (isMobileView) {
                autoOpenedOnce = true;
                volverAListaMobile();
                cargarConversaciones(true, false);
            } else if (cache.activeId) {
                autoOpenedOnce = true;
                seleccionarConversacion(cache.activeId);
                cargarConversaciones(true, false);
            } else {
                cargarConversaciones(true, true);
            }
        } else {
            const isMobileView = window.innerWidth < 768;
            cargarConversaciones(false, !isMobileView);
        }
        iniciarChatSSE();
    });

    function iniciarChatSSE() {
        if (chatEventSource) {
            try { chatEventSource.close(); } catch (e) {}
        }
        if (typeof EventSource === 'undefined') return;
        chatEventSource = new EventSource('/chat/api/stream');
        chatEventSource.addEventListener('chat', (ev) => {
            try {
                const payload = JSON.parse(ev.data || '{}');
                cargarConversaciones(true, false);
                if (conversacionActivaId && (!payload.conversacion_id || payload.conversacion_id === conversacionActivaId)) {
                    cargarMensajes(conversacionActivaId, false, true);
                }
            } catch (e) {}
        });
    }

    // ── GESTIÓN DE FILTROS ──
    function setFiltro(nuevoFiltro) {
        filtroActual = nuevoFiltro;
        actualizarBotonesFiltro();
        cargarConversaciones();
    }

    function toggleFiltroDefault() {
        setFiltro(filtroActual === 'default' ? 'todos' : 'default');
    }

    function toggleMobileSearch() {
        const box = document.getElementById('mobile-search-box');
        const btn = document.getElementById('btn-mobile-search');
        const inp = document.getElementById('input-buscar-mobile');
        if (!box) return;
        const abriendo = box.classList.contains('hidden');
        if (abriendo) {
            box.classList.remove('hidden');
            if (btn) btn.classList.add('text-indigo-600', 'border-indigo-300');
            setTimeout(() => { if (inp) inp.focus(); }, 20);
        } else {
            closeMobileSearch();
        }
    }

    function closeMobileSearch() {
        const box = document.getElementById('mobile-search-box');
        const btn = document.getElementById('btn-mobile-search');
        const inp = document.getElementById('input-buscar-mobile');
        const desk = document.getElementById('input-buscar');
        if (box) box.classList.add('hidden');
        if (btn) btn.classList.remove('text-indigo-600', 'border-indigo-300');
        if ((inp && inp.value) || (desk && desk.value)) {
            if (inp) inp.value = '';
            if (desk) desk.value = '';
            busquedaActual = '';
            cargarConversaciones();
        }
    }

    function syncAndDebounceBuscar(val) {
        const desk = document.getElementById('input-buscar');
        const mob = document.getElementById('input-buscar-mobile');
        if (desk && desk.value !== val) desk.value = val;
        if (mob && mob.value !== val) mob.value = val;
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            busquedaActual = String(val || '').trim();
            cargarConversaciones();
        }, 300);
    }

    function setCanal(nuevoCanal) {
        canalActual = (canalActual === nuevoCanal) ? '' : nuevoCanal;
        actualizarChipsCanal();
        cargarConversaciones();
    }

    function setTipo(nuevoTipo) {
        tipoActual = (tipoActual === nuevoTipo) ? '' : nuevoTipo;
        actualizarChipsTipo();
        cargarConversaciones();
    }

    function actualizarChipsTipo() {
        ['mensajes', 'comentarios'].forEach(t => {
            const btn = document.getElementById(`chip-tipo-${t}`);
            if (!btn) return;
            if (t === tipoActual) {
                btn.className = 'px-1.5 py-1 rounded-lg text-[11px] font-bold transition truncate bg-indigo-600 text-white shadow-sm cursor-pointer';
            } else {
                btn.className = 'px-1.5 py-1 rounded-lg text-[11px] font-semibold transition truncate text-slate-600 dark:text-slate-300 hover:bg-white/70 dark:hover:bg-slate-700 cursor-pointer';
            }
        });
    }

    function esConversacionComentario(c) {
        if (!c) return false;
        const nom = (c.nombre_contacto || '').toLowerCase();
        const ext = (c.identificador_externo || '').toLowerCase();
        return nom.includes('(comentario)') || nom.includes('comentario') || ext.includes('comment') || c.canal === 'ml_pregunta';
    }

    function actualizarBotonesFiltro() {
        ['default', 'todos', 'no_leidos', 'en_curso', 'cerrados'].forEach(f => {
            const btn = document.getElementById(`btn-filtro-${f}`);
            if (!btn) return;
            if (f === filtroActual) {
                btn.className = "px-3 py-1.5 text-xs font-bold rounded-xl transition flex items-center gap-1.5 bg-indigo-600 text-white shadow-sm ring-2 ring-indigo-500/20";
            } else {
                btn.className = "px-3 py-1.5 text-xs font-semibold rounded-xl transition text-slate-600 dark:text-slate-300 hover:bg-slate-200/70 border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900";
            }
        });
    }

    function actualizarChipsCanal() {
        ['whatsapp', 'instagram', 'facebook', 'ml_pregunta', 'ml_orden', 'ml_reclamo'].forEach(c => {
            const btn = document.getElementById(`chip-canal-${c}`);
            if (!btn) return;
            if (c === canalActual) {
                btn.classList.add('bg-slate-900', 'text-white', 'border-slate-900');
                btn.classList.remove('bg-white');
            } else {
                btn.classList.remove('bg-slate-900', 'text-white', 'border-slate-900');
                btn.classList.add('bg-white');
            }
        });
    }

    function debounceBuscar() {
        const desk = document.getElementById('input-buscar');
        const mob = document.getElementById('input-buscar-mobile');
        const val = (desk && desk.value) || (mob && mob.value) || '';
        syncAndDebounceBuscar(val);
    }

    // ── CARGAR CONVERSACIONES (API incremental + apertura automática) ──
    async function cargarConversaciones(silencioso = false, permitirAutoOpen = false) {
        const container = document.getElementById('lista-conversaciones');
        if (!container) return;
        if (!silencioso && !container.children.length) {
            container.innerHTML = `
                <div class="p-8 text-center text-slate-400 dark:text-slate-500 text-xs">
                    <i class="fas fa-spinner fa-spin text-xl text-indigo-500 mb-2"></i>
                    <p>Cargando conversaciones...</p>
                </div>`;
        }

        try {
            const params = new URLSearchParams({
                filtro: filtroActual,
                canal: canalActual,
                q: busquedaActual,
                limit: tipoActual ? '200' : '50',
            });

            const resp = await fetch(`/chat/api/conversaciones/?${params.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const data = await resp.json();
            if (!data.ok) return;

            if (typeof data.chat_prioritize_ml === 'boolean') {
                var chkMl = document.getElementById('toggle-prioritize-ml');
                if (chkMl) chkMl.checked = data.chat_prioritize_ml;
            }

            if (data.counts) {
                document.getElementById('badge-count-default').textContent = data.counts.default || 0;
                document.getElementById('badge-count-todos').textContent = `(${data.counts.todos || 0})`;
                document.getElementById('badge-count-no_leidos').textContent = `(${data.counts.no_leidos || 0})`;
                document.getElementById('badge-count-en_curso').textContent = `(${data.counts.en_curso || 0})`;
            }

            // Si entramos en 'default' y está vacío pero existen conversaciones en 'todos', cambiar automáticamente
            if (permitirAutoOpen && !autoOpenedOnce && filtroActual === 'default' && (!data.conversaciones || data.conversaciones.length === 0) && data.counts && data.counts.todos > 0) {
                filtroActual = 'todos';
                actualizarBotonesFiltro();
                return cargarConversaciones(false, true);
            }

            nextBeforeId = data.next_before_id || null;
            window.__kouxChatCache = window.__kouxChatCache || {};
            window.__kouxChatCache.convs = data.conversaciones || [];
            window.__kouxChatCache.counts = data.counts || null;
            window.__kouxChatCache.filtro = filtroActual;
            window.__kouxChatCache.canal = canalActual;
            renderConversaciones(data.conversaciones);

            // Apertura automática solo en desktop (en móvil siempre mostrar la lista al entrar)
            const urlConv = parseInt(new URLSearchParams(window.location.search).get('conv') || '0', 10);
            if (permitirAutoOpen && !autoOpenedOnce && data.conversaciones && data.conversaciones.length > 0 && (window.innerWidth >= 768 || urlConv > 0)) {
                autoOpenedOnce = true;
                const savedConv = parseInt(localStorage.getItem('koux_last_chat_id') || '0', 10);
                let target = data.conversaciones.find(c => c.id === urlConv)
                    || data.conversaciones.find(c => c.no_leido)
                    || data.conversaciones.find(c => c.id === savedConv)
                    || data.conversaciones[0];
                if (target) {
                    seleccionarConversacion(target.id);
                }
            }
        } catch (e) {
            console.error("Error cargando conversaciones:", e);
        }
    }

    function renderConversaciones(conversaciones) {
        const container = document.getElementById('lista-conversaciones');
        let lista = Array.isArray(conversaciones) ? conversaciones : [];
        if (window.innerWidth >= 768) {
            if (tipoActual === 'comentarios') {
                lista = lista.filter(esConversacionComentario);
            } else if (tipoActual === 'mensajes') {
                lista = lista.filter(c => !esConversacionComentario(c));
            }
        }
        conversaciones = lista;
        if (!conversaciones || conversaciones.length === 0) {
            let mensajeVacio = "No hay conversaciones que coincidan con los filtros.";
            if (filtroActual === 'default') {
                mensajeVacio = "¡Todo al día! No tienes mensajes sin leer ni marcados como en curso.";
            }
            container.innerHTML = `
                <div class="p-8 text-center text-slate-400 dark:text-slate-500 text-xs flex flex-col items-center">
                    <i class="fas fa-check-circle text-3xl text-emerald-400 mb-2"></i>
                    <p class="font-medium text-slate-600 dark:text-slate-300">${mensajeVacio}</p>
                    ${filtroActual === 'default' ? '<button onclick="setFiltro(\'todos\')" class="mt-3 px-3 py-1 bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 text-slate-700 dark:text-slate-200 font-bold rounded-lg">Ver todas las conversaciones</button>' : ''}
                </div>`;
            return;
        }

        container.innerHTML = conversaciones.map(c => {
            const esActiva = (c.id === conversacionActivaId);
            const canalColor = getCanalColor(c.canal);
            const canalIcon = getCanalIcon(c.canal);
            const esReclamo = (c.canal === 'ml_reclamo');
            const esMl = (c.canal === 'ml_pregunta' || c.canal === 'ml_orden' || c.canal === 'ml_reclamo');
            const canalRgb = canalColor.rgb || '100,116,139';
            const canalHex = canalColor.hex || '#64748b';
            const rowStyle = esReclamo
                ? (esActiva
                    ? `border-left: 4px solid #eab308; box-shadow: inset 2px 0 0 #e11d48; background: linear-gradient(90deg, rgba(225,29,72, 0.22) 0%, rgba(234,179,8, 0.10) 55%, rgba(225,29,72, 0.03) 100%);`
                    : `border-left: 4px solid #eab308; box-shadow: inset 2px 0 0 #e11d48; background: linear-gradient(90deg, rgba(225,29,72, 0.09) 0%, rgba(234,179,8, 0.03) 45%, transparent 100%);`)
                : (esActiva
                    ? `border-left: 4px solid ${canalHex}; background: linear-gradient(90deg, rgba(${canalRgb}, 0.24) 0%, rgba(${canalRgb}, 0.10) 55%, rgba(${canalRgb}, 0.03) 100%);`
                    : `border-left: 4px solid ${canalHex}; background: linear-gradient(90deg, rgba(${canalRgb}, 0.10) 0%, rgba(${canalRgb}, 0.025) 45%, transparent 100%);`);
            const rowCls = esActiva ? 'shadow-inner' : '';

            const displayNombre = esMl
                ? (c.ml_buyer_name || c.cliente_nombre || c.nombre_contacto || 'Comprador ML')
                : (c.nombre_contacto || 'Contacto');
            const mlNick = (esMl && c.ml_buyer_nickname) ? `@${c.ml_buyer_nickname}` : '';
            const pubTitle = esMl ? (c.ml_item_title || '') : '';

            // Avatar: para ml_reclamo mostrar foto de la campera/publicación si existe, si no Squircle rojo limpio con "R"
            let avatarHtml = '';
            const mlImg = c.ml_item_image || '';
            if (esReclamo) {
                if (mlImg) {
                    avatarHtml = `
                        <div class="relative shrink-0">
                            <img src="${escapeHtml(mlImg)}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                 onerror="this.style.display='none';this.nextElementSibling.style.display='flex';"
                                 class="w-9 h-9 rounded-xl object-cover border border-rose-300 bg-slate-200 dark:bg-slate-700 shadow-xs">
                            <div style="display:none" class="w-9 h-9 rounded-xl bg-rose-600 text-white items-center justify-center font-black text-sm shadow-xs shrink-0">
                                R
                            </div>
                        </div>`;
                } else {
                    avatarHtml = `
                        <div class="w-9 h-9 rounded-xl bg-rose-600 text-white flex items-center justify-center font-black text-sm shadow-xs shrink-0">
                            R
                        </div>`;
                }
            } else {
                avatarHtml = `
                    <div class="relative shrink-0">
                        ${c.avatar_url
                            ? `<img src="${escapeHtml(c.avatar_url)}" alt="" loading="lazy" referrerpolicy="no-referrer"
                                    onerror="this.style.display='none';this.nextElementSibling.style.display='flex';"
                                    class="w-9 h-9 rounded-xl object-cover bg-slate-200 dark:bg-slate-700">
                               <div style="display:none" class="w-9 h-9 rounded-xl items-center justify-center font-bold text-white text-xs ${canalColor.bg}">
                                    ${(displayNombre || 'U')[0].toUpperCase()}
                               </div>`
                            : `<div class="w-9 h-9 rounded-xl flex items-center justify-center font-bold text-white text-xs ${canalColor.bg}">
                                    ${(displayNombre || 'U')[0].toUpperCase()}
                               </div>`
                        }
                    </div>`;
            }

            const line2Text = (pubTitle && !c.ultimo_mensaje_texto)
                ? pubTitle
                : (pubTitle ? `${pubTitle} — ${c.ultimo_mensaje_texto}` : (c.ultimo_mensaje_texto || 'Sin mensajes'));

            return `
                <div onclick="seleccionarConversacion(${c.id})"
                     style="${rowStyle}"
                     class="px-3 py-2 flex items-center gap-2.5 cursor-pointer transition relative hover:brightness-[0.97] dark:hover:brightness-110 ${rowCls}">
                    
                    <!-- Avatar -->
                    <div class="shrink-0">${avatarHtml}</div>

                    <!-- Datos del chat (2 renglones compactos) -->
                    <div class="flex-1 min-w-0">
                        <!-- Renglón 1: Nombre + badge n + hora -->
                        <div class="flex items-center justify-between gap-1.5 leading-tight">
                            <div class="min-w-0 flex items-baseline gap-1">
                                <h4 class="text-xs font-bold truncate ${c.no_leido ? 'text-slate-900 dark:text-slate-100 font-black' : 'text-slate-700 dark:text-slate-200'}">
                                    ${escapeHtml(displayNombre)}
                                </h4>
                                ${mlNick ? `<span class="text-[10px] text-slate-400 dark:text-slate-500 truncate shrink-0 max-w-[85px]">${escapeHtml(mlNick)}</span>` : ''}
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                ${c.pedido_id ? `<span class="px-1 py-0.2 rounded bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800 text-[9px] font-bold">#${c.pedido_id}</span>` : ''}
                                ${c.no_leido ? `<span class="min-w-[16px] h-4 px-1 rounded-full text-[9px] font-black bg-blue-600 text-white inline-flex items-center justify-center leading-none">${(c.cantidad_no_leidos || 1)}</span>` : ''}
                                <span class="text-[10px] text-slate-400 dark:text-slate-500">${c.fecha_ultimo_mensaje}</span>
                            </div>
                        </div>

                        <!-- Renglón 2: Último mensaje + acciones rápidas -->
                        <div class="flex items-center justify-between gap-1.5 mt-0.5 leading-tight">
                            <p class="flex-1 min-w-0 text-[11px] truncate ${c.no_leido ? 'text-slate-800 dark:text-slate-100 font-semibold' : 'text-slate-500 dark:text-slate-400'}">
                                ${c.marcado_en_curso ? '<i class="fas fa-star text-[9px] text-amber-500 mr-1"></i>' : ''}${escapeHtml(line2Text)}
                            </p>
                            <div class="flex items-center gap-0.5 shrink-0">
                                <button type="button" onclick="event.stopPropagation(); marcarConversacionVista(${c.id}, true)"
                                        data-visto-btn="${c.id}"
                                        title="${c.no_leido ? 'Marcar como visto' : 'Visto (click para marcar no leído)'}"
                                        class="text-[10px] px-1 py-0.5 rounded transition cursor-pointer ${c.no_leido ? 'text-blue-600 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-950/40' : 'text-sky-500/70 hover:text-sky-600 hover:bg-slate-100 dark:hover:bg-slate-800'}">
                                    <i class="fas fa-check-double"></i>
                                </button>
                                <button type="button" onclick="event.stopPropagation(); toggleEnCursoItem(${c.id})"
                                        title="${c.marcado_en_curso ? 'Quitar marca En Curso' : 'Marcar En Curso'}"
                                        class="text-[11px] px-1 py-0.5 transition cursor-pointer ${c.marcado_en_curso ? 'text-amber-500 hover:text-amber-600' : 'text-slate-300 dark:text-slate-600 hover:text-amber-400'}">
                                    <i class="${c.marcado_en_curso ? 'fas fa-star' : 'far fa-star'}"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>`;
        }).join('');
    }

    function isAutoVistoEnabled() {
        try { return localStorage.getItem('koux_chat_auto_visto') === '1'; } catch (e) { return false; }
    }

    function toggleAutoVisto(checked) {
        try { localStorage.setItem('koux_chat_auto_visto', checked ? '1' : '0'); } catch (e) {}
    }

    async function togglePrioritizeMl(checked) {
        try {
            var resp = await fetch('/chat/api/prioritize-ml/', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRFToken': getKouxCsrfToken() },
                body: JSON.stringify({ enabled: !!checked }),
            });
            var data = await resp.json();
            if (data && data.ok) {
                if (window.__kouxChatCache) window.__kouxChatCache.convs = [];
                cargarConversaciones(false, false);
            }
        } catch (e) { console.error(e); }
    }

    function actualizarBotonVistoComposer(noLeido) {
        var btn = document.getElementById('btn-marcar-visto-composer');
        if (!btn) return;
        if (noLeido) {
            btn.className = 'p-2.5 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold transition shadow-sm shrink-0 flex items-center justify-center cursor-pointer';
            btn.title = 'Marcar conversación como vista (tiene mensajes sin leer)';
        } else {
            btn.className = 'p-2.5 rounded-xl bg-sky-50 dark:bg-sky-950/40 border border-sky-200 dark:border-sky-800 text-sky-600 dark:text-sky-400 font-bold transition shadow-sm shrink-0 flex items-center justify-center cursor-pointer';
            btn.title = 'Conversación vista (click para marcar no leída)';
        }
    }

    function refreshSidebarChatBadges() {
        try {
            if (window.htmx) {
                window.htmx.ajax('GET', '/chat/unread-badge', { target: '#chat-unread-badge', swap: 'innerHTML' });
            } else {
                var el = document.getElementById('chat-unread-badge');
                if (el) {
                    fetch('/chat/unread-badge', { credentials: 'same-origin' })
                        .then(function(r) { return r.ok ? r.text() : ''; })
                        .then(function(html) { el.innerHTML = html; })
                        .catch(function() {});
                }
            }
        } catch (e) {}
    }

    async function marcarConversacionVista(id, toggle) {
        try {
            var q = toggle ? '?toggle=1' : '';
            var resp = await fetch(`/chat/api/conversaciones/${id}/marcar-visto/${q}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRFToken': getKouxCsrfToken() },
            });
            if (!resp.ok) {
                var errTxt = await resp.text().catch(function() { return ''; });
                console.error('Error marcar-visto HTTP', resp.status, errTxt);
                alert('Error al marcar como visto (HTTP ' + resp.status + '): ' + errTxt.slice(0, 120));
                return;
            }
            var data = await resp.json();
            if (!data.ok) return;
            if (window.__kouxChatCache && Array.isArray(window.__kouxChatCache.convs)) {
                window.__kouxChatCache.convs.forEach(function(c) {
                    if (c.id === id) {
                        c.no_leido = !!data.no_leido;
                        c.cantidad_no_leidos = data.no_leido ? 1 : 0;
                    }
                });
                renderConversaciones(window.__kouxChatCache.convs);
            }
            if (conversacionActivaId === id) {
                actualizarBotonVistoComposer(!!data.no_leido);
                if (conversacionActivaData && conversacionActivaData.conversacion) {
                    conversacionActivaData.conversacion.no_leido = !!data.no_leido;
                }
            }
            await cargarConversaciones(true, false);
            refreshSidebarChatBadges();
            if (window.kouxChatHeads && window.kouxChatHeads.refresh) {
                window.kouxChatHeads.refresh();
            }
        } catch (e) { console.error('Error marcarConversacionVista:', e); }
    }

    async function marcarConversacionActivaVista() {
        if (!conversacionActivaId) return;
        await marcarConversacionVista(conversacionActivaId, true);
    }

    // ── SELECCIONAR Y CARGAR MENSAJES DE UNA CONVERSACIÓN ──
    async function seleccionarConversacion(id) {
        conversacionActivaId = id;
        window.__kouxChatCache = window.__kouxChatCache || {};
        window.__kouxChatCache.activeId = id;
        lastMessageId = 0;
        currentOrigenRespuesta = 'human';
        try { localStorage.setItem('koux_last_chat_id', String(id)); } catch (e) {}

        // Master-detail en móvil: ocultar lista y abrir conversación con caja de respuesta
        const paneLista = document.getElementById('pane-conversaciones');
        const paneChat = document.getElementById('pane-chat');
        if (paneLista && paneChat) {
            paneLista.classList.add('hidden', 'md:flex');
            paneChat.classList.remove('hidden');
            paneChat.classList.add('flex');
        }
        // Historial del navegador en móvil para que el botón "Atrás" vuelva a la lista de chats
        if (window.innerWidth < 768) {
            try {
                if (!history.state || history.state.kouxChatMobileOpen !== id) {
                    history.pushState({ kouxChatMobileOpen: id }, '', `${window.location.pathname}${window.location.search}#chat-${id}`);
                }
            } catch (e) {}
        }

        document.getElementById('chat-empty-state').classList.add('hidden');
        document.getElementById('chat-active-container').classList.remove('hidden');

        cargarConversaciones(true, false);
        await cargarMensajes(id, isAutoVistoEnabled(), false, 0, true);
    }

    async function cargarMensajes(id, marcarLeido = false, diferencial = false, pedidoOverride = 0, forceScrollBottom = false) {
        try {
            const since = (diferencial && lastMessageId > 0) ? `&since_id=${lastMessageId}` : '';
            const pedParam = pedidoOverride > 0 ? `&pedido_id=${pedidoOverride}` : '';
            const resp = await fetch(`/chat/api/conversaciones/${id}/mensajes/?marcar_leido=${marcarLeido ? '1' : '0'}${since}${pedParam}`);
            const data = await resp.json();
            if (!data.ok) return;

            if (typeof data.chat_prioritize_ml === 'boolean') {
                var chkMl = document.getElementById('toggle-prioritize-ml');
                if (chkMl) chkMl.checked = data.chat_prioritize_ml;
            }

            conversacionActivaData = data;
            actualizarHeaderChat(data.conversacion, data.ml_info);
            renderOrderTimeline(data.order_timeline);
            actualizarBotonVistoComposer(!!(data.conversacion && data.conversacion.no_leido));
            if (diferencial && data.differential) {
                if (data.mensajes && data.mensajes.length > 0) {
                    appendMensajes(data.mensajes);
                }
            } else {
                renderMensajes(data.mensajes, forceScrollBottom);
            }
            if (data.mensajes && data.mensajes.length > 0) {
                lastMessageId = Math.max(lastMessageId, ...data.mensajes.map(m => m.id || 0));
            }
            actualizarPanelContexto(data.cliente, data.conversacion);
        } catch (e) {
            console.error("Error cargando mensajes:", e);
        }
    }

    async function toggleAutoReplyActivo() {
        if (!conversacionActivaId) return;
        const resp = await fetch(`/chat/api/conversaciones/${conversacionActivaId}/toggle-auto-reply/`, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRFToken': getKouxCsrfToken() } });
        const data = await resp.json();
        if (data.ok) {
            await cargarMensajes(conversacionActivaId, false, false);
        }
    }

    async function sugerirRespuestaMCP() {
        if (!conversacionActivaId) return;
        const resp = await fetch(`/chat/api/conversaciones/${conversacionActivaId}/sugerir-respuesta/`, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRFToken': getKouxCsrfToken() } });
        const data = await resp.json();
        if (data.ok && data.suggestion && data.suggestion.suggested_text) {
            const input = document.getElementById('chat-input-texto');
            input.value = data.suggestion.suggested_text;
            currentOrigenRespuesta = 'suggested';
            input.focus();
        }
    }

    function actualizarHeaderChat(c, mlInfo) {
        const esMl = (c.canal === 'ml_pregunta' || c.canal === 'ml_orden' || c.canal === 'ml_reclamo' || c.canal === 'mercadolibre');
        const esReclamo = (c.canal === 'ml_reclamo');
        const cachedAv = (window.__kouxChatCache && window.__kouxChatCache.convs || []).find(x => x.id === c.id);

        // Titular: para ML mostrar "Nombre Comprador - @usuario - #pedido_id" (sin repetir datos)
        let titleTxt = c.nombre_contacto || '';
        let subtitleTxt = `${c.canal_display} • ${c.contacto_identificador || c.identificador_externo}`;
        if (esMl && mlInfo) {
            const parts = [];
            const rawBuyer = (mlInfo.cliente_nombre || '').trim();
            if (rawBuyer) parts.push(rawBuyer);
            const rawNick = (mlInfo.buyer_nickname || '').trim();
            if (rawNick && rawNick.toLowerCase() !== rawBuyer.toLowerCase()) {
                parts.push(rawNick.startsWith('@') ? rawNick : `@${rawNick}`);
            }
            const pid = mlInfo.pedido_id || c.pedido_id;
            if (pid) parts.push(`#${pid}`);
            if (parts.length > 0) {
                titleTxt = parts.join(' - ');
            }
            const subParts = [];
            if (mlInfo.modelo_nombre) {
                const det = [mlInfo.color, mlInfo.talle].filter(Boolean).join(' · ');
                subParts.push(`${mlInfo.modelo_nombre}${det ? ' (' + det + ')' : ''}`);
            } else if (mlInfo.item_title) {
                subParts.push(mlInfo.item_title);
            }
            if (mlInfo.ml_order_id) {
                subParts.push(`Orden #${mlInfo.ml_order_id}`);
            } else if (c.contacto_identificador) {
                subParts.push(c.contacto_identificador);
            }
            subtitleTxt = subParts.length > 0 ? subParts.join(' • ') : c.canal_display;
        }
        document.getElementById('chat-header-title').textContent = titleTxt;
        document.getElementById('chat-header-subtitle').textContent = subtitleTxt;

        const avEl = document.getElementById('chat-header-avatar');
        const hdrAvUrl = (mlInfo && mlInfo.imagen_url) || c.avatar_url || (cachedAv && (cachedAv.ml_item_image || cachedAv.avatar_url)) || '';
        const hdrLetter = esReclamo ? 'R' : ((titleTxt || 'U')[0].toUpperCase());
        const avShape = 'rounded-xl';
        const avBg = esReclamo ? 'bg-rose-600' : 'bg-indigo-600';
        if (hdrAvUrl) {
            avEl.className = `w-10 h-10 ${avShape} flex items-center justify-center font-bold text-white text-sm ${avBg} shadow-sm overflow-hidden`;
            avEl.innerHTML = `<img src="${escapeHtml(hdrAvUrl)}" alt="" referrerpolicy="no-referrer" class="w-full h-full object-cover" onerror="this.remove();this.parentElement.textContent='${hdrLetter.replace(/'/g, '')}';">`;
        } else {
            avEl.className = `w-10 h-10 ${avShape} flex items-center justify-center font-bold text-white text-sm ${avBg} shadow-sm`;
            avEl.textContent = hdrLetter;
        }

        const canalColor = getCanalColor(c.canal);
        document.getElementById('chat-header-channel-badge').className = `absolute -bottom-1 -right-1 w-5 h-5 rounded-full flex items-center justify-center text-[10px] text-white ${canalColor.badge} border-2 border-white shadow-xs`;
        document.getElementById('chat-header-channel-badge').innerHTML = `<i class="${getCanalIcon(c.canal)}"></i>`;

        // Estado badge
        const badge = document.getElementById('chat-header-status-badge');
        if (c.estado === 'en_curso' || c.marcado_en_curso) {
            badge.className = "px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 dark:bg-amber-900/30 text-amber-800 dark:text-amber-300";
            badge.textContent = "En curso";
        } else if (c.estado === 'cerrado') {
            badge.className = "px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 dark:bg-emerald-900/30 text-emerald-800 dark:text-emerald-300";
            badge.textContent = "Cerrado / Resuelto";
        } else {
            badge.className = "px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 dark:bg-slate-800 text-slate-700";
            badge.textContent = "Abierto";
        }

        // Botón Estrella En Curso Header
        const starIcon = document.getElementById('icon-star-en-curso');
        const starLabel = document.getElementById('label-star-en-curso');
        const starBtn = document.getElementById('btn-toggle-en-curso');
        if (c.marcado_en_curso) {
            starIcon.className = "fas fa-star text-amber-500";
            starLabel.textContent = "En Curso";
            starBtn.className = "px-3 py-1.5 rounded-xl border text-xs font-bold transition flex items-center gap-1.5 bg-amber-50 dark:bg-amber-950/40 border-amber-300 text-amber-800 dark:text-amber-300";
        } else {
            starIcon.className = "far fa-star text-slate-400 dark:text-slate-500";
            starLabel.textContent = "Marcar En Curso";
            starBtn.className = "px-3 py-1.5 rounded-xl border text-xs font-bold transition flex items-center gap-1.5 bg-white dark:bg-slate-900 border-slate-200 text-slate-700 dark:text-slate-200 hover:border-amber-400";
        }

        // Helper inferior de canal + botones MCP / Auto-Reply
        const autoTag = c.auto_reply_enabled
            ? `<button type="button" onclick="toggleAutoReplyActivo()" class="ml-2 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700">🤖 Auto-Reply ON</button>`
            : `<button type="button" onclick="toggleAutoReplyActivo()" class="ml-2 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-100 dark:bg-slate-800 text-slate-500">🤖 Auto-Reply OFF</button>`;
        const sugBtn = `<button type="button" onclick="sugerirRespuestaMCP()" class="ml-1.5 px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100">✨ Sugerir (MCP)</button>`;
        document.getElementById('chat-canal-helper').innerHTML = `<i class="${getCanalIcon(c.canal)} mr-1"></i> Respondiendo por <b>${c.canal_display}</b>${autoTag}${sugBtn}`;

        // Banner contextual compacto de Mercado Libre (solo publicación + envío + link, sin repetir cliente/reclamo/fecha ya visibles)
        const banner = document.getElementById('chat-ml-banner');
        if (mlInfo) {
            const chips = [];
            if (mlInfo.modelo_nombre) {
                const det = [mlInfo.color, mlInfo.talle].filter(Boolean).join(' · ');
                chips.push(`<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-white/80 dark:bg-slate-800 border border-amber-200 dark:border-amber-800 font-bold"><i class="fas fa-tshirt text-indigo-500 text-[10px]"></i> ${escapeHtml(mlInfo.modelo_nombre)}${det ? ' (' + escapeHtml(det) + ')' : ''}</span>`);
            } else if (mlInfo.item_title) {
                chips.push(`<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-white/80 dark:bg-slate-800 border border-amber-200 dark:border-amber-800 font-semibold">${escapeHtml(mlInfo.item_title)}</span>`);
            } else if (mlInfo.ml_item_id) {
                chips.push(`<span class="text-[11px] font-mono text-amber-800 dark:text-amber-200">Publicación ${escapeHtml(mlInfo.ml_item_id)}</span>`);
            }
            if (mlInfo.ml_claim_id && mlInfo.claim_status) {
                chips.push(`<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-700 dark:text-rose-300 font-bold text-[10px]"><i class="fas fa-exclamation-triangle text-[9px]"></i> Reclamo #${escapeHtml(mlInfo.ml_claim_id)} · ${escapeHtml(mlInfo.claim_status)}</span>`);
            }
            if (mlInfo.fecha_envio || mlInfo.estado_envio) {
                const envTxt = [mlInfo.estado_envio || '', mlInfo.tracking ? ('#' + mlInfo.tracking) : ''].filter(Boolean).join(' · ');
                if (envTxt) {
                    chips.push(`<span class="inline-flex items-center gap-1 text-[11px]"><i class="fas fa-truck text-amber-600 text-[10px]"></i> ${escapeHtml(envTxt)}</span>`);
                }
            }
            const imgHtml = mlInfo.imagen_url ? `<img src="${escapeHtml(mlInfo.imagen_url)}" class="w-8 h-8 rounded-lg object-cover border border-amber-300 shrink-0 mr-1" alt="">` : '';
            document.getElementById('chat-ml-banner-text').innerHTML = `<div class="flex items-center flex-wrap gap-1.5">${imgHtml}${chips.join('') || '<span class="italic text-amber-700/80">Publicación pendiente de vincular (usá Backfill ML)</span>'}</div>`;
            const linkEl = document.getElementById('chat-ml-banner-link');
            if (mlInfo.pedido_id) {
                linkEl.href = `/pedidos/${mlInfo.pedido_id}`;
                linkEl.innerHTML = `<i class="fas fa-external-link-alt text-[10px] mr-1"></i>Pedido #${mlInfo.pedido_id}`;
            } else {
                linkEl.href = '/ventas/importaciones/mercadolibre?vista=reclamos';
                linkEl.innerHTML = `Ver ML <i class="fas fa-external-link-alt text-[10px]"></i>`;
            }
            banner.classList.remove('hidden');
        } else {
            banner.classList.add('hidden');
        }
    }

    var timelineCollapsed = false;
    function toggleTimelineCollapse() {
        timelineCollapsed = !timelineCollapsed;
        const ev = document.getElementById('chat-timeline-events');
        const lbl = document.getElementById('label-toggle-timeline');
        if (ev) ev.classList.toggle('hidden', timelineCollapsed);
        if (lbl) lbl.textContent = timelineCollapsed ? 'Timeline' : 'Ocultar';
    }

    function seleccionarPedidoTimeline(pid) {
        if (!conversacionActivaId || !pid) return;
        cargarMensajes(conversacionActivaId, false, false, pid);
    }

    function renderOrderTimeline(tl) {
        const bar = document.getElementById('chat-order-timeline-bar');
        const ordersEl = document.getElementById('chat-timeline-orders');
        const eventsEl = document.getElementById('chat-timeline-events');
        if (!bar || !ordersEl || !eventsEl) return;

        if (!tl || ((!tl.ventas_relevantes || tl.ventas_relevantes.length === 0) && (!tl.eventos || tl.eventos.length === 0))) {
            bar.classList.add('hidden');
            return;
        }
        bar.classList.remove('hidden');

        // Fila superior: chips de ventas relevantes
        if (tl.ventas_relevantes && tl.ventas_relevantes.length > 0) {
            ordersEl.innerHTML = tl.ventas_relevantes.map(v => {
                const act = v.active;
                const prod = v.producto ? ` · ${escapeHtml(v.producto)}` : '';
                const cls = act
                    ? 'bg-indigo-600 text-white border-indigo-600 font-bold'
                    : 'bg-white dark:bg-slate-900 text-slate-700 dark:text-slate-200 border-slate-200 dark:border-slate-700 hover:border-indigo-400';
                return `<div class="inline-flex items-center gap-1 rounded-lg border px-2 py-0.5 shrink-0 ${cls}">
                    <button type="button" onclick="seleccionarPedidoTimeline(${v.id})" class="inline-flex items-center gap-1 cursor-pointer">
                        <span>#${v.id}${prod}</span>
                        <span class="opacity-80">$${v.monto}</span>
                        <span class="text-[9px] opacity-70">${escapeHtml(v.fecha || '')}</span>
                    </button>
                    <a href="/pedidos/${v.id}" title="Abrir pedido #${v.id}" class="ml-0.5 opacity-75 hover:opacity-100"><i class="fas fa-external-link-alt text-[9px]"></i></a>
                </div>`;
            }).join('');
        } else {
            ordersEl.innerHTML = '<span class="text-[10px] text-slate-400 italic">Sin pedido local vinculado aún</span>';
        }

        // Fila inferior: stepper horizontal de eventos
        const colorMap = {
            emerald: 'bg-emerald-100 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
            blue: 'bg-blue-100 dark:bg-blue-950/50 text-blue-700 dark:text-blue-300 border-blue-200 dark:border-blue-800',
            indigo: 'bg-indigo-100 dark:bg-indigo-950/50 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-800',
            sky: 'bg-sky-100 dark:bg-sky-950/50 text-sky-700 dark:text-sky-300 border-sky-200 dark:border-sky-800',
            amber: 'bg-amber-100 dark:bg-amber-950/50 text-amber-800 dark:text-amber-300 border-amber-200 dark:border-amber-800',
            rose: 'bg-rose-100 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-800',
        };
        if (tl.eventos && tl.eventos.length > 0) {
            eventsEl.innerHTML = tl.eventos.map((ev, idx) => {
                const cCls = colorMap[ev.color] || colorMap.indigo;
                const det = ev.detalle ? ` <span class="opacity-75 font-normal">${escapeHtml(ev.detalle)}</span>` : '';
                const arrow = idx > 0 ? '<i class="fas fa-chevron-right text-[8px] text-slate-300 dark:text-slate-600 shrink-0"></i>' : '';
                return `${arrow}<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border text-[10px] font-bold shrink-0 ${cCls}">
                    <i class="${escapeHtml(ev.icono || 'fas fa-circle')} text-[9px]"></i>
                    <span>${escapeHtml(ev.label)}</span>${det}
                    <span class="opacity-65 font-normal text-[9px]">${escapeHtml(ev.fecha || '')}</span>
                </span>`;
            }).join('');
            eventsEl.classList.toggle('hidden', timelineCollapsed);
        } else {
            eventsEl.innerHTML = '';
            eventsEl.classList.add('hidden');
        }
    }

    function renderMensajeHtml(m) {
        const esSaliente = (String(m.direccion || '').toLowerCase() === 'saliente');
        const txt = String(m.texto || '');
        // Mensajes automáticos de cabecera de reclamo ML: mostrar como nota compacta de sistema (sin burbuja redundante)
        if (!esSaliente && /^Reclamo #\d+\s*\([^)]+\)\s*[—-]\s*Estado:/i.test(txt.trim())) {
            return `
                <div class="flex justify-center my-1" data-msg-id="${m.id}">
                    <span class="px-3 py-1 rounded-full bg-slate-100 dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-[10px] text-slate-500 dark:text-slate-400">
                        <i class="fas fa-info-circle mr-1 text-rose-500"></i>${escapeHtml(txt)} · ${escapeHtml(m.fecha)}
                    </span>
                </div>`;
        }
        const origBadge = m.origen_respuesta === 'auto_replied'
            ? '<span class="ml-1 px-1.5 py-0.2 rounded bg-emerald-500/30 text-[8px] font-bold">🤖 AUTO</span>'
            : (m.origen_respuesta === 'suggested' ? '<span class="ml-1 px-1.5 py-0.2 rounded bg-amber-400/30 text-[8px] font-bold">✨ MCP</span>' : '');
        return `
            <div class="flex flex-col ${esSaliente ? 'items-end' : 'items-start'}" data-msg-id="${m.id}">
                <div class="max-w-[85%] md:max-w-[70%] rounded-2xl px-4 py-2.5 text-xs shadow-xs ${esSaliente ? 'bg-indigo-600 text-white rounded-br-xs' : 'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 text-slate-800 dark:text-slate-100 rounded-bl-xs'}">
                    ${!esSaliente && m.remitente_nombre ? `<div class="font-bold text-[10px] text-indigo-500 mb-0.5">${escapeHtml(m.remitente_nombre)}</div>` : ''}
                    <div class="whitespace-pre-wrap leading-relaxed">${escapeHtml(m.texto)}</div>
                    <div class="flex items-center justify-end gap-1 mt-1 text-[9px] ${esSaliente ? 'text-indigo-200' : 'text-slate-400 dark:text-slate-500'}">
                        ${origBadge}
                        <span>${m.fecha}</span>
                        ${esSaliente ? (m.estado_envio === 'error' || m.estado_envio === 'fallido' ? '<i class="fas fa-exclamation-triangle text-amber-300" title="' + escapeHtml(m.error_detalle || 'Error') + '"></i>' : '<i class="fas fa-check-double text-[8px]"></i>') : ''}
                    </div>
                </div>
            </div>`;
    }

    function appendMensajes(nuevos) {
        const container = document.getElementById('chat-messages-container');
        if (!container || !nuevos.length) return;
        const wasScrolledBottom = container.scrollHeight - container.scrollTop <= container.clientHeight + 100;
        nuevos.forEach(m => {
            if (!container.querySelector(`[data-msg-id="${m.id}"]`)) {
                container.insertAdjacentHTML('beforeend', renderMensajeHtml(m));
            }
        });
        if (wasScrolledBottom) container.scrollTop = container.scrollHeight;
    }

    function renderMensajes(mensajes, forceScrollBottom = false) {
        const container = document.getElementById('chat-messages-container');
        if (!mensajes || mensajes.length === 0) {
            container.innerHTML = `<div class="text-center text-xs text-slate-400 dark:text-slate-500 py-10">No hay mensajes anteriores en esta conversación.</div>`;
            return;
        }
        const wasScrolledBottom = container.scrollHeight - container.scrollTop <= container.clientHeight + 120;
        container.innerHTML = mensajes.map(renderMensajeHtml).join('');
        if (forceScrollBottom || wasScrolledBottom) {
            container.scrollTop = container.scrollHeight;
            requestAnimationFrame(() => { container.scrollTop = container.scrollHeight; });
        }
    }

    // ── ENVIAR MENSAJE ──
    async function enviarMensaje(e) {
        if (e) e.preventDefault();
        if (!conversacionActivaId) return;

        const input = document.getElementById('chat-input-texto');
        const texto = input.value.trim();
        if (!texto) return;

        const btn = document.getElementById('btn-enviar-msg');
        btn.disabled = true;
        btn.innerHTML = `<i class="fas fa-spinner fa-spin text-xs"></i>`;

        try {
            const formData = new FormData();
            formData.append('texto', texto);
            formData.append('origen_respuesta', currentOrigenRespuesta);
            formData.append('csrfmiddlewaretoken', csrfToken);

            const resp = await fetch(`/chat/api/conversaciones/${conversacionActivaId}/enviar/`, {
                method: 'POST',
                body: formData,
            });
            const data = await resp.json();

            if (data.ok) {
                input.value = '';
                currentOrigenRespuesta = 'human';
                await cargarMensajes(conversacionActivaId, false, true);
                cargarConversaciones(true, false);
            } else {
                alert(`Error al enviar: ${data.error || 'Ocurrió un error inesperado'}`);
            }
        } catch (err) {
            console.error("Error al enviar mensaje:", err);
            alert("Error de conexión al enviar el mensaje.");
        } finally {
            btn.disabled = false;
            btn.innerHTML = `<i class="fas fa-paper-plane text-xs"></i>`;
        }
    }

    function manejarTeclaTexto(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            enviarMensaje();
        }
    }

    // ── ACCIONES RÁPIDAS DE ESTADO (TOGGLE EN CURSO Y RESOLVER) ──
    async function toggleEnCursoActivo() {
        if (!conversacionActivaId) return;
        await toggleEnCursoItem(conversacionActivaId);
        await cargarMensajes(conversacionActivaId, false);
    }

    async function toggleEnCursoItem(id) {
        try {
            const formData = new FormData();
            formData.append('csrfmiddlewaretoken', csrfToken);

            const resp = await fetch(`/chat/api/conversaciones/${id}/toggle-en-curso/`, {
                method: 'POST',
                body: formData,
            });
            const data = await resp.json();
            if (data.ok) {
                cargarConversaciones(true);
            }
        } catch (e) {
            console.error("Error toggling en curso:", e);
        }
    }

    async function toggleNoLeidoActivo() {
        if (!conversacionActivaId) return;
        try {
            const formData = new FormData();
            formData.append('toggle_no_leido', '1');
            formData.append('csrfmiddlewaretoken', csrfToken);

            const resp = await fetch(`/chat/api/conversaciones/${conversacionActivaId}/cambiar-estado/`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRFToken': getKouxCsrfToken() },
                body: formData,
            });
            if (!resp.ok) {
                const errTxt = await resp.text().catch(() => '');
                console.error('Error toggleNoLeidoActivo HTTP', resp.status, errTxt);
                alert('Error al cambiar estado leído (HTTP ' + resp.status + '): ' + errTxt.slice(0, 120));
                return;
            }
            const data = await resp.json();
            if (data && data.ok) {
                const isUnread = !!data.no_leido;
                actualizarBotonVistoComposer(isUnread);
                if (conversacionActivaData && conversacionActivaData.conversacion) {
                    conversacionActivaData.conversacion.no_leido = isUnread;
                }
                if (window.__kouxChatCache && Array.isArray(window.__kouxChatCache.convs)) {
                    window.__kouxChatCache.convs.forEach(function(c) {
                        if (c.id === conversacionActivaId) {
                            c.no_leido = isUnread;
                            c.cantidad_no_leidos = isUnread ? 1 : 0;
                        }
                    });
                    renderConversaciones(window.__kouxChatCache.convs);
                }
            }
            await cargarConversaciones(true, false);
            refreshSidebarChatBadges();
        } catch (e) {
            console.error("Error marcando no leído:", e);
        }
    }

    async function cambiarEstadoActivo(nuevoEstado) {
        if (!conversacionActivaId) return;
        try {
            const formData = new FormData();
            formData.append('estado', nuevoEstado);
            formData.append('csrfmiddlewaretoken', csrfToken);

            await fetch(`/chat/api/conversaciones/${conversacionActivaId}/cambiar-estado/`, {
                method: 'POST',
                body: formData,
            });
            await cargarMensajes(conversacionActivaId, false);
            cargarConversaciones(true);
        } catch (e) {
            console.error("Error cambiando estado:", e);
        }
    }

    // ── PANEL DE CONTEXTO ERP ──
    function togglePanelContexto() {
        const pane = document.getElementById('pane-contexto');
        pane.classList.toggle('hidden');
    }

    // ── DESPLEGABLE DE AJUSTES ──
    function toggleChatSettingsDropdown() {
        const dd = document.getElementById('chat-settings-dropdown');
        if (dd) dd.classList.toggle('hidden');
        closeMobileHubDropdown();
    }
    function toggleMobileHubDropdown() {
        const dd = document.getElementById('mobile-hub-dropdown');
        if (dd) dd.classList.toggle('hidden');
    }
    function closeMobileHubDropdown() {
        const dd = document.getElementById('mobile-hub-dropdown');
        if (dd) dd.classList.add('hidden');
    }
    document.addEventListener('click', function() {
        const dd = document.getElementById('chat-settings-dropdown');
        if (dd && !dd.classList.contains('hidden')) dd.classList.add('hidden');
        closeMobileHubDropdown();
    });

    function actualizarPanelContexto(cliente, conversacion) {
        if (cliente) {
            document.getElementById('ctx-cliente-nombre').textContent = cliente.nombre;
            document.getElementById('ctx-cliente-tel').innerHTML = `<i class="fas fa-phone text-[10px]"></i> ${cliente.telefono || 'Sin teléfono'}`;
            document.getElementById('ctx-cliente-email').innerHTML = `<i class="fas fa-envelope text-[10px]"></i> ${cliente.email || 'Sin email'}`;
            document.getElementById('ctx-btn-ver-cliente').href = `/clientes?q=${encodeURIComponent(cliente.nombre)}`;
            document.getElementById('ctx-btn-nueva-venta').href = `/ventas/nuevo-pedido?cliente_id=${cliente.id}`;

            const pedidosContainer = document.getElementById('ctx-pedidos-list');
            if (cliente.pedidos && cliente.pedidos.length > 0) {
                pedidosContainer.innerHTML = cliente.pedidos.map(p => `
                    <div class="p-2 rounded-lg bg-slate-50 dark:bg-slate-800 border border-slate-200 dark:border-slate-800 text-[11px] flex items-center justify-between">
                        <div>
                            <span class="font-bold text-slate-700 dark:text-slate-200">#${p.id}</span> • $${p.monto_total}
                            <div class="text-[9px] text-slate-400 dark:text-slate-500">${p.fecha_creacion} • ${p.estado_envio}</div>
                        </div>
                        <a href="/ventas/pedidos-produccion/?q=${p.id}" class="text-indigo-600 hover:underline text-[10px] font-bold">Ver</a>
                    </div>
                `).join('');
            } else {
                pedidosContainer.innerHTML = `<p class="text-slate-400 dark:text-slate-500 text-[11px] italic">Sin pedidos registrados.</p>`;
            }
        } else {
            document.getElementById('ctx-cliente-nombre').textContent = conversacion.nombre_contacto || "No registrado";
            document.getElementById('ctx-cliente-tel').innerHTML = `<i class="fas fa-phone text-[10px]"></i> ${conversacion.contacto_identificador || '-'}`;
            document.getElementById('ctx-cliente-email').innerHTML = `<i class="fas fa-envelope text-[10px]"></i> Sin email`;
            document.getElementById('ctx-pedidos-list').innerHTML = `<p class="text-slate-400 dark:text-slate-500 text-[11px] italic">Cliente no vinculado aún a la base de Flexible.</p>`;
        }

        document.getElementById('ctx-notas-internas').value = conversacion.notas_internas || '';
    }

    async function guardarNotasInternas() {
        if (!conversacionActivaId) return;
        const notas = document.getElementById('ctx-notas-internas').value;
        const formData = new FormData();
        formData.append('notas', notas);
        formData.append('csrfmiddlewaretoken', csrfToken);

        await fetch(`/chat/api/conversaciones/${conversacionActivaId}/guardar-notas/`, {
            method: 'POST',
            body: formData,
        });
        alert('Nota guardada.');
    }

    // ── BACKFILL MERCADO LIBRE (Nombres, @usuario, publicación y mensajes de reclamos) ──
    async function ejecutarBackfillML() {
        const icon = document.getElementById('icon-backfill-ml');
        const btn = document.getElementById('btn-backfill-ml');
        if (icon) icon.className = 'fas fa-spinner fa-spin';
        if (btn) btn.disabled = true;
        try {
            const resp = await fetch('/chat/api/backfill-ml/', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRFToken': getKouxCsrfToken() } });
            const rawText = await resp.text();
            let data = null;
            try { data = JSON.parse(rawText); } catch (_) {}
            if (resp.ok && data && data.ok) {
                if (window.__kouxChatCache) window.__kouxChatCache.convs = [];
                await cargarConversaciones(false, false);
                alert(`Backfill ML listo: ${data.buyers_enriched || 0} compradores enriquecidos, ${data.linked_items || 0} publicaciones vinculadas, ${data.messages_inserted || 0} mensajes nuevos.`);
            } else {
                alert(`Error Backfill ML (HTTP ${resp.status}): ${(data && data.error) || rawText.slice(0, 180) || 'Respuesta inválida'}`);
            }
        } catch (e) {
            console.error('Error backfill ML:', e);
            alert('Error de conexión ejecutando backfill de ML: ' + (e && e.message ? e.message : e));
        } finally {
            if (icon) icon.className = 'fas fa-download';
            if (btn) btn.disabled = false;
        }
    }

    // ── SINCRONIZAR MERCADO LIBRE ──
    async function sincronizarML() {
        const icon = document.getElementById('icon-sync-ml');
        icon.classList.add('fa-spin');
        try {
            const formData = new FormData();
            formData.append('csrfmiddlewaretoken', csrfToken);

            const resp = await fetch(`/chat/api/sincronizar-ml/`, {
                method: 'POST',
                body: formData,
            });
            const data = await resp.json();
            cargarConversaciones(true);
            alert(`Sincronización completada.`);
        } catch (e) {
            console.error("Error en sincro ML:", e);
        } finally {
            icon.classList.remove('fa-spin');
        }
    }

    function volverAListaMobile(fromPopState) {
        const paneLista = document.getElementById('pane-conversaciones');
        const paneChat = document.getElementById('pane-chat');
        if (paneLista && paneChat) {
            paneLista.classList.remove('hidden');
            paneChat.classList.add('hidden');
            paneChat.classList.remove('flex');
        }
        document.getElementById('chat-active-container').classList.add('hidden');
        document.getElementById('chat-empty-state').classList.remove('hidden');
        const paneCtx = document.getElementById('pane-contexto');
        if (paneCtx) paneCtx.classList.add('hidden');
        if (!fromPopState && window.innerWidth < 768) {
            try {
                if (history.state && history.state.kouxChatMobileOpen) {
                    history.back();
                }
            } catch (e) {}
        }
    }

    if (!window.__kouxChatPopstateBound) {
        window.__kouxChatPopstateBound = true;
        window.addEventListener('popstate', () => {
            if (window.innerWidth >= 768) return;
            const paneChat = document.getElementById('pane-chat');
            if (paneChat && !paneChat.classList.contains('hidden')) {
                volverAListaMobile(true);
            }
        });
    }

    // ── HELPERS VISUALES ──
    function getCanalColor(canal) {
        switch (canal) {
            case 'whatsapp': return { bg: 'bg-emerald-600', badge: 'bg-emerald-500', hex: '#10b981', rgb: '16,185,129' };
            case 'instagram': return { bg: 'bg-gradient-to-tr from-amber-500 via-pink-500 to-purple-600', badge: 'bg-pink-600', hex: '#ec4899', rgb: '236,72,153' };
            case 'facebook':
            case 'messenger': return { bg: 'bg-blue-600', badge: 'bg-blue-600', hex: '#2563eb', rgb: '37,99,235' };
            case 'ml_pregunta': return { bg: 'bg-yellow-500', badge: 'bg-yellow-500', hex: '#eab308', rgb: '234,179,8' };
            case 'ml_orden': return { bg: 'bg-amber-600', badge: 'bg-amber-600', hex: '#d97706', rgb: '217,119,6' };
            case 'ml_reclamo': return { bg: 'bg-rose-600', badge: 'bg-rose-600', hex: '#e11d48', rgb: '225,29,72' };
            default: return { bg: 'bg-slate-600', badge: 'bg-slate-500', hex: '#64748b', rgb: '100,116,139' };
        }
    }

    function getCanalIcon(canal) {
        switch (canal) {
            case 'whatsapp': return 'fab fa-whatsapp';
            case 'instagram': return 'fab fa-instagram';
            case 'facebook':
            case 'messenger': return 'fab fa-facebook-messenger';
            case 'ml_pregunta': return 'fas fa-question';
            case 'ml_orden': return 'fas fa-box';
            case 'ml_reclamo': return 'fas fa-exclamation-triangle';
            default: return 'fas fa-comment';
        }
    }

    function escapeHtml(text) {
        if (!text) return '';
        const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
        return text.replace(/[&<>"']/g, m => map[m]);
    }

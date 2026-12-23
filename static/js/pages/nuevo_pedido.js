(function() {
  'use strict';

  // ── DATA FROM DJANGO ──────────────────────────
  var modelosStock = window.__KOUX_NP_CFG__.modelosStock;
  var todosModelos = window.__KOUX_NP_CFG__.todosModelos;
  var prodTodos = todosModelos.map(m => ({ ...m, stock_disponible: 9999 }));
  var esquemasPrecios = window.__KOUX_NP_CFG__.esquemasPrecios;
  var metodosPago = window.__KOUX_NP_CFG__.metodosPago;
  var defaultsMap = window.__KOUX_NP_CFG__.defaultsMap;
  var talleresConfeccion = window.__KOUX_NP_CFG__.talleresConfeccion;
  var CLIENTE_URUGUAY_PK = window.__KOUX_NP_CFG__.clienteUruguayPk;
  var PREV_MODO_CLIENTE_VENTA = window.__KOUX_NP_CFG__.prevModoClienteVenta;
  var canalesPills = window.__KOUX_NP_CFG__.canalesPills;
  var canalDataMap = {};
  canalesPills.forEach(function(c) { canalDataMap[String(c.pk)] = c; });

  // ── COUNTERS ──────────────────────────────────
  var itemIndex = window.__KOUX_NP_CFG__.itemIndex;
  var customIndex = 0;
  var producirIndex = 0;
  var arregloIndex = 0;
  var prefillRefIdx = 0;
  var _refreshMode = false;
  var prefillReferenceItems = window.__KOUX_NP_CFG__.prefillReferenceItems;
  var GENERO_COLORS = { M: '#4f46e5', F: '#ec4899', U: '#64748b', A: '#059669' };

  // ── IS MOBILE ─────────────────────────────────
  function isMobile() { return window.innerWidth < 768; }

  // ── STOCK HELPERS ─────────────────────────────
  function getCommittedQtyByModeloPk() {
    var committed = new Map();
    document.querySelectorAll('#itemsContainer > .item-row:not(.producir-row)').forEach(function(row) {
      const pkInput = row.querySelector('.item-modelo-pk-input');
      if (!pkInput || !String(pkInput.value || '').trim()) return;
      const pk = String(pkInput.value).trim();
      const qty = parseInt(row.querySelector('.item-cantidad')?.value || '1', 10);
      if (!Number.isFinite(qty) || qty < 1) return;
      committed.set(pk, (committed.get(pk) || 0) + qty);
    });
    return committed;
  }

  function getAvailableStockForPk(data, modeloPkStr) {
    var m = data.find(x => String(x.pk) === String(modeloPkStr));
    if (!m) return 0;
    var committed = getCommittedQtyByModeloPk();
    var used = committed.get(String(modeloPkStr)) || 0;
    return Math.max(0, m.stock_disponible - used);
  }

  // ── CASCADING MODEL HELPERS ──────────────────
  function getUniqueModelos(data) {
    var seen = new Set(), result = [];
    (data || []).forEach(m => {
      const nom = (m.nombre || '').trim();
      if (!nom) return;
      const gen = m.genero || 'U';
      const key = nom.toLowerCase() + '|' + gen;
      if (!seen.has(key)) {
        seen.add(key);
        result.push({ nombre: nom, genero: gen });
      }
    });
    return result.sort((a, b) => a.nombre.localeCompare(b.nombre));
  }

  function getColorsForModelo(data, nombre, genero) {
    var gen = genero || 'U';
    var normNombre = (nombre || '').trim().toLowerCase();
    var colors = [...new Set((data || []).filter(m => (m.nombre || '').trim().toLowerCase() === normNombre && (m.genero || 'U') === gen).map(m => m.color).filter(Boolean))];
    return colors.sort();
  }

  function getTallesForModeloColor(data, nombre, genero, color) {
    var gen = genero || 'U';
    var normNombre = (nombre || '').trim().toLowerCase();
    var TALLES = ['XS','S','M','L','XL','XXL','XXXL','UNI'];
    return (data || [])
      .filter(m => (m.nombre || '').trim().toLowerCase() === normNombre && (m.genero || 'U') === gen && m.color === color)
      .map(m => ({ pk: m.pk, talle: m.talle, precio_lista: m.precio_lista, stock_disponible: m.stock_disponible }))
      .sort((a, b) => TALLES.indexOf(a.talle) - TALLES.indexOf(b.talle));
  }

  function getFullStockForPk(data, pk) {
    return data.find(m => String(m.pk) === String(pk));
  }

  function getDefaultMetodo() {
    var canalEl = document.getElementById('id_canal');
    var canalId = canalEl ? String(canalEl.value) : '';
    return defaultsMap[canalId] || '';
  }

  function getPrecio(precioLista, metodoId) {
    var canalEl = document.getElementById('id_canal');
    var canalId = canalEl ? String(canalEl.value) : '';
    var metodoKey = String(metodoId || '');
    var canalEsquemas = esquemasPrecios[canalId] || {};
    var porcentaje = canalEsquemas[metodoKey] || 0;
    return Math.round(parseFloat(precioLista) * (1 + porcentaje / 100));
  }

  // ── STEADY TOTAL POP ANIMATION ────────────────
  var _totalPopTimer = null;
  function popTotal() {
    var el = document.getElementById('totalEstimado');
    if (!el) return;
    el.classList.add('pop');
    clearTimeout(_totalPopTimer);
    _totalPopTimer = setTimeout(function() { el.classList.remove('pop'); }, 300);
  }

  // ── RECALC TOTAL ──────────────────────────────
  function recalcTotal() {
    var totalArs = 0, totalUsd = 0;
    var itemCount = 0;
    var itemLabels = [];
    document.querySelectorAll('.item-row').forEach(row => {
      const precio = PrecioFormatter.parse(row.querySelector('.item-precio')?.value || '0');
      const cantidad = parseInt(row.querySelector('.item-cantidad')?.value || 1);
      const moneda = row.querySelector('.item-moneda')?.value || 'ARS';
      if (!isNaN(precio) && !isNaN(cantidad)) {
        if (moneda === 'USD') totalUsd += precio * cantidad;
        else totalArs += precio * cantidad;
        if (row.querySelector('.item-precio')?.value) {
          itemCount += cantidad;
          const label = row.dataset.itemLabel;
          if (label) {
            for (let i = 0; i < cantidad; i++) itemLabels.push(label);
          }
        }
      }
    });

    var reqEnvChk = document.getElementById('requiereEnvio');
    var costoEnvio = 0;
    if (reqEnvChk && reqEnvChk.checked) {
      costoEnvio = PrecioFormatter.parse(document.querySelector('input[name="costo_envio"]')?.value || '0');
    }
    if (!isNaN(costoEnvio)) totalArs += costoEnvio; // shipping always ARS

    // ── Seña / Restante ──
    var senaInput = document.getElementById('montoSena');
    var senaSection = document.getElementById('vrSenaSection');
    var senaAmount = document.getElementById('vrSenaAmount');
    var restanteAmount = document.getElementById('vrRestanteAmount');
    var senaMonedaSelect = document.getElementById('monedaSena');
    var senaCurrency = senaMonedaSelect ? senaMonedaSelect.value : 'ARS';
    var sena = 0;
    var senaEsVacia = false;
    if (senaInput) {
      const valStr = senaInput.value.trim();
      if (valStr === "") {
        senaEsVacia = true;
      } else {
        sena = PrecioFormatter.parse(valStr);
      }
    }
    if (isNaN(sena)) sena = 0;

    // Update seña section visibility
    if (senaSection) {
      // senaSection is now toggled by tieneProduccion logic, not by sena amount.
    }

    var senaFmt = function(v) { return Math.round(v).toLocaleString('es-AR'); };

    if (senaCurrency === 'USD') {
      // Seña en USD — restante y bottom bar en USD
      const restante = senaEsVacia ? 0 : Math.max(0, totalUsd - sena);
      if (restanteAmount) {
        restanteAmount.textContent = 'U$S ' + senaFmt(restante);
      }
    } else {
      // Seña en ARS (default)
      const restante = senaEsVacia ? 0 : Math.max(0, totalArs - sena);
      if (restanteAmount) {
        restanteAmount.textContent = 'AR$ ' + senaFmt(restante);
      }
    }

    // Update seña input label
    var senaLabel = document.getElementById('senaCurrencySign');
    if (senaLabel) {
      senaLabel.textContent = senaCurrency === 'USD' ? 'U$S' : 'AR$';
      senaLabel.classList.toggle('ars', senaCurrency === 'ARS');
      senaLabel.classList.toggle('usd', senaCurrency === 'USD');
    }

    // ── Total display (disaggregated when mixed) ──
    var totalEl = document.getElementById('totalEstimado');
    var countEl = document.getElementById('vrItemCount');
    var fmt = function(v) { return Math.round(v).toLocaleString('es-AR'); };

    if (totalUsd > 0 && totalArs > 0) {
      // Mixed currencies — show both totals
      totalEl.innerHTML = '<span class="total-ars" style="color:#38bdf8">AR$ ' + fmt(totalArs) + '</span>'
        + ' <span style="color:#94a3b8;font-size:0.75rem">|</span> '
        + '<span class="total-usd" style="color:#34d399">U$S ' + fmt(totalUsd) + '</span>';
    } else if (totalUsd > 0) {
      totalEl.textContent = 'U$S ' + fmt(totalUsd);
    } else {
      totalEl.textContent = 'AR$ ' + fmt(totalArs);
    }

    if (countEl) {
      if (!isMobile() && itemLabels.length > 0) {
        if (itemLabels.length === 1) {
          countEl.textContent = itemLabels[0];
        } else {
          countEl.textContent = itemCount + ' items: ' + itemLabels.join(', ');
        }
      } else {
        countEl.textContent = itemCount + ' item' + (itemCount !== 1 ? 's' : '');
      }
    }

    popTotal();
  }
  window.recalcTotal = recalcTotal;

  // ── METHODS OF PAYMENT FILTER ────────────────
  function filterMetodosByCanal() {
    document.querySelectorAll('.item-row').forEach(function(row) {
      renderMetodoChips(row);
    });
  }

  function updatePricesByCanal() {
    document.querySelectorAll('.item-row').forEach(row => {
      const pkInput = row.querySelector('.item-modelo-pk-input');
      const producirPkInput = row.querySelector('.producir-modelo-pk-input');
      const producirRefInput = row.querySelector('.producir-ref-modelo-pk-input');
      let precioBase = null;

      if (pkInput && pkInput.value) {
        const mData = getFullStockForPk(modelosStock, pkInput.value);
        if (mData) precioBase = mData.precio_lista;
      }
      if (precioBase === null && (producirPkInput || producirRefInput)) {
        const lookupPk = (producirPkInput && producirPkInput.value) ? producirPkInput.value : (producirRefInput ? producirRefInput.value : '');
        if (lookupPk) {
          const mData = getFullStockForPk(todosModelos, lookupPk);
          if (mData) precioBase = mData.precio_lista;
        }
      }
      if (precioBase === null) return;
      const precioInput = row.querySelector('.item-precio');
      const metodoSelect = row.querySelector('.item-metodo');
      if (!precioInput) return;
      const metodoId = metodoSelect ? metodoSelect.value : '';
      PrecioFormatter.set(precioInput, getPrecio(precioBase, metodoId));
    });
    recalcTotal();
  }

  // ── CANAL PILLS ───────────────────────────────
  function updateCanalScrollIndicators() {
    // No-op since pills wrap
  }

  function renderCanalPills() {
    var container = document.getElementById('canalPillsContainer');
    if (!container) return;
    var currentPk = document.getElementById('id_canal').value;
    // Remove pills but keep the bolt icon
    container.querySelectorAll('.canal-pill').forEach(function(el) { el.remove(); });
    canalesPills.forEach(function(c) {
      var pill = document.createElement('button');
      pill.type = 'button';
      pill.className = 'canal-pill';
      pill.dataset.canalPk = c.pk;
      pill.dataset.canalModo = c.modo;
      pill.style.color = c.color;
      pill.style.backgroundColor = c.color + '1A';
      if (String(c.pk) === String(currentPk)) pill.classList.add('active');
      pill.innerHTML = '<span class="pill-dot" style="background-color:' + c.color + '"></span>'
        + '<span>' + c.nombre + '</span>'
        + '<span class="pill-pct">+' + c.porcentaje_default + '%</span>';
      pill.addEventListener('click', function() { selectCanalPill(c.pk); });
      container.appendChild(pill);
    });
    updateCanalScrollIndicators();
  }

  function selectCanalPill(pk) {
    var hiddenInput = document.getElementById('id_canal');
    if (!hiddenInput) return;
    hiddenInput.value = pk;
    document.querySelectorAll('.canal-pill').forEach(function(pill) {
      pill.classList.toggle('active', String(pill.dataset.canalPk) === String(pk));
    });
    aplicarModoClienteVenta(true);
    filterMetodosByCanal();
    updatePricesByCanal();
  }

  // ── CLIENT MODE ───────────────────────────────
  function aplicarContactoDesdeClienteVenta(pk) {
    var clienteSel = document.getElementById('id_cliente');
    var telefonoCliente = document.getElementById('id_telefono_cliente');
    var direccionCliente = document.getElementById('id_direccion_cliente');
    if (!clienteSel || !telefonoCliente || !direccionCliente) return;
    var pkStr = String(pk || '');
    if (!pkStr) { telefonoCliente.value = ''; direccionCliente.value = ''; return; }
    clienteSel.value = pkStr;
    var opt = clienteSel.selectedOptions[0];
    if (opt && clienteSel.value === pkStr) {
      telefonoCliente.value = opt.dataset.telefono || '';
      direccionCliente.value = opt.dataset.direccion || '';
    }
  }

  function aplicarModoClienteVenta(fromUserChange) {
    var cInput = document.getElementById('id_canal');
    var bloqueUy = document.getElementById('bloque-uruguay-venta');
    var bloqueSel = document.getElementById('bloque-select-mayorista-venta');
    var clienteSel = document.getElementById('id_cliente');
    if (!cInput || !bloqueUy || !bloqueSel || !clienteSel) return;
    var canalData = canalDataMap[String(cInput.value)] || {};
    var modo = canalData.modo || 'otro';
    var prev = PREV_MODO_CLIENTE_VENTA;
    bloqueUy.classList.toggle('hidden', modo !== 'uruguay');
    bloqueSel.classList.toggle('hidden', modo !== 'mayorista');
    if (modo === 'uruguay' && CLIENTE_URUGUAY_PK) {
      clienteSel.value = String(CLIENTE_URUGUAY_PK);
      if (fromUserChange) aplicarContactoDesdeClienteVenta(String(CLIENTE_URUGUAY_PK));
    } else if (modo === 'mayorista') {
      if (fromUserChange && prev === 'uruguay') {
        clienteSel.selectedIndex = 0;
        aplicarContactoDesdeClienteVenta('');
      }
    } else if (modo === 'otro') {
      clienteSel.selectedIndex = 0;
      if (fromUserChange) aplicarContactoDesdeClienteVenta('');
    }
    PREV_MODO_CLIENTE_VENTA = modo;
    updateClienteBadge();
  }

  function updateClienteBadge() {
    var badge = document.getElementById('clienteBadge');
    if (!badge) return;
    var nombre = document.getElementById('id_nombre_comprador');
    var clienteSel = document.getElementById('id_cliente');
    if ((nombre && nombre.value.trim()) || (clienteSel && clienteSel.value)) {
      badge.textContent = '✓ Completo';
      badge.className = 'panel-badge complete';
    } else {
      badge.textContent = 'Opcional';
      badge.className = 'panel-badge';
    }
  }

  // ── SEÑA TOGGLE ───────────────────────────────
  function toggleSenaVisibility() {
    var tieneProduccion = document.querySelectorAll('.producir-row, .arreglo-row, .custom-row').length > 0;
    var senaSection = document.getElementById('vrSenaSection');
    if (senaSection) {
      senaSection.classList.toggle('visible', tieneProduccion);
    }
    // Si se oculta la seña, limpiar el valor y actualizar el bar
    if (!tieneProduccion) {
      const senaInput = document.getElementById('montoSena');
      if (senaInput) senaInput.value = '';
    }
    recalcTotal();
  }

  // ── VALIDATION ────────────────────────────────
  function hideVentaRapidaBanner() {
    var b = document.getElementById('ventaRapidaBanner');
    if (b) b.classList.add('hidden');
    var ul = document.getElementById('ventaRapidaBannerList');
    if (ul) ul.innerHTML = '';
  }

  function clearStockRowHighlight() {
    document.querySelectorAll('.item-row.stock-row-highlight').forEach(el => el.classList.remove('stock-row-highlight'));
  }

  function validateAggregatedStock() {
    var rowsAll = [...document.querySelectorAll('#itemsContainer > .item-row:not(.producir-row)')];
    var agg = new Map();
    rowsAll.forEach(row => {
      const pkIn = row.querySelector('.item-modelo-pk-input');
      if (!pkIn || !String(pkIn.value || '').trim()) return;
      const pk = String(pkIn.value).trim();
      const qty = parseInt(row.querySelector('.item-cantidad')?.value || '1', 10);
      if (!Number.isFinite(qty) || qty < 1) return;
      if (!agg.has(pk)) agg.set(pk, { total: 0, rows: [] });
      const entry = agg.get(pk);
      entry.total += qty;
      entry.rows.push(row);
    });
    var bullets = [];
    agg.forEach((data, pk) => {
      const m = modelosStock.find(x => String(x.pk) === pk);
      const avail = m ? Number(m.stock_disponible) : 0;
      if (data.total > avail) {
        const label = m ? `${m.nombre} · ${m.talle} · ${m.color}` : `Producto #${pk}`;
        const nums = [...new Set(data.rows.map(r => rowsAll.indexOf(r) + 1))].sort((a, b) => a - b).join(', ');
        bullets.push({ text: `Ítem(s) ${nums}: ${label} — pedís ${data.total}, hay ${avail} en stock.`, rows: data.rows });
      }
    });
    return bullets;
  }

  function showVentaRapidaBanner(bullets) {
    var wrap = document.getElementById('ventaRapidaBanner');
    var ul = document.getElementById('ventaRapidaBannerList');
    if (!wrap || !ul) return;
    ul.innerHTML = '';
    bullets.forEach(b => {
      const li = document.createElement('li');
      li.textContent = typeof b === 'string' ? b : b.text;
      ul.appendChild(li);
      if (b.rows && b.rows.length) b.rows.forEach(r => r.classList.add('stock-row-highlight'));
    });
    wrap.classList.remove('hidden');
  }

  function showMobileToast(msg) {
    if (!isMobile()) return;
    var el = document.getElementById('vrToastError');
    var textEl = document.getElementById('vrToastErrorText');
    if (!el || !textEl) return;
    textEl.textContent = msg;
    el.classList.add('show');
    setTimeout(function() { el.classList.remove('show'); }, 4000);
  }

  // ── QUANTITY STEPPER ──────────────────────────
  function setupStepper(row) {
    var stepper = row.querySelector('.vr-stepper');
    if (!stepper) return;
    var decBtn = stepper.querySelector('.stepper-dec');
    var incBtn = stepper.querySelector('.stepper-inc');
    var valueEl = stepper.querySelector('.stepper-value');
    var hiddenInput = row.querySelector('.item-cantidad');
    if (!decBtn || !incBtn || !valueEl || !hiddenInput) return;

    function getVal() { return parseInt(hiddenInput.value || '1', 10); }

    function getMaxStock() {
      // For stock items, limit to available stock
      if (row.classList.contains('type-stock') && !row.classList.contains('producir-row')) {
        const pkInput = row.querySelector('.item-modelo-pk-input');
        if (pkInput && pkInput.value) {
          const pkStr = String(pkInput.value).trim();
          if (pkStr) {
            const committed = getCommittedQtyByModeloPk();
            const m = modelosStock.find(function(x) { return String(x.pk) === pkStr; });
            if (m) {
              const used = committed.get(pkStr) || 0;
              // Don't count this row's own qty in "used" since we're about to change it
              const ownQty = getVal();
              const totalUsed = used - ownQty; // subtract own row to get others' usage
              return m.stock_disponible - totalUsed;
            }
          }
        }
      }
      return Infinity;
    }

    function setVal(v) {
      const maxStock = getMaxStock();
      const val = Math.min(Math.max(1, v), maxStock);
      hiddenInput.value = val;
      valueEl.textContent = val;
      // Visual feedback on the inc button when at max
      incBtn.disabled = val >= maxStock;
      recalcTotal();
    }

    decBtn.addEventListener('click', function(e) {
      e.preventDefault();
      setVal(getVal() - 1);
    });
    incBtn.addEventListener('click', function(e) {
      e.preventDefault();
      setVal(getVal() + 1);
    });
  }

  // ── SEÑA CURRENCY TOGGLE — click AR$/U$S to toggle ARS/USD ──
  function setupSenaCurrencyToggle() {
    var sign = document.getElementById('senaCurrencySign');
    var moneda = document.getElementById('monedaSena');
    if (!sign || !moneda) return;

    function syncSign() {
      if (moneda.value === 'USD') {
        sign.textContent = 'U$S';
        sign.classList.add('usd');
        sign.classList.remove('ars');
      } else {
        sign.textContent = 'AR$';
        sign.classList.add('ars');
        sign.classList.remove('usd');
      }
    }

    sign.addEventListener('click', function(e) {
      e.preventDefault();
      moneda.value = moneda.value === 'USD' ? 'ARS' : 'USD';
      syncSign();
      moneda.dispatchEvent(new Event('change', { bubbles: true }));
    });

    moneda.addEventListener('change', function() {
      syncSign();
      recalcTotal();
    });

    syncSign();
  }

  // ── CURRENCY TOGGLE — click $/U$S to toggle ARS/USD ──
  function setupCurrencyToggle(row) {
    var sign = row.querySelector('.vr-price-sign');
    var moneda = row.querySelector('.item-moneda');
    if (!sign || !moneda) return;

    function syncSign() {
      if (moneda.value === 'USD') {
        sign.textContent = 'U$S';
        sign.classList.add('usd');
        sign.classList.remove('ars');
      } else {
        sign.textContent = 'AR$';
        sign.classList.add('ars');
        sign.classList.remove('usd');
      }
    }

    sign.addEventListener('click', function(e) {
      e.preventDefault();
      moneda.value = moneda.value === 'USD' ? 'ARS' : 'USD';
      syncSign();
      moneda.dispatchEvent(new Event('change', { bubbles: true }));
    });

    moneda.addEventListener('change', function() {
      syncSign();
      recalcTotal();
    });

    syncSign();
  }

  // ── REMOVE ITEM WITH ANIMATION ────────────────
  function removeItemWithAnimation(row) {
    row.classList.add('removing');
    setTimeout(function() {
      row.remove();
      recalcTotal();
      toggleSenaVisibility();
      updateEmptyState();
    }, 450);
  }

  function updateEmptyState() {
    var container = document.getElementById('itemsContainer');
    var emptyState = document.getElementById('vrEmptyState');
    if (!emptyState) return;
    var hasItems = container.querySelectorAll('.item-row').length > 0;
    emptyState.classList.toggle('hidden', hasItems);
  }

  // ── MODELO AUTOCOMPLETE — searchable model list (click-to-open, name-only) ──
  function createModeloAutocomplete(input, dataArray, onModeloSelect) {
    var wrapper = input.parentElement;
    var dropdown = wrapper.querySelector('.vr-autocomplete-dropdown');
    if (!dropdown) {
      dropdown = document.createElement('div');
      dropdown.className = 'vr-autocomplete-dropdown';
      wrapper.appendChild(dropdown);
    }
    var highlightedIdx = -1;
    var currentResults = [];

    function getUniqueWithStock() {
      const seen = new Set();
      const committed = getCommittedQtyByModeloPk();
      const isStockData = dataArray.some(x => x.stock_disponible !== undefined && x.stock_disponible !== 9999);
      return dataArray.filter(m => {
        const nom = (m.nombre || '').trim();
        if (!nom) return false;
        const gen = m.genero || 'U';
        const key = nom.toLowerCase() + '|' + gen;
        if (seen.has(key)) return false;
        if (isStockData) {
          const totalStock = dataArray
            .filter(x => (x.nombre || '').trim().toLowerCase() === nom.toLowerCase() && (x.genero || 'U') === gen)
            .reduce((sum, x) => sum + Math.max(0, (x.stock_disponible || 0) - (committed.get(String(x.pk)) || 0)), 0);
          if (totalStock <= 0) return false;
        }
        seen.add(key);
        return true;
      });
    }

    function filterResults(query) {
      const all = getUniqueWithStock();
      if (!query || query.length < 1) return all.slice(0, 30);
      const q = normalizeSearchStr(query);
      return all.filter(o => normalizeSearchStr(o.nombre).includes(q)).slice(0, 30);
    }

    function renderDropdown(results) {
      currentResults = results;
      highlightedIdx = results.length > 0 ? 0 : -1;
      if (!results.length) { dropdown.classList.remove('open'); dropdown.innerHTML = ''; return; }
      dropdown.classList.add('open');
      const committed = getCommittedQtyByModeloPk();
      const isStockData = dataArray.some(x => x.stock_disponible !== undefined && x.stock_disponible !== 9999);
      dropdown.innerHTML = results.map((r, i) => {
        const rNom = (r.nombre || '').trim().toLowerCase();
        const rGen = r.genero || 'U';
        let stockBadge = '';
        if (isStockData) {
          const totalStock = dataArray
            .filter(m => (m.nombre || '').trim().toLowerCase() === rNom && (m.genero || 'U') === rGen)
            .reduce((sum, m) => sum + Math.max(0, (m.stock_disponible || 0) - (committed.get(String(m.pk)) || 0)), 0);
          stockBadge = '<span class="ac-stock">' + totalStock + ' disp.</span>';
        }
        const genderColor = GENERO_COLORS[r.genero] || GENERO_COLORS.U;
        const generoLabel = r.genero === 'M' ? 'Hombre' : r.genero === 'F' ? 'Mujer' : r.genero === 'A' ? 'Niñx' : 'Unisex';
        const cls = i === 0 ? 'vr-autocomplete-option vr-modelo-ac-option highlighted' : 'vr-autocomplete-option vr-modelo-ac-option';
        return '<div class="' + cls + '" data-index="' + i + '">'
          + '<span class="ac-gender-dot" style="background:' + genderColor + '"></span>'
          + '<span><span class="ac-name">' + r.nombre + '</span>'
          + ' <span class="ac-detail">· ' + generoLabel + '</span></span>'
          + stockBadge
          + '</div>';
      }).join('');

      dropdown.querySelectorAll('.vr-modelo-ac-option').forEach(el => {
        el.addEventListener('mousedown', function(e) {
          e.preventDefault();
          const idx = parseInt(this.dataset.index);
          if (currentResults[idx]) onModeloSelect(currentResults[idx]);
          dropdown.classList.remove('open');
        });
        el.addEventListener('mouseenter', function() {
          highlightedIdx = parseInt(this.dataset.index);
          dropdown.querySelectorAll('.highlighted').forEach(h => h.classList.remove('highlighted'));
          this.classList.add('highlighted');
        });
      });
    }

    input.addEventListener('focus', function() {
      if (isMobile()) return;
      const results = filterResults(this.value);
      renderDropdown(results);
    });

    input.addEventListener('input', function() {
      if (isMobile()) return;
      const results = filterResults(this.value);
      renderDropdown(results);
    });

    input.addEventListener('keydown', function(e) {
      const items = dropdown.querySelectorAll('.vr-autocomplete-option');
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        highlightedIdx = Math.min(highlightedIdx + 1, items.length - 1);
        items.forEach((el, i) => el.classList.toggle('highlighted', i === highlightedIdx));
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        highlightedIdx = Math.max(highlightedIdx - 1, -1);
        items.forEach((el, i) => el.classList.toggle('highlighted', i === highlightedIdx));
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (highlightedIdx >= 0 && currentResults[highlightedIdx]) {
          onModeloSelect(currentResults[highlightedIdx]);
          dropdown.classList.remove('open');
        }
      } else if (e.key === 'Escape') {
        dropdown.classList.remove('open');
      }
    });

    document.addEventListener('click', function(e) {
      if (!wrapper.contains(e.target)) {
        dropdown.classList.remove('open');
      }
    });
  }

  // ── BOTTOM SHEET (mobile model search) ────────
  var _sheetOnSelect = null;
  var _sheetOptions = [];
  var _sheetCurrentResults = [];
  var _sheetCurrentSelected = '';

  function normalizeSearchStr(str) {
    return (str || '')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .trim();
  }

  function adjustSheetForVisualViewport() {
    var sheet = document.getElementById('vrBottomSheet');
    if (!sheet || !sheet.classList.contains('open')) return;
    if (window.visualViewport) {
      const vv = window.visualViewport;
      sheet.style.top = Math.max(0, vv.offsetTop || 0) + 'px';
      sheet.style.height = vv.height + 'px';
    } else {
      sheet.style.top = '0px';
      sheet.style.height = '100dvh';
    }
  }

  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', adjustSheetForVisualViewport);
    window.visualViewport.addEventListener('scroll', adjustSheetForVisualViewport);
  }
  window.addEventListener('resize', adjustSheetForVisualViewport);
  window.addEventListener('orientationchange', adjustSheetForVisualViewport);

  // Bottom sheet for modelo selection (mobile) — shows unique model names
  function openBottomSheetModelos(dataArray, onSelect, currentNombre) {
    _sheetCurrentSelected = currentNombre || '';
    _sheetOnSelect = function(m) { onSelect({ nombre: m.nombre, genero: m.genero }); };
    var unique = getUniqueModelos(dataArray);
    var committed = getCommittedQtyByModeloPk();
    var isStockData = dataArray.some(x => x.stock_disponible !== undefined && x.stock_disponible !== 9999);

    _sheetOptions = unique.map(m => {
      let totalStock = 0;
      const mNom = (m.nombre || '').trim().toLowerCase();
      const mGen = m.genero || 'U';
      if (isStockData) {
        totalStock = dataArray
          .filter(x => (x.nombre || '').trim().toLowerCase() === mNom && (x.genero || 'U') === mGen)
          .reduce((sum, x) => sum + Math.max(0, (x.stock_disponible || 0) - (committed.get(String(x.pk)) || 0)), 0);
      } else {
        totalStock = 9999;
      }
      const modelItems = dataArray.filter(x => (x.nombre || '').trim().toLowerCase() === mNom && (x.genero || 'U') === mGen);
      const colors = [...new Set(modelItems.map(x => x.color).filter(Boolean))];
      const talles = [...new Set(modelItems.map(x => x.talle).filter(Boolean))];
      const generoLabel = m.genero === 'M' ? 'hombre masculino' : m.genero === 'F' ? 'mujer femenino' : m.genero === 'A' ? 'ninx accesorio ninos ninas' : 'unisex';
      return {
        ...m,
        stock_disponible: totalStock,
        isStock: isStockData,
        colors: colors,
        talles: talles,
        searchIndex: normalizeSearchStr(m.nombre + ' ' + generoLabel + ' ' + colors.join(' ') + ' ' + talles.join(' '))
      };
    }).filter(m => !m.isStock || m.stock_disponible > 0);

    var overlay = document.getElementById('vrSheetOverlay');
    var sheet = document.getElementById('vrBottomSheet');
    var searchInput = document.getElementById('vrSheetSearchInput');
    var clearBtn = document.getElementById('vrSheetSearchClear');
    if (!overlay || !sheet || !searchInput) return;

    // Ocultar barra flotante verde del total mientras se busca modelo
    document.body.classList.add('vr-sheet-open');
    var bottomBar = document.getElementById('vrBottomBar');
    if (bottomBar) bottomBar.style.display = 'none';

    searchInput.value = '';
    if (clearBtn) clearBtn.classList.add('hidden');
    renderSheetModelos(_sheetOptions);
    overlay.classList.add('open');
    sheet.classList.add('open');
    sheet.style.transform = '';
    adjustSheetForVisualViewport();
    document.body.style.overflow = 'hidden';
    setTimeout(function() {
      try {
        searchInput.focus({ preventScroll: true });
      } catch (err) {
        searchInput.focus();
      }
      adjustSheetForVisualViewport();
    }, 120);
  }

  function closeBottomSheet() {
    var overlay = document.getElementById('vrSheetOverlay');
    var sheet = document.getElementById('vrBottomSheet');
    var searchInput = document.getElementById('vrSheetSearchInput');
    if (searchInput) searchInput.blur();
    if (!overlay || !sheet) return;
    overlay.classList.remove('open');
    sheet.classList.remove('open');
    sheet.style.transform = '';
    sheet.style.top = '';
    sheet.style.height = '';
    document.body.classList.remove('vr-sheet-open');
    document.body.style.overflow = '';
    // Restaurar barra flotante verde del total
    var bottomBar = document.getElementById('vrBottomBar');
    if (bottomBar) bottomBar.style.display = '';
    _sheetOnSelect = null;
    _sheetCurrentSelected = '';
  }

  function renderSheetModelos(results) {
    _sheetCurrentResults = results;
    var listEl = document.getElementById('vrSheetList') || document.getElementById('vrSheetBody');
    var emptyText = document.getElementById('vrSheetEmpty');
    if (!listEl) return;

    if (!results.length) {
      if (emptyText) emptyText.classList.remove('hidden');
      listEl.innerHTML = '';
      return;
    }

    if (emptyText) emptyText.classList.add('hidden');
    listEl.innerHTML = results.map((r, i) => {
      const genderColor = GENERO_COLORS[r.genero] || GENERO_COLORS.U;
      const generoLabel = r.genero === 'M' ? 'Hombre' : r.genero === 'F' ? 'Mujer' : r.genero === 'A' ? 'Niñx' : 'Unisex';
      const colorPreview = r.colors && r.colors.length ? ' · ' + r.colors.slice(0, 3).join(', ') + (r.colors.length > 3 ? '...' : '') : '';
      const stockBadge = r.isStock
        ? '<span class="bs-stock">' + r.stock_disponible + ' disp.</span>'
        : '<span class="bs-stock font-bold text-purple-600 bg-purple-50 dark:bg-purple-950/50 dark:text-purple-300">A fabricar</span>';

      const isCurrent = _sheetCurrentSelected && (r.nombre || '').trim().toLowerCase() === _sheetCurrentSelected.trim().toLowerCase();
      const currentIndicator = isCurrent ? '<i class="fas fa-check text-indigo-600 dark:text-indigo-400 text-xs ml-1.5"></i>' : '';
      const currentStyle = isCurrent ? ' style="border-left: 3px solid #6366f1; background-color: rgba(99,102,241,0.06);"' : '';

      return '<div class="vr-bottom-sheet-option" data-index="' + i + '"' + currentStyle + '>'
        + '<span class="ac-gender-dot" style="background:' + genderColor + '; width:12px;height:12px;"></span>'
        + '<div style="flex:1;min-width:0">'
        + '<div class="bs-name flex items-center">' + r.nombre + currentIndicator + '</div>'
        + '<div class="bs-detail">' + generoLabel + colorPreview + '</div></div>'
        + stockBadge
        + '</div>';
    }).join('');

    listEl.querySelectorAll('.vr-bottom-sheet-option').forEach(el => {
      el.addEventListener('click', function() {
        const idx = parseInt(this.dataset.index);
        if (_sheetCurrentResults[idx] && _sheetOnSelect) {
          _sheetOnSelect(_sheetCurrentResults[idx]);
        }
        closeBottomSheet();
      });
    });
  }

  function doSheetFilter() {
    var searchInput = document.getElementById('vrSheetSearchInput');
    var clearBtn = document.getElementById('vrSheetSearchClear');
    if (!searchInput) return;
    var rawQ = searchInput.value;
    var q = normalizeSearchStr(rawQ);
    if (clearBtn) clearBtn.classList.toggle('hidden', !rawQ);

    if (!q) {
      renderSheetModelos(_sheetOptions);
      adjustSheetForVisualViewport();
      return;
    }

    var words = q.split(/\s+/).filter(Boolean);
    var filtered = _sheetOptions.filter(o => {
      return words.every(w => o.searchIndex.includes(w));
    }).slice(0, 60);

    renderSheetModelos(filtered);
    adjustSheetForVisualViewport();
  }

  // Sheet overlay/close
  document.getElementById('vrSheetOverlay')?.addEventListener('click', closeBottomSheet);

  // Sheet search input, keydown, and clear button
  var vrSearchInputEl = document.getElementById('vrSheetSearchInput');
  if (vrSearchInputEl) {
    vrSearchInputEl.addEventListener('input', doSheetFilter);
    vrSearchInputEl.addEventListener('keydown', function(e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        if (_sheetCurrentResults && _sheetCurrentResults.length === 1 && _sheetOnSelect) {
          _sheetOnSelect(_sheetCurrentResults[0]);
          closeBottomSheet();
        } else {
          vrSearchInputEl.blur();
        }
      } else if (e.key === 'Escape') {
        e.preventDefault();
        closeBottomSheet();
      }
    });
  }

  document.getElementById('vrSheetSearchClear')?.addEventListener('click', function() {
    var searchInput = document.getElementById('vrSheetSearchInput');
    if (searchInput) {
      searchInput.value = '';
      searchInput.focus();
      doSheetFilter();
    }
  });

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
      const sheet = document.getElementById('vrBottomSheet');
      if (sheet && sheet.classList.contains('open')) {
        closeBottomSheet();
      }
    }
  });

  // Swipe-down to dismiss gesture
  (function initSheetGestures() {
    var sheet = document.getElementById('vrBottomSheet');
    if (!sheet) return;
    var startY = 0;
    var currentY = 0;
    var isDragging = false;
    var handle = sheet.querySelector('.vr-bottom-sheet-handle') || sheet.querySelector('.vr-bottom-sheet-header');

    if (handle) {
      handle.addEventListener('touchstart', function(e) {
        if (!e.touches || e.touches.length === 0) return;
        startY = e.touches[0].clientY;
        isDragging = true;
      }, { passive: true });

      handle.addEventListener('touchmove', function(e) {
        if (!isDragging || !e.touches || e.touches.length === 0) return;
        currentY = e.touches[0].clientY;
        const diff = currentY - startY;
        if (diff > 0) {
          sheet.style.transform = 'translateY(' + diff + 'px)';
          sheet.style.transition = 'none';
        }
      }, { passive: true });

      handle.addEventListener('touchend', function() {
        if (!isDragging) return;
        isDragging = false;
        sheet.style.transition = '';
        const diff = currentY - startY;
        sheet.style.transform = '';
        if (diff > 70) {
          closeBottomSheet();
        }
        startY = 0;
        currentY = 0;
      }, { passive: true });
    }
  })();

  // ── CASCADING — color chips + talle chips ──
  // Update color chips (button-style)
  function updateColorChips(container, dataArray, nombre, genero, onColorClick) {
    container.innerHTML = '';
    getColorsForModelo(dataArray, nombre, genero).forEach(c => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vr-color-chip';
      btn.dataset.color = c;
      btn.textContent = c;
      btn.addEventListener('click', function() {
        container.querySelectorAll('.vr-color-chip').forEach(x => x.classList.remove('active'));
        this.classList.add('active');
        if (onColorClick) onColorClick(c);
      });
      container.appendChild(btn);
    });
    container.style.display = '';
  }

  // Update talle chips (button-style)
  function updateTalleChips(container, dataArray, nombre, genero, color, onTalleClick) {
    container.innerHTML = '';
    getTallesForModeloColor(dataArray, nombre, genero, color).forEach(t => {
      const used = getCommittedQtyByModeloPk().get(String(t.pk)) || 0;
      const eff = t.stock_disponible - used;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vr-talle-chip' + (eff <= 0 ? ' disabled' : '');
      btn.dataset.pk = t.pk;
      btn.dataset.precio = t.precio_lista;
      btn.dataset.talle = t.talle;
      btn.disabled = eff <= 0;
      btn.innerHTML = t.talle + ' <span class="chip-stock">(' + eff + ')</span>';
      btn.addEventListener('click', function() {
        container.querySelectorAll('.vr-talle-chip').forEach(c => c.classList.remove('active'));
        this.classList.add('active');
        if (onTalleClick) onTalleClick(t.pk, t.precio_lista, t.talle);
      });
      container.appendChild(btn);
    });
    container.style.display = '';
    // Auto-select first available talle
    var firstAvail = container.querySelector('.vr-talle-chip:not(.disabled)');
    if (firstAvail) {
      firstAvail.classList.add('active');
      if (onTalleClick) onTalleClick(firstAvail.dataset.pk, firstAvail.dataset.precio, firstAvail.dataset.talle);
    }
  }

  // ── METODO CHIP HELPERS ──────────────────────
  // Deterministic color for a payment method based on its name.
  function getMetodoColor(nombre) {
    var palette = [
      '#059669', '#2563eb', '#d97706', '#dc2626',
      '#7c3aed', '#0891b2', '#be185d', '#65a30d'
    ];
    var hash = 0;
    for (var i = 0; i < nombre.length; i++) {
      hash = ((hash << 5) - hash) + nombre.charCodeAt(i);
      hash |= 0;
    }
    return palette[Math.abs(hash) % palette.length];
  }

  // Render (or refresh) metodo chips in a row and sync with the hidden <select>.
  // The hidden select keeps the form value; chips are the visual UI on desktop.
  function renderMetodoChips(row) {
    var canalEl = document.getElementById('id_canal');
    var canalId = canalEl ? String(canalEl.value) : '';
    var canalEsquemas = esquemasPrecios[canalId] || {};
    var metodosDisponibles = new Set(Object.keys(canalEsquemas));

    var metodoSelect = row.querySelector('.item-metodo');
    if (!metodoSelect) return;

    // Sync select options (visible on mobile, also holds form value)
    var oldVal = String(metodoSelect.value || '');
    var newHtml = '';
    metodosPago.forEach(function(m) {
      var pkStr = String(m.pk);
      if (metodosDisponibles.has(pkStr)) {
        newHtml += '<option value="' + pkStr + '">' + m.nombre + '</option>';
      }
    });
    metodoSelect.innerHTML = newHtml;
    if (oldVal && metodosDisponibles.has(oldVal)) {
      metodoSelect.value = oldVal;
    }

    // Find or create the chips container
    var chipsContainer = row.querySelector('.vr-metodo-chips');
    if (!chipsContainer) {
      chipsContainer = document.createElement('div');
      chipsContainer.className = 'vr-metodo-chips';
      metodoSelect.parentNode.insertBefore(chipsContainer, metodoSelect);
    }
    chipsContainer.innerHTML = '';

    var currentVal = String(metodoSelect.value || '');
    var defaultPk = String(getDefaultMetodo() || '');

    metodosPago.forEach(function(m) {
      var pkStr = String(m.pk);
      var available = metodosDisponibles.has(pkStr);
      if (!available) return;  // Skip unavailable methods in chips
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vr-metodo-chip';
      btn.dataset.pk = pkStr;
      var color = getMetodoColor(m.nombre);
      btn.textContent = m.nombre;
      btn.style.setProperty('--chip-color', color);
      btn.style.borderColor = color;
      btn.style.color = color;
      if (pkStr === currentVal) {
        btn.classList.add('active');
        btn.style.borderColor = '#4f46e5';
        btn.style.color = '#fff';
        btn.style.background = '#4f46e5';
      }
      btn.addEventListener('click', function() {
        // Deselect siblings, select this
        chipsContainer.querySelectorAll('.vr-metodo-chip').forEach(function(c) {
          c.classList.remove('active');
          var cColor = c.style.getPropertyValue('--chip-color') || getMetodoColor(c.textContent);
          c.style.borderColor = cColor;
          c.style.color = cColor;
          c.style.background = '';
        });
        this.classList.add('active');
        this.style.borderColor = '#4f46e5';
        this.style.color = '#fff';
        this.style.background = '#4f46e5';
        // Sync hidden select + trigger price recalculation
        metodoSelect.value = pkStr;
        metodoSelect.dispatchEvent(new Event('change', { bubbles: true }));
      });
      chipsContainer.appendChild(btn);
    });

    // If no selection and there's a default, apply default
    if (!currentVal || !metodosDisponibles.has(currentVal)) {
      var targetPk = defaultPk && metodosDisponibles.has(defaultPk) ? defaultPk : '';
      if (!targetPk && metodosDisponibles.size > 0) {
        targetPk = metodosDisponibles.values().next().value;
      }
      if (targetPk) {
        metodoSelect.value = targetPk;
        var targetChip = chipsContainer.querySelector('[data-pk="' + targetPk + '"]');
        if (targetChip) {
          chipsContainer.querySelectorAll('.vr-metodo-chip').forEach(function(c) { c.classList.remove('active'); c.style.background = ''; c.style.color = c.style.getPropertyValue('--chip-color') || getMetodoColor(c.textContent); c.style.borderColor = c.style.getPropertyValue('--chip-color') || getMetodoColor(c.textContent); });
          targetChip.classList.add('active');
          targetChip.style.borderColor = '#4f46e5';
          targetChip.style.color = '#fff';
          targetChip.style.background = '#4f46e5';
        }
      }
    }
  }

  // ── ADD STOCK ITEM ────────────────────────────
  function addStockItem(prefillModelo) {
    var idx = itemIndex++;
    var defMetodo = getDefaultMetodo();
    var metodoOpts = metodosPago.map((m) =>
      `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
    ).join('');

    var row = document.createElement('div');
    row.className = 'item-row type-stock';
    row.dataset.index = idx;
    row.innerHTML = `
      <div class="card-header">
        <i class="fas fa-box"></i> Stock
        <button type="button" class="btn-remove-item" title="Quitar"><i class="fas fa-times"></i></button>
      </div>
      <div class="card-body">
        <input type="hidden" name="items[${idx}][modelo_pk]" class="item-modelo-pk-input" value="">
        <!-- Modelo (autocomplete, searchable) -->
        <div class="vr-autocomplete-wrapper" style="margin-bottom:0.5rem">
          <input type="text" class="vr-ac-input vr-modelo-ac" placeholder="Seleccionar campera…" autocomplete="off">
        </div>
        <!-- Cascading: color chips + talle chips -->
        <div class="vr-cascade-row" style="display:none">
          <div style="margin-bottom:0.5rem">
            <div class="vr-color-chips vr-color-select" style="display:none"></div>
          </div>
          <div class="vr-talle-chips vr-talle-select" style="display:none"></div>
        </div>
      </div>
      <div class="card-footer">
        <div class="vr-qty-row">
          <div class="vr-stepper">
            <button type="button" class="stepper-dec" aria-label="Disminuir">−</button>
            <span class="stepper-value">1</span>
            <button type="button" class="stepper-inc" aria-label="Aumentar">+</button>
          </div>
          <input type="hidden" name="items[${idx}][cantidad]" value="1" class="item-cantidad">
        </div>
        <div class="vr-price-row">
          <div class="vr-price-input-wrap">
            <span class="vr-price-sign">$</span>
            <input type="text" inputmode="decimal" name="items[${idx}][precio]" value="" data-pf placeholder="0" class="item-precio">
          </div>
          <div class="vr-metodo-chips"></div>
          <select name="items[${idx}][metodo_pago]" class="item-metodo">${metodoOpts}</select>
          <select name="items[${idx}][moneda]" class="item-moneda"><option value="ARS" selected>ARS</option><option value="USD">USD</option></select>
        </div>
      </div>
    `;
    document.getElementById('itemsContainer').appendChild(row);
    PrecioFormatter.init(row);
    setupCurrencyToggle(row);
    filterMetodosByCanal();
    toggleSenaVisibility();
    updateEmptyState();

    var precioInput = row.querySelector('.item-precio');
    var metodoSel = row.querySelector('.item-metodo');
    var pkInput = row.querySelector('.item-modelo-pk-input');
    var acInput = row.querySelector('.vr-modelo-ac');
    var colorChips = row.querySelector('.vr-color-select');
    var talleChips = row.querySelector('.vr-talle-select');
    var cascadeRow = row.querySelector('.vr-cascade-row');
    var _selectedNombre = '', _selectedGenero = '', _selectedColor = '';

    if (isMobile()) {
      acInput.setAttribute('readonly', 'readonly');
      acInput.setAttribute('inputmode', 'none');
    }

    precioInput.addEventListener('input', recalcTotal);
    metodoSel.addEventListener('change', updatePricesByCanal);
    row.querySelector('.btn-remove-item').addEventListener('click', function() {
      removeItemWithAnimation(row);
    });
    setupStepper(row);

    // Helper: on modelo selected — populate color chips and auto-select first one
    function onModeloSelected(nombre, genero) {
      _selectedNombre = nombre;
      _selectedGenero = genero;
      _selectedColor = '';
      pkInput.value = '';
      precioInput.value = '';
      cascadeRow.style.display = '';
      talleChips.innerHTML = '';
      talleChips.style.display = 'none';
      acInput.value = nombre;
      row.dataset.itemLabel = '';
      // Populate color chips
      updateColorChips(colorChips, modelosStock, nombre, genero, function(color) {
        _selectedColor = color;
        talleChips.innerHTML = '';
        // Reset quantity to 1 when color changes (talle list reloads)
        const qtyInput = row.querySelector('.item-cantidad');
        const qtyDisplay = row.querySelector('.stepper-value');
        if (qtyInput) { qtyInput.value = 1; }
        if (qtyDisplay) { qtyDisplay.textContent = 1; }
        updateTalleChips(talleChips, modelosStock, _selectedNombre, _selectedGenero, color,
          function(pk, precioLista, talle) {
            pkInput.value = pk;
            const metodoId = metodoSel ? metodoSel.value : '';
            if (typeof PrecioFormatter !== 'undefined') {
              PrecioFormatter.set(precioInput, getPrecio(precioLista, metodoId));
            } else {
              precioInput.value = getPrecio(precioLista, metodoId);
            }
            row.dataset.itemLabel = _selectedNombre + ' · ' + _selectedColor + ' · ' + talle;
            // Reset quantity to 1 when talle changes
            if (qtyInput) { qtyInput.value = 1; }
            if (qtyDisplay) { qtyDisplay.textContent = 1; }
            recalcTotal();
          }
        );
      });
      // Auto-select first color chip
      const firstColor = colorChips.querySelector('.vr-color-chip');
      if (firstColor) firstColor.click();
      setTimeout(function() { row.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }, 150);
    }

    row.__onModeloSelected = onModeloSelected;

    // Desktop & fallback: createModeloAutocomplete
    createModeloAutocomplete(acInput, modelosStock, function(m) {
      onModeloSelected(m.nombre, m.genero);
    });

    // Mobile: open bottom sheet on click OR focus with debounce
    var _sheetOpening = false;
    function triggerMobileSheet(e) {
      if (isMobile()) {
        if (e) {
          e.preventDefault();
          e.stopPropagation();
        }
        acInput.blur();
        if (_sheetOpening) return;
        _sheetOpening = true;
        setTimeout(function() { _sheetOpening = false; }, 400);
        openBottomSheetModelos(modelosStock, function(m) {
          onModeloSelected(m.nombre, m.genero);
        }, _selectedNombre || acInput.value);
      }
    }
    acInput.addEventListener('click', triggerMobileSheet);
    acInput.addEventListener('focus', triggerMobileSheet);

    // Color/talle handling now done via chip click callbacks in onModeloSelected
    return row;
  }

  // ── ADD CUSTOM ITEM (Pedido libre) ────────────
  function addCustomItem() {
    var cidx = customIndex++;
    var defMetodo = getDefaultMetodo();
    var metodoOpts = metodosPago.map((m) =>
      `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
    ).join('');

    var row = document.createElement('div');
    row.className = 'item-row type-custom producir-row';
    row.innerHTML = `
      <div class="card-header">
        <i class="fas fa-edit"></i> Pedido libre
        <button type="button" class="btn-remove-item" title="Quitar"><i class="fas fa-times"></i></button>
      </div>
      <div class="card-body">
        <input type="text" name="custom[${cidx}][descripcion]" placeholder="Nombre / descripción del artículo…" required
          class="vr-input">
      </div>
      <div class="card-footer">
        <div class="vr-qty-row">
          <div class="vr-stepper">
            <button type="button" class="stepper-dec" aria-label="Disminuir">−</button>
            <span class="stepper-value">1</span>
            <button type="button" class="stepper-inc" aria-label="Aumentar">+</button>
          </div>
          <input type="hidden" name="custom[${cidx}][cantidad]" value="1" class="item-cantidad">
        </div>
        <div class="vr-price-row">
          <div class="vr-price-input-wrap">
            <span class="vr-price-sign">$</span>
            <input type="text" inputmode="decimal" name="custom[${cidx}][precio]" value="" data-pf placeholder="0" class="item-precio">
          </div>
          <div class="vr-metodo-chips"></div>
          <select name="custom[${cidx}][metodo_pago]" class="item-metodo">${metodoOpts}</select>
          <select name="custom[${cidx}][moneda]" class="item-moneda"><option value="ARS" selected>ARS</option><option value="USD">USD</option></select>
        </div>
      </div>
      <div class="card-extra">
        <input type="text" name="custom[${cidx}][notas]" placeholder="Notas de producción (opcional)…"
          class="vr-input text-sm">
      </div>
    `;
    document.getElementById('itemsContainer').appendChild(row);
    PrecioFormatter.init(row);
    setupCurrencyToggle(row);
    filterMetodosByCanal();
    toggleSenaVisibility();
    updateEmptyState();

    row.querySelector('.item-precio').addEventListener('input', recalcTotal);
    row.querySelector('.btn-remove-item').addEventListener('click', function() { removeItemWithAnimation(row); });
    setupStepper(row);
    return row;
  }

  // ── ADD PRODUCIR ITEM ─────────────────────────
  function addProducirItem() {
    var pidx = producirIndex++;
    var defMetodo = getDefaultMetodo();
    var metodoOpts = metodosPago.map((m) =>
      `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
    ).join('');

    var row = document.createElement('div');
    row.className = 'item-row type-producir producir-row';
    row.innerHTML = `
      <div class="card-header">
        <i class="fas fa-industry"></i> A producir
        <button type="button" class="btn-remove-item" title="Quitar"><i class="fas fa-times"></i></button>
      </div>
      <div class="card-body space-y-2">
        <input type="hidden" name="producir[${pidx}][modelo_pk]" class="producir-modelo-pk-input" value="">
        <input type="hidden" name="producir[${pidx}][ref_modelo_pk]" class="producir-ref-modelo-pk-input" value="">
        <input type="hidden" name="producir[${pidx}][talle_override]" class="producir-talle-override-input" value="">
        <!-- Modelo (autocomplete, searchable) -->
        <div class="vr-autocomplete-wrapper" style="margin-bottom:0.5rem">
          <input type="text" class="vr-ac-input vr-producir-ac" placeholder="Seleccionar campera…" autocomplete="off">
        </div>
        <div class="vr-producir-cascade" style="display:none">
          <div style="margin-bottom:0.5rem">
            <div class="vr-color-chips vr-producir-color" style="display:none"></div>
          </div>
          <div class="vr-talle-chips vr-producir-talle" style="display:none"></div>
        </div>
      </div>
      <div class="card-footer">
        <div class="vr-qty-row">
          <div class="vr-stepper">
            <button type="button" class="stepper-dec" aria-label="Disminuir">−</button>
            <span class="stepper-value">1</span>
            <button type="button" class="stepper-inc" aria-label="Aumentar">+</button>
          </div>
          <input type="hidden" name="producir[${pidx}][cantidad]" value="1" class="item-cantidad">
        </div>
        <div class="vr-price-row">
          <div class="vr-price-input-wrap">
            <span class="vr-price-sign">$</span>
            <input type="text" inputmode="decimal" name="producir[${pidx}][precio]" value="" data-pf placeholder="0" class="item-precio">
          </div>
          <div class="vr-metodo-chips"></div>
          <select name="producir[${pidx}][metodo_pago]" class="item-metodo">${metodoOpts}</select>
          <select name="producir[${pidx}][moneda]" class="item-moneda"><option value="ARS" selected>ARS</option><option value="USD">USD</option></select>
        </div>
      </div>
      <div class="card-extra">
        <input type="text" name="producir[${pidx}][notas]" placeholder="Notas de producción (opcional)…"
          class="vr-input text-sm">
      </div>
    `;
    document.getElementById('itemsContainer').appendChild(row);
    PrecioFormatter.init(row);
    setupCurrencyToggle(row);
    filterMetodosByCanal();
    toggleSenaVisibility();
    updateEmptyState();

    var precioInput = row.querySelector('.item-precio');
    var metodoSel = row.querySelector('.item-metodo');
    var pkInput = row.querySelector('.producir-modelo-pk-input');
    var refInput = row.querySelector('.producir-ref-modelo-pk-input');
    var acInput = row.querySelector('.vr-producir-ac');
    var colorChips = row.querySelector('.vr-producir-color');
    var talleChips = row.querySelector('.vr-producir-talle');
    var cascadeRow = row.querySelector('.vr-producir-cascade');
    var _selectedNombre = '', _selectedGenero = '', _selectedColor = '';

    if (isMobile()) {
      acInput.setAttribute('readonly', 'readonly');
      acInput.setAttribute('inputmode', 'none');
    }

    precioInput.addEventListener('input', recalcTotal);
    metodoSel.addEventListener('change', function() {
      const lookupPk = (pkInput && pkInput.value) ? pkInput.value : (refInput ? refInput.value : '');
      if (lookupPk) {
        const modelo = todosModelos.find(m => String(m.pk) === String(lookupPk));
        if (modelo) {
          if (typeof PrecioFormatter !== 'undefined') {
            PrecioFormatter.set(precioInput, getPrecio(modelo.precio_lista, this.value));
          } else {
            precioInput.value = getPrecio(modelo.precio_lista, this.value);
          }
        }
      }
      recalcTotal();
    });
    row.querySelector('.btn-remove-item').addEventListener('click', function() { removeItemWithAnimation(row); });
    setupStepper(row);

    function onProducirModeloSelected(nombre, genero) {
      _selectedNombre = nombre;
      _selectedGenero = genero;
      _selectedColor = '';
      pkInput.value = '';
      refInput.value = '';
      precioInput.value = '';
      cascadeRow.style.display = '';
      talleChips.innerHTML = '';
      talleChips.style.display = 'none';
      acInput.value = nombre;
      row.dataset.itemLabel = '';
      // Color chips with auto-populate talle
      updateColorChips(colorChips, prodTodos, nombre, genero, function(color) {
        _selectedColor = color;
        talleChips.innerHTML = '';
        // Reset quantity to 1 when color changes (talle list reloads)
        const prodQtyInput = row.querySelector('.item-cantidad');
        const prodQtyDisplay = row.querySelector('.stepper-value');
        if (prodQtyInput) { prodQtyInput.value = 1; }
        if (prodQtyDisplay) { prodQtyDisplay.textContent = 1; }
        updateTalleChips(talleChips, prodTodos, _selectedNombre, _selectedGenero, color,
          function(pk, precioLista, talle) {
            pkInput.value = pk;
            refInput.value = '';
            const metodoId = metodoSel ? metodoSel.value : '';
            if (typeof PrecioFormatter !== 'undefined') {
              PrecioFormatter.set(precioInput, getPrecio(precioLista, metodoId));
            } else {
              precioInput.value = getPrecio(precioLista, metodoId);
            }
            row.dataset.itemLabel = _selectedNombre + ' · ' + _selectedColor + ' · ' + talle;
            // Reset quantity to 1 when talle changes
            if (prodQtyInput) { prodQtyInput.value = 1; }
            if (prodQtyDisplay) { prodQtyDisplay.textContent = 1; }
            recalcTotal();
          }
        );
      });
      // Auto-select first color chip
      const firstColor = colorChips.querySelector('.vr-color-chip');
      if (firstColor) firstColor.click();
      setTimeout(function() { row.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }, 150);
    }

    row.__onModeloSelected = onProducirModeloSelected;

    // Desktop & fallback: createModeloAutocomplete
    createModeloAutocomplete(acInput, prodTodos, function(m) {
      onProducirModeloSelected(m.nombre, m.genero);
    });

    // Mobile: open bottom sheet on click OR focus with debounce
    var _sheetOpeningProd = false;
    function triggerMobileProducirSheet(e) {
      if (isMobile()) {
        if (e) {
          e.preventDefault();
          e.stopPropagation();
        }
        acInput.blur();
        if (_sheetOpeningProd) return;
        _sheetOpeningProd = true;
        setTimeout(function() { _sheetOpeningProd = false; }, 400);
        openBottomSheetModelos(prodTodos, function(m) {
          onProducirModeloSelected(m.nombre, m.genero);
        }, _selectedNombre || acInput.value);
      }
    }
    acInput.addEventListener('click', triggerMobileProducirSheet);
    acInput.addEventListener('focus', triggerMobileProducirSheet);

    // Color/talle handling done via chip click callbacks in onProducirModeloSelected
    return row;
  }

  // ── ADD ARREGLO ITEM ──────────────────────────
  function addArregloItem() {
    var aidx = arregloIndex++;
    var defMetodo = getDefaultMetodo();
    var metodoOpts = metodosPago.map((m) =>
      `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
    ).join('');
    var tallerOpts = talleresConfeccion.map(t =>
      `<option value="${t.pk}">${t.nombre}</option>`
    ).join('');

    var row = document.createElement('div');
    row.className = 'item-row type-arreglo arreglo-row';
    row.innerHTML = `
      <div class="card-header">
        <i class="fas fa-tools"></i> Arreglo — Cliente trae
        <button type="button" class="btn-remove-item" title="Quitar"><i class="fas fa-times"></i></button>
      </div>
      <div class="card-body space-y-2">
        <input type="text" name="arreglo[${aidx}][descripcion]" placeholder="Descripción del arreglo…" required
          class="vr-input">
      </div>
      <div class="card-footer">
        <div class="vr-qty-row">
          <div class="vr-stepper">
            <button type="button" class="stepper-dec" aria-label="Disminuir">−</button>
            <span class="stepper-value">1</span>
            <button type="button" class="stepper-inc" aria-label="Aumentar">+</button>
          </div>
          <input type="hidden" name="arreglo[${aidx}][cantidad]" value="1" class="item-cantidad">
        </div>
        <div class="vr-price-row">
          <div class="vr-price-input-wrap">
            <span class="vr-price-sign">$</span>
            <input type="text" inputmode="decimal" name="arreglo[${aidx}][precio]" value="" data-pf placeholder="0" class="item-precio">
          </div>
          <div class="vr-metodo-chips"></div>
          <select name="arreglo[${aidx}][metodo_pago]" class="item-metodo">${metodoOpts}</select>
          <select name="arreglo[${aidx}][moneda]" class="item-moneda"><option value="ARS" selected>ARS</option><option value="USD">USD</option></select>
        </div>
      </div>
      <div class="card-extra">
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label class="block text-[10px] font-bold text-rose-700 dark:text-rose-300 uppercase tracking-wide mb-0.5">Taller <span class="font-normal normal-case text-rose-500">(opcional)</span></label>
            <select name="arreglo[${aidx}][taller_confeccion_id]" class="vr-select text-xs">
              <option value="">— Sin taller —</option>
              ${tallerOpts}
            </select>
          </div>
          <div>
            <label class="block text-[10px] font-bold text-rose-700 dark:text-rose-300 uppercase tracking-wide mb-0.5">Notas producción</label>
            <input type="text" name="arreglo[${aidx}][notas]" placeholder="Detalles…" class="vr-input text-xs">
          </div>
        </div>
      </div>
    `;
    document.getElementById('itemsContainer').appendChild(row);
    PrecioFormatter.init(row);
    setupCurrencyToggle(row);
    filterMetodosByCanal();
    toggleSenaVisibility();
    updateEmptyState();

    row.querySelector('.item-precio').addEventListener('input', recalcTotal);
    row.querySelector('.btn-remove-item').addEventListener('click', function() { removeItemWithAnimation(row); });
    setupStepper(row);
    return row;
  }

  // ── PREFILL PRE-SELECT ────────────────────────
  function tryPrefillPreselect(idx, acInput) {
    if (!prefillReferenceItems || !prefillReferenceItems.length) return;
    var ref = prefillReferenceItems[prefillRefIdx];
    if (!ref || !ref.matched || !ref.modelo_pk || ref.stock_disponible <= 0) {
      prefillRefIdx++;
      if (prefillRefIdx < prefillReferenceItems.length) tryPrefillPreselect(idx, acInput);
      return;
    }
    if (ref.modelo_nombre && ref.modelo_color && ref.modelo_talle) {
      acInput.value = ref.modelo_nombre + ' · ' + ref.modelo_color + ' · ' + ref.modelo_talle;
      const modelo = modelosStock.find(m => String(m.pk) === String(ref.modelo_pk));
      if (modelo) {
        const row = acInput.closest('.item-row');
        const pkInput = row.querySelector('.item-modelo-pk-input');
        const precioInput = row.querySelector('.item-precio');
        const metodoSel = row.querySelector('.item-metodo');
        if (pkInput) pkInput.value = modelo.pk;
        const metodoId = metodoSel ? metodoSel.value : '';
        PrecioFormatter.set(precioInput, getPrecio(modelo.precio_lista, metodoId));
        const talleLabel = modelo.talle === 'UNI' ? 'Único' : modelo.talle;
        row.dataset.itemLabel = modelo.nombre + ' · ' + modelo.color + ' · ' + talleLabel;
        recalcTotal();
      }
    }
    prefillRefIdx++;
  }

  // ── AUTO-ADD PREFILL ITEMS (uses new cascading card structure with chips shown) ──
  function autoAddPrefillItems() {
    if (window.__KOUX_NP_CFG__.prefillSource === 'mercadolibre' || window.__KOUX_NP_CFG__.prefillSource === 'woocommerce') return;
    if (!prefillReferenceItems || !prefillReferenceItems.length) return;
    var existingRows = document.querySelectorAll('#itemsContainer > .item-row:not(.producir-row)');
    if (existingRows.length > 1) return;

    prefillReferenceItems.forEach(function(ref) {
      if (!ref.matched || !ref.modelo_pk || ref.stock_disponible <= 0) return;
      const modelo = modelosStock.find(m => String(m.pk) === String(ref.modelo_pk));
      if (!modelo) return;

      const idx = itemIndex++;
      const defMetodo = getDefaultMetodo();
      const metodoOpts = metodosPago.map((m) =>
        `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
      ).join('');
      const talleLabel = modelo.talle === 'UNI' ? 'Único' : modelo.talle;

      // Prefilled cards use same structure as new cascading cards, but cascading fields are hidden since data is complete
      const html = `
        <div class="item-row type-stock" data-index="${idx}" data-item-label="${modelo.nombre} · ${modelo.color} · ${talleLabel}">
          <div class="card-header">
            <i class="fas fa-box"></i> Stock
            <button type="button" class="btn-remove-item" title="Quitar"><i class="fas fa-times"></i></button>
          </div>
          <div class="card-body">
            <input type="hidden" name="items[${idx}][modelo_pk]" class="item-modelo-pk-input" value="${modelo.pk}">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-bold text-sm text-slate-800 dark:text-slate-100">${modelo.nombre}</span>
              <span class="vr-chip">${modelo.color}</span>
              <span class="vr-chip">${talleLabel}</span>
            </div>
          </div>
          <div class="card-footer">
            <div class="vr-qty-row">
              <div class="vr-stepper">
                <button type="button" class="stepper-dec" aria-label="Disminuir">−</button>
                <span class="stepper-value">${ref.cantidad}</span>
                <button type="button" class="stepper-inc" aria-label="Aumentar">+</button>
              </div>
              <input type="hidden" name="items[${idx}][cantidad]" value="${ref.cantidad}" class="item-cantidad">
            </div>
            <div class="vr-price-row">
              <div class="vr-price-input-wrap">
                <span class="vr-price-sign">$</span>
                <input type="text" inputmode="decimal" name="items[${idx}][precio]" value="${ref.precio}" data-pf class="item-precio">
              </div>
              <div class="vr-metodo-chips"></div>
              <select name="items[${idx}][metodo_pago]" class="item-metodo">${metodoOpts}</select>
              <select name="items[${idx}][moneda]" class="item-moneda"><option value="ARS" selected>ARS</option><option value="USD">USD</option></select>
            </div>
          </div>
        </div>`;
      const container = document.getElementById('itemsContainer');
      container.insertAdjacentHTML('beforeend', html);
      const row = container.querySelector(`.item-row[data-index="${idx}"]`);
      PrecioFormatter.init(row);
      setupCurrencyToggle(row);
      filterMetodosByCanal();
      row.querySelector('.item-precio').addEventListener('input', recalcTotal);
      row.querySelector('.item-metodo').addEventListener('change', updatePricesByCanal);
      row.querySelector('.btn-remove-item').addEventListener('click', function() { removeItemWithAnimation(row); });
      setupStepper(row);
      prefillRefIdx++;
    });
    updatePricesByCanal();
    recalcTotal();
    toggleSenaVisibility();
    updateEmptyState();
  }

  // ── IMAGE PREVIEW ─────────────────────────────
  function setupImageHandling() {
    var input = document.getElementById('imagenesInput');
    var preview = document.getElementById('imagenesPreview');
    var emptyEl = document.getElementById('vrImagenesEmptyState');
    var countEl = document.getElementById('vrImagenesCount');
    var dropzone = document.getElementById('vrDropzone');
    var cameraBtn = document.getElementById('vrCameraBtn');
    var galleryBtn = document.getElementById('vrGalleryBtn');

    function openFilePicker(capture) {
      if (capture) { input.setAttribute('capture', 'environment'); }
      else { input.removeAttribute('capture'); }
      input.click();
    }

    if (cameraBtn) cameraBtn.addEventListener('click', function() { openFilePicker(true); });
    if (galleryBtn) galleryBtn.addEventListener('click', function() { openFilePicker(false); });

    if (dropzone) {
      dropzone.addEventListener('click', function() { input.click(); });
      dropzone.addEventListener('dragover', function(e) { e.preventDefault(); this.classList.add('drag-over'); });
      dropzone.addEventListener('dragleave', function() { this.classList.remove('drag-over'); });
      dropzone.addEventListener('drop', function(e) {
        e.preventDefault();
        this.classList.remove('drag-over');
        if (e.dataTransfer.files.length) {
          input.files = e.dataTransfer.files;
          input.dispatchEvent(new Event('change'));
        }
      });
    }

    input.addEventListener('change', function() {
      preview.innerHTML = '';
      const files = Array.from(this.files).filter(f => f.type.startsWith('image/'));
      if (countEl) countEl.textContent = String(files.length);
      if (files.length === 0) {
        preview.classList.add('hidden');
        if (emptyEl) emptyEl.classList.remove('hidden');
        return;
      }
      preview.classList.remove('hidden');
      if (emptyEl) emptyEl.classList.add('hidden');
      files.forEach((file, fi) => {
        const reader = new FileReader();
        reader.onload = function(e) {
          const wrap = document.createElement('div');
          wrap.className = 'vr-img-thumb';
          const img = document.createElement('img');
          img.src = e.target.result;
          img.alt = file.name;
          wrap.appendChild(img);
          const removeBtn = document.createElement('button');
          removeBtn.type = 'button';
          removeBtn.className = 'img-remove';
          removeBtn.innerHTML = '<i class="fas fa-times"></i>';
          removeBtn.addEventListener('click', function() {
            wrap.remove();
            const remaining = preview.querySelectorAll('.vr-img-thumb').length;
            if (countEl) countEl.textContent = String(remaining);
            if (remaining === 0) { preview.classList.add('hidden'); if (emptyEl) emptyEl.classList.remove('hidden'); }
          });
          wrap.appendChild(removeBtn);
          preview.appendChild(wrap);
        };
        reader.readAsDataURL(file);
      });
    });
  }

  // ── ACCORDION (mobile panels) ─────────────────
  function setupAccordion() {
    document.querySelectorAll('[data-panel-toggle]').forEach(function(header) {
      header.addEventListener('click', function() {
        const target = this.dataset.panelToggle;
        const body = document.querySelector(`[data-panel-body="${target}"]`);
        const chevron = document.querySelector(`[data-panel-chevron="${target}"]`);
        if (!body) return;
        body.classList.toggle('collapsed');
        if (chevron) chevron.classList.toggle('open');
      });
    });
  }

  // ── REINDEX FORM ROWS ───────────────────────
  function reindexFormRows() {
    var stockIdx = 0;
    document.querySelectorAll('#itemsContainer > .item-row.type-stock:not(.producir-row)').forEach(row => {
      row.dataset.index = stockIdx;
      row.querySelectorAll('input, select, textarea').forEach(el => {
        if (el.name) el.name = el.name.replace(/^items\[\d+\]/, `items[${stockIdx}]`);
      });
      stockIdx++;
    });
    var customIdx = 0;
    document.querySelectorAll('#itemsContainer > .item-row.type-custom').forEach(row => {
      row.querySelectorAll('input, select, textarea').forEach(el => {
        if (el.name) el.name = el.name.replace(/^custom\[\d+\]/, `custom[${customIdx}]`);
      });
      customIdx++;
    });
    var prodIdx = 0;
    document.querySelectorAll('#itemsContainer > .item-row.type-producir').forEach(row => {
      row.querySelectorAll('input, select, textarea').forEach(el => {
        if (el.name) el.name = el.name.replace(/^producir\[\d+\]/, `producir[${prodIdx}]`);
      });
      prodIdx++;
    });
    var arregloIdx = 0;
    document.querySelectorAll('#itemsContainer > .item-row.type-arreglo').forEach(row => {
      row.querySelectorAll('input, select, textarea').forEach(el => {
        if (el.name) el.name = el.name.replace(/^arreglo\[\d+\]/, `arreglo[${arregloIdx}]`);
      });
      arregloIdx++;
    });
  }

  // ── SUBMIT VALIDATION ───────────────────────
  document.getElementById('ventaRapidaForm').addEventListener('submit', function(e) {
    if (this.dataset.submitting === '1') { e.preventDefault(); return; }
    hideVentaRapidaBanner();
    clearStockRowHighlight();

    var canalSubmit = document.getElementById('id_canal');
    var clienteSubmit = document.getElementById('id_cliente');
    if (canalSubmit && clienteSubmit) {
      const canalData = canalDataMap[String(canalSubmit.value)] || {};
      const modo = canalData.modo || 'otro';
      if (modo === 'uruguay' && CLIENTE_URUGUAY_PK) clienteSubmit.value = String(CLIENTE_URUGUAY_PK);
      else if (modo === 'otro') clienteSubmit.selectedIndex = 0;
    }

    document.querySelectorAll('.row-error-msg').forEach(el => el.remove());
    document.querySelectorAll('.item-row[data-has-error]').forEach(el => el.removeAttribute('data-has-error'));

    var hasErrors = false;
    var incompleteRows = false;

    var allRows = document.querySelectorAll('#itemsContainer > .item-row');
    if (allRows.length === 0) {
      hasErrors = true;
      incompleteRows = true;
      showVentaRapidaBanner([{ text: 'Agregá al menos un ítem al pedido (Stock, Libre o Producir).' }]);
    }

    document.querySelectorAll('.item-row').forEach(row => {
      // Stock rows — check cascading fields (modelo autocomplete + color + talle)
      const stockAc = row.querySelector('.vr-modelo-ac');
      const stockPk = row.querySelector('.item-modelo-pk-input');
      const stockColor = row.querySelector('.vr-color-select');
      const stockTalle = row.querySelector('.vr-talle-select');
      if (stockAc) {
        if (!stockPk || !stockPk.value) {
          hasErrors = true;
          incompleteRows = true;
          row.setAttribute('data-has-error', '1');
          row.classList.add('shake-error');
          const msg = document.createElement('p');
          msg.className = 'row-error-msg';
          msg.innerHTML = '<i class="fas fa-exclamation-circle mr-1"></i>Seleccioná modelo, color y talle.';
          row.querySelector('.card-body')?.appendChild(msg);
        }
      }

      // Producir rows — check cascading fields (modelo ac + color + talle)
      const producirAc = row.querySelector('.vr-producir-ac');
      const producirPk = row.querySelector('.producir-modelo-pk-input');
      const prodColor = row.querySelector('.vr-producir-color');
      const prodTalle = row.querySelector('.vr-producir-talle');
      if (producirAc) {
        if (!producirPk || !producirPk.value) {
          hasErrors = true;
          incompleteRows = true;
          row.setAttribute('data-has-error', '1');
          row.classList.add('shake-error');
          const msg = document.createElement('p');
          msg.className = 'row-error-msg';
          msg.innerHTML = '<i class="fas fa-exclamation-circle mr-1"></i>Seleccioná modelo, color y talle.';
          row.querySelector('.card-body')?.appendChild(msg);
        }
      }

      // Arreglo rows
      const arregloDesc = row.querySelector('input[name^="arreglo["]');
      if (arregloDesc && !arregloDesc.value.trim()) {
        hasErrors = true;
        incompleteRows = true;
        row.setAttribute('data-has-error', '1');
        row.classList.add('shake-error');
        const msg = document.createElement('p');
        msg.className = 'row-error-msg';
        msg.innerHTML = '<i class="fas fa-exclamation-circle mr-1"></i>Describí el arreglo.';
        row.querySelector('.card-body')?.appendChild(msg);
      }

      // Custom rows
      const customDesc = row.querySelector('input[name^="custom["]');
      if (customDesc && !customDesc.value.trim()) {
        hasErrors = true;
        incompleteRows = true;
        row.setAttribute('data-has-error', '1');
        row.classList.add('shake-error');
        const msg = document.createElement('p');
        msg.className = 'row-error-msg';
        msg.innerHTML = '<i class="fas fa-exclamation-circle mr-1"></i>Describí el artículo.';
        row.querySelector('.card-body')?.appendChild(msg);
      }
    });

    var stockBullets = validateAggregatedStock();
    if (stockBullets.length) hasErrors = true;
    var bannerBullets = [...stockBullets];
    if (incompleteRows) {
      bannerBullets.unshift({ text: 'Hay líneas incompletas. Revisá los mensajes en rojo.' });
    }
    if (bannerBullets.length) showVentaRapidaBanner(bannerBullets);

    if (hasErrors) {
      e.preventDefault();
      if (isMobile()) {
        showMobileToast(incompleteRows ? 'Completá todos los items antes de confirmar' : 'Revisá el stock antes de confirmar');
        // Scroll to first error
        document.querySelector('.item-row[data-has-error]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      } else {
        const bannerEl = document.getElementById('ventaRapidaBanner');
        if (bannerEl && !bannerEl.classList.contains('hidden')) {
          bannerEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else {
          document.querySelector('.item-row[data-has-error]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      }
      return;
    }

    // Reindexar filas antes de enviar para garantizar orden limpio en el POST
    reindexFormRows();

    // Garantizar que montoSena y monedaSena se envíen con el formulario
    var senaInput = document.getElementById('montoSena');
    var senaMoneda = document.getElementById('monedaSena');
    if (senaInput) {
      senaInput.setAttribute('form', 'ventaRapidaForm');
      if (!this.contains(senaInput)) {
        let hiddenSena = this.querySelector('input[name="monto_sena"]');
        if (!hiddenSena) {
          hiddenSena = document.createElement('input');
          hiddenSena.type = 'hidden';
          hiddenSena.name = 'monto_sena';
          this.appendChild(hiddenSena);
        }
        hiddenSena.value = senaInput.value;
      }
    }
    if (senaMoneda) {
      senaMoneda.setAttribute('form', 'ventaRapidaForm');
      if (!this.contains(senaMoneda)) {
        let hiddenMon = this.querySelector('input[name="moneda_sena"]');
        if (!hiddenMon) {
          hiddenMon = document.createElement('input');
          hiddenMon.type = 'hidden';
          hiddenMon.name = 'moneda_sena';
          this.appendChild(hiddenMon);
        }
        hiddenMon.value = senaMoneda.value;
      }
    }

    this.dataset.submitting = '1';
    var btn = document.getElementById('btnConfirmarVentaRapida');
    if (btn) {
      btn.disabled = true;
      btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando…';
    }
  });

  // Clear errors on input
  document.getElementById('itemsContainer').addEventListener('change', function(e) {
    hideVentaRapidaBanner();
    clearStockRowHighlight();
    var row = e.target.closest('.item-row[data-has-error]');
    if (!row) return;
    row.querySelectorAll('.row-error-msg').forEach(el => el.remove());
    row.removeAttribute('data-has-error');
    row.classList.remove('shake-error');
  });

  document.getElementById('itemsContainer').addEventListener('input', function(e) {
    if (!e.target.matches('.item-cantidad, .item-precio')) return;
    hideVentaRapidaBanner();
    clearStockRowHighlight();
  });

  // ── CLIENTE AUTOFILL ──────────────────────────
  var clienteSelect = document.getElementById('id_cliente');
  var telefonoCliente = document.getElementById('id_telefono_cliente');
  var emailCliente = document.getElementById('id_email_cliente');
  var direccionCliente = document.getElementById('id_direccion_cliente');
  var nombreComprador = document.getElementById('id_nombre_comprador');
  if (clienteSelect && telefonoCliente && direccionCliente) {
    clienteSelect.addEventListener('change', function() {
      const opt = this.selectedOptions[0];
      if (this.value && opt) {
        telefonoCliente.value = opt.dataset.telefono || '';
        if (emailCliente) emailCliente.value = opt.dataset.email || '';
        direccionCliente.value = opt.dataset.direccion || '';
      } else {
        telefonoCliente.value = '';
        if (emailCliente) emailCliente.value = '';
        direccionCliente.value = '';
      }
      updateClienteBadge();
    });
  }
  if (nombreComprador) {
    nombreComprador.addEventListener('input', updateClienteBadge);
  }

  // ── DNI/CUIT AUTO FORMAT ──────────────────────
  var dniInput = document.getElementById('id_dni_cuit_cuil');
  if (dniInput) {
    dniInput.addEventListener('input', function(e) {
      let val = this.value.replace(/\D/g, '');
      if (val.length > 11) val = val.substring(0, 11);
      
      if (val.length === 11) {
        this.value = val.substring(0, 2) + '-' + val.substring(2, 10) + '-' + val.substring(10, 11);
      } else if (val.length > 3 && val.length <= 8) {
        this.value = new Intl.NumberFormat('es-AR').format(val).replace(/,/g, '.');
      } else {
        this.value = val;
      }
    });
  }

  // ── ENVIO HANDLING ────────────────────────────
  var costoEnvioInput = document.getElementById('costoEnvioInput');
  var requiereEnvioChk = document.getElementById('requiereEnvio');
  if (costoEnvioInput) costoEnvioInput.addEventListener('input', recalcTotal);
  if (requiereEnvioChk) requiereEnvioChk.addEventListener('change', recalcTotal);

  // ── SEÑA ──────────────────────────────────────
  document.getElementById('montoSena').addEventListener('input', recalcTotal);

  document.getElementById('btnAgregarItem').addEventListener('click', function() {
    var row = addStockItem();
    if (isMobile() && row) {
      openBottomSheetModelos(modelosStock, function(m) {
        if (row.__onModeloSelected) row.__onModeloSelected(m.nombre, m.genero);
      }, '');
    }
  });
  document.getElementById('btnAgregarCustom').addEventListener('click', function() {
    var row = addCustomItem();
    if (isMobile() && row) {
      const descInput = row.querySelector('input[name$="[descripcion]"]');
      if (descInput) {
        setTimeout(function() { descInput.focus(); }, 60);
      }
    }
  });
  document.getElementById('btnAgregarProducir').addEventListener('click', function() {
    var row = addProducirItem();
    if (isMobile() && row) {
      openBottomSheetModelos(prodTodos, function(m) {
        if (row.__onModeloSelected) row.__onModeloSelected(m.nombre, m.genero);
      }, '');
    }
  });
  document.getElementById('btnAgregarArreglo').addEventListener('click', function() {
    var row = addArregloItem();
    if (isMobile() && row) {
      const descInput = row.querySelector('input[name$="[descripcion]"]');
      if (descInput) {
        setTimeout(function() { descInput.focus(); }, 60);
      }
    }
  });

  // ── CANAL SCROLL INDICATORS ──────────────────
  var canalContainer = document.getElementById('canalPillsContainer');
  if (canalContainer) {
    canalContainer.addEventListener('scroll', updateCanalScrollIndicators);
    window.addEventListener('resize', updateCanalScrollIndicators);
  }


  // ── INIT ──────────────────────────────────────
  kouxReady(function() {
    renderCanalPills();
    // Move bottom bar OUT of the <section> to escape contain:paint / content-visibility:auto
    // that break position:fixed. This physically relocates the node to document.body.
    (function() {
      var bar = document.getElementById('vrBottomBar');
      if (bar && bar.parentNode) {
        // Only move if not already at body level
        if (bar.parentNode !== document.body) {
          document.body.appendChild(bar);
        }
      }
    })();

    aplicarModoClienteVenta(false);
    filterMetodosByCanal();
    updatePricesByCanal();
    recalcTotal();
    toggleSenaVisibility();
    setupImageHandling();
    autoAddPrefillItems();
    setupAccordion();
    updateEmptyState();

    // Init PrecioFormatter on all data-pf inputs
    PrecioFormatter.init();

    // Setup currency toggle on existing rows (Django-preloaded or prefill)
    document.querySelectorAll('#itemsContainer .item-row').forEach(setupCurrencyToggle);
    // Setup seña currency toggle
    setupSenaCurrencyToggle();
  });

})();

/* ── Panel accordion toggle with max-height animation ── */
function togglePanel(h) {
  h.classList.toggle('open');
  var b = h.nextElementSibling;
  if (b) b.classList.toggle('open');
}

/* ── Integraciones y Vínculos Externos ── */
function actualizarOpcionesOrdenesExternas() {
  var sel = document.getElementById('vinculoSelectSource');
  if (!sel) return;
  var src = sel.value;
  var grpWoo = document.getElementById('optgroupWoo');
  var grpML = document.getElementById('optgroupML');
  if (grpWoo && grpML) {
    if (src === 'woocommerce') {
      grpWoo.style.display = '';
      grpML.style.display = 'none';
    } else {
      grpWoo.style.display = 'none';
      grpML.style.display = '';
    }
  }
}

function seleccionarOrdenCandidata(sel) {
  var val = sel.value;
  if (!val) return;
  var opt = sel.options[sel.selectedIndex];
  var extInput = document.getElementById('vinculoInputExternalId');
  if (extInput) {
    extInput.value = val;
  }
  var src = opt.getAttribute('data-source');
  var srcSelect = document.getElementById('vinculoSelectSource');
  if (src && srcSelect) {
    srcSelect.value = src;
    actualizarOpcionesOrdenesExternas();
  }
}

kouxReady(function() {
  actualizarOpcionesOrdenesExternas();
});

function expandPedidoCambio() {
  var panel = document.getElementById('pedido-cambio');
  if (panel) {
    var header = panel.querySelector('.pd-panel-header');
    var body = panel.querySelector('.pd-panel-body');
    if (header && body) {
      header.classList.add('open');
      body.classList.add('open');
    }
  }
}

/* ── Inline Add Item Logic ── */
var todosModelos = window.__KOUX_DP_CFG__.todosModelos;
var modelosConStock = window.__KOUX_DP_CFG__.modelosConStock;
var metodosPago = window.__KOUX_DP_CFG__.metodosPago;
var clientesContacto = window.__KOUX_DP_CFG__.clientesContacto;
var GENERO_COLORS = { M: '#4f46e5', F: '#ec4899', U: '#64748b' };

function initMayoristaAutofill() {
  var clienteSelect = document.getElementById('id_cliente');
  var telefonoInput = document.getElementById('id_telefono_cliente');
  var emailInput = document.getElementById('id_email_cliente');
  var direccionInput = document.getElementById('id_direccion_cliente');
  if (clienteSelect && clientesContacto) {
    clienteSelect.addEventListener('change', function() {
      const data = clientesContacto[this.value];
      if (data) {
        if (telefonoInput) telefonoInput.value = data.telefono || '';
        if (emailInput) emailInput.value = data.email || '';
        if (direccionInput) direccionInput.value = data.direccion || '';
      }
    });
  }
}

var itemIndex = 0;
var producirIndex = 0;
var customIndex = 0;
var arregloIndex = 0;

function isMobile() { return window.innerWidth < 768; }

function getCommittedQtyByModeloPk() {
  var committed = new Map();
  document.querySelectorAll('#itemsContainer > .pd-item-row.type-stock').forEach(function(row) {
    var pkInput = row.querySelector('.item-modelo-pk-input');
    if (!pkInput || !String(pkInput.value || '').trim()) return;
    var pk = String(pkInput.value).trim();
    var qty = parseInt(row.querySelector('.item-cantidad')?.value || '1', 10);
    if (!Number.isFinite(qty) || qty < 1) return;
    committed.set(pk, (committed.get(pk) || 0) + qty);
  });
  return committed;
}

function getUniqueModelos(data) {
  var seen = new Set(), result = [];
  (data || []).forEach(m => {
    var nom = (m.nombre || '').trim();
    if (!nom) return;
    var gen = m.genero || 'U';
    var key = nom.toLowerCase() + '|' + gen;
    if (!seen.has(key)) {
      seen.add(key);
      result.push({ nombre: nom, genero: gen });
    }
  });
  return result.sort((a, b) => a.nombre.localeCompare(b.nombre));
}

function getColorsForModelo(dataArray, nombre, genero) {
  var gen = genero || 'U';
  var normNombre = (nombre || '').trim().toLowerCase();
  var colors = [...new Set((dataArray || []).filter(m => (m.nombre || '').trim().toLowerCase() === normNombre && (m.genero || 'U') === gen).map(m => m.color).filter(Boolean))];
  return colors.sort();
}

function getTallesForModeloColor(dataArray, nombre, genero, color) {
  var gen = genero || 'U';
  var normNombre = (nombre || '').trim().toLowerCase();
  return (dataArray || []).filter(m => 
    (m.nombre || '').trim().toLowerCase() === normNombre && 
    (m.genero || 'U') === gen && 
    m.color === color
  );
}

function getDefaultMetodo() {
  var firstMetodo = document.querySelector('select[name$="_metodo_pago"]');
  if (firstMetodo) return firstMetodo.value;
  return metodosPago.length > 0 ? String(metodosPago[0].pk) : '';
}

function createModeloAutocomplete(input, dataArray, onModeloSelect) {
  var wrapper = input.parentElement;
  wrapper.classList.add('vr-autocomplete-wrapper');
  var dropdown = wrapper.querySelector('.vr-autocomplete-dropdown');
  if (!dropdown) {
    dropdown = document.createElement('div');
    dropdown.className = 'vr-autocomplete-dropdown';
    wrapper.appendChild(dropdown);
  }
  var highlightedIdx = -1;
  var currentResults = [];

  function getUniqueWithStock() {
    var seen = new Set();
    var committed = getCommittedQtyByModeloPk();
    var isStockData = dataArray.some(x => x.stock_disponible !== undefined && x.stock_disponible !== 9999);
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
    var all = getUniqueWithStock();
    if (!query || query.length < 1) return all.slice(0, 30);
    var q = normalizeSearchStr(query);
    return all.filter(o => normalizeSearchStr(o.nombre).includes(q)).slice(0, 30);
  }

  function renderDropdown(results) {
    currentResults = results;
    highlightedIdx = results.length > 0 ? 0 : -1;
    if (!results.length) { dropdown.classList.remove('open'); dropdown.innerHTML = ''; return; }
    dropdown.classList.add('open');
    var committed = getCommittedQtyByModeloPk();
    var isStockData = dataArray.some(x => x.stock_disponible !== undefined && x.stock_disponible !== 9999);
    dropdown.innerHTML = results.map((r, i) => {
      const rNom = (r.nombre || '').trim().toLowerCase();
      const rGen = r.genero || 'U';
      const genderColor = GENERO_COLORS[r.genero] || GENERO_COLORS.U;
      const generoLabel = r.genero === 'M' ? 'Hombre' : r.genero === 'F' ? 'Mujer' : r.genero === 'A' ? 'Niñx' : 'Unisex';
      let stockBadge = '';
      if (isStockData) {
        const totalStock = dataArray
          .filter(m => (m.nombre || '').trim().toLowerCase() === rNom && (m.genero || 'U') === rGen)
          .reduce((sum, m) => sum + Math.max(0, (m.stock_disponible || 0) - (committed.get(String(m.pk)) || 0)), 0);
        stockBadge = '<span class="ac-stock">' + totalStock + ' disp.</span>';
      }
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

  var _acOpening = false;
  function triggerAutocompleteMobile(e) {
    if (isMobile()) {
      if (e) {
        e.preventDefault();
        e.stopPropagation();
      }
      input.blur();
      if (_acOpening) return;
      _acOpening = true;
      setTimeout(function() { _acOpening = false; }, 400);
      openBottomSheetModelos(dataArray, onModeloSelect);
      return;
    }
  }

  input.addEventListener('focus', function(e) {
    if (isMobile()) {
      triggerAutocompleteMobile(e);
      return;
    }
    this.select();
    var results = filterResults(this.value);
    renderDropdown(results);
  });

  input.addEventListener('click', function(e) {
    if (isMobile()) {
      triggerAutocompleteMobile(e);
      return;
    }
    this.select();
    var results = filterResults(this.value);
    renderDropdown(results);
  });

  input.addEventListener('input', function() {
    if (isMobile()) return;
    var results = filterResults(this.value);
    renderDropdown(results);
  });

  input.addEventListener('keydown', function(e) {
    var items = dropdown.querySelectorAll('.vr-autocomplete-option');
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

/* ── Bottom Sheet (mobile model search) ── */
var _sheetOnSelect = null;
var _sheetOptions = [];
var _sheetCurrentResults = [];

function normalizeSearchStr(str) {
  return (str || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .trim();
}

function openBottomSheetModelos(dataArray, onSelect) {
  _sheetOnSelect = function(m) { onSelect({ nombre: m.nombre, genero: m.genero }); };
  var unique = getUniqueModelos(dataArray);
  var committed = getCommittedQtyByModeloPk();
  var isStockData = dataArray.some(x => x.stock_disponible !== undefined && x.stock_disponible !== 9999);

  _sheetOptions = unique.map(m => {
    var totalStock = 0;
    var mNom = (m.nombre || '').trim().toLowerCase();
    var mGen = m.genero || 'U';
    if (isStockData) {
      totalStock = dataArray
        .filter(x => (x.nombre || '').trim().toLowerCase() === mNom && (x.genero || 'U') === mGen)
        .reduce((sum, x) => sum + Math.max(0, (x.stock_disponible || 0) - (committed.get(String(x.pk)) || 0)), 0);
    } else {
      totalStock = 9999;
    }
    var modelItems = dataArray.filter(x => (x.nombre || '').trim().toLowerCase() === mNom && (x.genero || 'U') === mGen);
    var colors = [...new Set(modelItems.map(x => x.color).filter(Boolean))];
    var talles = [...new Set(modelItems.map(x => x.talle).filter(Boolean))];
    var generoLabel = m.genero === 'M' ? 'hombre masculino' : m.genero === 'F' ? 'mujer femenino' : m.genero === 'A' ? 'ninx accesorio ninos ninas' : 'unisex';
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

  searchInput.value = '';
  if (clearBtn) clearBtn.classList.add('hidden');
  renderSheetModelos(_sheetOptions);
  overlay.classList.add('open');
  sheet.classList.add('open');
  sheet.style.transform = '';
  document.body.style.overflow = 'hidden';
  setTimeout(function() { searchInput.focus(); }, 120);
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
  document.body.style.overflow = '';
  _sheetOnSelect = null;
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
    var genderColor = GENERO_COLORS[r.genero] || GENERO_COLORS.U;
    var generoLabel = r.genero === 'M' ? 'Hombre' : r.genero === 'F' ? 'Mujer' : r.genero === 'A' ? 'Niñx' : 'Unisex';
    var colorPreview = r.colors && r.colors.length ? ' · ' + r.colors.slice(0, 3).join(', ') + (r.colors.length > 3 ? '...' : '') : '';
    var stockBadge = r.isStock
      ? '<span class="bs-stock">' + r.stock_disponible + ' disp.</span>'
      : '<span class="bs-stock font-bold text-purple-600 bg-purple-50 dark:bg-purple-950/50 dark:text-purple-300">A fabricar</span>';

    return '<div class="vr-bottom-sheet-option" data-index="' + i + '">'
      + '<span class="ac-gender-dot" style="background:' + genderColor + '; width:12px;height:12px;"></span>'
      + '<div style="flex:1;min-width:0">'
      + '<div class="bs-name">' + r.nombre + '</div>'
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
    return;
  }

  var words = q.split(/\s+/).filter(Boolean);
  var filtered = _sheetOptions.filter(o => {
    return words.every(w => o.searchIndex.includes(w));
  }).slice(0, 60);

  renderSheetModelos(filtered);
}

document.getElementById('vrSheetOverlay')?.addEventListener('click', closeBottomSheet);

var pdSearchInputEl = document.getElementById('vrSheetSearchInput');
if (pdSearchInputEl) {
  pdSearchInputEl.addEventListener('input', doSheetFilter);
  pdSearchInputEl.addEventListener('keydown', function(e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (_sheetCurrentResults && _sheetCurrentResults.length === 1 && _sheetOnSelect) {
        _sheetOnSelect(_sheetCurrentResults[0]);
        closeBottomSheet();
      } else {
        pdSearchInputEl.blur();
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
    var sheet = document.getElementById('vrBottomSheet');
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

function updateColorChips(container, dataArray, nombre, genero, onColorClick) {
  container.innerHTML = '';
  getColorsForModelo(dataArray, nombre, genero).forEach(c => {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'vr-color-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95';
    btn.dataset.color = c;
    btn.textContent = c;
    btn.addEventListener('click', function() {
      container.querySelectorAll('.vr-color-chip').forEach(x => {
        x.classList.remove('active');
        x.className = 'vr-color-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95';
      });
      this.classList.add('active');
      this.className = 'vr-color-chip active px-3 py-1.5 text-xs border border-indigo-600 rounded-lg font-bold bg-indigo-600 text-white transition active:scale-95';
      if (onColorClick) onColorClick(c);
    });
    container.appendChild(btn);
  });
  container.style.display = '';
  var firstColor = container.querySelector('.vr-color-chip');
  if (firstColor) firstColor.click();
}

function updateTalleChips(container, dataArray, nombre, genero, color, onTalleClick) {
  container.innerHTML = '';
  getTallesForModeloColor(dataArray, nombre, genero, color).forEach(t => {
    var used = getCommittedQtyByModeloPk().get(String(t.pk)) || 0;
    var eff = t.stock_disponible - used;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'vr-talle-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95' + (eff <= 0 ? ' opacity-40 cursor-not-allowed disabled' : '');
    btn.dataset.pk = t.pk;
    btn.dataset.precio = t.precio_lista;
    btn.dataset.talle = t.talle;
    btn.disabled = eff <= 0;
    btn.innerHTML = t.talle + ' <span class="text-[10px] font-normal">(' + eff + ')</span>';
    btn.addEventListener('click', function() {
      container.querySelectorAll('.vr-talle-chip').forEach(c => {
        c.classList.remove('active');
        if (c.disabled) {
          c.className = 'vr-talle-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95 opacity-40 cursor-not-allowed disabled';
        } else {
          c.className = 'vr-talle-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95';
        }
      });
      this.classList.add('active');
      this.className = 'vr-talle-chip active px-3 py-1.5 text-xs border border-indigo-600 rounded-lg font-bold bg-indigo-600 text-white transition active:scale-95';
      if (onTalleClick) onTalleClick(t.pk, t.precio_lista, t.talle);
    });
    container.appendChild(btn);
  });
  container.style.display = '';
  var firstAvail = container.querySelector('.vr-talle-chip:not(.disabled)');
  if (firstAvail) firstAvail.click();
}

function setupStepper(row) {
  var stepper = row.querySelector('.vr-stepper');
  if (!stepper) return;
  var decBtn = stepper.querySelector('.stepper-dec');
  var incBtn = stepper.querySelector('.stepper-inc');
  var valueEl = stepper.querySelector('.stepper-value');
  var hiddenInput = row.querySelector('.item-cantidad');
  if (!decBtn || !incBtn || !valueEl || !hiddenInput) return;

  function getVal() { return parseInt(hiddenInput.value || '1', 10); }

  function setVal(v) {
    var val = Math.max(1, v);
    hiddenInput.value = val;
    valueEl.textContent = val;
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

function removeEmptyStateIfNeeded() {
  var es = document.getElementById('itemsEmptyState');
  if (es) es.remove();
}

function addStockItem() {
  removeEmptyStateIfNeeded();
  var idx = itemIndex++;
  var defMetodo = getDefaultMetodo();
  var metodoOpts = metodosPago.map((m) =>
    `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
  ).join('');

  var row = document.createElement('div');
  row.className = 'pd-item-row type-stock';
  row.innerHTML = `
    <div class="pd-card-header">
      <i class="fas fa-box"></i> Stock (Nuevo)
      <button type="button" class="btn-remove-item" onclick="this.closest('.pd-item-row').remove(); recalcTotal();" title="Quitar"><i class="fas fa-times"></i></button>
    </div>
    <div class="pd-card-body space-y-3">
      <input type="hidden" name="items[${idx}][modelo_pk]" class="item-modelo-pk-input" form="pedidoEditForm" required>
      <div>
        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Buscar Modelo</label>
        <div class="relative">
          <input type="text" class="pd-input w-full vr-modelo-ac" placeholder="Escribí para buscar modelo…" autocomplete="off" required>
        </div>
      </div>
      <div class="vr-cascade-row space-y-3" style="display:none">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Color</label>
          <div class="vr-color-chips flex flex-wrap gap-1.5"></div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Talle</label>
          <div class="vr-talle-chips flex flex-wrap gap-1.5"></div>
        </div>
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Precio Cobrado</label>
          <div class="relative">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-slate-500 text-sm">$</span>
            <input type="text" inputmode="decimal" name="items[${idx}][precio]" value="" placeholder="0" class="pd-input w-full pl-7 text-right font-bold item-precio" data-pf form="pedidoEditForm" required>
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cantidad</label>
          <div class="flex items-center gap-1 mt-1 vr-stepper">
            <button type="button" class="stepper-dec w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">−</button>
            <span class="stepper-value w-10 text-center font-bold">1</span>
            <button type="button" class="stepper-inc w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">+</button>
            <input type="hidden" name="items[${idx}][cantidad]" value="1" class="item-cantidad" form="pedidoEditForm">
          </div>
        </div>
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Método de Pago</label>
          <select name="items[${idx}][metodo_pago]" class="pd-select w-full item-metodo" form="pedidoEditForm" required>${metodoOpts}</select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Moneda</label>
          <select name="items[${idx}][moneda]" class="pd-select w-full item-moneda" form="pedidoEditForm" required>
            <option value="ARS" selected>ARS</option>
            <option value="USD">USD</option>
          </select>
        </div>
      </div>
    </div>
  `;

  document.getElementById('itemsContainer').appendChild(row);
  setupStepper(row);
  if (typeof PrecioFormatter !== 'undefined') PrecioFormatter.init(row);

  var priceInput = row.querySelector('.item-precio');
  priceInput.addEventListener('input', recalcTotal);

  var acInput = row.querySelector('.vr-modelo-ac');
  var cascadeRow = row.querySelector('.vr-cascade-row');
  var colorContainer = row.querySelector('.vr-color-chips');
  var talleContainer = row.querySelector('.vr-talle-chips');
  var pkInput = row.querySelector('.item-modelo-pk-input');

  function onModeloSelected(nombre, genero) {
    acInput.value = nombre;
    cascadeRow.style.display = 'block';
    colorContainer.innerHTML = '';
    talleContainer.innerHTML = '';
    pkInput.value = '';

    updateColorChips(colorContainer, modelosConStock, nombre, genero, function(color) {
      updateTalleChips(talleContainer, modelosConStock, nombre, genero, color, function(pk, precioLista, talle) {
        pkInput.value = pk;
        if (typeof PrecioFormatter !== 'undefined') {
          PrecioFormatter.set(priceInput, precioLista);
        } else {
          priceInput.value = precioLista;
        }
        recalcTotal();
      });
    });
  }

  row.__onModeloSelected = onModeloSelected;

  createModeloAutocomplete(acInput, modelosConStock, function(mSelected) {
    onModeloSelected(mSelected.nombre, mSelected.genero);
  });

  return row;
}

function addProducirItem() {
  removeEmptyStateIfNeeded();
  var idx = producirIndex++;
  var defMetodo = getDefaultMetodo();
  var metodoOpts = metodosPago.map((m) =>
    `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
  ).join('');

  var row = document.createElement('div');
  row.className = 'pd-item-row type-producir';
  row.innerHTML = `
    <div class="pd-card-header">
      <i class="fas fa-industry"></i> A Producir (Nuevo)
      <button type="button" class="btn-remove-item" onclick="this.closest('.pd-item-row').remove(); recalcTotal();" title="Quitar"><i class="fas fa-times"></i></button>
    </div>
    <div class="pd-card-body space-y-3">
      <input type="hidden" name="producir[${idx}][modelo_pk]" class="item-modelo-pk-input" form="pedidoEditForm">
      <input type="hidden" name="producir[${idx}][ref_modelo_pk]" class="item-ref-modelo-pk-input" form="pedidoEditForm">
      <input type="hidden" name="producir[${idx}][talle_override]" class="item-talle-override-input" form="pedidoEditForm">
      <div>
        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Buscar Modelo</label>
        <div class="relative">
          <input type="text" class="pd-input w-full vr-modelo-ac" placeholder="Escribí para buscar modelo…" autocomplete="off" required>
        </div>
      </div>
      <div class="vr-cascade-row space-y-3" style="display:none">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Color</label>
          <div class="vr-color-chips flex flex-wrap gap-1.5"></div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Talle</label>
          <div class="vr-talle-chips flex flex-wrap gap-1.5"></div>
        </div>
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Precio Cobrado</label>
          <div class="relative">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-slate-500 text-sm">$</span>
            <input type="text" inputmode="decimal" name="producir[${idx}][precio]" value="" placeholder="0" class="pd-input w-full pl-7 text-right font-bold item-precio" data-pf form="pedidoEditForm" required>
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cantidad</label>
          <div class="flex items-center gap-1 mt-1 vr-stepper">
            <button type="button" class="stepper-dec w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">−</button>
            <span class="stepper-value w-10 text-center font-bold">1</span>
            <button type="button" class="stepper-inc w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">+</button>
            <input type="hidden" name="producir[${idx}][cantidad]" value="1" class="item-cantidad" form="pedidoEditForm">
          </div>
        </div>
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Método de Pago</label>
          <select name="producir[${idx}][metodo_pago]" class="pd-select w-full item-metodo" form="pedidoEditForm" required>${metodoOpts}</select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Moneda</label>
          <select name="producir[${idx}][moneda]" class="pd-select w-full item-moneda" form="pedidoEditForm" required>
            <option value="ARS" selected>ARS</option>
            <option value="USD">USD</option>
          </select>
        </div>
      </div>
      <div>
        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Notas de producción (opcional)</label>
        <input type="text" name="producir[${idx}][notas]" placeholder="Ej: Bordado personalizado..." class="pd-input w-full" form="pedidoEditForm">
      </div>
    </div>
  `;

  document.getElementById('itemsContainer').appendChild(row);
  setupStepper(row);
  if (typeof PrecioFormatter !== 'undefined') PrecioFormatter.init(row);

  var priceInput = row.querySelector('.item-precio');
  priceInput.addEventListener('input', recalcTotal);

  var acInput = row.querySelector('.vr-modelo-ac');
  var cascadeRow = row.querySelector('.vr-cascade-row');
  var colorContainer = row.querySelector('.vr-color-chips');
  var talleContainer = row.querySelector('.vr-talle-chips');
  var pkInput = row.querySelector('.item-modelo-pk-input');
  var refPkInput = row.querySelector('.item-ref-modelo-pk-input');
  var overrideInput = row.querySelector('.item-talle-override-input');

  function onProducirModeloSelected(nombre, genero) {
    acInput.value = nombre;
    cascadeRow.style.display = 'block';
    colorContainer.innerHTML = '';
    talleContainer.innerHTML = '';
    pkInput.value = '';
    refPkInput.value = '';
    overrideInput.value = '';

    var colors = getColorsForModelo(todosModelos, nombre, genero);
    colors.forEach(col => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'vr-color-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95';
      btn.textContent = col;
      btn.addEventListener('click', function() {
        colorContainer.querySelectorAll('.vr-color-chip').forEach(b => { b.classList.remove('active'); b.className = 'vr-color-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95'; });
        this.classList.add('active');
        this.className = 'vr-color-chip active px-3 py-1.5 text-xs border border-indigo-600 rounded-lg font-bold bg-indigo-600 text-white transition active:scale-95';

        talleContainer.innerHTML = '';
        const talles = getTallesForModeloColor(todosModelos, nombre, genero, col);
        
        let talleList = [...talles];
        const standardTalles = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'];
        const existingTalles = talles.map(t => t.talle);
        standardTalles.forEach(st => {
          if (!existingTalles.includes(st)) {
            talleList.push({
              pk: '',
              talle: st,
              color: col,
              nombre: nombre,
              genero: genero,
              precio_lista: talles.length > 0 ? talles[0].precio_lista : 0,
              is_override: true
            });
          }
        });

        talleList.forEach(t => {
          const tBtn = document.createElement('button');
          tBtn.type = 'button';
          tBtn.className = 'vr-talle-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95';
          tBtn.innerHTML = t.talle;
          tBtn.addEventListener('click', function() {
            talleContainer.querySelectorAll('.vr-talle-chip').forEach(b => { b.classList.remove('active'); b.className = 'vr-talle-chip px-3 py-1.5 text-xs border border-slate-300 dark:border-slate-700 rounded-lg hover:border-indigo-500 font-bold bg-white dark:bg-slate-900 text-slate-700 transition active:scale-95'; });
            this.classList.add('active');
            this.className = 'vr-talle-chip active px-3 py-1.5 text-xs border border-indigo-600 rounded-lg font-bold bg-indigo-600 text-white transition active:scale-95';

            if (t.is_override) {
              pkInput.value = '';
              const ref = talles.find(x => !x.is_override);
              refPkInput.value = ref ? ref.pk : '';
              overrideInput.value = t.talle;
            } else {
              pkInput.value = t.pk;
              refPkInput.value = '';
              overrideInput.value = '';
            }

            if (typeof PrecioFormatter !== 'undefined') {
              PrecioFormatter.set(priceInput, t.precio_lista);
            } else {
              priceInput.value = t.precio_lista;
            }
            recalcTotal();
          });
          talleContainer.appendChild(tBtn);
        });

        const firstTalle = talleContainer.querySelector('.vr-talle-chip');
        if (firstTalle) firstTalle.click();
      });
      colorContainer.appendChild(btn);
    });

    var firstColor = colorContainer.querySelector('.vr-color-chip');
    if (firstColor) firstColor.click();
  }

  row.__onModeloSelected = onProducirModeloSelected;

  createModeloAutocomplete(acInput, todosModelos, function(mSelected) {
    onProducirModeloSelected(mSelected.nombre, mSelected.genero);
  });

  return row;
}

function handleAddStockBtn() {
  var row = addStockItem();
  if (isMobile() && row) {
    openBottomSheetModelos(modelosConStock, function(m) {
      if (row.__onModeloSelected) row.__onModeloSelected(m.nombre, m.genero);
    });
  }
}

function handleAddProducirBtn() {
  var row = addProducirItem();
  if (isMobile() && row) {
    openBottomSheetModelos(todosModelos, function(m) {
      if (row.__onModeloSelected) row.__onModeloSelected(m.nombre, m.genero);
    });
  }
}

function handleAddCustomBtn() {
  var row = addCustomItem();
  if (isMobile() && row) {
    var descInput = row.querySelector('input[name$="[descripcion]"]');
    if (descInput) setTimeout(function() { descInput.focus(); }, 60);
  }
}

function handleAddArregloBtn() {
  var row = addArregloItem();
  if (isMobile() && row) {
    var descInput = row.querySelector('input[name$="[descripcion]"]');
    if (descInput) setTimeout(function() { descInput.focus(); }, 60);
  }
}

function addCustomItem() {
  removeEmptyStateIfNeeded();
  var idx = customIndex++;
  var defMetodo = getDefaultMetodo();
  var metodoOpts = metodosPago.map((m) =>
    `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
  ).join('');

  var row = document.createElement('div');
  row.className = 'pd-item-row type-custom';
  row.innerHTML = `
    <div class="pd-card-header">
      <i class="fas fa-edit"></i> Pedido libre (Nuevo)
      <button type="button" class="btn-remove-item" onclick="this.closest('.pd-item-row').remove(); recalcTotal();" title="Quitar"><i class="fas fa-times"></i></button>
    </div>
    <div class="pd-card-body space-y-3">
      <div>
        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Descripción del Item</label>
        <input type="text" name="custom[${idx}][descripcion]" placeholder="Nombre / descripción del artículo…" required class="pd-input w-full" form="pedidoEditForm">
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Precio Cobrado</label>
          <div class="relative">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-slate-500 text-sm">$</span>
            <input type="text" inputmode="decimal" name="custom[${idx}][precio]" value="" placeholder="0" class="pd-input w-full pl-7 text-right font-bold item-precio" data-pf form="pedidoEditForm" required>
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cantidad</label>
          <div class="flex items-center gap-1 mt-1 vr-stepper">
            <button type="button" class="stepper-dec w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">−</button>
            <span class="stepper-value w-10 text-center font-bold">1</span>
            <button type="button" class="stepper-inc w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">+</button>
            <input type="hidden" name="custom[${idx}][cantidad]" value="1" class="item-cantidad" form="pedidoEditForm">
          </div>
        </div>
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Método de Pago</label>
          <select name="custom[${idx}][metodo_pago]" class="pd-select w-full item-metodo" form="pedidoEditForm" required>${metodoOpts}</select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Moneda</label>
          <select name="custom[${idx}][moneda]" class="pd-select w-full item-moneda" form="pedidoEditForm" required>
            <option value="ARS" selected>ARS</option>
            <option value="USD">USD</option>
          </select>
        </div>
      </div>
      <div>
        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Notas de producción (opcional)</label>
        <input type="text" name="custom[${idx}][notas]" placeholder="Notas de producción (opcional)…" class="pd-input w-full" form="pedidoEditForm">
      </div>
    </div>
  `;

  document.getElementById('itemsContainer').appendChild(row);
  setupStepper(row);
  if (typeof PrecioFormatter !== 'undefined') PrecioFormatter.init(row);

  var priceInput = row.querySelector('.item-precio');
  priceInput.addEventListener('input', recalcTotal);
}

function addArregloItem() {
  removeEmptyStateIfNeeded();
  var idx = arregloIndex++;
  var defMetodo = getDefaultMetodo();
  var metodoOpts = metodosPago.map((m) =>
    `<option value="${m.pk}" ${String(m.pk) === defMetodo ? 'selected' : ''}>${m.nombre}</option>`
  ).join('');

  var tallerOpts = (window.__KOUX_DP_CFG__.talleresConfeccion || []).map(t => `<option value="${t.pk}">${t.nombre}</option>`).join('');

  var row = document.createElement('div');
  row.className = 'pd-item-row type-arreglo';
  row.innerHTML = `
    <div class="pd-card-header">
      <i class="fas fa-tools"></i> Arreglo (Nuevo)
      <button type="button" class="btn-remove-item" onclick="this.closest('.pd-item-row').remove(); recalcTotal();" title="Quitar"><i class="fas fa-times"></i></button>
    </div>
    <div class="pd-card-body space-y-3">
      <div>
        <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Descripción del Arreglo</label>
        <input type="text" name="arreglo[${idx}][descripcion]" placeholder="Ej: Cambiar cierre…" required class="pd-input w-full" form="pedidoEditForm">
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Precio Cobrado</label>
          <div class="relative">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 dark:text-slate-500 text-sm">$</span>
            <input type="text" inputmode="decimal" name="arreglo[${idx}][precio]" value="" placeholder="0" class="pd-input w-full pl-7 text-right font-bold item-precio" data-pf form="pedidoEditForm" required>
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cantidad</label>
          <div class="flex items-center gap-1 mt-1 vr-stepper">
            <button type="button" class="stepper-dec w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">−</button>
            <span class="stepper-value w-10 text-center font-bold">1</span>
            <button type="button" class="stepper-inc w-8 h-8 rounded-lg border border-slate-300 dark:border-slate-700 flex items-center justify-center font-bold text-slate-600 dark:text-slate-300 hover:bg-slate-100">+</button>
            <input type="hidden" name="arreglo[${idx}][cantidad]" value="1" class="item-cantidad" form="pedidoEditForm">
          </div>
        </div>
      </div>
      
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Método de Pago</label>
          <select name="arreglo[${idx}][metodo_pago]" class="pd-select w-full item-metodo" form="pedidoEditForm" required>${metodoOpts}</select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Moneda</label>
          <select name="arreglo[${idx}][moneda]" class="pd-select w-full item-moneda" form="pedidoEditForm" required>
            <option value="ARS" selected>ARS</option>
            <option value="USD">USD</option>
          </select>
        </div>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Taller Confección</label>
          <select name="arreglo[${idx}][taller_confeccion_id]" class="pd-select w-full" form="pedidoEditForm">
            <option value="">— Sin taller —</option>
            ${tallerOpts}
          </select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Notas de producción (opcional)</label>
          <input type="text" name="arreglo[${idx}][notas]" placeholder="Notas (opcional)…" class="pd-input w-full" form="pedidoEditForm">
        </div>
      </div>
    </div>
  `;

  document.getElementById('itemsContainer').appendChild(row);
  setupStepper(row);
  if (typeof PrecioFormatter !== 'undefined') PrecioFormatter.init(row);

  var priceInput = row.querySelector('.item-precio');
  priceInput.addEventListener('input', recalcTotal);
}
function openArregloModal(d,u){document.getElementById('arreglo-form').action='/detalles/0/arreglo'.replace('/0/','/'+d+'/');document.getElementById('arreglo-modal').classList.remove('hidden');}
function closeArregloModal(){document.getElementById('arreglo-modal').classList.add('hidden');}
function openEnviarCorteModal(d,u){document.getElementById('enviar-corte-form').action='/detalles/0/enviar-a-corte'.replace('/0/','/'+d+'/');document.getElementById('enviar-corte-modal').classList.remove('hidden');}
function closeEnviarCorteModal(){document.getElementById('enviar-corte-modal').classList.add('hidden');}
function openReasignarTallerModal(d,u){document.getElementById('reasignar-taller-form').action='/detalles/0/reasignar-taller-arreglo'.replace('/0/','/'+d+'/');document.getElementById('reasignar-taller-modal').classList.remove('hidden');}
function closeReasignarTallerModal(){document.getElementById('reasignar-taller-modal').classList.add('hidden');}
function openConvertirArregloModal(p){document.getElementById('convertir-arreglo-form').action='/pedidos/0/convertir-a-arreglo'.replace('/0/','/'+p+'/');document.getElementById('convertir-arreglo-modal').classList.remove('hidden');}
function closeConvertirArregloModal(){document.getElementById('convertir-arreglo-modal').classList.add('hidden');}
function openCorreoEtiquetaModal(){document.getElementById('correo-etiqueta-modal').classList.remove('hidden');if(typeof loadCorreoEtiquetaForm==='function')loadCorreoEtiquetaForm();}
function closeCorreoEtiquetaModal(){document.getElementById('correo-etiqueta-modal').classList.add('hidden');}

/* ── Metodo de pago chips ── */
function initMetodoChips() {
  var colorPalette = ['#059669','#2563eb','#d97706','#dc2626','#7c3aed','#0891b2','#be185d','#65a30d'];
  function getColor(name) {
    var hash = 0;
    for (var i = 0; i < name.length; i++) { hash = ((hash << 5) - hash) + name.charCodeAt(i); hash |= 0; }
    return colorPalette[Math.abs(hash) % colorPalette.length];
  }
  // Find each item edit section that has a metodo_pago select
  document.querySelectorAll('select[name$="_metodo_pago"]').forEach(function(select) {
    if (select.closest('.pd-metodo-chips')) return; // already initialized
    var container = document.createElement('div');
    container.className = 'pd-metodo-chips';
    select.parentNode.insertBefore(container, select);
    var options = select.querySelectorAll('option');
    options.forEach(function(opt) {
      if (!opt.value) return; // skip "-- Metodo --" placeholder
      var chip = document.createElement('button');
      chip.type = 'button';
      chip.className = 'pd-metodo-chip';
      chip.dataset.value = opt.value;
      chip.textContent = opt.text;
      var color = getColor(opt.text);
      chip.style.setProperty('--chip-color', color);
      chip.style.borderColor = color;
      chip.style.color = color;
      if (opt.selected) {
        chip.classList.add('active');
        chip.style.background = '#4f46e5';
        chip.style.borderColor = '#4f46e5';
        chip.style.color = '#fff';
      }
      chip.addEventListener('click', function() {
        container.querySelectorAll('.pd-metodo-chip').forEach(function(c) {
          c.classList.remove('active');
          var cColor = c.style.getPropertyValue('--chip-color') || getColor(c.textContent);
          c.style.borderColor = cColor;
          c.style.color = cColor;
          c.style.background = '';
        });
        this.classList.add('active');
        this.style.background = '#4f46e5';
        this.style.borderColor = '#4f46e5';
        this.style.color = '#fff';
        select.value = this.dataset.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      container.appendChild(chip);
    });
  });
}

/* ── Move bottom bar to body (fix position:fixed inside contain:paint) ── */
function moveBottomBarToBody() {
  var bar = document.getElementById('pdBottomBar');
  if (bar && bar.parentNode && bar.parentNode !== document.body) {
    document.body.appendChild(bar);
  }
}

/* ── Autoguardado ── */
function initAutoguardado() {
  var form = document.getElementById('pedidoEditForm');
  if (!form) return;

  var elements = Array.prototype.filter.call(
    document.querySelectorAll('input, select, textarea'),
    function(el) { return el.form === form || el.closest('#pedidoEditForm'); }
  );

  elements.forEach(function(el) {
    if (el.tagName === 'SELECT' || el.type === 'checkbox' || el.type === 'radio') {
      el.addEventListener('change', function() {
        form.submit();
      });
    } else {
      el.addEventListener('blur', function() {
        if (el.dataset.oldValue !== el.value) {
          form.submit();
        }
      });
      el.dataset.oldValue = el.value;
      
      if (el.tagName === 'INPUT' && (el.type === 'text' || el.type === 'number' || el.type === 'tel')) {
        el.addEventListener('keydown', function(e) {
          if (e.key === 'Enter') {
            e.preventDefault();
            if (el.dataset.oldValue !== el.value) {
              form.submit();
            }
          }
        });
      }
    }
  });
}

/* ── Init on DOM ready ── */
(function() {
  function checkHash() {
    if (window.location.hash === '#pedido-cambio') {
      expandPedidoCambio();
    }
  }
  if (document.readyState === 'loading') {
    kouxReady(function() {
      initMetodoChips();
      moveBottomBarToBody();
      initMayoristaAutofill();
      initAutoguardado();
      checkHash();
    });
  } else {
    initMetodoChips();
    moveBottomBarToBody();
    initMayoristaAutofill();
    initAutoguardado();
    checkHash();
  }
})();

/* ── Eliminar ítem inline con AJAX + animación (como venta_rapida) ── */
function eliminarItem(btn, detallePk) {
  if (!confirm('¿Quitar este ítem del pedido?')) return;

  var row = btn.closest('.pd-item-row');
  if (!row) return;

  row.classList.add('removing');

  fetch('/detalles/' + detallePk + '/eliminar', {
    method: 'POST',
    headers: {
      'X-CSRFToken': document.querySelector('[name=csrfmiddlewaretoken]')?.value || '',
      'X-Requested-With': 'XMLHttpRequest'
    }
  })
  .then(function(r) { return r.json(); })
  .then(function(data) {
    if (data.ok) {
      setTimeout(function() {
        row.remove();
        actualizarTotalPedido();
      }, 450);
    } else {
      row.classList.remove('removing');
      alert('Error al eliminar: ' + (data.msg || 'Error desconocido'));
    }
  })
  .catch(function(err) {
    row.classList.remove('removing');
    alert('Error de conexión: ' + err.message);
  });
}

/* ── Recargar página para actualizar total después de eliminar ── */
function actualizarTotalPedido() {
  location.reload();
}

/* ── Delete modal ── */
function openDeleteModal() {
  var modal = document.getElementById('delete-modal');
  if (!modal) return;
  // Move to body if not already there (avoids contain:layout issues)
  if (modal.parentNode !== document.body) {
    document.body.appendChild(modal);
  }
  modal.style.display = 'block';
  var input = document.getElementById('delete-confirm-input');
  if (input) {
    input.value = '';
    input.classList.remove('error-shake');
    input.focus();
    // Attach event listeners once
    if (!input._deleteInit) {
      input._deleteInit = true;
      input.addEventListener('input', validateDeleteInput);
      input.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          var btn = document.getElementById('delete-confirm-btn');
          if (btn && !btn.disabled) {
            document.getElementById('delete-form').submit();
          }
        }
      });
    }
  }
  var btn = document.getElementById('delete-confirm-btn');
  if (btn) btn.disabled = true;
}
function closeDeleteModal() {
  var modal = document.getElementById('delete-modal');
  if (modal) modal.style.display = 'none';
}
function validateDeleteInput() {
  var input = document.getElementById('delete-confirm-input');
  var btn = document.getElementById('delete-confirm-btn');
  if (!input || !btn) return;
  var expected = input.getAttribute('data-pedido-pk') || '';
  var match = input.value.trim() === expected;
  btn.disabled = !match;
  if (match) {
    input.classList.remove('error-shake');
  }
}

(function () {
  var KEY = 'cmpt_cart';
  function uuid() {
    return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() :
      'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
  }
  function money(n) { return (Number(n) || 0).toFixed(2) + ' ' + CMPT.currency; }
  function clampQty(v) { v = parseInt(v, 10) || 0; return Math.max(0, Math.min(CMPT.maxQty || 10000, v)); }

  /* ---- cart (browser only; the server re-reads every price) ---- */
  function load() { try { var c = JSON.parse(localStorage.getItem(KEY)); return c && typeof c === 'object' ? c : {}; } catch (e) { return {}; } }
  function save(c) { try { localStorage.setItem(KEY, JSON.stringify(c)); } catch (e) {} paintCount(); }
  function paintCount() {
    var n = Object.keys(load()).length;
    document.querySelectorAll('[data-cmpt-count]').forEach(function (el) { el.textContent = n; });
  }
  paintCount();

  document.addEventListener('click', function (e) {
    var b = e.target.closest('.cmpt-add');
    if (!b) return;
    var wrap = b.closest('.cmpt-actions');
    var qi = wrap && wrap.querySelector('.cmpt-qty');
    var qty = qi ? clampQty(qi.value) : 1;
    if (qty < 1) return;
    var c = load(), id = String(parseInt(b.dataset.id, 10));
    if (!id || id === 'NaN') return;
    var cur = c[id] ? c[id].q : 0;
    c[id] = { n: b.dataset.name || '', s: b.dataset.sku || '', p: parseFloat(b.dataset.price) || 0, q: clampQty(cur + qty) };
    save(c);
    var old = b.textContent; b.textContent = CMPT.added;
    setTimeout(function () { b.textContent = old; }, 1200);
  });

  /* ---- cart page ---- */
  var cartEl = document.querySelector('[data-cmpt-cart]');
  function renderCart() {
    if (!cartEl) return;
    var c = load(), ids = Object.keys(c);
    cartEl.querySelector('[data-cmpt-empty]').hidden = ids.length > 0;
    cartEl.querySelector('[data-cmpt-full]').hidden = ids.length === 0;
    var body = cartEl.querySelector('[data-cmpt-body]');
    body.textContent = '';
    var total = 0;
    ids.forEach(function (id) {
      var it = c[id], tr = document.createElement('tr');
      var td = document.createElement('td'); td.textContent = it.n + (it.s ? ' (' + it.s + ')' : ''); tr.appendChild(td);
      if (CMPT.showPrice) { td = document.createElement('td'); td.textContent = money(it.p); tr.appendChild(td); }
      td = document.createElement('td');
      var qi = document.createElement('input'); qi.type = 'number'; qi.min = 1; qi.max = CMPT.maxQty; qi.value = it.q; qi.dataset.id = id;
      qi.setAttribute('aria-label', it.n); td.appendChild(qi); tr.appendChild(td);
      td = document.createElement('td');
      var rm = document.createElement('button'); rm.type = 'button'; rm.className = 'cmpt-rm'; rm.dataset.id = id; rm.textContent = CMPT.remove;
      td.appendChild(rm); tr.appendChild(td);
      body.appendChild(tr);
      total += it.p * it.q;
    });
    var t = cartEl.querySelector('[data-cmpt-total]'); if (t) t.textContent = money(total);
  }
  if (cartEl) {
    cartEl.addEventListener('change', function (e) {
      var i = e.target.closest('input[data-id]'); if (!i) return;
      var c = load(), q = clampQty(i.value);
      if (c[i.dataset.id]) { if (q < 1) delete c[i.dataset.id]; else c[i.dataset.id].q = q; }
      save(c); renderCart();
    });
    cartEl.addEventListener('click', function (e) {
      var r = e.target.closest('.cmpt-rm'); if (!r) return;
      var c = load(); delete c[r.dataset.id]; save(c); renderCart();
    });
    renderCart();
  }

  /* ---- order / checkout forms ---- */
  document.querySelectorAll('form.cmpt-order').forEach(function (form) {
    var key = form.querySelector('[name=key]');
    var out = form.querySelector('.cmpt-result');
    var totalEl = form.querySelector('[data-cmpt-total]');
    var fromCart = form.hasAttribute('data-cart');
    key.value = uuid();

    function total() {
      if (!totalEl || fromCart) return;
      var sum = 0;
      form.querySelectorAll('input[data-price]').forEach(function (i) {
        sum += (parseFloat(i.dataset.price) || 0) * (parseInt(i.value, 10) || 0);
      });
      totalEl.textContent = money(sum);
    }
    form.addEventListener('input', total);

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!form.reportValidity()) return;
      var data = new FormData(form);
      if (fromCart) {
        var c = load();
        Object.keys(c).forEach(function (id) { data.append('qty[' + id + ']', c[id].q); });
      }
      var btn = form.querySelector('button[type=submit]');
      btn.disabled = true; out.className = 'cmpt-result'; out.textContent = CMPT.sending;
      fetch(CMPT.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          var ok = j && j.success;
          out.className = 'cmpt-result ' + (ok ? 'ok' : 'err');
          out.textContent = (j && j.data && j.data.message) || '';
          if (ok) {
            form.reset(); key.value = uuid(); total();
            if (fromCart) {
              save({});
              var full = cartEl && cartEl.querySelector('[data-cmpt-full]');
              if (full) { full.hidden = true; var msg = document.createElement('p'); msg.className = 'cmpt-result ok'; msg.textContent = out.textContent; full.parentNode.appendChild(msg); }
            }
          }
        })
        .catch(function () { out.className = 'cmpt-result err'; out.textContent = CMPT.network; })
        .finally(function () { btn.disabled = false; });
    });
  });
})();

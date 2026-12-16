// Kaufkasten Artikelseite: Gesamt = Preis x Menge, Liefertermin aus Werktagen (ohne Sa/So), Handy-Leiste weg wenn echter Knopf sichtbar
(function () {
  'use strict';
  var BUY = '.buy-widget-container .btn-buy, form .btn-buy, button[name="inWarenkorb"]:not(.btn-hidden), button[name="add-to-cart"], .single_add_to_cart_button';
  var watcher = null;
  // JTL laedt den Kaufbereich nach Variantenwahl per Ajax neu > dann neu starten (MutationObserver unten)
  var init = function (box) {
  if (!box || box.getAttribute('data-mt-ready')) { return; }
  box.setAttribute('data-mt-ready', '1');
  // Shopware: lineItems[..][quantity], JTL: anzahl, Woo: quantity
  var QTY = /(\[quantity\]|^anzahl|^quantity)$/;
  var scope = box.closest('.product-detail-buy, #buy_form, form') || document;
  var out = box.querySelector('[data-mt-total]');
  // Preis + Format immer frisch lesen, Woo-Varianten aendern beides (Event mt:refresh)
  var cents = function () { return parseInt(box.getAttribute('data-price'), 10) || 0; };
  // JTL liefert Preise mit &euro; > als Text entschluesseln (textarea, kein HTML ins DOM)
  var money = function () {
    var t = document.createElement('textarea');
    t.innerHTML = box.getAttribute('data-money') || '';
    return t.value;
  };
  // Waehrungsformat vom Shop: nur die Zahl tauschen, Zeichen + Abstand bleiben
  var fmt = function (c) {
    var mo = money();
    var m = mo.match(/[0-9][0-9.,\s ]*[0-9]/);
    if (!m) { return mo; }
    var dec = /,[0-9]{2}$/.test(m[0]) ? ',' : '.';
    var grp = dec === ',' ? '.' : ',';
    var v = (c / 100).toFixed(2).split('.');
    return mo.replace(m[0], v[0].replace(/\B(?=(\d{3})+(?!\d))/g, grp) + dec + v[1]);
  };
  if (out) {
    var upd = function (e) {
      var t = e.target;
      if (!t || !t.name || !QTY.test(t.name)) { return; }
      out.textContent = fmt(cents() * Math.max(1, parseInt(t.value, 10) || 1));
    };
    var reread = function () {
      var q = scope.querySelector('input[name$="[quantity]"], input[name="anzahl"], input[name="quantity"]');
      if (q) { upd({ target: q }); } else { out.textContent = fmt(cents()); }
    };
    box.addEventListener('mt:refresh', reread);
    scope.addEventListener('input', upd);
    scope.addEventListener('change', upd);
    // Plus/Minus-Knoepfe aendern den Wert per JS ohne Event > kurz nachlesen
    scope.addEventListener('click', function () {
      setTimeout(reread, 0);
    });
  }
  var del = box.querySelector('[data-mt-delivery]');
  if (del) {
    var m = (del.getAttribute('data-mt-delivery') || '').match(/^\s*(\d{1,2})\s*(?:-\s*(\d{1,2}))?\s*$/);
    if (m) {
      var lo = parseInt(m[1], 10), hi = m[2] ? parseInt(m[2], 10) : lo;
      var add = function (n) {
        var d = new Date();
        while (n > 0) { d.setDate(d.getDate() + 1); if (d.getDay() !== 0 && d.getDay() !== 6) { n--; } }
        return d;
      };
      var f = new Intl.DateTimeFormat(del.getAttribute('data-lang') || 'de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' });
      var a = f.format(add(Math.max(lo, 1))), b = f.format(add(Math.max(lo, hi, 1)));
      del.querySelector('[data-mt-delivery-out]').textContent = del.getAttribute('data-prefix') + ' ' + (a === b ? a : a + ' – ' + b);
      del.hidden = false;
    }
  }
  var bar = document.querySelector('[data-mt-sticky-bar]');
  var btn = scope.querySelector(BUY);
  if (bar && btn) {
    // Klick nur einmal je Leiste binden, Knopf erst beim Klick suchen (nach Ajax ist es ein neuer)
    if (!bar.getAttribute('data-mt-ready')) {
      bar.setAttribute('data-mt-ready', '1');
      bar.querySelector('[data-mt-sticky-buy]').addEventListener('click', function () {
        var b = document.querySelector('[data-mt-buybox]');
        var f = b && b.closest('.product-detail-buy, #buy_form, form');
        var real = f ? f.querySelector(BUY) : null;
        if (real) { real.click(); }
      });
    }
    if ('IntersectionObserver' in window) {
      if (watcher) { watcher.disconnect(); }
      watcher = new IntersectionObserver(function (e) { bar.classList.toggle('is-away', e[0].isIntersecting); });
      watcher.observe(btn);
    }
  } else if (bar) {
    bar.remove();
  }
  };
  init(document.querySelector('[data-mt-buybox]'));
  if ('MutationObserver' in window) {
    new MutationObserver(function () {
      init(document.querySelector('[data-mt-buybox]:not([data-mt-ready])'));
    }).observe(document.body, { childList: true, subtree: true });
  }
})();

// Warenkorb Handy-Leiste: weg sobald der echte "Zur Kasse"-Knopf im Bild ist
(function () {
  'use strict';
  var bar = document.querySelector('[data-mt-cart-bar]');
  var real = document.querySelector('.checkout-aside .begin-checkout-btn, .wc-proceed-to-checkout .checkout-button, #cart-checkout-btn, [data-mt-cart-proceed]');
  if (!bar) { return; }
  // Glas-Effekt (backdrop-filter) an der Summe faengt position:fixed ein > Leiste direkt in den body
  document.body.appendChild(bar);
  if (!real || !('IntersectionObserver' in window)) { return; }
  new IntersectionObserver(function (e) { bar.classList.toggle('is-away', e[0].isIntersecting); }).observe(real);
})();

// Konto: Augen-Knopf am Passwortfeld (nur anzeigen/verbergen, Formular bleibt wie es ist)
(function () {
  'use strict';
  var de = (document.documentElement.lang || 'de').toLowerCase().indexOf('de') === 0;
  var txt = de ? ['Passwort anzeigen', 'Passwort verbergen'] : ['Show password', 'Hide password'];
  var eye = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg>';
  // Knopf nur daneben legen, Feld bleibt an seinem Platz (Fehlertexte haengen am Feld per ~ Selektor)
  var place = function (input, btn) {
    if (!input.offsetHeight) { return; } // versteckt (z. B. Konto-Menue zu), spaeter nochmal
    btn.style.top = (input.offsetTop + (input.offsetHeight - 40) / 2) + 'px';
  };
  var all = [];
  document.querySelectorAll('form input[type="password"]:not([data-mt-pw])').forEach(function (input) {
    var box = input.parentNode;
    input.setAttribute('data-mt-pw', '');
    box.classList.add('mt-pw');
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mt-pw__btn';
    btn.innerHTML = eye;
    btn.setAttribute('aria-label', txt[0]);
    btn.setAttribute('aria-pressed', 'false');
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', txt[show ? 1 : 0]);
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    });
    input.insertAdjacentElement('afterend', btn);
    place(input, btn);
    // versteckte Felder erst beim Aufklappen messen (wie JTL 2.5.13)
    if (window.ResizeObserver) { new ResizeObserver(function () { place(input, btn); }).observe(input); }
    all.push([input, btn]);
  });
  if (all.length) {
    var again = function () { all.forEach(function (a) { place(a[0], a[1]); }); };
    window.addEventListener('resize', again);
    document.addEventListener('shown.bs.collapse', again);
  }
})();

// Lese-Layout: Tabellen wischbar, ab 4 Zwischenueberschriften die Liste "Auf dieser Seite" (laeuft beim Lesen mit)
(function () {
  'use strict';
  var MIN = 4;
  document.querySelectorAll('[data-mt-prose]').forEach(function (prose) {
    prose.querySelectorAll('table').forEach(function (t) {
      if (t.parentElement.classList.contains('mt-table-scroll')) { return; }
      var w = document.createElement('div');
      w.className = 'mt-table-scroll';
      w.tabIndex = 0;
      t.parentNode.insertBefore(w, t);
      w.appendChild(t);
    });
    var hs = Array.prototype.filter.call(prose.querySelectorAll('h2'), function (h) { return h.textContent.trim() !== ''; });
    // Schalter content_toc in MGD Tools aus > keine Liste
    if (hs.length < MIN || document.documentElement.getAttribute('data-mt-content-toc') === '0') { return; }
    var box = prose.closest('.mt-read');
    if (!box) {
      // Shopware/JTL: langer Text aus dem Seiten-Editor > selbst einrahmen, kurze Texte bleiben wie sie sind
      box = document.createElement('div');
      box.className = 'mt-read mt-read--auto';
      prose.parentNode.insertBefore(box, prose);
      box.appendChild(prose);
      prose.classList.add('mt-prose');
    }
    var nav = document.createElement('nav');
    nav.className = 'mt-toc';
    nav.setAttribute('aria-label', prose.getAttribute('data-mt-toc-label') || (document.documentElement.lang.indexOf('de') === 0 ? 'Auf dieser Seite' : 'On this page'));
    var title = document.createElement('p');
    title.className = 'mt-toc__title';
    title.textContent = nav.getAttribute('aria-label');
    var ul = document.createElement('ul');
    var links = [];
    hs.forEach(function (h, i) {
      if (!h.id) { h.id = 'mt-abschnitt-' + (i + 1); }
      var a = document.createElement('a');
      a.href = '#' + h.id;
      a.textContent = h.textContent.trim();
      var li = document.createElement('li');
      li.appendChild(a);
      ul.appendChild(li);
      links.push(a);
    });
    nav.appendChild(title);
    nav.appendChild(ul);
    box.appendChild(nav);
    box.classList.add('mt-read--toc');
    if (!('IntersectionObserver' in window)) { return; }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (e) {
        if (!e.isIntersecting) { return; }
        links.forEach(function (a) { a.removeAttribute('aria-current'); });
        var on = links[hs.indexOf(e.target)];
        if (on) { on.setAttribute('aria-current', 'true'); }
      });
    }, { rootMargin: '0px 0px -70% 0px' });
    hs.forEach(function (h) { io.observe(h); });
  });
})();

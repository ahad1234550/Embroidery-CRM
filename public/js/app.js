/* Small conveniences only: every page works, and every rule is enforced on the server, without this file. */
(function () {
  'use strict';

  // ---- Yes/No questions before important actions. "No" has the focus, so Enter never confirms by accident.
  var dialog = document.getElementById('ask');
  function ask(text, onYes) {
    if (!dialog || !dialog.showModal) { if (window.confirm(text)) onYes(); return; }
    dialog.querySelector('p').textContent = text;
    dialog.returnValue = 'no';
    dialog.onclose = function () { if (dialog.returnValue === 'yes') onYes(); };
    dialog.showModal();
    dialog.querySelector('button[value=no]').focus();
  }

  function question(form) {
    var box = form.querySelector('[data-confirm-change]');
    if (box && box.checked !== box.defaultChecked) return box.dataset.confirmChange;
    if (!form.dataset.confirm) return null;
    return form.dataset.confirm.replace(/\{(\w+)\}/g, function (all, name) {
      return form.elements[name] ? form.elements[name].value : all;
    });
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (form.method.toLowerCase() !== 'post') return;
    if (form.dataset.busy) { e.preventDefault(); return; }              // double click
    var text = question(form);
    if (text && !form.dataset.confirmed) {
      e.preventDefault();
      var button = e.submitter;
      ask(text, function () { form.dataset.confirmed = '1'; form.requestSubmit(button || undefined); });
      return;
    }
    form.dataset.busy = '1';
    document.body.classList.add('busy');
    rememberScroll();
  });
  // Coming back with the browser's Back button must not leave forms blocked.
  window.addEventListener('pageshow', function () {
    document.body.classList.remove('busy');
    document.querySelectorAll('form[data-busy]').forEach(function (f) { delete f.dataset.busy; delete f.dataset.confirmed; });
  });

  // ---- filters submit themselves
  var timer;
  document.querySelectorAll('[data-autosubmit]').forEach(function (input) {
    var typing = input.type === 'search';
    input.addEventListener(typing ? 'input' : 'change', function () {
      if (!input.checkValidity() || (input.type === 'date' && !input.value)) return;
      clearTimeout(timer);
      timer = setTimeout(function () { input.form.requestSubmit(); }, typing ? 350 : input.type === 'date' ? 250 : 0);
    });
    if (typing && input.value) { input.focus(); input.setSelectionRange(input.value.length, input.value.length); }
  });

  // ---- click anywhere on a person's row to select it; stay at the same place on the page
  document.querySelectorAll('tr[data-href]').forEach(function (row) {
    row.addEventListener('click', function (e) {
      if (!e.target.closest('a, button, input') && !String(window.getSelection())) { rememberScroll(); location.href = row.dataset.href; }
    });
    row.querySelectorAll('a').forEach(function (a) { a.addEventListener('click', rememberScroll); });
  });
  document.querySelectorAll('#work a').forEach(function (a) { a.addEventListener('click', rememberScroll); });

  function rememberScroll() {
    var list = document.getElementById('people');
    try { sessionStorage.setItem('scroll', JSON.stringify({ path: location.pathname, y: window.scrollY, list: list ? list.scrollTop : 0 })); } catch (ignore) {}
  }
  try {
    var saved = JSON.parse(sessionStorage.getItem('scroll') || 'null');
    sessionStorage.removeItem('scroll');
    if (saved && saved.path === location.pathname && !document.querySelector('.msg.bad[role=alert], .msg.warn[role=alert]')) {
      window.scrollTo(0, saved.y);
      if (document.getElementById('people')) document.getElementById('people').scrollTop = saved.list;
    }
  } catch (ignore) {}

  var focus = document.querySelector('[data-focus]');
  if (focus) focus.focus({ preventScroll: true });

  // ---- LT number: our own list instead of the browser's, which also searches the pieces and stitches shown beside each LT.
  // Matches the number or the description. Nothing is chosen until the user picks it, so Enter never takes a guess.
  document.querySelectorAll('input[data-pick]').forEach(function (input) {
    var plain = function (text) { return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim(); };
    var lts = Array.prototype.map.call(input.list.options, function (o) {
      return { value: o.value, text: o.text, number: plain(o.value), about: plain(o.dataset.about) };
    });
    var box = document.createElement('ul'), at = -1;
    box.id = input.list.id + '-found';
    box.hidden = true;
    box.setAttribute('role', 'listbox');
    box.setAttribute('aria-label', 'Open LTs');
    input.removeAttribute('list');
    input.closest('.pick').appendChild(box);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', box.id);
    input.setAttribute('aria-expanded', 'false');

    var mark = function (i) {
      var items = box.querySelectorAll('[role=option]');
      if (items[at]) items[at].setAttribute('aria-selected', 'false');
      at = items.length ? (i + items.length) % items.length : -1;
      if (at < 0) return;
      items[at].setAttribute('aria-selected', 'true');
      items[at].scrollIntoView({ block: 'nearest' });
      input.setAttribute('aria-activedescendant', items[at].id);
    };
    var close = function () {
      box.hidden = true;
      at = -1;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    };
    var open = function () {
      var typed = plain(input.value), words = typed.split(/\s+/).filter(Boolean);
      // Best first: the number itself, numbers starting with the text, numbers containing it, then descriptions.
      var rank = function (lt) { return lt.number === typed ? 0 : lt.number.indexOf(typed) === 0 ? 1 : lt.number.indexOf(typed) > 0 ? 2 : 3; };
      var found = lts.filter(function (lt) {
        return words.every(function (w) { return lt.number.indexOf(w) >= 0 || lt.about.indexOf(w) >= 0; });
      }).sort(function (a, b) { return rank(a) - rank(b); });
      close();
      box.textContent = '';
      found.forEach(function (lt, i) {
        var li = document.createElement('li'), more = document.createElement('small');
        li.id = box.id + '-' + i;
        li.dataset.value = lt.value;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        li.textContent = lt.value;
        more.textContent = lt.text;
        li.appendChild(more);
        box.appendChild(li);
      });
      if (!found.length) {
        var none = document.createElement('li');
        none.className = 'note';
        none.setAttribute('role', 'presentation');
        none.textContent = lts.length ? 'No open LT matches' : 'There are no open LTs';
        box.appendChild(none);
      }
      box.hidden = false;
      box.scrollTop = 0;
      input.setAttribute('aria-expanded', 'true');
    };
    var choose = function (li) { input.value = li.dataset.value; close(); };

    input.addEventListener('input', open);
    input.addEventListener('click', function () { if (box.hidden) open(); });
    input.addEventListener('blur', close);
    input.addEventListener('keydown', function (e) {
      if (e.isComposing || e.altKey || e.ctrlKey || e.metaKey) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (box.hidden) open();
        mark(e.key === 'ArrowDown' ? at + 1 : at < 0 ? -1 : at - 1);
      } else if (e.key === 'Enter' && !box.hidden && at >= 0) {
        e.preventDefault();
        choose(box.querySelectorAll('[role=option]')[at]);
      } else if (e.key === 'Escape' && !box.hidden) {
        e.preventDefault();
        close();
      }
    });
    box.addEventListener('mousedown', function (e) { e.preventDefault(); });   // keep the cursor in the box
    box.addEventListener('click', function (e) { var li = e.target.closest('[role=option]'); if (li) choose(li); });
  });

  // ---- Alt + number opens a section
  document.addEventListener('keydown', function (e) {
    if (!e.altKey || e.ctrlKey || e.metaKey || !/^Digit\d$/.test(e.code)) return;
    var link = document.querySelector('.side a[data-key="' + e.code.slice(5) + '"]');
    if (link) { e.preventDefault(); link.click(); }
  });

  // ---- phones: app.css shows each row of a "stack" table as a card. Every cell gets its column heading as a label.
  document.querySelectorAll('table.stack').forEach(function (table) {
    var heads = Array.prototype.map.call(table.tHead.rows[0].cells, function (th) { return th.textContent.trim(); });
    var typing = table.classList.contains('lines');
    Array.prototype.forEach.call(table.rows, function (row) {
      if (row.parentNode === table.tHead || row.querySelector('[colspan]')) return;
      var cells = Array.prototype.slice.call(row.cells);
      cells.forEach(function (td, i) {
        if (heads[i] && (typing || i > 0)) td.dataset.label = heads[i];
        if (!typing && td.textContent.trim().length > 24) td.classList.add('full');
      });
      if (typing) { cells[1].classList.add('full'); return; }
      // Beside the name: the status, or else a single button.
      var corner = cells.filter(function (td) { return td.querySelector('.tag'); })[0] ||
        cells.filter(function (td) { return td.classList.contains('acts') && td.querySelectorAll('.btn').length === 1; })[0];
      cells[0].classList.add('head');
      if (corner && corner !== cells[0]) {
        cells[0].classList.add('short');
        corner.classList.add('corner');
        delete corner.dataset.label;
      }
    });
    table.classList.add('stacked');
  });
  // The other wide tables say that there is more to see.
  var hints = function () {
    document.querySelectorAll('.scroll').forEach(function (box) {
      if (box.querySelector('.stacked')) return;
      var hint = box.previousElementSibling, has = hint && hint.classList.contains('swipe');
      if (!has) { hint = document.createElement('p'); hint.className = 'swipe noprint'; hint.textContent = 'Swipe the table sideways to see more →'; box.before(hint); }
      hint.hidden = box.scrollWidth <= box.clientWidth + 1;
    });
  };
  hints();
  document.querySelectorAll('.scroll table:not(.stacked) td:first-child').forEach(function (td) { if (td.textContent.trim().length > 16) td.classList.add('longname'); });
  window.addEventListener('resize', hints);

  // ---- reports: show only the inputs the chosen report uses
  var kind = document.querySelector('select[data-uses]');
  if (kind) {
    var show = function () {
      var uses = kind.selectedOptions[0].dataset.uses.split(' ');
      document.querySelectorAll('[data-use]').forEach(function (el) { el.hidden = uses.indexOf(el.dataset.use) < 0; });
    };
    kind.addEventListener('change', show);
    show();
  }

  function money(paisa) {   // BigInt 120050n -> "1,200.50"
    var t = paisa.toString().padStart(3, '0');
    return t.slice(0, -2).replace(/\B(?=(\d{3})+$)/g, ',') + '.' + t.slice(-2);
  }

  // ---- search inside one stock list: every word must match; each total row adds only the rows shown above it
  document.querySelectorAll('[data-search]').forEach(function (input) {
    var section = input.closest('section');
    input.closest('[data-search-box]').hidden = false;
    var filter = function () {
      if (!section.querySelector('tr[data-find]')) return;   // the list is empty and says so itself
      var words = input.value.toLowerCase().split(/\s+/).filter(Boolean), sum = 0n, shown = 0, any = false;
      section.querySelectorAll('tr[data-find], tr[data-sum]').forEach(function (row) {
        if (row.hasAttribute('data-find')) {
          var text = row.dataset.find.toLowerCase();
          row.hidden = !words.every(function (w) { return text.indexOf(w) >= 0; });
          if (!row.hidden) { shown++; any = true; sum += BigInt(row.dataset.paisa || 0); }
          return;
        }
        var label = row.querySelector('[data-found]');
        label.dataset.all = label.dataset.all || label.textContent;
        label.textContent = words.length ? label.dataset.found : label.dataset.all;
        row.querySelector('[data-sum-value]').textContent = money(sum);
        row.hidden = shown === 0;
        sum = 0n;
        shown = 0;
      });
      section.querySelector('[data-none]').hidden = any;
      section.querySelector('.scroll').hidden = !any;
    };
    input.addEventListener('input', filter);
    if (input.value) filter();   // the browser may refill the box after Back
  });

  // ---- stock lines: totals while typing, and more rows. Whole-number arithmetic (BigInt), with the server's rules for typed numbers.
  var lines = document.querySelector('table[data-lines]');
  if (lines) {
    var body = lines.tBodies[0];
    var hundredths = function (text) {
      var m = /^(\d+|\d{1,3}(?:,\d{3})+)(?:\.(\d{1,2})0*)?$/.exec(text.trim().replace(/^Rs\.\s*/i, ''));
      return m ? BigInt(m[1].replace(/,/g, '') + ((m[2] || '') + '00').slice(0, 2)) : null;
    };
    var put = function (selector, value) { var cell = lines.querySelector(selector); if (cell) cell.textContent = value; };
    var totals = function () {
      var sum = 0n;
      body.querySelectorAll('tr').forEach(function (row) {
        var cell = row.querySelector('[data-line-total]');
        if (!cell) return;
        var q = hundredths(row.querySelector('[name^=quantity_]').value), p = hundredths(row.querySelector('[name^=price_]').value);
        var total = q === null || p === null ? null : (q * p + 50n) / 100n;
        cell.textContent = total === null ? '' : money(total);
        sum += total || 0n;
      });
      put('[data-new-total]', money(sum));
      put('[data-grand-total]', money(sum + BigInt(lines.dataset.saved)));
    };
    lines.addEventListener('input', totals);
    totals();

    var more = document.querySelector('[data-add-line]');
    more.hidden = false;
    more.addEventListener('click', function () {
      var n = body.rows.length + 1, row = body.rows[0].cloneNode(true);
      row.cells[0].textContent = n;
      row.querySelectorAll('[name]').forEach(function (el) {
        el.name = el.name.replace(/\d+$/, n);
        if (el.tagName === 'SELECT') {
          Array.prototype.forEach.call(el.options, function (o) { o.defaultSelected = false; });
          el.selectedIndex = 0;
        } else { el.value = ''; }
      });
      body.appendChild(row);
      totals();
      row.querySelector('select').focus();
      more.hidden = n >= Number(lines.dataset.lines);
    });

    // Another date has another grand total: open it, keeping what was typed.
    var day = document.querySelector('[data-reload-day]'), wait;
    if (day) day.addEventListener('change', function () {
      clearTimeout(wait);
      wait = setTimeout(function () {
        if (!day.value || !day.checkValidity()) return;
        var keep = new URLSearchParams();
        new FormData(day.form).forEach(function (value, name) { if (value !== '' && name.charAt(0) !== '_') keep.append(name, value); });
        location.href = location.pathname + '?' + keep;
      }, 600);
    });
  }
  document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
})();

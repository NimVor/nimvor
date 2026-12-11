/* Plugin store: search, filters and sorting of the plugin cards, and the details window with its picture slider and the install,
 * update, uninstall and authenticate actions. Everything shown comes from the signed catalog (data-plugins) and is written with
 * textContent, never as HTML. Actions are ordinary form posts (with the page's CSRF token), so they work like every other form. */
(function () {
    'use strict';
    var root = document.querySelector('[data-nim-store]');
    if (!root) { return; }
    var plugins = {};
    try { JSON.parse(root.getAttribute('data-plugins') || '[]').forEach(function (p) { plugins[p.name] = p; }); } catch (e) { return; }

    function el(tag, text, cls) { var e = document.createElement(tag); if (text !== undefined && text !== null) { e.textContent = text; } if (cls) { e.className = cls; } return e; }
    function money(v) { return '$' + Number(v).toFixed(2) + ' USD'; }
    function clear(n) { while (n.firstChild) { n.removeChild(n.firstChild); } }

    // ---- search, filters, sorting ----------------------------------------------------------------------------------------------
    var grid = root.querySelector('.nim-store-grid');
    var cards = Array.prototype.slice.call(root.querySelectorAll('[data-store-card]'));
    var search = root.querySelector('[data-store-search]');
    var filters = {};
    root.querySelectorAll('[data-store-filter]').forEach(function (s) { filters[s.getAttribute('data-store-filter')] = s; });
    var sortSel = root.querySelector('[data-store-sort]');
    var count = root.querySelector('[data-store-count]');
    var empty = root.querySelector('[data-store-empty]');
    var reset = root.querySelector('[data-store-reset]');

    function apply() {
        var q = (search.value || '').trim().toLowerCase();
        var words = q === '' ? [] : q.split(/\s+/);
        var shown = 0;
        cards.forEach(function (c) {
            var hay = c.getAttribute('data-search') || '';
            var price = parseFloat(c.getAttribute('data-price') || '0') || 0;
            var ok = words.every(function (w) { return hay.indexOf(w) !== -1; })
                && (filters.category.value === '' || c.getAttribute('data-category') === filters.category.value)
                && (filters.price.value === '' || (filters.price.value === 'free' ? price === 0 : price > 0))
                && (filters.status.value === '' || c.getAttribute('data-status') === filters.status.value);
            c.hidden = !ok;
            if (ok) { shown++; }
        });
        var by = sortSel.value;
        var sorted = cards.slice().sort(function (a, b) {
            var pa = parseFloat(a.getAttribute('data-price') || '0') || 0, pb = parseFloat(b.getAttribute('data-price') || '0') || 0;
            var ta = a.getAttribute('data-title') || '', tb = b.getAttribute('data-title') || '';
            if (by === 'price-asc') { return pa - pb || ta.localeCompare(tb); }
            if (by === 'price-desc') { return pb - pa || ta.localeCompare(tb); }
            if (by === 'name') { return ta.localeCompare(tb); }
            return (b.getAttribute('data-updated') || '').localeCompare(a.getAttribute('data-updated') || '') || ta.localeCompare(tb);
        });
        sorted.forEach(function (c) { grid.appendChild(c); });
        count.textContent = shown + (shown === 1 ? ' plugin' : ' plugins') + (shown === cards.length ? '' : ' of ' + cards.length);
        empty.classList.toggle('d-none', shown !== 0);
        grid.classList.toggle('d-none', shown === 0);
        reset.hidden = q === '' && filters.category.value === '' && filters.price.value === '' && filters.status.value === '' && by === 'updated';
    }
    search.addEventListener('input', apply);
    Object.keys(filters).forEach(function (k) { filters[k].addEventListener('change', apply); });
    sortSel.addEventListener('change', apply);
    reset.addEventListener('click', function () {
        search.value = ''; Object.keys(filters).forEach(function (k) { filters[k].value = ''; }); sortSel.value = 'updated'; apply(); search.focus();
    });
    apply();

    // ---- the details window ----------------------------------------------------------------------------------------------------
    var modalEl = root.querySelector('[data-store-modal]');
    var modal = null;
    var carousel = null;
    var csrfTpl = root.querySelector('template[data-nim-store-csrf]');
    function m(name) { return modalEl.querySelector('[data-store-m-' + name + ']'); }

    function postForm(url, confirmText, label, cls) {
        var f = el('form'); f.method = 'post'; f.action = url;
        f.appendChild(document.importNode(csrfTpl.content, true));
        var b = el('button', label, cls); b.type = 'submit'; f.appendChild(b);
        f.addEventListener('submit', function (e) {
            if (confirmText && !window.confirm(confirmText)) { e.preventDefault(); return; }
            b.disabled = true; b.textContent = 'Please wait…';
        });
        return f;
    }

    function slider(p) {
        var box = m('slider');
        clear(box);
        if (carousel) { carousel.dispose(); carousel = null; }
        box.hidden = p.screenshots.length === 0;
        if (p.screenshots.length === 0) { return; }
        var id = 'nim-store-carousel';
        var c = el('div', null, 'carousel slide');
        c.id = id;
        var inner = el('div', null, 'carousel-inner');
        p.screenshots.forEach(function (u, i) {
            var item = el('div', null, 'carousel-item' + (i === 0 ? ' active' : ''));
            var img = el('img', null, 'd-block w-100'); img.src = u; img.alt = p.title + ', screenshot ' + (i + 1); img.loading = 'lazy'; img.referrerPolicy = 'no-referrer';
            item.appendChild(img); inner.appendChild(item);
        });
        c.appendChild(inner);
        if (p.screenshots.length > 1) {
            [['prev', 'Previous'], ['next', 'Next']].forEach(function (d) {
                var b = el('button', null, 'carousel-control-' + d[0]); b.type = 'button'; b.setAttribute('data-bs-target', '#' + id); b.setAttribute('data-bs-slide', d[0]);
                b.appendChild(el('span', null, 'carousel-control-' + d[0] + '-icon')); var s = el('span', d[1], 'visually-hidden'); b.appendChild(s); c.appendChild(b);
            });
            var dots = el('div', null, 'carousel-indicators');
            p.screenshots.forEach(function (u, i) {
                var b = el('button'); b.type = 'button'; b.setAttribute('data-bs-target', '#' + id); b.setAttribute('data-bs-slide-to', String(i)); b.setAttribute('aria-label', 'Screenshot ' + (i + 1));
                if (i === 0) { b.className = 'active'; b.setAttribute('aria-current', 'true'); } dots.appendChild(b);
            });
            c.appendChild(dots);
        }
        box.appendChild(c);
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        carousel = new bootstrap.Carousel(c, { interval: reduce ? false : 3500, ride: reduce || p.screenshots.length < 2 ? false : 'carousel', pause: 'hover', touch: true, wrap: true });
    }

    function fact(dl, k, v, href) {
        if (v === '' || v === null || v === undefined) { return; }
        dl.appendChild(el('dt', k));
        var dd = el('dd');
        if (href) { var a = el('a', v); a.href = href; a.target = '_blank'; a.rel = 'noopener noreferrer'; dd.appendChild(a); } else { dd.textContent = v; }
        dl.appendChild(dd);
    }

    function authForm(p) {
        var f = el('form', null, 'nim-store-auth'); f.method = 'post'; f.action = p.urls.authenticate;
        f.appendChild(document.importNode(csrfTpl.content, true));
        f.appendChild(el('h3', 'Authenticate this plugin', 'h6'));
        f.appendChild(el('p', 'This plugin asks for the details below before it can be enabled. They are checked by the plugin\'s own code' + (p.price_usd > 0 ? ' (paid plugin, ' + money(p.price_usd) + ')' : '') + '. NimVor passes them on and does not keep them.', 'small text-body-secondary'));
        p.auth_fields.forEach(function (a) {
            var g = el('div', null, 'mb-2');
            var l = el('label', a.label + (a.required ? '' : ' (optional)'), 'form-label small mb-1'); l.setAttribute('for', 'nim-auth-' + a.name); g.appendChild(l);
            var i = el('input', null, 'form-control'); i.id = 'nim-auth-' + a.name; i.name = a.name; i.type = a.type; i.required = a.required; i.autocomplete = 'off'; i.maxLength = 500; g.appendChild(i);
            if (a.help) { g.appendChild(el('div', a.help, 'form-text')); }
            f.appendChild(g);
        });
        var b = el('button', 'Authenticate', 'btn btn-success'); b.type = 'submit'; f.appendChild(b);
        f.addEventListener('submit', function () { b.disabled = true; b.textContent = 'Checking…'; });
        return f;
    }

    function show(name) {
        var p = plugins[name];
        if (!p) { return; }
        var icon = m('icon'); clear(icon);
        icon.className = 'nim-plugin-icon is-small nim-hue-' + (p.hue || 0);
        if (p.icon) { var im = el('img'); im.src = p.icon; im.alt = ''; im.width = 48; im.height = 48; im.referrerPolicy = 'no-referrer'; icon.appendChild(im); } else { icon.appendChild(el('span', (p.title || '?').charAt(0).toUpperCase())); }
        m('title').textContent = p.title;
        m('sub').textContent = 'Version ' + p.version + (p.author ? ' · by ' + p.author : '');
        slider(p);
        var badges = m('badges'); clear(badges);
        badges.appendChild(el('span', p.price_usd > 0 ? money(p.price_usd) : (p.paid ? 'Licence required' : 'Free'), 'badge ' + (p.paid ? 'text-bg-primary' : 'text-bg-success')));
        if (p.category_label) { badges.appendChild(el('span', p.category_label, 'badge text-bg-light')); }
        if (p.installed !== null) { badges.appendChild(el('span', 'Installed ' + p.installed, 'badge text-bg-success')); }
        if (p.update) { badges.appendChild(el('span', 'Update to ' + p.version, 'badge text-bg-warning')); }
        (p.tags || []).forEach(function (t) { badges.appendChild(el('span', '#' + t, 'badge text-bg-secondary-subtle text-body')); });
        m('desc').textContent = p.description;
        var cl = m('changelog'); clear(cl);
        if (p.changelog) { cl.appendChild(el('h3', 'What is new in ' + p.version, 'h6')); cl.appendChild(el('p', p.changelog, 'nim-pre-line')); }
        var facts = m('facts'); clear(facts);
        fact(facts, 'Name', p.name); fact(facts, 'Licence', p.license); fact(facts, 'Size', Math.max(1, Math.round(p.size / 1024)) + ' KB');
        fact(facts, 'Needs NimVor', p.min_nimvor ? p.min_nimvor + ' or newer' : ''); fact(facts, 'Updated', p.updated);
        fact(facts, 'Code and notes', p.homepage, p.homepage); fact(facts, 'SHA-256', p.sha256);
        var auth = m('auth'); clear(auth);
        var actions = m('actions'); clear(actions);
        if (p.installed !== null && p.auth_fields.length > 0 && !p.authenticated) { auth.appendChild(authForm(p)); }
        var close = el('button', 'Close', 'btn btn-outline-secondary me-auto'); close.type = 'button'; close.setAttribute('data-bs-dismiss', 'modal'); actions.appendChild(close);
        var byHand = p.installed !== null && !p.from_store;
        if (byHand) {
            // The store never replaces or removes a plugin it did not install: say how to hand it over.
            var note = el('div', null, 'alert alert-secondary small mt-3 mb-0');
            note.appendChild(el('strong', 'Installed by hand. '));
            note.appendChild(document.createTextNode('The store does not replace or remove a plugin it did not install' + (p.update ? ', so it cannot update this one' : '') + '. To use the store\'s copy: disable the plugin on the Plugins page, remove its folder on the server as root, then install it from here (its saved settings stay):'));
            var pre = el('pre', 'sudo rm -rf ' + p.dir, 'mb-0 mt-2 user-select-all');
            note.appendChild(pre);
            auth.appendChild(note);
        }
        if (p.installed !== null && p.from_store) {
            actions.appendChild(postForm(p.urls.remove, 'Uninstall ' + p.title + '? It is switched off and its files are removed.', 'Uninstall', 'btn btn-outline-danger'));
        }
        if (!byHand && (p.installed === null || p.update)) {
            var label = p.update ? 'Update to ' + p.version : (p.price_usd > 0 ? 'Install · ' + money(p.price_usd) : 'Install');
            var note = p.update ? 'Update ' : 'Install ';
            actions.appendChild(postForm(p.urls.install, note + p.title + ' ' + p.version + '? It is PHP code that will run inside the panel once you enable it.' + (p.paid && p.installed === null ? ' It asks for authentication before it can be enabled.' : ''), label, 'btn btn-primary'));
        } else if (p.installed !== null && (p.auth_fields.length === 0 || p.authenticated)) {
            var a = el('a', p.enabled ? 'Manage' : 'Enable it', 'btn btn-success'); a.href = p.urls.plugins; actions.appendChild(a);
        }
        if (!modal) { modal = bootstrap.Modal.getOrCreateInstance(modalEl); }
        modal.show();
    }

    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-store-open]');
        if (b) { e.preventDefault(); show(b.getAttribute('data-store-open')); return; }
        var card = e.target.closest('[data-store-card]');
        if (card && !e.target.closest('a, button, form')) { show(card.getAttribute('data-store-card')); }
    });
    modalEl.addEventListener('hidden.bs.modal', function () { if (carousel) { carousel.pause(); } });
    var open = root.getAttribute('data-open');
    if (open && plugins[open]) { show(open); }
})();

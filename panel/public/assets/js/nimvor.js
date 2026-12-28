// NimVor UI behaviours. No inline scripts are used anywhere (strict CSP).
(function () {
    'use strict';

    var NimVor = window.NimVor = window.NimVor || {};

    NimVor.csrfToken = function () {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') : '';
    };

    // JSON fetch helper with CSRF header and uniform error handling.
    NimVor.fetchJson = function (url, options) {
        options = options || {};
        var headers = Object.assign({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, options.headers || {});
        if (options.method && options.method !== 'GET') {
            headers['X-CSRF-Token'] = NimVor.csrfToken();
            headers['Content-Type'] = 'application/json';
        }
        return fetch(url, Object.assign({}, options, { headers: headers, credentials: 'same-origin' }))
            .then(function (res) {
                if (res.status === 401) {
                    window.location.href = '/login';
                    throw new Error('Session ended');
                }
                return res.json().then(function (body) {
                    // The password must be confirmed again (updates, SSH keys, accounts): go to the confirm page, which returns here.
                    if (res.status === 403 && typeof body.redirect === 'string' && body.redirect.indexOf('/confirm-password') === 0) {
                        window.location.href = body.redirect;
                        throw Object.assign(new Error('Confirm your password to continue.'), { status: 403, details: {} });
                    }
                    if (!res.ok || body.success === false) {
                        var err = new Error((body.error && body.error.message) || 'Request failed');
                        err.details = body.error || {};
                        err.status = res.status;
                        throw err;
                    }
                    return body;
                });
            });
    };

    NimVor.toast = function (message, variant) {
        var container = document.getElementById('nim-toasts');
        if (!container || !window.bootstrap) { return; }
        var el = document.createElement('div');
        el.className = 'toast align-items-center border-0 text-bg-' + (variant || 'secondary');
        el.setAttribute('role', 'status');
        el.setAttribute('aria-live', 'polite');
        var wrap = document.createElement('div');
        wrap.className = 'd-flex';
        var body = document.createElement('div');
        body.className = 'toast-body';
        body.textContent = message;
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close btn-close-white me-2 m-auto';
        close.setAttribute('data-bs-dismiss', 'toast');
        close.setAttribute('aria-label', 'Close');
        wrap.appendChild(body);
        wrap.appendChild(close);
        el.appendChild(wrap);
        container.appendChild(el);
        var t = new bootstrap.Toast(el, { delay: 5000 });
        el.addEventListener('hidden.bs.toast', function () { el.remove(); });
        t.show();
    };

    // Sidebar toggle: phones slide it in; on wider screens it is hidden or
    // shown, and that is remembered in this browser.
    function desktop() { return window.matchMedia('(min-width: 992px)').matches; }
    try { if (localStorage.getItem('nim-sidebar-hidden') === '1') { document.documentElement.classList.add('nim-sidebar-collapsed'); } } catch (e) { /* not remembered */ }
    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-nim-toggle="sidebar"]');
        if (!t) { return; }
        if (desktop() && t.classList.contains('nim-sidebar-toggle')) {
            var hidden = document.documentElement.classList.toggle('nim-sidebar-collapsed');
            try { localStorage.setItem('nim-sidebar-hidden', hidden ? '1' : '0'); } catch (err) { /* not remembered */ }
            return;
        }
        document.getElementById('nim-sidebar').classList.toggle('is-open');
    });
    // Entries with sub-pages (Security, SSL, …) open them in place; the
    // entry's own page is the sub-menu's first item.
    document.addEventListener('click', function (e) {
        var a = e.target.closest('[data-nim-subnav-toggle]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) { return; }
        var sub = document.getElementById(a.getAttribute('aria-controls'));
        if (!sub) { return; }
        e.preventDefault();
        var open = sub.hidden;
        sub.hidden = !open;
        a.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    // Theme toggle.
    document.addEventListener('click', function (e) {
        if (!e.target.closest('[data-nim-theme-toggle]')) { return; }
        var root = document.documentElement;
        var next = root.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
        root.setAttribute('data-bs-theme', next);
        try { localStorage.setItem('nim-theme', next); } catch (err) { /* ignore */ }
    });

    // Appearance: saving a light/dark choice makes this browser follow it (the toggle in the top bar keeps its own
    // per-browser override until then).
    document.addEventListener('submit', function (e) {
        if (!e.target.matches('[data-nim-appearance-form]')) { return; }
        try { localStorage.removeItem('nim-theme'); } catch (err) { /* ignore */ }
    });

    // App installer (Website → Apps): the category buttons switch which
    // category's application panel is shown.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-app-cat]');
        if (!btn) { return; }
        var root = btn.closest('#app-installer');
        if (!root) { return; }
        var slug = btn.getAttribute('data-app-cat');
        root.querySelectorAll('[data-app-cat]').forEach(function (b) { b.classList.toggle('active', b === btn); });
        root.querySelectorAll('[data-app-cat-panel]').forEach(function (p) {
            p.classList.toggle('d-none', p.getAttribute('data-app-cat-panel') !== slug);
        });
    });

    // App installer: search, and the details / plan windows. One shared window (#nim-app-modal) is filled from
    // the server; its Install button hands over to that application's own install window.
    (function () {
        function root() { return document.getElementById('app-installer'); }
        document.addEventListener('input', function (e) {
            var box = e.target.closest && e.target.closest('[data-app-search]');
            var r = root();
            if (!box || !r) { return; }
            var q = box.value.trim().toLowerCase(), any = false;
            r.querySelectorAll('[data-app-cat-panel]').forEach(function (p) {
                var shown = 0;
                p.querySelectorAll('[data-app-card]').forEach(function (c) {
                    var hit = q === '' || (c.getAttribute('data-app-hay') || '').indexOf(q) !== -1;
                    c.classList.toggle('d-none', !hit);
                    if (hit) { shown++; }
                });
                var title = p.querySelector('[data-app-cat-title]');
                if (title) { title.classList.toggle('d-none', q === ''); }
                // Searching looks across every category; clearing returns to the selected one.
                if (q !== '') { p.classList.toggle('d-none', shown === 0); any = any || shown > 0; }
                else { var act = r.querySelector('[data-app-cat].active'); p.classList.toggle('d-none', !act || act.getAttribute('data-app-cat') !== p.getAttribute('data-app-cat-panel')); }
            });
            var empty = r.querySelector('[data-app-search-empty]');
            if (empty) { empty.classList.toggle('d-none', q === '' || any); }
        });
        function open(url) {
            var m = document.getElementById('nim-app-modal');
            if (!m || !window.bootstrap) { return false; }
            var body = m.querySelector('[data-app-modal-body]');
            body.innerHTML = '<div class="modal-body text-center py-5"><span class="spinner-border" aria-hidden="true"></span></div>';
            bootstrap.Modal.getOrCreateInstance(m).show();
            fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                .then(function (r) { return r.text(); })
                .then(function (html) { body.innerHTML = html; })
                .catch(function () { body.innerHTML = '<div class="modal-body text-danger small">The window could not be loaded.</div>'; });
            return true;
        }
        document.addEventListener('click', function (e) {
            var t = e.target.closest && e.target.closest('[data-app-details],[data-app-plan],[data-app-install]');
            if (!t) { return; }
            if (t.hasAttribute('data-app-install')) {
                var m = document.getElementById('nim-app-modal'), target = document.getElementById('app-' + t.getAttribute('data-app-install'));
                if (!m || !target) { return; }
                e.preventDefault();
                m.addEventListener('hidden.bs.modal', function () { bootstrap.Modal.getOrCreateInstance(target).show(); }, { once: true });
                bootstrap.Modal.getOrCreateInstance(m).hide();
                return;
            }
            var url = t.getAttribute('data-app-details') || t.getAttribute('data-app-plan');
            if (url && open(url)) { e.preventDefault(); }
        });
    })();

    // Website → Settings: the custom disable_functions box shows only when the
    // PHP security profile is "custom".
    document.addEventListener('change', function (e) {
        var sel = e.target.closest('#f-php-profile');
        if (!sel) { return; }
        var wrap = sel.closest('.mt-3');
        var box = wrap ? wrap.querySelector('[data-nim-php-custom]') : null;
        if (box) { box.classList.toggle('d-none', sel.value !== 'custom'); }
    });

    // MongoDB "Add database" modal: reveal the optional user fields when the
    // "Also create a user" switch is on, and require them only then.
    document.addEventListener('change', function (e) {
        var toggle = e.target.closest('[data-mongo-dbuser-toggle]');
        if (!toggle) { return; }
        var form = toggle.closest('form');
        var fields = form ? form.querySelector('[data-mongo-dbuser-fields]') : null;
        if (!fields) { return; }
        var on = toggle.checked;
        fields.classList.toggle('d-none', !on);
        var user = form.querySelector('#mdb-user');
        var pw = form.querySelector('#mdb-pw');
        if (user) { user.required = on; }
        if (pw) { pw.required = on; }
    });

    // MongoDB "Change password" modal: fill the hidden user/db fields from the
    // button that opened it.
    document.addEventListener('show.bs.modal', function (e) {
        var modal = e.target;
        var b = e.relatedTarget;
        if (!modal || !b) { return; }
        if (modal.id === 'mongo-pw') {
            var user = modal.querySelector('#mpw-user');
            var db = modal.querySelector('#mpw-db');
            if (user) { user.value = b.getAttribute('data-user') || ''; }
            if (db) { db.value = b.getAttribute('data-db') || ''; }
        } else if (modal.id === 'pg-grant') {
            // PostgreSQL "Give a user access": the database the button belongs to.
            var pgdb = modal.querySelector('input[name="database_id"]');
            var pgtitle = modal.querySelector('#pg-grant-t');
            if (pgdb) { pgdb.value = b.getAttribute('data-database') || ''; }
            if (pgtitle) { pgtitle.textContent = 'Access to ' + (b.getAttribute('data-name') || 'the database'); }
        } else if (modal.id === 'mongo-note') {
            var ndb = modal.querySelector('#mnote-db');
            var ntext = modal.querySelector('#mnote-text');
            var nlabel = modal.querySelector('[data-mongo-note-db]');
            var name = b.getAttribute('data-db') || '';
            if (ndb) { ndb.value = name; }
            if (ntext) { ntext.value = b.getAttribute('data-note') || ''; }
            if (nlabel) { nlabel.textContent = name; }
        }
    });

    // Loading state on submit for forms marked data-nim-busy.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches('[data-nim-busy]') || e.defaultPrevented) { return; }
        var btn = form.querySelector('button[type="submit"], button:not([type])');
        if (btn) {
            btn.disabled = true;
            var spin = btn.querySelector('.spinner-border');
            if (spin) { spin.classList.remove('d-none'); }
        }
    });

    // Confirmation modal for destructive forms: data-nim-confirm="message",
    // optional data-nim-confirm-word="text the user must type".
    // A button may ask on its own: data-nim-confirm-submit="message".
    var pendingForm = null;
    var pendingSubmitter = null;
    document.addEventListener('submit', function (e) {
        var form = e.target;
        var btn = e.submitter && e.submitter.matches('[data-nim-confirm-submit]') ? e.submitter : null;
        if ((!btn && !form.matches('[data-nim-confirm]')) || form.dataset.nimConfirmed === '1') { return; }
        e.preventDefault();
        pendingForm = form;
        pendingSubmitter = e.submitter || null;
        var modalEl = document.getElementById('nim-confirm');
        modalEl.querySelector('[data-nim-confirm-message]').textContent = btn ? btn.getAttribute('data-nim-confirm-submit') : form.getAttribute('data-nim-confirm');
        var word = btn ? btn.getAttribute('data-nim-confirm-word') : form.getAttribute('data-nim-confirm-word');
        var typed = modalEl.querySelector('[data-nim-confirm-typed]');
        var input = modalEl.querySelector('#nim-confirm-input');
        var ok = modalEl.querySelector('[data-nim-confirm-ok]');
        input.value = '';
        if (word) {
            typed.classList.remove('d-none');
            modalEl.querySelector('[data-nim-confirm-word]').textContent = word;
            ok.disabled = true;
        } else {
            typed.classList.add('d-none');
            ok.disabled = false;
        }
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }, true);

    document.addEventListener('input', function (e) {
        if (e.target.id !== 'nim-confirm-input' || !pendingForm) { return; }
        var word = pendingForm.getAttribute('data-nim-confirm-word') || '';
        document.querySelector('[data-nim-confirm-ok]').disabled = e.target.value !== word;
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('[data-nim-confirm-ok]') || !pendingForm) { return; }
        var form = pendingForm;
        var submitter = pendingSubmitter;
        pendingForm = null;
        pendingSubmitter = null;
        form.dataset.nimConfirmed = '1';
        bootstrap.Modal.getInstance(document.getElementById('nim-confirm')).hide();
        if (form.requestSubmit) { form.requestSubmit(submitter && submitter.form === form ? submitter : undefined); } else { form.submit(); }
    });

    // Mail queue: headers of a message, loaded into a modal.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-nim-mail-headers]');
        if (!btn) { return; }
        var modalEl = document.getElementById('nim-headers');
        var body = modalEl.querySelector('[data-nim-headers-body]');
        body.replaceChildren();
        var loading = document.createElement('dd');
        loading.className = 'col-12 nim-muted';
        loading.textContent = 'Loading…';
        body.appendChild(loading);
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        fetch(btn.getAttribute('data-nim-mail-headers'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                body.replaceChildren();
                if (!d.success) {
                    loading.textContent = (d.error && d.error.message) || 'The message could not be read.';
                    body.appendChild(loading);
                    return;
                }
                ['from', 'to', 'reply-to', 'subject', 'date', 'message-id'].forEach(function (k) {
                    if (!d.headers[k]) { return; }
                    var dt = document.createElement('dt');
                    dt.className = 'col-sm-3 text-capitalize';
                    dt.textContent = k;
                    var dd = document.createElement('dd');
                    dd.className = 'col-sm-9 text-break';
                    dd.textContent = d.headers[k];
                    body.append(dt, dd);
                });
            })
            .catch(function () { loading.textContent = 'The message could not be read.'; body.replaceChildren(loading); });
    });

    // Settings: the tab named in the address (#dns) opens; switching tabs
    // updates the address so a reload or a saved form comes back to it.
    // (Runs again when a saved form brings the page back.)
    function openSettingsTab() {
        var root = document.querySelector('[data-nim-settings-tabs]');
        if (!root || !window.bootstrap) { return; }
        var id = (location.hash || '').replace(/[^a-z]/g, '');
        var link = id && root.querySelector('#tab-' + id);
        if (link && !root.querySelector('.tab-pane.show [aria-invalid="true"], .tab-pane.show .is-invalid')) { bootstrap.Tab.getOrCreateInstance(link).show(); }
    }
    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-nim-settings-tabs]');
        if (!root) { return; }
        root.addEventListener('shown.bs.tab', function (e) { history.replaceState(history.state, '', e.target.getAttribute('href')); });
        openSettingsTab();
    });
    window.addEventListener('hashchange', openSettingsTab);

    // Live statistics (Monitoring → Live): polled every 3 seconds while the
    // page is visible; every value is set as text.
    (function () {
        var root = document.querySelector('[data-nim-live]');
        if (!root) { return; }
        var url = root.getAttribute('data-nim-live');
        var paused = false, timer = null, busy = false;
        var q = function (sel) { return root.querySelector(sel); };
        var set = function (k, v) { var x = q('[data-live="' + k + '"]'); if (x) { x.textContent = v; } };
        var el = function (tag, cls, text) { var x = document.createElement(tag); if (cls) { x.className = cls; } if (text !== undefined) { x.textContent = text; } return x; };
        var bytes = function (n) { var u = ['B', 'KB', 'MB', 'GB', 'TB']; var i = 0; n = Number(n) || 0; while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; } return (i ? n.toFixed(1) : String(Math.round(n))) + ' ' + u[i]; };
        var rate = function (n) { return bytes(n) + '/s'; };
        var pct = function (n) { return (Number(n) || 0).toFixed(1) + '%'; };
        var dur = function (s) { s = Math.floor(s || 0); var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60); return (d ? d + ' d ' : '') + h + ' h ' + m + ' min'; };
        var row = function (cells) { var tr = el('tr'); cells.forEach(function (c) { tr.appendChild(el('td', c[1] || '', c[0])); }); return tr; };
        var procs = function (body, list) {
            body.replaceChildren();
            (list || []).forEach(function (p) {
                body.appendChild(row([[p.name, 'font-monospace text-break'], [p.user], [String(p.pid), 'text-end'], [pct(p.cpu_percent), 'text-end'], [bytes(p.rss_bytes) + ' (' + pct(p.mem_percent) + ')', 'text-end text-nowrap']]));
            });
        };
        var render = function (d) {
            set('cpu', pct(d.cpu.percent)); set('cpu-sub', d.cpu.threads + ' logical CPUs');
            var m = d.memory;
            set('mem', pct(m.used_percent)); set('mem-sub', bytes(m.used_bytes) + ' of ' + bytes(m.total_bytes));
            set('swap', m.swap_total_bytes ? pct(100 * m.swap_used_bytes / m.swap_total_bytes) : 'none'); set('swap-sub', m.swap_total_bytes ? bytes(m.swap_used_bytes) + ' of ' + bytes(m.swap_total_bytes) : '');
            set('load', [d.load.load1, d.load.load5, d.load.load15].map(function (x) { return (Number(x) || 0).toFixed(2); }).join(' / '));
            set('load-sub', (d.cpu.threads ? (100 * d.load.load1 / d.cpu.threads).toFixed(0) + '% of the CPUs' : ''));
            set('uptime', dur(d.uptime_seconds));
            set('procs', String(d.processes)); set('procs-sub', d.running + ' running · ' + d.threads + ' threads' + (d.zombies ? ' · ' + d.zombies + ' zombie' : ''));
            set('cpu-model', d.cpu.model || '—'); set('cpu-arch', d.cpu.architecture);
            set('cpu-topology', d.cpu.sockets + ' / ' + d.cpu.cores + ' / ' + d.cpu.threads);
            set('cpu-freq', d.cpu.mhz ? Math.round(d.cpu.mhz) + ' MHz' + (d.cpu.max_mhz ? ' (max ' + Math.round(d.cpu.max_mhz) + ' MHz)' : '') : 'not reported');
            var cores = q('[data-live-cores]'); cores.replaceChildren();
            (d.cpu.per_core || []).forEach(function (c) {
                var w = el('div', 'small'); var pr = el('progress'); pr.max = 100; pr.value = c.percent; pr.setAttribute('aria-label', c.cpu + ' ' + pct(c.percent));
                w.append(el('span', 'text-body-secondary', c.cpu + ' '), el('span', '', pct(c.percent)), pr); cores.appendChild(w);
            });
            var net = q('[data-live-net]'); net.replaceChildren();
            (d.interfaces || []).forEach(function (n) {
                net.appendChild(row([[n.name, 'font-monospace'], [rate(n.rx_bytes_per_sec), 'text-end text-nowrap'], [rate(n.tx_bytes_per_sec), 'text-end text-nowrap'], [bytes(n.rx_bytes), 'text-end'], [bytes(n.tx_bytes), 'text-end'], [(n.rx_errors + n.tx_errors) + ' / ' + (n.rx_dropped + n.tx_dropped), 'text-end']]));
            });
            procs(q('[data-live-topcpu]'), d.top_cpu); procs(q('[data-live-topmem]'), d.top_memory);
            var disks = q('[data-live-disks]'); disks.replaceChildren();
            (d.disks || []).forEach(function (k) {
                var tr = row([[k.mount_point || k.mountpoint || '', 'font-monospace'], [k.device || '', 'small text-body-secondary'], [bytes(k.used_bytes), 'text-end'], [bytes(k.free_bytes), 'text-end'], [bytes(k.total_bytes), 'text-end']]);
                var td = el('td'); var pr = el('progress', 'nim-du-bar'); pr.max = 100; pr.value = k.used_percent; pr.setAttribute('aria-label', pct(k.used_percent)); td.append(pr, el('span', 'small text-body-secondary', ' ' + pct(k.used_percent))); tr.appendChild(td);
                disks.appendChild(tr);
            });
            set('status', '');
            q('[data-live-status]').textContent = 'Updated ' + new Date(d.timestamp).toLocaleTimeString() + ' · every 3 seconds';
        };
        var poll = function () {
            clearTimeout(timer);
            if (paused || document.hidden || busy) { return; }
            busy = true;
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (d.error) { throw new Error(d.error); } render(d); })
                .catch(function (e) { q('[data-live-status]').textContent = 'Not updated: ' + (e.message || 'the request failed') + '. Retrying…'; })
                .finally(function () { busy = false; timer = setTimeout(poll, 3000); });
        };
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
        var tog = document.querySelector('[data-nim-live-toggle]');
        if (tog) {
            tog.addEventListener('click', function () {
                paused = !paused;
                tog.setAttribute('aria-pressed', paused ? 'true' : 'false');
                tog.querySelector('span').textContent = paused ? 'Resume' : 'Pause';
                tog.querySelector('i').className = 'bi ' + (paused ? 'bi-play-fill' : 'bi-pause-fill') + ' me-1';
                if (!paused) { poll(); }
            });
        }
        poll();
    })();

    // Website file permissions (Advanced page): check, then offer repair.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-nim-perm-check]');
        if (!btn) { return; }
        var box = document.querySelector('[data-nim-perm-results]');
        var repair = document.querySelector('[data-nim-perm-repair]');
        var el = function (tag, cls, text) { var x = document.createElement(tag); if (cls) { x.className = cls; } if (text !== undefined) { x.textContent = text; } return x; };
        var names = { owner: 'another owner', group: 'another account\'s group', world_write: 'writable by anyone', setid: 'set-ID bit', unreadable: 'owner cannot read', web_read: 'web server cannot read it (403)' };
        btn.disabled = true;
        box.hidden = false;
        repair.hidden = true;
        box.replaceChildren(el('span', 'nim-muted', 'Checking the files…'));
        fetch(btn.getAttribute('data-nim-perm-check'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                box.replaceChildren();
                if (d.error) { box.appendChild(el('span', 'text-danger-emphasis', d.error)); return; }
                if (!d.issues) {
                    box.appendChild(el('span', 'text-success-emphasis', 'All ' + d.checked + ' files and folders are in order.'));
                    return;
                }
                var parts = Object.keys(d.counts).map(function (k) { return d.counts[k] + ' × ' + (names[k] || k); });
                box.appendChild(el('div', 'fw-medium', d.issues + ' of ' + d.checked + ' files and folders need repair: ' + parts.join(', ') + '.'));
                var ul = el('ul', 'mb-0 mt-1 ps-3 nim-scroll-400');
                (d.sample || []).forEach(function (s) {
                    var li = el('li', 'text-break');
                    li.append(el('code', '', s.path), document.createTextNode(' ' + s.mode + ' — ' + s.problems.map(function (p) { return names[p] || p; }).join(', ')));
                    ul.appendChild(li);
                });
                box.appendChild(ul);
                if (d.skipped_count) { box.appendChild(el('div', 'nim-muted mt-1', d.skipped_count + ' link(s) or special file(s) are never changed.')); }
                repair.hidden = false;
            })
            .catch(function () { box.replaceChildren(el('span', 'text-danger-emphasis', 'The check failed.')); })
            .finally(function () { btn.disabled = false; });
    });

    // Email authentication checker (mail domain page): results as a list.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-nim-dns-check]');
        if (!btn) { return; }
        var box = document.querySelector('[data-nim-dns-results]');
        var el = function (tag, cls, text) { var x = document.createElement(tag); if (cls) { x.className = cls; } if (text !== undefined) { x.textContent = text; } return x; };
        var labels = { pass: 'Pass', warning: 'Warning', fail: 'Fail', missing: 'Missing', info: 'Note' };
        var states = { pass: 'is-ok', warning: 'is-warn', fail: 'is-error', missing: 'is-error', info: '' };
        btn.disabled = true;
        box.hidden = false;
        box.replaceChildren(el('div', 'nim-muted small', 'Checking the public DNS…'));
        fetch(btn.getAttribute('data-nim-dns-check'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                box.replaceChildren();
                if (d.error || !d.checks) {
                    box.appendChild(el('div', 'text-danger-emphasis small', d.error || 'The check failed.'));
                    return;
                }
                if (d.simulated) {
                    box.appendChild(el('div', 'nim-muted small', 'Not checked: the agent simulates commands (development mode).'));
                }
                d.checks.forEach(function (c) {
                    var row = el('div', 'border rounded p-2 mb-2 small');
                    var head = el('div', 'd-flex flex-wrap align-items-center gap-2');
                    head.append(el('span', 'fw-semibold', c.label), el('span', 'nim-state ' + (states[c.status] || ''), labels[c.status] || c.status));
                    row.appendChild(head);
                    row.appendChild(el('div', 'mt-1', c.detail));
                    if (c.found) { var f = el('div', 'text-body-secondary text-break mt-1', 'Found: '); f.appendChild(el('code', '', c.found)); row.appendChild(f); }
                    if (c.expected && c.status !== 'pass') { var x = el('div', 'text-body-secondary text-break', 'Expected: '); x.appendChild(el('code', '', c.expected)); row.appendChild(x); }
                    box.appendChild(row);
                });
            })
            .catch(function () { box.replaceChildren(el('div', 'text-danger-emphasis small', 'The check failed.')); })
            .finally(function () { btn.disabled = false; });
    });

    // Show only the fields that belong to the selected type (website kind,
    // storage type…). data-nim-kind may list several kinds; inputs in
    // hidden groups are disabled so they are neither validated nor sent.
    function applyKind(select) {
        // Radio cards call this for every option on load; act only on the
        // selected one so the checked card wins (a <select> has no .checked).
        if (select.type === 'radio' && !select.checked) { return; }
        var kind = select.value;
        var scope = select.form || document;
        scope.querySelectorAll('[data-nim-kind]').forEach(function (el) {
            var on = el.getAttribute('data-nim-kind').split(/\s+/).indexOf(kind) >= 0;
            el.classList.toggle('d-none', !on);
            el.querySelectorAll('input, select, textarea').forEach(function (i) { i.disabled = !on; });
        });
    }
    document.addEventListener('change', function (e) {
        if (e.target.matches('[data-nim-toggle-kind]')) { applyKind(e.target); }
    });
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-nim-toggle-kind]').forEach(applyKind);
    });

    // New-website owner choice (administrators): the pane of the chosen option shows (existing customer: a list; new customer: email
    // and login); the fields of the others are disabled, so they are not sent.
    function ownerPanes(root) {
        (root || document).querySelectorAll('[data-nim-owner]').forEach(function (box) {
            var on = box.querySelector('input[name="owner_mode"]:checked');
            var mode = on ? on.value : '';
            box.querySelectorAll('[data-nim-owner-pane]').forEach(function (pane) {
                var show = pane.getAttribute('data-nim-owner-pane') === mode;
                pane.classList.toggle('d-none', !show);
                pane.querySelectorAll('input, select').forEach(function (f) { f.disabled = !show; });
            });
        });
    }
    document.addEventListener('change', function (e) { if (e.target.matches && e.target.matches('input[name="owner_mode"]')) { ownerPanes(e.target.closest('form')); } });
    document.addEventListener('DOMContentLoaded', function () { ownerPanes(document); });
    document.addEventListener('nim:modal-loaded', function (e) { ownerPanes(e.detail); });

    // Add website: a name under a local ending (.test, .lan …) asks before it is made a local domain.
    function localName(box, value) {
        var v = value.trim().toLowerCase().replace(/\.$/, '');
        return (box.getAttribute('data-suffixes') || '').split(' ').some(function (s) { return v === s || v.slice(-s.length - 1) === '.' + s; });
    }
    function localState(form) {
        var box = form && form.querySelector('[data-nim-local]');
        var domain = form && form.querySelector('[name="domain"]');
        if (!box || !domain) { return; }
        var is = localName(box, domain.value), pick = box.querySelector('[name="domain_kind"]');
        var denied = box.querySelector('[data-nim-local-denied]');
        if (denied) { denied.hidden = !is; return; }
        if (!is) { pick.value = ''; }
        box.querySelector('[data-nim-local-ask]').hidden = !is || pick.value !== '';
        box.querySelector('[data-nim-local-settings]').hidden = pick.value !== 'local';
        form.querySelectorAll('[data-nim-review-local]').forEach(function (el) { el.hidden = pick.value !== 'local'; });
    }
    document.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches('input[name="domain"]')) {
            var pick = e.target.form && e.target.form.querySelector('[name="domain_kind"]');
            if (pick) { pick.value = ''; }
            localState(e.target.form);
        }
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-nim-local-choice]');
        if (!b) { return; }
        var form = b.closest('form'), choice = b.getAttribute('data-nim-local-choice');
        var pick = form.querySelector('[name="domain_kind"]'), domain = form.querySelector('[name="domain"]');
        pick.value = choice === 'ask' ? '' : choice;
        if (choice === '') { domain.value = ''; domain.focus(); }
        localState(form);
    });
    document.addEventListener('DOMContentLoaded', function () { document.querySelectorAll('form[data-nim-wizard]').forEach(localState); });
    document.addEventListener('nim:modal-loaded', function (e) { localState(e.detail.querySelector('form')); });

    // New-website wizard: the form's cards carry data-nim-step (1 type, 2 domain,
    // 3 settings, 4 review). Without this script every card is shown at once.
    function initWizard(form) {
        var steps = Array.prototype.slice.call(form.querySelectorAll('[data-nim-step]'));
        if (!steps.length) { return; }
        var backs = form.querySelectorAll('[data-nim-wizard-back]'), nexts = form.querySelectorAll('[data-nim-wizard-next]');
        var submit = form.querySelector('[data-nim-wizard-submit]');
        var tabs = document.querySelectorAll('[data-nim-step-tab]');
        var last = steps.reduce(function (m, el) { return Math.max(m, parseInt(el.getAttribute('data-nim-step'), 10) || 1); }, 1), cur = 1;
        function field(name) {
            var els = form.querySelectorAll('[name="' + name + '"]');
            for (var i = 0; i < els.length; i++) {
                var el = els[i];
                if (el.disabled) { continue; }
                if (el.type === 'radio') { if (el.checked) { return el; } continue; }
                return el;
            }
            return null;
        }
        function label(el) {
            if (!el) { return ''; }
            if (el.tagName === 'SELECT') { return el.options[el.selectedIndex] ? el.options[el.selectedIndex].text : ''; }
            if (el.type === 'radio') { var l = el.id ? form.querySelector('label[for="' + el.id + '"]') : el.closest('label'); var t = l ? (l.querySelector('[data-nim-label]') || l) : null; return t ? t.textContent.trim() : el.value; }
            return el.value.trim();
        }
        // Who the website belongs to, for the review: the chosen option and what goes with it.
        function ownerText() {
            var m = field('owner_mode');
            if (!m) { return ''; }
            var t = label(m), mode = m.value, d = '';
            if (mode === 'existing') { d = label(field('owner_id')); }
            if (mode === 'new') { var em = field('new_email'); d = em ? em.value.trim() : ''; }
            return t + (d ? ': ' + d : '');
        }
        function review() {
            form.querySelectorAll('[data-nim-review-field]').forEach(function (dd) {
                var n = dd.getAttribute('data-nim-review-field');
                var v = n === 'owner' ? ownerText() : label(field(n));
                if (n === 'app_runtime') { var port = field('app_port'); v = v + (port && port.value ? ' on port ' + port.value : ''); }
                dd.textContent = v === '' ? '—' : v;
            });
        }
        function show(n) {
            cur = Math.max(1, Math.min(last, n));
            steps.forEach(function (el) { el.hidden = el.getAttribute('data-nim-step') !== String(cur); });
            tabs.forEach(function (t) {
                var k = parseInt(t.getAttribute('data-nim-step-tab'), 10);
                t.classList.toggle('active', k === cur);
                t.classList.toggle('done', k < cur);
            });
            form.setAttribute('data-nim-cur', String(cur));
            backs.forEach(function (b) { b.hidden = cur === 1; });
            nexts.forEach(function (b) { b.hidden = cur === last; });
            if (submit) { submit.hidden = cur !== last; }
            if (cur === last) { review(); }
        }
        function ok(n) {
            // Step 2 needs a domain and (for an administrator) a chosen owner with what goes with it; the server checks everything else.
            if (n === 2) {
                var d = form.querySelector('[name="domain"]');
                if (d && d.value.trim() === '') { d.classList.add('is-invalid'); d.focus(); return false; }
                // A local name needs an answer first; an account that may not create one is stopped here (and by the server).
                var waiting = form.querySelector('[data-nim-local-ask]:not([hidden]), [data-nim-local-denied]:not([hidden])');
                if (waiting) { var b = waiting.querySelector('button'); if (b) { b.focus(); } return false; }
                var oe = form.querySelector('[data-nim-owner-error]');
                var modes = form.querySelectorAll('input[name="owner_mode"]');
                if (modes.length) {
                    var m = field('owner_mode'), bad = null, msg = '';
                    if (!m) { msg = 'Choose who the website belongs to.'; }
                    else if (m.value === 'existing' && !(field('owner_id') && field('owner_id').value)) { bad = field('owner_id'); msg = 'Choose the customer.'; }
                    else if (m.value === 'new' && !(field('new_email') && field('new_email').value.trim())) { bad = field('new_email'); msg = 'Enter the customer\'s email address.'; }
                    if (msg) {
                        if (oe) { oe.textContent = msg; oe.classList.add('d-block'); }
                        if (bad) { bad.classList.add('is-invalid'); bad.focus(); } else if (modes[0]) { modes[0].focus(); }
                        return false;
                    }
                    if (oe) { oe.classList.remove('d-block'); }
                }
            }
            return true;
        }
        form.classList.add('nim-wizard-on');
        // A type card opens the form for that type (the radio is already checked when its click arrives).
        form.addEventListener('click', function (e) {
            if (cur === 1 && e.target.closest('.nim-type-card')) { setTimeout(function () { show(2); }, 0); }
        });
        form.addEventListener('click', function (e) {
            if (e.target.closest('[data-nim-wizard-next]')) { if (ok(cur)) { show(cur + 1); } }
            if (e.target.closest('[data-nim-wizard-back]')) { show(cur - 1); }
        });
        tabs.forEach(function (t) {
            t.addEventListener('click', function () {
                var k = parseInt(t.getAttribute('data-nim-step-tab'), 10);
                if (k < cur || (k === cur + 1 && ok(cur))) { show(k); }
            });
        });
        // Enter in a text field goes to the next step instead of submitting early.
        form.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && cur < last && e.target.tagName === 'INPUT' && e.target.type !== 'submit') {
                e.preventDefault();
                if (ok(cur)) { show(cur + 1); }
            }
        });
        // A refused background submit (the form in a window) marks the fields: go to the first step that has one.
        form.addEventListener('nim:modal-invalid', function () {
            for (var j = 0; j < steps.length; j++) {
                if (steps[j].querySelector('.is-invalid')) { show(parseInt(steps[j].getAttribute('data-nim-step'), 10)); return; }
            }
        });
        // After a server-side error, start at the first step that has one.
        var first = 1;
        for (var i = 0; i < steps.length; i++) {
            if (steps[i].querySelector('.is-invalid, .invalid-feedback:not([data-nim-owner-error])')) { first = parseInt(steps[i].getAttribute('data-nim-step'), 10); break; }
        }
        show(first);
    }
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('form[data-nim-wizard]').forEach(initWizard);
    });
    // The wizard opened in a window (Create website): start it, and the card toggles of its fields, once its HTML is loaded.
    document.addEventListener('nim:modal-loaded', function (e) {
        var root = e.detail || document;
        root.querySelectorAll('[data-nim-toggle-kind]').forEach(applyKind);
        root.querySelectorAll('form[data-nim-wizard]').forEach(initWizard);
    });

    // DNS record modal: one form for adding and editing (buttons carry the
    // record as JSON), with the fields of the chosen type only.
    var dnsHints = {
        A: ['IPv4 address', 'e.g. 192.0.2.10'], AAAA: ['IPv6 address', 'e.g. 2001:db8::10'],
        CNAME: ['Target host', 'Another name: www → @, or a full host ending in a dot.'],
        NS: ['Name server', 'Host name of the name server, e.g. ns1.example.net.'],
        PTR: ['Host name', 'The host this address belongs to, ending in a dot.'],
        MX: ['Mail server', 'Host that receives mail, e.g. mail or mx.example.net.'],
        SRV: ['Target host', 'Host offering the service (or . for none).']
    };
    function dnsFill(form, rec) {
        var set = function (name, v) { form.querySelectorAll('[name="' + name + '"]').forEach(function (el) { el.value = v === undefined || v === null ? '' : String(v); }); };
        var type = rec.type || 'A';
        set('_record', rec.id || 0); set('type', type); set('name', rec.name || '@'); set('ttl', rec.ttl || 0);
        set('priority', rec.priority !== undefined ? rec.priority : 10); set('weight', rec.weight || 0); set('port', rec.port || 0);
        set('srv_service', ''); set('srv_protocol', '');
        if (type === 'CAA') {
            var v = String(rec.value || ''), sp = v.indexOf(' ');
            set('caa_flags', rec.priority === 128 ? 128 : 0);
            set('caa_tag', sp > 0 ? v.slice(0, sp) : 'issue'); set('caa_value', sp > 0 ? v.slice(sp + 1) : v);
            set('value', '');
        } else {
            set('value', rec.value || ''); set('caa_flags', 0); set('caa_tag', 'issue'); set('caa_value', '');
        }
        form.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
        form.querySelectorAll('.invalid-feedback').forEach(function (el) { el.remove(); });
        dnsType(form);
    }
    function dnsType(form) {
        var sel = form.querySelector('[name="type"]');
        applyKind(sel);
        var h = dnsHints[sel.value] || ['Value', ''];
        var label = form.querySelector('[data-nim-dns-value-label]'), hint = form.querySelector('[data-nim-dns-hint]');
        if (label) { label.textContent = h[0]; }
        if (hint) { hint.textContent = h[1]; }
    }
    function dnsOpen(action, rec, title) {
        var modalEl = document.getElementById('dns-record');
        if (!modalEl || !window.bootstrap) { return; }
        var form = modalEl.querySelector('[data-nim-dns-form]');
        form.setAttribute('action', action || form.getAttribute('data-store'));
        if (rec) { dnsFill(form, rec); }
        modalEl.querySelector('.modal-title').textContent = title;
        modalEl.querySelector('[data-nim-dns-shortcuts]').classList.toggle('d-none', title !== 'Add record');
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-nim-dns-edit], [data-nim-dns-new], [data-nim-dns-preset]');
        if (!b) { return; }
        var rec;
        try { rec = JSON.parse(b.getAttribute('data-nim-dns-edit') || b.getAttribute('data-nim-dns-preset') || '{}'); } catch (x) { rec = {}; }
        if (b.hasAttribute('data-nim-dns-preset')) {
            var form = b.closest('form');
            rec.id = 0;
            dnsFill(form, rec);
            var first = form.querySelector('[name="value"]:not([disabled]), [name="caa_value"]:not([disabled])');
            if (first) { first.focus(); }
            return;
        }
        if (b.hasAttribute('data-nim-dns-new')) { rec = {type: 'A', name: '@', ttl: 0, id: 0}; }
        dnsOpen(b.getAttribute('data-nim-dns-action'), rec, b.hasAttribute('data-nim-dns-new') ? 'Add record' : 'Edit record');
    });
    document.addEventListener('change', function (e) {
        if (e.target.matches('[data-nim-dns-form] [name="type"]')) { dnsType(e.target.form); }
    });
    document.addEventListener('DOMContentLoaded', function () {
        var modalEl = document.getElementById('dns-record');
        if (!modalEl) { return; }
        dnsType(modalEl.querySelector('[data-nim-dns-form]'));
        // After a refused save the form opens again with what was typed.
        if (modalEl.hasAttribute('data-nim-dns-reopen')) {
            var editing = modalEl.querySelector('[name="_record"]').value !== '0';
            dnsOpen(modalEl.getAttribute('data-nim-dns-reopen'), null, editing ? 'Edit record' : 'Add record');
        }
    });

    // Copy-to-clipboard buttons: data-nim-copy="<selector>".
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-nim-copy]');
        if (!b) { return; }
        var src = document.querySelector(b.getAttribute('data-nim-copy'));
        if (src && navigator.clipboard) {
            navigator.clipboard.writeText((src.matches('input, textarea') ? src.value : src.textContent).trim()).then(function () { NimVor.toast('Copied to the clipboard.', 'success'); });
        }
    });

    // Countdowns to an ISO deadline: data-nim-countdown="2026-01-01T00:00:00Z".
    // The page reloads when the deadline passes (e.g. a change was undone).
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-nim-countdown]').forEach(function (el) {
            var end = Date.parse(el.getAttribute('data-nim-countdown'));
            if (isNaN(end)) { return; }
            var tick = function () {
                // Stops once its page was swapped away.
                if (!el.isConnected) { clearInterval(timer); return; }
                var s = Math.max(0, Math.round((end - Date.now()) / 1000));
                el.textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
                if (s === 0) { clearInterval(timer); setTimeout(function () { window.location.reload(); }, 3000); }
            };
            var timer = setInterval(tick, 1000);
            tick();
        });
    });

    // Auto-submit selects.
    document.addEventListener('change', function (e) {
        if (e.target.matches('[data-nim-autosubmit]')) { var f = e.target.form; if (f.requestSubmit) { f.requestSubmit(); } else { f.submit(); } }
    });

    // Apply widths from data attributes (inline styles are blocked by CSP).
    NimVor.applyWidths = function (root) {
        (root || document).querySelectorAll('[data-width]').forEach(function (el) {
            var w = parseFloat(el.getAttribute('data-width'));
            if (!isNaN(w)) { el.style.width = Math.max(0, Math.min(100, w)) + '%'; }
        });
    };
    document.addEventListener('DOMContentLoaded', function () { NimVor.applyWidths(); });

    // After a web server switch the panel is unreachable for a few seconds: try again until it answers, then open the page.
    NimVor.reconnect = function (target) {
        var url = new URL(target, window.location.href);
        var probe = url.origin + url.pathname;
        NimVor.toast('The web server is being switched. Reconnecting to the panel…', 'info');
        var tries = 0;
        (function attempt() {
            tries++;
            fetch(probe, { credentials: 'same-origin', cache: 'no-store', redirect: 'manual' }).then(function () {
                window.location.href = url.href;
            }).catch(function () {
                if (tries < 60) { setTimeout(attempt, 2000); } else { NimVor.toast('The panel did not answer for two minutes. Open it again in your browser.', 'danger'); }
            });
        })();
    };

    // Background job viewer: polls /jobs/<id> and streams the log.
    NimVor.showJob = function (jobId) {
        var modalEl = document.getElementById('nim-job');
        if (!modalEl || !/^[a-f0-9]{16}$/.test(jobId)) { return; }
        var logEl = modalEl.querySelector('[data-nim-job-log]');
        var statusEl = modalEl.querySelector('[data-nim-job-status]');
        var reloadBtn = modalEl.querySelector('[data-nim-job-reload]');
        logEl.textContent = '';
        reloadBtn.classList.add('d-none');
        var offset = 0;
        var stopped = false;
        // Closed before the task ended: keep following it quietly and say
        // when it is done. Closed after: reload, so the page shows the
        // result (e.g. a component now installed).
        var quiet = false;
        var done = false;
        // A newer job shown in the same window replaces this one.
        var run = NimVor.jobRun = (NimVor.jobRun || 0) + 1;
        var classes = { queued: 'text-bg-secondary', running: 'text-bg-info', succeeded: 'text-bg-success', failed: 'text-bg-danger' };
        function setStatus(s) {
            statusEl.textContent = s;
            statusEl.className = 'badge ms-2 ' + (classes[s] || 'text-bg-secondary');
        }
        function poll() {
            if (stopped || run !== NimVor.jobRun) { return; }
            NimVor.fetchJson('/jobs/' + jobId + '?offset=' + offset).then(function (res) {
                if (stopped || run !== NimVor.jobRun) { return; }
                if (res.log) {
                    logEl.textContent += res.log;
                    logEl.scrollTop = logEl.scrollHeight;
                }
                offset = res.offset || offset;
                setStatus(res.job ? res.job.status : 'unknown');
                if (res.done) {
                    done = true;
                    reloadBtn.classList.remove('d-none');
                    var ok = res.job.status === 'succeeded';
                    var msg = ok ? 'Task completed.' : 'Task failed. See the log for details.';
                    NimVor.toast(quiet ? msg + ' Reload the page to see the result.' : msg, ok ? 'success' : 'danger');
                    return;
                }
                setTimeout(poll, 1000);
            }).catch(function (err) {
                logEl.textContent += '\n[panel] ' + err.message + '\n';
                setTimeout(poll, 3000);
            });
        }
        modalEl.addEventListener('hidden.bs.modal', function () {
            if (done) { stopped = true; window.location.reload(); } else { quiet = true; }
        }, { once: true });
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        setStatus('queued');
        poll();
    };
    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-nim-job-open]');
        if (t) { e.preventDefault(); NimVor.showJob(t.getAttribute('data-nim-job-open')); }
        if (e.target.closest('[data-nim-job-reload]')) { window.location.reload(); }
    });
    document.addEventListener('DOMContentLoaded', function () {
        var auto = document.querySelector('[data-nim-autojob]');
        if (auto) { NimVor.showJob(auto.getAttribute('data-nim-autojob')); }
    });

    // Sidebar groups fold; which are folded is remembered in this browser.
    // The group holding the current page is always open.
    document.addEventListener('DOMContentLoaded', function () {
        var key = 'nim-nav-folded';
        var folded = [];
        try { folded = JSON.parse(localStorage.getItem(key) || '[]') || []; } catch (e) { folded = []; }
        function set(btn, open) {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            var sec = document.getElementById(btn.getAttribute('aria-controls'));
            if (sec) { sec.hidden = !open; }
        }
        document.querySelectorAll('[data-nim-nav-toggle]').forEach(function (btn) {
            var name = btn.getAttribute('data-nim-nav-toggle');
            if (folded.indexOf(name) !== -1 && !btn.hasAttribute('data-nim-nav-current')) { set(btn, false); }
            btn.addEventListener('click', function () {
                var open = btn.getAttribute('aria-expanded') !== 'true';
                set(btn, open);
                folded = folded.filter(function (n) { return n !== name; });
                if (!open) { folded.push(name); }
                try { localStorage.setItem(key, JSON.stringify(folded)); } catch (e) { /* not remembered */ }
            });
        });
    });

    // Top bar: the server's load averages, every 5 seconds while the tab is
    // visible (passive: an idle session still times out), and the update
    // button when a newer NimVor was found. The dashboard sets the load from
    // its own live data (NimVor.setTopbarLoad), so both always agree.
    NimVor.setTopbarLoad = function (load) {
        var span = document.querySelector('[data-nim-topbar-load] span');
        if (span && load && load.length === 3) {
            span.textContent = load.map(function (v) { return Number(v).toFixed(2); }).join(' ');
        }
    };
    document.addEventListener('DOMContentLoaded', function () {
        var link = document.querySelector('[data-nim-topbar-load]');
        if (!link) { return; }
        var upd = document.querySelector('[data-nim-topbar-update]');
        var busy = false;
        // Pages swapped in place run this again: one timer only.
        if (NimVor.topbarTimer) { clearInterval(NimVor.topbarTimer); }
        NimVor.topbarTimer = setInterval(function () {
            // The dashboard polls the same figures itself and sets them here: no second request for them there.
            if (document.hidden || busy || document.getElementById('nim-dashboard')) { return; }
            busy = true;
            NimVor.fetchJson(link.getAttribute('data-nim-topbar-load')).then(function (res) {
                NimVor.setTopbarLoad(res.load);
                if (upd) { upd.classList.toggle('d-none', !res.update); }
                var dot = document.querySelector('[data-nim-topbar-update-dot]');
                if (dot) { dot.classList.toggle('d-none', !res.update); }
            }).catch(function () { /* keep the last values */ }).then(function () { busy = false; });
        }, 5000);
    });

    // The window's footer buttons open another window (feedback, change log) after this one has closed.
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-nim-modal-switch]');
        if (!b || !window.bootstrap) { return; }
        var from = b.closest('.modal'), to = document.querySelector(b.getAttribute('data-nim-modal-switch'));
        if (!from || !to) { return; }
        from.addEventListener('hidden.bs.modal', function () { bootstrap.Modal.getOrCreateInstance(to).show(); }, { once: true });
        bootstrap.Modal.getInstance(from).hide();
    });

    // Top bar → Check for updates: status of the installed NimVor, and an administrator can start the update from the window. The panel
    // restarts during an update, so failed polls are normal and are retried.
    (function () {
        var m = document.querySelector('[data-nim-updm-modal]');
        if (!m) { return; }
        function q(n) { return m.querySelector('[data-nim-updm-' + n + ']'); }
        var el = { icon: q('icon'), title: q('title'), sub: q('sub'), versions: q('versions'), from: q('from'), to: q('to'), warn: q('warn'), log: q('log'), hint: q('hint'),
            recheck: q('recheck'), start: q('start'), confirm: q('confirm'), reload: q('reload'),
            undo: q('undo'), undoConfirm: q('undo-confirm'), undoWarn: q('undo-warn'), undoWhat: q('undo-what') };
        var timer = null, canUpdate = m.getAttribute('data-can-update') === '1', last = null;
        function show(node, on) { if (node) { node.classList.toggle('d-none', !on); } }
        function short(s) { return s ? String(s).slice(0, 7) : '—'; }
        function icon(kind) {
            var map = { busy: ['spinner', ''], ok: ['bi-check-circle-fill', 'text-success'], up: ['bi-arrow-up-circle-fill', 'text-warning'], warn: ['bi-exclamation-triangle-fill', 'text-secondary'], run: ['spinner', ''] };
            var m2 = map[kind] || map.warn;
            el.icon.textContent = '';
            if (m2[0] === 'spinner') { var sp = document.createElement('span'); sp.className = 'spinner-border'; el.icon.appendChild(sp); return; }
            var i = document.createElement('i'); i.className = 'bi ' + m2[0] + ' ' + m2[1]; el.icon.appendChild(i);
        }
        function view(kind, title, sub) { icon(kind); el.title.textContent = title; el.sub.textContent = sub || ''; }
        function when(ts) { return ts ? new Date(ts * 1000).toLocaleString() : ''; }
        function reset() {
            show(el.versions, false); show(el.warn, false); show(el.log, false); show(el.hint, false); show(el.start, false); show(el.confirm, false); show(el.reload, false);
            show(el.undo, false); show(el.undoConfirm, false); show(el.undoWarn, false);
            el.recheck.disabled = false;
        }
        function render(d) {
            last = d; reset();
            var ver = 'NimVor ' + (d.version || '') + (d.current ? ' (' + short(d.current) + ')' : '') + (d.branch ? ' · ' + d.branch : '');
            if (d.running) { return follow(d); }
            if (d.available) {
                view('up', 'A new version is available', ver);
                el.from.textContent = d.current_version || short(d.current); el.to.textContent = d.latest_version || short(d.latest); show(el.versions, true);
                if (canUpdate && d.updatable) { show(el.start, true); }
                else if (canUpdate) { el.hint.textContent = (d.reason ? d.reason + ' ' : '') + (d.command ? 'Update over SSH: ' + d.command : ''); show(el.hint, true); }
            } else if (d.state === 'current') {
                view('ok', 'NimVor is up to date', ver + ' · checked ' + when(d.checked_at) + (d.reason ? ' · ' + d.reason : ''));
            } else {
                view('warn', 'The newest version could not be looked up', d.reason || 'Try again in a moment.');
                if (d.command) { el.hint.textContent = 'Update over SSH: ' + d.command; show(el.hint, true); }
            }
            if (el.undo && d.can_undo && d.snapshot && d.snapshot.version) {
                el.undoWhat.textContent = 'NimVor ' + d.snapshot.version + ', backed up ' + new Date(d.snapshot.time).toLocaleString();
                show(el.undo, true);
            }
            if (d.result && d.result !== 'success' && d.result !== '') { el.hint.textContent = 'The last update stopped: ' + d.result; show(el.hint, true); }
        }
        function load(refresh) {
            stop(); reset(); view('busy', 'Checking for updates…', '');
            el.recheck.disabled = true;
            NimVor.fetchJson(m.getAttribute('data-status-url') + (refresh ? '?refresh=1' : '')).then(function (r) { render(r.data); })
                .catch(function (e) { reset(); view('warn', 'The check failed', e.message || 'The panel could not be reached.'); });
        }
        function stop() { if (timer) { clearInterval(timer); timer = null; } }
        var doing = 'update';
        function follow(d) {
            view('run', doing === 'undo' ? 'Going back to the previous version…' : 'Updating NimVor…', 'Keep this window open; the panel restarts during it.');
            el.recheck.disabled = true; show(el.log, true);
            if (d && d.log) { el.log.textContent = d.log; el.log.scrollTop = el.log.scrollHeight; }
            stop();
            timer = setInterval(function () {
                NimVor.fetchJson(m.getAttribute('data-status-url')).then(function (r) {
                    var x = r.data;
                    if (x.log) { el.log.textContent = x.log; el.log.scrollTop = el.log.scrollHeight; }
                    if (!x.running) {
                        stop();
                        var ok = x.result === 'success';
                        view(ok ? 'ok' : 'warn', ok ? (doing === 'undo' ? 'The previous version was restored' : 'NimVor was updated') : (doing === 'undo' ? 'The rollback stopped' : 'The update stopped'), ok ? 'Reload the page to continue.' : (x.result || 'See the output below.'));
                        show(el.reload, ok); el.recheck.disabled = false;
                    }
                }).catch(function () { /* the panel is restarting: try again */ });
            }, 3000);
        }
        m.addEventListener('show.bs.modal', function () { load(false); });
        m.addEventListener('hidden.bs.modal', function () { if (!last || !last.running) { stop(); } });
        el.recheck.addEventListener('click', function () { load(true); });
        if (el.start) { el.start.addEventListener('click', function () { show(el.start, false); show(el.warn, true); show(el.confirm, true); }); }
        if (el.confirm) {
            el.confirm.addEventListener('click', function () {
                show(el.confirm, false); show(el.warn, false); el.confirm.disabled = true;
                NimVor.fetchJson(m.getAttribute('data-start-url'), { method: 'POST', body: '{}' }).then(function () { follow({ log: '' }); })
                    .catch(function (e) { render(Object.assign({}, last, { result: e.message })); }).then(function () { el.confirm.disabled = false; });
            });
        }
        if (el.undo) {
            el.undo.addEventListener('click', function () { show(el.undo, false); show(el.undoWarn, true); show(el.undoConfirm, true); });
            el.undoConfirm.addEventListener('click', function () {
                show(el.undoConfirm, false); show(el.undoWarn, false); el.undoConfirm.disabled = true;
                doing = 'undo';
                NimVor.fetchJson(m.getAttribute('data-undo-url'), { method: 'POST', body: '{}' }).then(function () { follow({ log: '' }); })
                    .catch(function (e) { doing = 'update'; render(Object.assign({}, last, { result: e.message })); }).then(function () { el.undoConfirm.disabled = false; });
            });
        }
        if (el.reload) { el.reload.addEventListener('click', function () { window.location.reload(); }); }
    })();

    // NimVor update page: follow the update's output while it runs. The
    // panel restarts during the update, so failed requests are retried.
    document.addEventListener('DOMContentLoaded', function () {
        var log = document.querySelector('[data-nim-update-log]');
        if (!log || log.getAttribute('data-running') !== '1') { return; }
        var state = document.querySelector('[data-nim-update-state]');
        if (NimVor.updateTimer) { clearInterval(NimVor.updateTimer); }
        var timer = NimVor.updateTimer = setInterval(function () {
            NimVor.fetchJson(log.getAttribute('data-nim-update-log')).then(function (res) {
                if (!res.success) { return; }
                if (res.log) { log.textContent = res.log; log.scrollTop = log.scrollHeight; }
                if (!res.running) {
                    clearInterval(timer);
                    if (state) { state.textContent = res.result === 'success' ? 'finished' : (res.result || 'stopped'); }
                    NimVor.toast(res.result === 'success' ? 'NimVor was updated. Reload the page to use the new version.' : 'The update stopped: ' + (res.result || 'see the output'), res.result === 'success' ? 'success' : 'danger');
                }
            }).catch(function () { /* the panel is restarting */ });
        }, 3000);
    });

    // Notification bell: refresh the unread count every minute while the
    // tab is visible. The request does not count as activity, so an idle
    // session still times out.
    document.addEventListener('DOMContentLoaded', function () {
        var bell = document.querySelector('[data-nim-bell]');
        if (!bell) { return; }
        var badge = bell.querySelector('[data-nim-bell-count]');
        var url = bell.getAttribute('data-nim-bell-url');
        function refresh() {
            if (document.hidden) { return; }
            NimVor.fetchJson(url).then(function (res) {
                var n = res.unread || 0;
                badge.textContent = n > 99 ? '99+' : String(n);
                badge.classList.toggle('d-none', n === 0);
                bell.setAttribute('aria-label', n > 0 ? 'Notifications (' + n + ' unread)' : 'Notifications');
            }).catch(function () { /* keep the last count */ });
        }
        // The dropdown: the newest notifications, loaded when it opens;
        // marking read (one or all) without leaving the page.
        var sevIcon = { critical: 'x-octagon-fill text-danger', error: 'x-circle-fill text-danger', warning: 'exclamation-triangle-fill text-warning', success: 'check-circle-fill text-success', info: 'info-circle-fill text-primary' };
        function markRead(body) {
            return NimVor.fetchJson(bell.getAttribute('data-nim-bell-read'), { method: 'POST', body: JSON.stringify(body) }).then(function (res) {
                var n = res.unread || 0;
                badge.textContent = n > 99 ? '99+' : String(n);
                badge.classList.toggle('d-none', n === 0);
                return res;
            });
        }
        function renderList(items) {
            var list = document.querySelector('[data-nim-bell-list]');
            if (!list) { return; }
            list.replaceChildren();
            if (!items || items.length === 0) {
                var none = document.createElement('div');
                none.className = 'px-3 py-3 small text-body-secondary';
                none.textContent = 'No unread notifications.';
                list.appendChild(none);
                return;
            }
            items.forEach(function (n) {
                var row = document.createElement('div');
                row.className = 'nim-bell-item d-flex gap-2 px-3 py-2' + (n.read ? '' : ' is-unread');
                var icon = document.createElement('i');
                icon.className = 'bi bi-' + (sevIcon[n.severity] || sevIcon.info) + ' mt-1';
                icon.setAttribute('aria-hidden', 'true');
                var text = document.createElement(n.link ? 'a' : 'div');
                text.className = 'flex-grow-1 min-w-0 text-reset text-decoration-none';
                if (n.link) { text.href = n.link; }
                var title = document.createElement('div');
                title.className = 'small' + (n.read ? '' : ' fw-semibold');
                title.textContent = n.title;
                var meta = document.createElement('div');
                meta.className = 'small text-body-secondary text-truncate';
                meta.textContent = n.ago + (n.where ? ' · ' + n.where : '') + (n.body ? ' · ' + n.body : '');
                text.appendChild(title);
                text.appendChild(meta);
                row.appendChild(icon);
                row.appendChild(text);
                if (!n.read) {
                    if (n.link) { text.addEventListener('click', function () { markRead({ ids: [n.id] }).catch(function () {}); }); }
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn btn-sm btn-link p-0 align-self-start';
                    btn.title = 'Mark as read';
                    btn.setAttribute('aria-label', 'Mark as read: ' + n.title);
                    var ci = document.createElement('i');
                    ci.className = 'bi bi-check2';
                    ci.setAttribute('aria-hidden', 'true');
                    btn.appendChild(ci);
                    btn.addEventListener('click', function () {
                        btn.disabled = true;
                        markRead({ ids: [n.id] }).then(function () { renderList(items.filter(function (x) { return x.id !== n.id; })); }).catch(function (err) { btn.disabled = false; NimVor.toast(err.message, 'danger'); });
                    });
                    row.appendChild(btn);
                }
                list.appendChild(row);
            });
        }
        function load() {
            NimVor.fetchJson(bell.getAttribute('data-nim-bell-url')).then(function (res) {
                var n = res.unread || 0;
                badge.textContent = n > 99 ? '99+' : String(n);
                badge.classList.toggle('d-none', n === 0);
                renderList(res.items || []);
            }).catch(function (err) {
                var list = document.querySelector('[data-nim-bell-list]');
                if (list) { list.textContent = err.message; }
            });
        }
        document.addEventListener('show.bs.dropdown', function (ev) {
            if (ev.target && ev.target.hasAttribute && ev.target.hasAttribute('data-nim-bell')) {
                bell = ev.target;
                badge = bell.querySelector('[data-nim-bell-count]');
                load();
            }
        });
        document.addEventListener('click', function (ev) {
            var all = ev.target.closest && ev.target.closest('[data-nim-bell-all]');
            if (!all) { return; }
            all.disabled = true;
            markRead({ all: '1' }).then(load).catch(function (err) { NimVor.toast(err.message, 'danger'); }).then(function () { all.disabled = false; });
        });
        if (NimVor.bellTimer) { return; }
        NimVor.bellTimer = setInterval(function () {
            var b = document.querySelector('[data-nim-bell]');
            if (b !== bell) { bell = b; if (!b) { return; } badge = b.querySelector('[data-nim-bell-count]'); }
            refresh();
        }, 60000);
        document.addEventListener('visibilitychange', refresh);
    });

    // The installation queue (server administrators). Installing a component, an update or a PHP extension adds a task to a queue on
    // the server; the tasks run one after another. The count beside the logo is the tasks waiting or running; clicking it (or the
    // Installation queue button on the Packages page) opens the window with the queue on the left and the output of the selected
    // task on the right. The count is read from the server every few seconds, so it follows tasks started from any page.
    document.addEventListener('DOMContentLoaded', function () {
        var modalEl = document.getElementById('nim-queue');
        if (!modalEl) { return; }
        var url = modalEl.getAttribute('data-nim-queue-url');
        var itemsEl = modalEl.querySelector('[data-nim-queue-items]');
        var emptyEl = modalEl.querySelector('[data-nim-queue-empty]');
        var logEl = modalEl.querySelector('[data-nim-queue-log]');
        var logNameEl = modalEl.querySelector('[data-nim-queue-logname]');
        var clearBtn = modalEl.querySelector('[data-nim-queue-clearbtn]');
        var badges = document.querySelectorAll('.nim-queue-badge');
        var tasks = [], seen = null, selected = 0, logJob = '', logOffset = 0, logBusy = false, timer = null, busy = false, view = 'queue';
        var LABELS = { queued: 'Queued', running: 'In process…', succeeded: 'Installed', failed: 'Failed' };
        var CLASSES = { queued: 'text-bg-secondary', running: 'text-bg-warning', succeeded: 'text-bg-success', failed: 'text-bg-danger' };
        function isOpen() { return modalEl.classList.contains('show'); }
        function pending(t) { return t.status === 'queued' || t.status === 'running'; }
        function api(path, method) {
            return NimVor.fetchJson(path, method ? { method: method, body: JSON.stringify({}) } : undefined);
        }
        function paint() {
            var count = tasks.filter(pending).length;
            document.querySelectorAll('[data-nim-queue-count]').forEach(function (e) { e.textContent = String(count); });
            badges.forEach(function (b) { b.classList.toggle('has-tasks', count > 0); });
            var q = document.querySelector('[data-nim-pkg-stat="queue"]');
            if (q) { q.textContent = String(count); }
            document.dispatchEvent(new CustomEvent('nim:queue', { detail: { tasks: tasks, count: count } }));
            if (!isOpen()) { return; }
            while (itemsEl.firstChild) { itemsEl.removeChild(itemsEl.firstChild); }
            clearBtn.hidden = !tasks.some(function (t) { return !pending(t); });
            var shown = view === 'history' ? tasks.filter(function (t) { return !pending(t); }) : tasks;
            emptyEl.hidden = shown.length > 0;
            emptyEl.textContent = view === 'history' ? 'Nothing finished in the last 30 days.' : 'Nothing is waiting. Installs you start (components, PHP extensions, updates) appear here.';
            if (!selected || !shown.some(function (t) { return t.id === selected; })) {
                var run = shown.filter(function (t) { return t.status === 'running'; })[0];
                selected = run ? run.id : (shown[0] ? shown[0].id : 0);
            }
            shown.forEach(function (t) {
                var li = document.createElement('li');
                li.className = 'list-group-item d-flex align-items-center gap-2' + (t.id === selected ? ' is-selected' : '') + (t.status === 'running' ? ' is-running' : '');
                li.setAttribute('data-nim-queue-item', String(t.id));
                li.style.cursor = 'pointer';
                var name = document.createElement('span');
                name.className = 'flex-grow-1 text-truncate';
                name.textContent = t.label;
                var badge = document.createElement('span');
                badge.className = 'badge ' + CLASSES[t.status];
                badge.textContent = LABELS[t.status] || t.status;
                li.appendChild(name);
                li.appendChild(badge);
                if (t.status === 'queued' || t.status === 'failed') {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'btn btn-sm btn-outline-secondary py-0';
                    b.setAttribute('data-nim-queue-act', t.status === 'queued' ? 'cancel' : 'retry');
                    b.textContent = t.status === 'queued' ? 'Remove' : 'Retry';
                    li.appendChild(b);
                }
                itemsEl.appendChild(li);
            });
            showLog();
        }
        function showLog() {
            var t = tasks.filter(function (x) { return x.id === selected; })[0];
            if (!t) { logNameEl.textContent = 'Output'; logEl.textContent = 'Select a task in the queue to see its output.'; logJob = ''; return; }
            logNameEl.textContent = t.label;
            if (!t.job_id) {
                logJob = '';
                logEl.textContent = t.status === 'failed' ? (t.error || 'It failed.') : 'Waiting for the tasks ahead of it to finish…';
                return;
            }
            if (!pending(t)) {
                if (logJob === 'stored:' + t.id) { return; }
                logJob = 'stored:' + t.id;
                logEl.textContent = 'Loading…';
                NimVor.fetchJson('/install-queue/' + t.id + '/log').then(function (res) {
                    if (logJob !== 'stored:' + t.id) { return; }
                    var d = res.data;
                    logEl.textContent = (d.log || '') + (d.error ? (d.log ? '\n' : '') + (d.status === 'failed' ? 'Error: ' : '') + d.error : '') || 'No output was kept.';
                    logEl.scrollTop = logEl.scrollHeight;
                }).catch(function () { logEl.textContent = 'The output could not be loaded.'; });
                return;
            }
            if (logJob !== t.job_id) { logJob = t.job_id; logOffset = 0; logEl.textContent = ''; }
            if (logBusy) { return; }
            logBusy = true;
            NimVor.fetchJson('/jobs/' + t.job_id + '?offset=' + logOffset).then(function (res) {
                logBusy = false;
                if (logJob !== t.job_id) { return; }
                if (res.log) { logEl.textContent += res.log; logEl.scrollTop = logEl.scrollHeight; }
                logOffset = res.offset || logOffset;
            }).catch(function () { logBusy = false; });
        }
        function announce(next) {
            if (seen !== null) {
                next.forEach(function (t) {
                    if (seen[t.id] && pending({ status: seen[t.id] }) && !pending(t)) {
                        NimVor.toast(t.label + (t.status === 'succeeded' ? ' finished.' : ' failed.'), t.status === 'succeeded' ? 'success' : 'danger');
                    }
                });
            }
            seen = {};
            next.forEach(function (t) { seen[t.id] = t.status; });
        }
        function load(data) {
            announce(data.tasks);
            tasks = data.tasks;
            paint();
        }
        function tick() {
            clearTimeout(timer);
            if (busy || document.hidden) { schedule(); return; }
            busy = true;
            api(url + (view === 'history' ? '?history=1' : '')).then(function (res) { busy = false; load(res.data); schedule(); }).catch(function () { busy = false; schedule(); });
        }
        function schedule() {
            var fast = isOpen() || tasks.some(pending);
            clearTimeout(timer);
            timer = setTimeout(tick, fast ? 2000 : 20000);
        }
        function act(path) {
            return api(path, 'POST').then(function (res) { load(res.data); }).catch(function (err) { NimVor.toast(err.message, 'danger'); });
        }
        function open() { bootstrap.Modal.getOrCreateInstance(modalEl).show(); }
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-nim-queue-open]')) { e.preventDefault(); open(); }
        });
        modalEl.addEventListener('shown.bs.modal', function () { paint(); tick(); });
        itemsEl.addEventListener('click', function (e) {
            var li = e.target.closest('[data-nim-queue-item]');
            if (!li) { return; }
            var id = li.getAttribute('data-nim-queue-item');
            var b = e.target.closest('[data-nim-queue-act]');
            if (b) { act('/install-queue/' + id + '/' + b.getAttribute('data-nim-queue-act')); return; }
            selected = parseInt(id, 10);
            paint();
        });
        modalEl.addEventListener('click', function (e) {
            var v = e.target.closest('[data-nim-queue-view]');
            if (v) {
                view = v.getAttribute('data-nim-queue-view');
                modalEl.querySelectorAll('[data-nim-queue-view]').forEach(function (b) { b.classList.toggle('active', b === v); });
                selected = 0; logJob = '';
                tick();
                return;
            }
            if (e.target.closest('[data-nim-queue-copy]') && navigator.clipboard) {
                navigator.clipboard.writeText(logEl.textContent).then(function () { NimVor.toast('Output copied.', 'success'); });
            }
        });
        clearBtn.addEventListener('click', function () { act(modalEl.getAttribute('data-nim-queue-clear')); });
        // Forms that add a task (Packages page): sent in the background so the page stays; the row shows it is queued.
        document.addEventListener('submit', function (e) {
            var form = e.target.closest('[data-nim-pkg-install]');
            if (!form) { return; }
            e.preventDefault();
            var name = form.querySelector('input[name=name]').value;
            NimVor.fetchJson(form.getAttribute('action'), { method: 'POST', body: JSON.stringify({ name: name }) }).then(function (res) {
                NimVor.toast(res.duplicate ? name + ' is already in the queue.' : 'Install ' + name + ' was added to the queue.', 'info');
                tick();
            }).catch(function (err) { NimVor.toast(err.message, 'danger'); });
        });
        // Packages page: a row shows Queued / In process… while its install is in the queue, and the page refreshes when it is done.
        document.addEventListener('nim:queue', function (e) {
            var list = document.querySelector('[data-nim-pkg-list]');
            if (!list) { return; }
            var byName = {};
            e.detail.tasks.forEach(function (t) {
                var n = t.params && t.params.name ? [t.params.name] : (t.params && t.params.names) || [];
                n.forEach(function (x) { if (!byName[x] || pending(t)) { byName[x] = t; } });
            });
            var reload = false;
            list.querySelectorAll('[data-nim-pkg]').forEach(function (row) {
                var t = byName[row.getAttribute('data-nim-pkg')];
                var tag = row.querySelector('[data-nim-queue-tag]');
                if (t && pending(t)) {
                    if (!tag) {
                        tag = document.createElement('span');
                        tag.setAttribute('data-nim-queue-tag', '');
                        var st = row.querySelector('[data-nim-pkg-state]');
                        if (st) { st.appendChild(tag); }
                    }
                    tag.className = 'badge ms-2 ' + CLASSES[t.status];
                    tag.textContent = LABELS[t.status];
                } else if (tag) {
                    tag.remove();
                    if (t && t.status === 'succeeded') { reload = true; }
                }
            });
            if (reload) { window.location.reload(); }
        });
        // PHP page: an extension in the queue shows Queued / In process…; the page reloads when its task is done.
        document.addEventListener('nim:queue', function (e) {
            var table = document.querySelector('[data-nim-php-extensions]');
            if (!table) { return; }
            var byName = {};
            e.detail.tasks.forEach(function (t) {
                if (t.action.indexOf('php.') === 0 && t.params && t.params.name && (!byName[t.params.name] || pending(t))) { byName[t.params.name] = t; }
            });
            var reload = false;
            table.querySelectorAll('input[name=name]').forEach(function (input) {
                var cell = input.closest('td');
                var t = byName[input.value];
                var tag = cell ? cell.querySelector('[data-nim-queue-tag]') : null;
                if (!cell) { return; }
                if (t && pending(t)) {
                    if (!tag) { tag = document.createElement('span'); tag.setAttribute('data-nim-queue-tag', ''); cell.appendChild(tag); }
                    tag.className = 'badge ms-2 ' + CLASSES[t.status];
                    tag.textContent = LABELS[t.status];
                } else if (tag) {
                    tag.remove();
                }
                if (t && t.status === 'succeeded' && seenPhp.indexOf(t.id) < 0) { reload = true; }
            });
            e.detail.tasks.forEach(function (t) { if (!pending(t) && seenPhp.indexOf(t.id) < 0) { seenPhp.push(t.id); } });
            if (reload && seenPhpReady) { window.location.reload(); }
            seenPhpReady = true;
        });
        var seenPhpReady = false;
        var seenPhp = [];
        tick();
    });
    // Backups → Account backups: upload a .nimvor-account file in parts of
    // 4 MiB (the agent appends each at its offset), then open its restore page.
    document.addEventListener('DOMContentLoaded', function () {
        var box = document.querySelector('[data-nim-account-upload]');
        if (!box) { return; }
        var input = box.querySelector('[data-nim-account-file]');
        var start = box.querySelector('[data-nim-account-start]');
        var bar = box.querySelector('[data-nim-account-progress]');
        var status = box.querySelector('[data-nim-account-status]');
        var CHUNK = 4 * 1024 * 1024;
        input.addEventListener('change', function () {
            var f = input.files[0];
            start.disabled = !f || !/\.nimvor-account$/.test(f.name);
            status.textContent = f && start.disabled ? 'Choose a file ending in .nimvor-account.' : '';
        });
        start.addEventListener('click', function () {
            var f = input.files[0];
            if (!f) { return; }
            var name = f.name.replace(/[^A-Za-z0-9._-]/g, '_').replace(/^[^A-Za-z0-9]+/, '');
            start.disabled = true;
            input.disabled = true;
            bar.classList.remove('d-none');
            var inner = bar.querySelector('.progress-bar');
            function send(offset) {
                var fd = new FormData();
                fd.append('_token', box.getAttribute('data-csrf'));
                fd.append('name', name);
                fd.append('offset', String(offset));
                fd.append('final', offset + CHUNK >= f.size ? '1' : '0');
                fd.append('chunk', f.slice(offset, offset + CHUNK), 'chunk');
                return fetch(box.getAttribute('data-url'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': box.getAttribute('data-csrf'), 'Accept': 'application/json' } })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (!res.success) { throw new Error((res.error && res.error.message) || 'Upload failed.'); }
                        var done = Math.min(f.size, offset + CHUNK);
                        var pct = f.size ? Math.round(100 * done / f.size) : 100;
                        inner.style.width = pct + '%';
                        status.textContent = 'Uploaded ' + pct + '%';
                        if (done < f.size) { return send(done); }
                        status.textContent = 'Uploaded. Opening the restore page…';
                        window.location.href = box.getAttribute('data-restore-url') + '?path=' + encodeURIComponent(res.data.path);
                    });
            }
            send(0).catch(function (err) {
                status.textContent = err.message;
                status.classList.add('text-danger');
                start.disabled = false;
                input.disabled = false;
            });
        });
    });
    // <span data-nim-reload-when-done="JOB">: reload the page once that agent
    // job has finished (e.g. an account backup being imported).
    document.addEventListener('DOMContentLoaded', function () {
        var el = document.querySelector('[data-nim-reload-when-done]');
        if (!el) { return; }
        var job = el.getAttribute('data-nim-reload-when-done');
        var timer = setInterval(function () {
            if (!document.body.contains(el)) { clearInterval(timer); return; }
            NimVor.fetchJson('/jobs/' + encodeURIComponent(job) + '?offset=0').then(function (res) {
                if (res.done) { clearInterval(timer); window.location.reload(); }
            }).catch(function () {});
        }, 2000);
    });
    // Website dashboard: "Search features…" filters the action list as a
    // combobox (arrows move, Enter opens, Escape closes).
    document.addEventListener('DOMContentLoaded', function () {
        var box = document.querySelector('[data-nim-feature-search]');
        if (!box) { return; }
        var input = box.querySelector('[data-nim-feature-input]');
        var list = box.querySelector('[data-nim-feature-results]');
        var none = list.querySelector('[data-nim-feature-none]');
        var items = Array.prototype.slice.call(list.querySelectorAll('[data-nim-feature]'));
        var shown = [];
        var focus = -1;
        function setFocus(i) {
            shown.forEach(function (el, n) { el.classList.toggle('is-focused', n === i); el.setAttribute('aria-selected', n === i ? 'true' : 'false'); });
            focus = i;
            if (i >= 0) { input.setAttribute('aria-activedescendant', shown[i].id); shown[i].scrollIntoView({ block: 'nearest' }); } else { input.removeAttribute('aria-activedescendant'); }
        }
        function update() {
            var words = input.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
            var ranked = [];
            items.forEach(function (el) {
                var hay = el.getAttribute('data-nim-feature');
                var label = el.getAttribute('data-nim-feature-label');
                var on = words.length > 0 && words.every(function (w) { return hay.indexOf(w) >= 0; });
                el.classList.toggle('d-none', !on);
                if (on) {
                    // Matches in the name first, names starting with the query before others.
                    var rank = words.every(function (w) { return label.indexOf(w) >= 0; }) ? (label.indexOf(words[0]) === 0 ? 0 : 1) : 2;
                    ranked.push({ el: el, rank: rank });
                }
            });
            ranked.sort(function (a, b) { return a.rank - b.rank; });
            shown = ranked.map(function (r) { return r.el; });
            shown.forEach(function (el) { list.insertBefore(el, none); });
            var open = words.length > 0;
            list.classList.toggle('d-none', !open);
            none.classList.toggle('d-none', !open || shown.length > 0);
            input.setAttribute('aria-expanded', open ? 'true' : 'false');
            setFocus(shown.length > 0 ? 0 : -1);
        }
        input.addEventListener('input', update);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' && shown.length) { e.preventDefault(); setFocus((focus + 1) % shown.length); }
            else if (e.key === 'ArrowUp' && shown.length) { e.preventDefault(); setFocus((focus - 1 + shown.length) % shown.length); }
            else if (e.key === 'Enter' && focus >= 0) { e.preventDefault(); window.location.href = shown[focus].href; }
            else if (e.key === 'Escape') { input.value = ''; update(); }
        });
        document.addEventListener('click', function (e) {
            if (!box.contains(e.target)) { list.classList.add('d-none'); input.setAttribute('aria-expanded', 'false'); }
        });
        input.addEventListener('focus', function () { if (input.value.trim() !== '') { update(); } });
        // "/" focuses the search, like many web apps.
        document.addEventListener('keydown', function (e) {
            if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && !document.activeElement.isContentEditable) {
                e.preventDefault(); input.focus();
            }
        });
    });

    // A link to #some-form opens that collapsed form (e.g. "+ Create
    // database" from the dashboard) and focuses its first field.
    function openFromHash() {
        var id = decodeURIComponent(window.location.hash.slice(1));
        // A link from the menu (?tab=events) opens that tab when there is no hash.
        if (!id) { id = new URLSearchParams(window.location.search).get('tab') || ''; }
        if (!id || !/^[A-Za-z][\w-]*$/.test(id) || !window.bootstrap) { return; }
        var el = document.getElementById(id);
        if (!el) { return; }
        if (el.classList.contains('collapse')) {
            bootstrap.Collapse.getOrCreateInstance(el, { toggle: false }).show();
        }
        if (el.tagName === 'DETAILS') { el.open = true; }
        // A form window (#new-database…): open it.
        if (el.classList.contains('modal')) { bootstrap.Modal.getOrCreateInstance(el).show(); return; }
        // A tab pane (#db-users…): show its tab.
        if (el.classList.contains('tab-pane')) {
            var tab = document.querySelector('[data-bs-toggle="tab"][data-bs-target="#' + id + '"]');
            if (tab) { bootstrap.Tab.getOrCreateInstance(tab).show(); }
        }
        setTimeout(function () {
            el.scrollIntoView({ block: 'start', behavior: 'auto' });
            var f = el.querySelector('input:not([type=hidden]):not([disabled]), select, textarea');
            if (f && el.classList.contains('collapse')) { f.focus({ preventScroll: true }); }
        }, 50);
    }
    document.addEventListener('DOMContentLoaded', openFromHash);
    window.addEventListener('hashchange', openFromHash);
    // Focus the first field when a form panel or window is opened.
    ['shown.bs.collapse', 'shown.bs.modal'].forEach(function (ev) {
        document.addEventListener(ev, function (e) {
            if (!e.target.matches('[data-nim-form-panel]')) { return; }
            var f = e.target.querySelector('input:not([type=hidden]):not([disabled]):not([readonly]), select, textarea');
            if (f) { f.focus(); }
        });
    });
    // A form window marked data-nim-modal-open (a refused save, shown again
    // with its errors) opens with the page.
    document.addEventListener('DOMContentLoaded', function () {
        var m = document.querySelector('.modal[data-nim-modal-open]');
        if (m && window.bootstrap) { bootstrap.Modal.getOrCreateInstance(m).show(); }
    });

    // Quick-settings windows of the Websites list: a menu link marked data-nim-site-modal loads the window's
    // HTML into #nim-site-modal; its form (data-nim-site-modal-form) is saved in the background, refused
    // fields are marked in place, and on success the list is reloaded.
    (function () {
        function box() { var m = document.getElementById('nim-site-modal'); return m ? { el: m, body: m.querySelector('[data-nim-site-modal-body]') } : null; }
        document.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('[data-nim-site-modal]');
            if (!a) { return; }
            var b = box();
            if (!b || !window.bootstrap) { return; }
            e.preventDefault();
            document.querySelectorAll('details[data-nim-menu][open]').forEach(function (d) { d.open = false; });
            b.body.innerHTML = '<div class="modal-body text-center py-5"><span class="spinner-border" aria-hidden="true"></span></div>';
            // data-nim-modal-xl on the link: a wider window (two-column settings).
            var dlg = b.el.querySelector('.modal-dialog');
            if (dlg) { dlg.classList.toggle('modal-xl', a.hasAttribute('data-nim-modal-xl')); }
            bootstrap.Modal.getOrCreateInstance(b.el).show();
            fetch(a.getAttribute('data-nim-modal-href') || a.getAttribute('href'), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                .then(function (r) { return r.text(); })
                .then(function (html) {
                    b.body.innerHTML = html;
                    // Windows with scripted parts (the new-website wizard) start them now that their HTML is in the page.
                    document.dispatchEvent(new CustomEvent('nim:modal-loaded', { detail: b.body }));
                })
                .catch(function () { b.body.innerHTML = '<div class="modal-body text-danger small">The window could not be loaded.</div>'; });
        });
        document.addEventListener('submit', function (e) {
            var f = e.target.closest && e.target.closest('form[data-nim-site-modal-form]');
            if (!f) { return; }
            e.preventDefault();
            var btn = f.querySelector('button[type=submit]'), spin = btn && btn.querySelector('.spinner-border'), err = f.querySelector('[data-nim-modal-error]');
            f.querySelectorAll('.is-invalid').forEach(function (x) { x.classList.remove('is-invalid'); });
            f.querySelectorAll('.nim-modal-fb').forEach(function (x) { x.remove(); });
            if (err) { err.classList.add('d-none'); }
            if (btn) { btn.disabled = true; }
            if (spin) { spin.classList.remove('d-none'); }
            fetch(f.getAttribute('action'), {
                method: 'POST', body: new FormData(f), credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': NimVor.csrfToken() }
            }).then(function (res) { return res.json().then(function (body) { return { ok: res.ok && body.success !== false, body: body }; }); })
              .then(function (r) {
                if (r.ok) {
                    var b = box();
                    if (b && window.bootstrap) { bootstrap.Modal.getOrCreateInstance(b.el).hide(); }
                    if (NimVor.toast) { NimVor.toast(r.body.message || 'Saved.', 'success'); }
                    // A window that creates something goes to it (a same-site address only); the others reload the page.
                    var to = r.body.redirect ? new URL(r.body.redirect, window.location.href) : null;
                    if (to && to.origin === window.location.origin) { setTimeout(function () { window.location.href = to.href; }, 500); return; }
                    setTimeout(function () { window.location.reload(); }, 700);
                    return;
                }
                var er = r.body && r.body.error || {}, fields = er.errors || {};
                Object.keys(fields).forEach(function (k) {
                    var inp = f.querySelector('[name="' + k.replace(/"/g, '') + '"]');
                    if (!inp) { return; }
                    inp.classList.add('is-invalid');
                    var m = document.createElement('div'); m.className = 'invalid-feedback d-block nim-modal-fb'; m.textContent = String(fields[k]);
                    inp.insertAdjacentElement('afterend', m);
                });
                if (err) { err.textContent = er.message || 'The change was not saved.'; err.classList.remove('d-none'); }
                f.dispatchEvent(new CustomEvent('nim:modal-invalid'));
            }).catch(function () {
                if (err) { err.textContent = 'The change could not be sent. Check the connection and try again.'; err.classList.remove('d-none'); }
            }).finally(function () {
                if (btn) { btn.disabled = false; }
                if (spin) { spin.classList.add('d-none'); }
            });
        });
    })();

    // Tabs that follow the address: <div data-nim-hash-tabs> holds .nim-subtabs buttons (data-bs-target="#pane") and the
    // panes. An address such as /profile#two-factor opens the tab whose pane contains that element and scrolls to it;
    // switching tabs updates the address, so a reload, or a form that redirects back, returns to the same tab.
    function openHashTab() {
        var root = document.querySelector('[data-nim-hash-tabs]');
        var id = decodeURIComponent((location.hash || '').slice(1));
        var target = root && id ? document.getElementById(id) : null;
        if (!root || !target || !window.bootstrap || !root.contains(target)) { return; }
        var pane = target.classList.contains('tab-pane') ? target : target.closest('.tab-pane');
        var button = pane && root.querySelector('[data-bs-target="#' + pane.id + '"]');
        if (button) { bootstrap.Tab.getOrCreateInstance(button).show(); }
        if (pane && pane !== target) { setTimeout(function () { target.scrollIntoView({ block: 'start' }); }, 200); }
    }
    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-nim-hash-tabs]');
        if (!root) { return; }
        root.addEventListener('shown.bs.tab', function (e) { history.replaceState(history.state, '', e.target.getAttribute('data-bs-target')); });
        openHashTab();
    });
    window.addEventListener('hashchange', openHashTab);

    // API token form: "Everything" hides the list of permissions; ticking a manage permission ticks its view permission.
    document.addEventListener('change', function (e) {
        var all = e.target.closest && e.target.closest('[data-nim-scope-all]');
        if (all) {
            var box = document.querySelector(all.getAttribute('data-nim-scope-all'));
            if (box) { box.classList.toggle('d-none', all.checked); }
            return;
        }
        var cb = e.target;
        if (cb.matches && cb.matches('input[name="scopes[]"]') && cb.checked && /\.manage$/.test(cb.value)) {
            var view = document.querySelector('input[name="scopes[]"][value="' + cb.value.replace(/\.manage$/, '.view') + '"]');
            if (view) { view.checked = true; }
        }
    });

    // Check-list helpers: <button data-nim-check-all="#box"> / data-nim-check-none
    // tick or untick every enabled checkbox inside #box.
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-nim-check-all], [data-nim-check-none]');
        if (!b) { return; }
        var all = b.hasAttribute('data-nim-check-all');
        var box = document.querySelector(b.getAttribute(all ? 'data-nim-check-all' : 'data-nim-check-none'));
        if (!box) { return; }
        box.querySelectorAll('input[type=checkbox]:not([disabled])').forEach(function (c) { c.checked = all; });
    });
    // Website cards: the refresh icon takes a new picture of the home page and swaps it in, without leaving the page.
    function refreshThumb(btn) {
        if (btn.classList.contains('is-busy')) { return; }
        btn.classList.add('is-busy');
        var thumb = btn.closest('.nim-site-thumb');
        fetch(btn.getAttribute('data-nim-thumb-refresh'), { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': NimVor.csrfToken(), 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (res) { return res.json().then(function (body) { return { ok: res.ok && body.success !== false, body: body }; }); })
            .then(function (r) {
                if (!r.ok) { throw new Error(r.body.error || 'The picture could not be taken.'); }
                var img = thumb.querySelector('.nim-site-shot');
                if (!img) {
                    img = document.createElement('img');
                    img.className = 'nim-site-shot'; img.alt = '';
                    thumb.insertBefore(img, thumb.querySelector('.nim-site-initial').nextSibling);
                }
                img.src = r.body.url;
                thumb.classList.add('has-shot');
                NimVor.toast('The picture of the home page was refreshed.', 'success');
            })
            .catch(function (e) { NimVor.toast(e.message || 'The picture could not be taken.', 'danger'); })
            .then(function () { btn.classList.remove('is-busy'); });
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('[data-nim-thumb-refresh]');
        if (!btn) { return; }
        e.preventDefault(); e.stopPropagation();
        refreshThumb(btn);
    });
    document.addEventListener('keydown', function (e) {
        var btn = e.target.closest && e.target.closest('[data-nim-thumb-refresh]');
        if (!btn || (e.key !== 'Enter' && e.key !== ' ')) { return; }
        e.preventDefault(); e.stopPropagation();
        refreshThumb(btn);
    });
    // Select all: <input type=checkbox data-nim-select-all="name[]"> in a table
    // header ticks or unticks the enabled, currently visible (not filtered
    // out or paged away) checkboxes of that name in the same table.
    document.addEventListener('change', function (e) {
        var master = e.target.closest && e.target.closest('[data-nim-select-all]');
        if (!master) { return; }
        var table = master.closest('table');
        if (!table) { return; }
        var name = master.getAttribute('data-nim-select-all');
        table.querySelectorAll('tbody tr:not(.d-none) input[type=checkbox]').forEach(function (c) {
            if (c.getAttribute('name') === name && !c.disabled) { c.checked = master.checked; }
        });
    });
    // List filter: <input data-nim-filter-list="#list"> hides [data-nim-filter-item]
    // entries without every typed word, and [data-nim-filter-group]s left empty.
    document.addEventListener('input', function (e) {
        var sel = e.target.getAttribute && e.target.getAttribute('data-nim-filter-list');
        if (!sel) { return; }
        var list = document.querySelector(sel);
        if (!list) { return; }
        var words = e.target.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        var shown = 0;
        list.querySelectorAll('[data-nim-filter-group]').forEach(function (g) {
            var n = 0;
            g.querySelectorAll('[data-nim-filter-item]').forEach(function (it) {
                var t = it.textContent.toLowerCase();
                var ok = words.every(function (w) { return t.indexOf(w) !== -1; });
                it.hidden = !ok;
                if (ok) { n++; }
            });
            g.hidden = n === 0;
            shown += n;
        });
        var empty = list.querySelector('[data-nim-filter-empty]');
        if (empty) { empty.hidden = shown !== 0; }
    });

    // Table filter: <input data-nim-filter="#table-id"> hides rows whose
    // text does not contain every typed word.
    document.addEventListener('input', function (e) {
        var sel = e.target.getAttribute && e.target.getAttribute('data-nim-filter');
        if (!sel) { return; }
        var table = document.querySelector(sel);
        if (!table) { return; }
        var words = e.target.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        var visible = 0;
        table.querySelectorAll('tbody tr:not([data-nim-filter-empty])').forEach(function (tr) {
            var on = words.every(function (w) { return tr.textContent.toLowerCase().indexOf(w) >= 0; });
            tr.classList.toggle('d-none', !on);
            if (on) { visible++; }
        });
        var empty = table.querySelector('[data-nim-filter-empty]');
        if (empty) { empty.classList.toggle('d-none', visible > 0); }
    });
    // Shortcut buttons fill a form: data-nim-fill='{"#field-id":"value"}'.
    // Fields not named keep their value; the last filled field gets focus
    // unless the value field is still empty.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-nim-fill]');
        if (!btn) { return; }
        var map;
        try { map = JSON.parse(btn.getAttribute('data-nim-fill')); } catch (err) { return; }
        var last = null;
        Object.keys(map).forEach(function (sel) {
            var el = document.querySelector(sel);
            if (!el) { return; }
            el.value = map[sel];
            el.dispatchEvent(new Event('change', { bubbles: true }));
            last = el;
        });
        var form = last && last.form;
        var value = form && form.querySelector('[name=value]');
        if (value && value.value === '') { value.focus(); } else if (last) { last.focus(); }
    });
    // Website cards (or rows): search, sort and status filter on the page.
    function applyCards(container) {
        var box = document.querySelector('[data-nim-cards-toolbar]');
        if (!container || !box) { return; }
        var q = (box.querySelector('[data-nim-cards-search]') || {}).value || '';
        var sort = (box.querySelector('[data-nim-cards-sort]') || {}).value || 'created';
        var status = (box.querySelector('[data-nim-cards-status]') || {}).value || '';
        var words = q.toLowerCase().trim().split(/\s+/).filter(Boolean);
        var cards = Array.prototype.slice.call(container.querySelectorAll('[data-nim-card]'));
        var shown = 0;
        cards.sort(function (a, b) {
            if (sort === 'name') { return a.dataset.name.localeCompare(b.dataset.name); }
            return (b.dataset.created || '').localeCompare(a.dataset.created || '');
        });
        cards.forEach(function (c) {
            var on = (status === '' || c.dataset.status === status) && words.every(function (w) { return c.dataset.search.indexOf(w) >= 0; });
            c.classList.toggle('d-none', !on);
            if (on) { shown++; }
            c.parentNode.appendChild(c);
        });
        var empty = container.querySelector('[data-nim-cards-empty]');
        if (empty) { empty.classList.toggle('d-none', shown > 0); empty.parentNode.appendChild(empty); }
    }
    ['input', 'change'].forEach(function (ev) {
        document.addEventListener(ev, function (e) {
            var t = e.target;
            var sel = t.getAttribute && (t.getAttribute('data-nim-cards-search') || t.getAttribute('data-nim-cards-sort') || t.getAttribute('data-nim-cards-status'));
            if (sel) { applyCards(document.querySelector(sel)); }
        });
    });
    document.addEventListener('DOMContentLoaded', function () {
        var c = document.querySelector('[data-nim-cards]');
        if (c) { applyCards(c); }
    });
    // A switch that submits its form (through the confirmation, if any);
    // cancelling the confirmation puts the switch back.
    document.addEventListener('change', function (e) {
        var sw = e.target;
        if (!sw.matches || !sw.matches('[data-nim-switch-submit]')) { return; }
        var form = sw.form;
        if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
    });
    document.addEventListener('hidden.bs.modal', function (e) {
        if (e.target.id !== 'nim-confirm') { return; }
        document.querySelectorAll('[data-nim-switch-submit]').forEach(function (sw) {
            if (sw.form && sw.form.dataset.nimConfirmed !== '1') { sw.checked = sw.defaultChecked; }
        });
    });

    // Row menus (<details> "⋮", popovers): one open at a time, closed by a
    // click elsewhere or Escape.
    document.addEventListener('click', function (e) {
        document.querySelectorAll('details[data-nim-menu][open]').forEach(function (d) {
            if (!d.contains(e.target)) { d.open = false; }
        });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') { return; }
        document.querySelectorAll('details[data-nim-menu][open]').forEach(function (d) { d.open = false; });
    });
    // Open menus are placed against the window, so a table's scroll box
    // does not cut them off; they close when the page scrolls.
    function placeMenu(d) {
        var menu = d.querySelector('.nim-dropmenu, .nim-popover');
        var sum = d.querySelector('summary');
        if (!menu || !sum) { return null; }
        var r = sum.getBoundingClientRect();
        menu.style.position = 'fixed';
        menu.style.top = (r.bottom + 4) + 'px';
        menu.style.right = 'auto';
        var w = menu.offsetWidth;
        menu.style.left = Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)) + 'px';
        var h = menu.offsetHeight;
        if (r.bottom + 4 + h > window.innerHeight - 8 && r.top - h - 4 > 8) { menu.style.top = (r.top - h - 4) + 'px'; }
        return menu;
    }
    document.addEventListener('toggle', function (e) {
        var d = e.target;
        if (!d.matches || !d.matches('details[data-nim-menu]') || !d.open) { return; }
        var menu = placeMenu(d);
        var f = menu && menu.querySelector('input:not([type=hidden]):not([type=file]), select');
        if (f) { f.focus({ preventScroll: true }); }
    }, true);
    // Menus close when the page scrolls; forms (popovers) follow it.
    window.addEventListener('scroll', function () {
        document.querySelectorAll('details[data-nim-menu][open]').forEach(function (d) {
            if (d.querySelector('.nim-popover')) { placeMenu(d); } else { d.open = false; }
        });
    }, true);

    // Feedback window: opens a new GitHub issue with the text filled in (nothing is sent from the server).
    document.addEventListener('submit', function (e) {
        var form = e.target.closest ? e.target.closest('[data-nim-feedback]') : null;
        if (!form) { return; }
        e.preventDefault();
        var f = new FormData(form);
        var body = String(f.get('text') || '') + '\n\n---\nNimVor ' + (form.getAttribute('data-version') || '') + ' · sent from the panel\'s feedback window';
        var url = form.getAttribute('data-nim-feedback') + '?title=' + encodeURIComponent('[' + f.get('kind') + '] ' + f.get('title')) + '&body=' + encodeURIComponent(body);
        window.open(url, '_blank', 'noopener,noreferrer');
        var modal = form.closest('.modal');
        if (modal && window.bootstrap) { window.bootstrap.Modal.getOrCreateInstance(modal).hide(); }
        form.reset();
    });

    // Change log window: opened from the version number; the content is fetched the first time.
    document.addEventListener('show.bs.modal', function (e) {
        var m = e.target;
        if (!m || m.id !== 'nim-changelog' || m.getAttribute('data-loaded') === '1') { return; }
        var body = m.querySelector('[data-changelog-body]');
        NimVor.fetchJson(m.getAttribute('data-url'))
            .then(function (res) { body.innerHTML = res.html; m.setAttribute('data-loaded', '1'); })
            .catch(function (err) { body.textContent = err.message; });
    });
    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('[data-bs-target="#nim-changelog"]')) { e.preventDefault(); e.target.click(); }
    });

    // Change log card: search the entries and filter by kind of change, in the browser.
    function changelogFilter(card) {
        var q = ((card.querySelector('[data-cl-search]') || {}).value || '').trim().toLowerCase();
        var kind = (card.querySelector('[data-cl-filter]') || {}).value || '';
        var any = false;
        card.querySelectorAll('[data-cl-release]').forEach(function (rel) {
            var shown = false;
            rel.querySelectorAll('[data-cl-group]').forEach(function (g) {
                var kindOk = kind === '' || g.getAttribute('data-cl-group') === kind, groupShown = false;
                g.querySelectorAll('[data-cl-text]').forEach(function (li) {
                    var ok = kindOk && (q === '' || li.textContent.toLowerCase().indexOf(q) !== -1);
                    li.classList.toggle('d-none', !ok);
                    groupShown = groupShown || ok;
                });
                g.classList.toggle('d-none', !groupShown);
                shown = shown || groupShown;
            });
            // A release with no groups matching still shows when nothing is being searched for.
            if (!shown && q === '' && kind === '') { shown = true; }
            rel.classList.toggle('d-none', !shown);
            any = any || shown;
        });
        var none = card.querySelector('[data-cl-none]');
        if (none) { none.classList.toggle('d-none', any); }
    }
    document.addEventListener('input', function (e) { var c = e.target.closest ? e.target.closest('.nim-cl') : null; if (c && e.target.matches('[data-cl-search]')) { changelogFilter(c); } });
    document.addEventListener('change', function (e) { var c = e.target.closest ? e.target.closest('.nim-cl') : null; if (c && e.target.matches('[data-cl-filter]')) { changelogFilter(c); } });

    // Tabs inside a dashboard widget: <div data-nim-tabs="key"> with buttons [data-nim-tab="name"] and panes [data-nim-pane="name"].
    // The chosen tab is remembered (the widget's HTML is replaced on every refresh) and charts in a pane are redrawn when it opens.
    (function () {
        var chosen = {};
        function show(box, name) {
            box.querySelectorAll('[data-nim-tab]').forEach(function (t) {
                var on = t.getAttribute('data-nim-tab') === name;
                t.classList.toggle('active', on); t.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            box.querySelectorAll('[data-nim-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-nim-pane') !== name; });
            box.querySelectorAll('[data-nim-chart]').forEach(function (c) { c.dispatchEvent(new CustomEvent('nim:chart-redraw')); });
        }
        function restore(root) {
            (root || document).querySelectorAll('[data-nim-tabs]').forEach(function (box) {
                var key = box.getAttribute('data-nim-tabs');
                if (chosen[key] && box.querySelector('[data-nim-tab="' + chosen[key] + '"]')) { show(box, chosen[key]); }
            });
        }
        document.addEventListener('click', function (e) {
            var t = e.target.closest ? e.target.closest('[data-nim-tab]') : null;
            var box = t ? t.closest('[data-nim-tabs]') : null;
            if (!box) { return; }
            var name = t.getAttribute('data-nim-tab');
            chosen[box.getAttribute('data-nim-tabs')] = name;
            show(box, name);
        });
        document.addEventListener('nim:widget-loaded', function (e) { restore(e.detail); });
    })();

    // Field hints: <button data-nim-hint aria-describedby="ID"> after a label, with its text in <span id="ID" hidden> (View::hint()).
    // The text shows in one small tooltip on hover or keyboard focus, and stays open when the icon is clicked or tapped (so touch
    // screens work); Escape, a click elsewhere or scrolling closes it. The tooltip stays while the pointer is on it.
    (function () {
        var tip = null, owner = null, pinned = false, timer = 0;
        function textOf(btn) { var t = document.getElementById(btn.getAttribute('aria-describedby') || ''); return t ? t.textContent : ''; }
        function close() {
            clearTimeout(timer);
            if (owner) { owner.setAttribute('aria-expanded', 'false'); }
            if (tip) { tip.hidden = true; }
            owner = null; pinned = false;
        }
        function place(btn) {
            var r = btn.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight, vw = document.documentElement.clientWidth, vh = window.innerHeight;
            var top = r.bottom + 8;
            if (top + h > vh - 8 && r.top - h - 8 > 8) { top = r.top - h - 8; }
            tip.style.top = Math.max(8, top) + 'px';
            tip.style.left = Math.max(8, Math.min(r.left + r.width / 2 - w / 2, vw - w - 8)) + 'px';
        }
        function open(btn, keep) {
            if (!tip) {
                tip = document.createElement('div');
                tip.className = 'nim-hint-tip';
                tip.setAttribute('role', 'tooltip');
                tip.hidden = true;
                tip.addEventListener('mouseenter', function () { clearTimeout(timer); });
                tip.addEventListener('mouseleave', function () { if (!pinned) { close(); } });
                document.body.appendChild(tip);
            }
            if (owner && owner !== btn) { owner.setAttribute('aria-expanded', 'false'); }
            owner = btn; pinned = !!keep;
            tip.textContent = textOf(btn);
            tip.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            place(btn);
        }
        function later(btn) { clearTimeout(timer); timer = setTimeout(function () { open(btn, false); }, 120); }
        function soon() { clearTimeout(timer); if (!pinned) { timer = setTimeout(close, 160); } }
        function hintOf(e) { return e.target.closest ? e.target.closest('[data-nim-hint]') : null; }
        document.addEventListener('mouseover', function (e) { var b = hintOf(e); if (b && window.matchMedia('(hover: hover)').matches) { later(b); } });
        document.addEventListener('mouseout', function (e) { var b = hintOf(e); if (b && !b.contains(e.relatedTarget) && !(tip && tip.contains(e.relatedTarget))) { soon(); } });
        document.addEventListener('focusin', function (e) { var b = hintOf(e); if (b) { open(b, false); } else if (!pinned) { close(); } });
        document.addEventListener('focusout', function (e) { if (hintOf(e) && !pinned) { soon(); } });
        document.addEventListener('click', function (e) {
            var b = hintOf(e);
            if (b) { e.preventDefault(); if (owner === b && pinned) { close(); } else { open(b, true); } return; }
            if (tip && !tip.hidden && !tip.contains(e.target)) { close(); }
        });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && owner) { var b = owner; close(); if (b.focus) { b.focus({ preventScroll: true }); } } });
        window.addEventListener('scroll', function () { if (owner) { if (pinned) { place(owner); } else { close(); } } }, true);
        window.addEventListener('resize', function () { if (owner) { place(owner); } });
    })();

    // Hover cards: anything with data-popover-url (a dashboard tile, the server name in the top bar) shows the
    // HTML that address returns in a small card while the pointer rests on it; a click or Enter does the same for
    // touch and keyboard. The card stays while the pointer is on it (it can hold buttons) and closes on Escape.
    var hover = { card: null, owner: null, openTimer: 0, closeTimer: 0 };
    function hoverClose() {
        clearTimeout(hover.openTimer); clearTimeout(hover.closeTimer);
        if (hover.card) { hover.card.remove(); }
        hover.card = hover.owner = null;
    }
    function hoverOpen(owner) {
        if (hover.owner === owner) { return; }
        hoverClose();
        var box = document.createElement('div');
        box.className = 'nim-hovercard';
        box.setAttribute('role', 'dialog');
        box.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Loading…';
        var r = owner.getBoundingClientRect();
        box.style.top = (window.scrollY + r.bottom + 6) + 'px';
        box.style.left = Math.max(8, Math.min(window.scrollX + r.left, window.scrollX + document.documentElement.clientWidth - 376)) + 'px';
        document.body.appendChild(box);
        hover.card = box; hover.owner = owner;
        box.addEventListener('mouseenter', function () { clearTimeout(hover.closeTimer); });
        box.addEventListener('mouseleave', function () { hover.closeTimer = setTimeout(function () { if (!box.contains(document.activeElement)) { hoverClose(); } }, 250); });
        NimVor.fetchJson(owner.getAttribute('data-popover-url'))
            .then(function (res) { if (hover.card === box) { box.innerHTML = res.html; NimVor.applyWidths(box); } })
            .catch(function (err) { if (hover.card === box) { box.textContent = err.message; } });
    }
    document.addEventListener('mouseover', function (e) {
        var owner = e.target.closest ? e.target.closest('[data-popover-url]') : null;
        if (!owner || !window.matchMedia('(hover: hover)').matches) { return; }
        clearTimeout(hover.closeTimer);
        if (hover.owner === owner) { return; }
        clearTimeout(hover.openTimer);
        hover.openTimer = setTimeout(function () { hoverOpen(owner); }, 250);
    });
    document.addEventListener('mouseout', function (e) {
        var owner = e.target.closest ? e.target.closest('[data-popover-url]') : null;
        if (!owner || owner.contains(e.relatedTarget)) { return; }
        clearTimeout(hover.openTimer);
        if (hover.owner === owner && !(hover.card && hover.card.contains(e.relatedTarget))) { hover.closeTimer = setTimeout(function () { if (!(hover.card && hover.card.contains(document.activeElement))) { hoverClose(); } }, 250); }
    });
    document.addEventListener('click', function (e) {
        var owner = e.target.closest ? e.target.closest('[data-popover-url]') : null;
        // The buttons and links inside a tile (stop, restart, settings) do their own thing.
        if (owner && e.target.closest('a, button') && owner.contains(e.target.closest('a, button'))) { return; }
        if (owner && owner.hasAttribute('data-nim-site-modal')) { hoverClose(); return; }
        if (owner) { if (hover.owner === owner) { hoverClose(); } else { hoverOpen(owner); } return; }
        if (hover.card && !hover.card.contains(e.target)) { hoverClose(); }
    });
    // A window that opens (restart the server, the change log) closes the card it was opened from: the card would
    // otherwise stay on top of the window and take its clicks.
    document.addEventListener('show.bs.modal', function () { hoverClose(); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { hoverClose(); }
        if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('[data-popover-url]')) { e.preventDefault(); hoverOpen(e.target); }
    });

    // Data tables: <div data-nim-dt data-page-size="10"> with a search box
    // [data-nim-dt-search], filter buttons [data-nim-dt-seg] (data-key,
    // data-value; rows carry data-dt-KEY), selects [data-nim-dt-select=KEY],
    // rows tr[data-nim-row], an empty row [data-nim-dt-empty] and a pager
    // [data-nim-dt-pager]. Everything stays in the page (no requests).
    function DataTable(box) {
        var self = this;
        this.box = box;
        this.rows = Array.prototype.slice.call(box.querySelectorAll('tr[data-nim-row]'));
        this.page = 1;
        this.key = 'nim-dt-size:' + window.location.pathname + ':' + (box.id || '');
        this.size = parseInt(box.getAttribute('data-page-size') || '10', 10);
        try { var saved = parseInt(localStorage.getItem(this.key) || '', 10); if (saved > 0) { this.size = saved; } } catch (err) { /* no storage */ }
        this.filters = {};
        box.querySelectorAll('[data-nim-dt-seg].active').forEach(function (b) { self.filters[b.getAttribute('data-key')] = b.getAttribute('data-value'); });
        box.querySelectorAll('[data-nim-dt-select]').forEach(function (sel) { self.filters[sel.getAttribute('data-nim-dt-select')] = sel.value; });
        box.addEventListener('input', function (e) { if (e.target.matches('[data-nim-dt-search]')) { self.page = 1; self.render(); } });
        box.addEventListener('change', function (e) {
            if (e.target.matches('[data-nim-dt-select]')) { self.filters[e.target.getAttribute('data-nim-dt-select')] = e.target.value; self.page = 1; self.render(); }
            if (e.target.matches('[data-nim-dt-size]')) {
                self.size = parseInt(e.target.value, 10); self.page = 1;
                try { localStorage.setItem(self.key, String(self.size)); } catch (err) { /* no storage */ }
                self.render();
            }
            if (e.target.matches('[data-nim-dt-goto]')) { self.page = parseInt(e.target.value, 10) || 1; self.render(); }
        });
        box.addEventListener('click', function (e) {
            var seg = e.target.closest('[data-nim-dt-seg]');
            if (seg) {
                seg.parentNode.querySelectorAll('[data-nim-dt-seg]').forEach(function (b) { b.classList.toggle('active', b === seg); b.setAttribute('aria-pressed', b === seg ? 'true' : 'false'); });
                self.filters[seg.getAttribute('data-key')] = seg.getAttribute('data-value');
                self.page = 1; self.render();
            }
            var pg = e.target.closest('[data-nim-dt-page]');
            if (pg) { self.page = parseInt(pg.getAttribute('data-nim-dt-page'), 10); self.render(); }
        });
        this.render();
    }
    DataTable.prototype.render = function () {
        var self = this;
        var search = this.box.querySelector('[data-nim-dt-search]') || (this.box.id ? document.querySelector('[data-nim-dt-search-for~="#' + this.box.id + '"]') : null);
        var words = search ? search.value.toLowerCase().trim().split(/\s+/).filter(Boolean) : [];
        var match = this.rows.filter(function (tr) {
            var hay = (tr.getAttribute('data-search') || tr.textContent).toLowerCase();
            if (!words.every(function (w) { return hay.indexOf(w) >= 0; })) { return false; }
            return Object.keys(self.filters).every(function (k) {
                var v = self.filters[k];
                return v === '' || v === undefined || (' ' + (tr.getAttribute('data-dt-' + k) || '') + ' ').indexOf(' ' + v + ' ') >= 0;
            });
        });
        var pages = Math.max(1, Math.ceil(match.length / this.size));
        this.page = Math.min(Math.max(1, this.page), pages);
        var from = (this.page - 1) * this.size, to = from + this.size;
        this.rows.forEach(function (tr) { tr.classList.add('d-none'); });
        match.forEach(function (tr, i) { tr.classList.toggle('d-none', i < from || i >= to); });
        var empty = this.box.querySelector('[data-nim-dt-empty]');
        if (empty) { empty.classList.toggle('d-none', match.length > 0); }
        var pager = this.box.querySelector('[data-nim-dt-pager]');
        if (!pager) { return; }
        pager.textContent = '';
        var el = function (tag, cls, text) { var x = document.createElement(tag); if (cls) { x.className = cls; } if (text !== undefined) { x.textContent = text; } return x; };
        var btn = function (label, page, disabled, active, aria) {
            var b = el('button', 'btn btn-sm btn-outline-secondary' + (active ? ' active' : ''), label);
            b.type = 'button'; b.disabled = disabled;
            b.setAttribute('data-nim-dt-page', String(page));
            if (aria) { b.setAttribute('aria-label', aria); }
            if (active) { b.setAttribute('aria-current', 'page'); }
            return b;
        };
        pager.appendChild(btn('\u2039', this.page - 1, this.page === 1, false, 'Previous page'));
        var start = Math.max(1, Math.min(this.page - 2, pages - 4)), end = Math.min(pages, start + 4);
        for (var p = start; p <= end; p++) { pager.appendChild(btn(String(p), p, false, p === this.page, 'Page ' + p)); }
        pager.appendChild(btn('\u203a', this.page + 1, this.page === pages, false, 'Next page'));
        var sel = el('select', 'form-select form-select-sm');
        sel.setAttribute('data-nim-dt-size', ''); sel.setAttribute('aria-label', 'Rows per page');
        [10, 20, 50, 100].forEach(function (n) { var o = el('option', '', n + ' / page'); o.value = String(n); o.selected = n === self.size; sel.appendChild(o); });
        pager.appendChild(sel);
        var gl = el('label', 'd-inline-flex align-items-center gap-1', 'Goto');
        var gi = el('input', 'form-control form-control-sm');
        gi.type = 'number'; gi.min = '1'; gi.max = String(pages); gi.value = String(this.page);
        gi.setAttribute('data-nim-dt-goto', '');
        gl.appendChild(gi);
        pager.appendChild(gl);
        pager.appendChild(el('span', 'nim-pager-total', 'Total ' + match.length));
    };
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-nim-dt]').forEach(function (box) { box.nimTable = new DataTable(box); });
    });
    // A search box outside the tables it filters: data-nim-dt-search-for="#a #b".
    document.addEventListener('input', function (e) {
        var ids = e.target.getAttribute && e.target.getAttribute('data-nim-dt-search-for');
        if (!ids) { return; }
        ids.split(/\s+/).forEach(function (id) {
            var box = id && document.querySelector(id);
            if (box && box.nimTable) { box.nimTable.page = 1; box.nimTable.render(); }
        });
    });

    // "Generate" fills a password field (and its confirmation) with a
    // strong random password and shows it so it can be copied.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-nim-genpass]');
        if (!btn) { return; }
        var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_.!@#%';
        var bytes = new Uint32Array(20);
        window.crypto.getRandomValues(bytes);
        var pw = '';
        bytes.forEach(function (b) { pw += chars[b % chars.length]; });
        [btn.getAttribute('data-nim-genpass'), btn.getAttribute('data-nim-genpass-confirm')].forEach(function (sel) {
            var el = sel && document.querySelector(sel);
            if (el) { el.value = pw; el.type = 'text'; }
        });
        NimVor.toast('A strong password was generated. Copy it before creating the account.', 'success');
    });

    // SQL import: upload the chosen file in chunks into the website's tmp/
    // folder (through the file manager's upload), then start the import;
    // or import a file already in the website.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches('[data-nim-sql-import]') || form.dataset.nimReady === '1') { return; }
        e.preventDefault();
        var err = form.querySelector('[data-nim-import-error]');
        var fail = function (msg) { err.textContent = msg; err.classList.remove('d-none'); btn.disabled = false; };
        var btn = form.querySelector('button[type=submit]');
        var input = form.querySelector('[data-nim-import-file]');
        var file = input && input.files && input.files[0];
        var existing = form.querySelector('[name=existing]').value.trim();
        err.classList.add('d-none');
        btn.disabled = true;
        var go = function (path, uploaded) {
            form.querySelector('[name=path]').value = path;
            form.querySelector('[name=uploaded]').value = uploaded ? '1' : '0';
            form.dataset.nimReady = '1';
            form.submit();
        };
        if (!file) {
            if (!/\.sql(\.gz)?$/.test(existing)) { return fail('Choose a .sql or .sql.gz file.'); }
            return go(existing, false);
        }
        var ext = /\.sql\.gz$/i.test(file.name) ? '.sql.gz' : (/\.sql$/i.test(file.name) ? '.sql' : '');
        if (!ext) { return fail('Choose a .sql or .sql.gz file.'); }
        var rand = '';
        var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        var bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        bytes.forEach(function (b) { rand += chars[b % chars.length]; });
        var path = 'tmp/nimvor-import-' + rand + ext;
        var CHUNK = 1024 * 1024;
        var bar = form.querySelector('[data-nim-import-progress]');
        bar.classList.remove('d-none');
        var fill = bar.querySelector('.progress-bar');
        var url = form.getAttribute('data-upload-url');
        (function chunk(offset) {
            var fd = new FormData();
            fd.append('chunk', file.slice(offset, offset + CHUNK), 'chunk');
            fd.append('path', path);
            fd.append('offset', String(offset));
            fd.append('final', offset + CHUNK >= file.size ? '1' : '0');
            fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': NimVor.csrfToken(), 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res.success) { throw new Error((res.error && res.error.message) || 'Upload failed'); }
                    var done = Math.min(file.size, offset + CHUNK);
                    fill.style.width = (file.size ? Math.round(done / file.size * 100) : 100) + '%';
                    if (offset + CHUNK < file.size) { chunk(offset + CHUNK); } else { go(path, true); }
                })
                .catch(function (x) { fail(x.message); });
        })(0);
    });

    // Forms in the page submit in the background: the server answers a
    // form action with {redirect} (see AjaxForms), the page loads that
    // address and swaps in the new content, keeping the scroll position and
    // showing the result as a notification. Validation, CSRF and
    // authorization are the server's, exactly as for a normal submit.
    // Applies to forms in the page and its header actions. Left alone:
    // forms with a target, data-nim-noajax (on the form or a parent), GET
    // forms, and pages that load their own scripts
    // (<body data-nim-ajax="off">). Anything unexpected falls back to a
    // normal page load.
    // The form's address. Not form.action: a field named "action" (such as
    // a firewall rule's Allow/Deny) shadows that property, and the form
    // would be sent to "[object HTMLInputElement]".
    function formUrl(form) {
        return new URL(form.getAttribute('action') || window.location.href, window.location.href).href;
    }

    function ajaxEligible(form) {
        if (!window.fetch || !window.DOMParser || !window.history.pushState) { return false; }
        if (document.body.getAttribute('data-nim-ajax') === 'off') { return false; }
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post' || form.hasAttribute('target')) { return false; }
        if (form.closest('[data-nim-noajax]') || !form.closest('.nim-content, .nim-topbar-actions')) { return false; }
        var action = new URL(formUrl(form));
        return action.origin === window.location.origin;
    }

    function sameAssets(doc) {
        var list = function (d) {
            return Array.prototype.map.call(d.querySelectorAll('script[src], link[rel="stylesheet"]'), function (el) {
                return el.getAttribute('src') || el.getAttribute('href');
            }).join('|');
        };
        return list(doc) === list(document);
    }

    // Replaces the page with a fetched document; false when it cannot be
    // swapped in place (different scripts), so the caller loads it fully.
    NimVor.swapPage = function (html, url, keepScroll) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var shell = doc.querySelector('.nim-shell');
        if (!shell || !sameAssets(doc) || doc.body.getAttribute('data-nim-ajax') === 'off') { return false; }
        var y = window.scrollY;
        // Windows of the old page go at once (a hide transition would finish
        // after the swap and undo the new page's window state). The shared
        // windows outside the page (confirmation, job log) close by themselves.
        var closed = false;
        document.querySelectorAll('.nim-shell .modal').forEach(function (m) {
            var inst = window.bootstrap && bootstrap.Modal.getInstance(m);
            if (inst) { inst.dispose(); closed = true; }
        });
        if (closed && !document.querySelector('.modal.show')) {
            document.querySelectorAll('.modal-backdrop').forEach(function (b) { b.remove(); });
            document.body.classList.remove('modal-open');
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
        }
        document.querySelector('.nim-shell').replaceWith(document.adoptNode(shell));
        document.body.className = doc.body.className;
        document.title = doc.title;
        var meta = doc.querySelector('meta[name="csrf-token"]');
        if (meta) { document.querySelector('meta[name="csrf-token"]').setAttribute('content', meta.getAttribute('content')); }
        if (url) {
            var next = new URL(url, window.location.href);
            // A history step, as a normal form post makes one.
            window.history.pushState({ nim: 1 }, '', next.href);
        }
        // Page behaviours run again for the new content.
        document.dispatchEvent(new Event('DOMContentLoaded'));
        if (keepScroll && !window.location.hash) { window.scrollTo(0, y); }
        // The result (flash message) as a notification when it is not in view.
        var alert = document.querySelector('.nim-content > .alert');
        if (alert) {
            var r = alert.getBoundingClientRect();
            if (r.bottom < 0 || r.top > window.innerHeight) {
                var variant = alert.classList.contains('alert-success') ? 'success' : (alert.classList.contains('alert-danger') ? 'danger' : 'secondary');
                NimVor.toast(alert.textContent.replace(/\s+/g, ' ').trim(), variant);
            }
        }
        return true;
    };

    function loadInto(url, keepScroll) {
        return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } }).then(function (res) {
            var final = res.url || url;
            if (new URL(final).pathname === '/login') { window.location.href = final; return; }
            return res.text().then(function (html) {
                // fetch drops the #section of the address; keep the requested one.
                var hash = new URL(url, window.location.href).hash;
                if (!NimVor.swapPage(html, final.split('#')[0] + hash, keepScroll)) { window.location.href = url; }
            });
        });
    }

    function download(res) {
        var cd = res.headers.get('Content-Disposition') || '';
        var m = cd.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i);
        return res.blob().then(function (blob) {
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = m ? decodeURIComponent(m[1]) : 'download';
            document.body.appendChild(a);
            a.click();
            setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
        });
    }

    function restore(form) {
        form.removeAttribute('aria-busy');
        delete form.dataset.nimConfirmed;
        form.querySelectorAll('button[type="submit"], button:not([type])').forEach(function (b) {
            b.disabled = false;
            var spin = b.querySelector('.spinner-border');
            if (spin) { spin.classList.add('d-none'); }
        });
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || !ajaxEligible(form)) { return; }
        // The pressed button may send elsewhere (formaction) or open a window.
        var pressed = e.submitter && e.submitter.form === form ? e.submitter : null;
        if (pressed && (pressed.hasAttribute('formtarget') || (pressed.getAttribute('formmethod') || 'post').toLowerCase() !== 'post')) { return; }
        var actionUrl = pressed && pressed.hasAttribute('formaction') ? pressed.formAction : formUrl(form);
        if (new URL(actionUrl, window.location.href).origin !== window.location.origin) { return; }
        if (form.getAttribute('aria-busy') === 'true') { e.preventDefault(); return; }
        e.preventDefault();
        var data = new FormData(form);
        var sub = e.submitter;
        if (sub && sub.name && !data.has(sub.name)) { data.append(sub.name, sub.value || ''); }
        form.setAttribute('aria-busy', 'true');
        // Loading state: the pressed button (or the form's first) spins.
        var btn = (sub && sub.form === form ? sub : null) || form.querySelector('button[type="submit"], button:not([type])');
        if (btn) {
            btn.disabled = true;
            var spin = btn.querySelector('.spinner-border');
            if (spin) { spin.classList.remove('d-none'); }
        }
        fetch(actionUrl, {
            method: 'POST', body: data, credentials: 'same-origin',
            headers: { 'X-NimVor-Ajax': '1', 'Accept': 'text/html' }, // as a normal form post
        }).then(function (res) {
            var type = res.headers.get('Content-Type') || '';
            if (type.indexOf('application/json') === 0) {
                return res.json().then(function (body) {
                    if (body && body.redirect) {
                        var to = new URL(body.redirect, window.location.href);
                        if (to.origin !== window.location.origin || to.pathname === '/login') { window.location.href = to.href; return; }
                        // An action on a tabbed page comes back to the tab it was on.
                        var tab = window.location.hash.length > 1 && document.getElementById(window.location.hash.slice(1));
                        if (to.pathname === window.location.pathname && !to.hash && tab && tab.classList.contains('tab-pane')) { to.hash = window.location.hash; }
                        return loadInto(to.href, true);
                    }
                    restore(form);
                    NimVor.toast((body && body.error && body.error.message) || (body && body.message) || (res.ok ? 'Done.' : 'The request failed.'), res.ok ? 'success' : 'danger');
                });
            }
            if (type.indexOf('text/html') === 0) {
                // A page rendered for the form (e.g. an error page).
                return res.text().then(function (html) {
                    if (!NimVor.swapPage(html, null, false)) { document.open(); document.write(html); document.close(); }
                });
            }
            restore(form);
            if (res.ok) { return download(res); }
            NimVor.toast('The request failed (HTTP ' + res.status + ').', 'danger');
        }).catch(function () {
            restore(form);
            // A web server switch stops the server that serves this page for a moment: that is not a failure. Wait until the panel
            // answers again and show the page.
            if (form.hasAttribute('data-nim-reconnect')) { NimVor.reconnect(form.getAttribute('data-nim-reconnect')); return; }
            NimVor.toast('The panel could not be reached. Check the connection and try again.', 'danger');
        });
    });

    // Tabs, filters, pagination and Refresh inside <data-nim-nav> swap the page in place; the address changes, so
    // Back, reload and bookmarks keep the tab, search and page number.
    function navTo(url) {
        var shell = document.querySelector('.nim-content');
        if (shell) { shell.setAttribute('aria-busy', 'true'); }
        loadInto(url, true).catch(function () { window.location.href = url; });
    }
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        var link = e.target.closest('[data-nim-nav] a[href], a[data-nim-nav-link], a.nim-stat[href], a[data-nim-refresh]');
        if (!link || !window.history.pushState || link.target) { return; }
        e.preventDefault();
        navTo(link.hasAttribute('data-nim-refresh') ? window.location.href : link.href);
    });
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches('[data-nim-nav-form]') || !window.history.pushState) { return; }
        e.preventDefault();
        var url = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        url.search = new URLSearchParams(new FormData(form)).toString();
        navTo(url.href);
    });

    // Image picker: images on this server and on the registry, chosen without leaving the form.
    function pickerRuntime(box) {
        var field = document.getElementById(box.getAttribute('data-runtime-field') || '');
        return field && field.value ? field.value : box.getAttribute('data-runtime');
    }
    function pickerRow(list, ref, note, buttons) {
        var li = document.createElement('li'), text = document.createElement('div'), name = document.createElement('div'), sub = document.createElement('div');
        li.className = 'list-group-item d-flex gap-2 align-items-center';
        text.className = 'flex-grow-1 min-w-0';
        name.className = 'font-monospace small text-truncate';
        name.textContent = ref;
        sub.className = 'small nim-muted text-truncate';
        sub.textContent = note;
        text.appendChild(name);
        text.appendChild(sub);
        li.appendChild(text);
        buttons.forEach(function (b) {
            var el = document.createElement('button');
            el.type = 'button';
            el.className = 'btn btn-sm ' + b[1];
            el.textContent = b[0];
            el.setAttribute(b[2], ref);
            li.appendChild(el);
        });
        list.appendChild(li);
    }
    function pickerLoad(box) {
        var state = box.querySelector('[data-picker-state]'), local = box.querySelector('[data-picker-local]'), found = box.querySelector('[data-picker-results]');
        var term = box.querySelector('[data-picker-term]').value.trim();
        state.textContent = 'Looking…';
        fetch(box.getAttribute('data-lookup') + '?runtime=' + encodeURIComponent(pickerRuntime(box)) + '&q=' + encodeURIComponent(term), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (r.status === 401) { window.location.reload(); } return r.json(); })
            .then(function (d) {
                local.textContent = '';
                found.textContent = '';
                if (!d.success) { state.textContent = d.error && d.error.message || 'The images could not be read.'; return; }
                state.textContent = '';
                d.local.forEach(function (i) { pickerRow(local, i.ref, i.size_mb + ' MB · downloaded', [['Use', 'btn-primary', 'data-picker-use']]); });
                if (!d.local.length) { local.innerHTML = '<li class="list-group-item small nim-muted">No downloaded image matches.</li>'; }
                d.results.forEach(function (i) { pickerRow(found, i.name, (i.official ? 'official · ' : '') + i.stars + ' stars · ' + i.description, [['Download', 'btn-outline-primary', 'data-picker-pull'], ['Use', 'btn-outline-secondary', 'data-picker-use']]); });
                if (term && !d.results.length) { found.innerHTML = '<li class="list-group-item small nim-muted">The registry has nothing under that word.</li>'; }
            })
            .catch(function () { state.textContent = 'The images could not be read. Try again.'; });
    }
    function pickerPull(box, ref, button) {
        var state = box.querySelector('[data-picker-state]'), tag = box.querySelector('[data-picker-tag]').value.trim();
        if (tag && ref.lastIndexOf(':') <= ref.lastIndexOf('/')) { ref = ref + ':' + tag; }
        var fd = new FormData();
        fd.append('_token', NimVor.csrfToken());
        fd.append('picker', '1');
        fd.append('runtime', pickerRuntime(box));
        fd.append('image', ref);
        button.disabled = true;
        state.textContent = 'Downloading ' + ref + '…';
        var fail = function (message) { button.disabled = false; state.textContent = message || 'The download failed.'; };
        fetch(box.getAttribute('data-pull'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-Token': NimVor.csrfToken() } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { fail(d.error && d.error.message); return; }
                (function poll() {
                    fetch('/jobs/' + encodeURIComponent(d.job_id), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                        .then(function (r) { return r.json(); })
                        .then(function (j) {
                            var status = j.job ? j.job.status : '';
                            if (status === 'succeeded') { button.disabled = false; pickerLoad(box); NimVor.toast(ref + ' was downloaded.', 'success'); return; }
                            if (!j.success || status === 'failed') { fail(j.job && j.job.error); return; }
                            var lines = (j.log || '').trim().split('\n');
                            state.textContent = 'Downloading ' + ref + '… ' + (lines[lines.length - 1] || '');
                            setTimeout(poll, 2000);
                        })
                        .catch(function () { fail(); });
                })();
            })
            .catch(function () { fail(); });
    }
    document.addEventListener('shown.bs.modal', function (e) {
        var box = e.target.querySelector('[data-nim-image-picker]');
        if (box) { pickerLoad(box); box.querySelector('[data-picker-term]').focus(); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.matches && e.target.matches('[data-picker-term]')) { e.preventDefault(); pickerLoad(e.target.closest('[data-nim-image-picker]')); }
    });
    document.addEventListener('click', function (e) {
        var box = e.target.closest('[data-nim-image-picker]');
        if (!box) { return; }
        if (e.target.closest('[data-picker-search]')) { pickerLoad(box); return; }
        var pull = e.target.closest('[data-picker-pull]');
        if (pull) { pickerPull(box, pull.getAttribute('data-picker-pull'), pull); return; }
        var use = e.target.closest('[data-picker-use]');
        if (use) {
            var ref = use.getAttribute('data-picker-use'), tag = box.querySelector('[data-picker-tag]').value.trim();
            if (tag && ref.lastIndexOf(':') <= ref.lastIndexOf('/')) { ref = ref + ':' + tag; }
            var input = document.getElementById(box.getAttribute('data-target'));
            if (input) { input.value = ref; input.dispatchEvent(new Event('input', { bubbles: true })); }
            bootstrap.Modal.getInstance(box.closest('.modal')).hide();
        }
    });

    // A tab that is filled when first opened: <div class="tab-pane" data-nim-fragment="/path">. The HTML is the panel's own.
    function loadFragment(box) {
        if (box.dataset.nimLoaded) { return; }
        box.dataset.nimLoaded = '1';
        box.setAttribute('aria-busy', 'true');
        fetch(box.getAttribute('data-nim-fragment'), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error()); })
            .then(function (html) { box.innerHTML = html; })
            .catch(function () { delete box.dataset.nimLoaded; box.textContent = 'This could not be loaded. Open the tab again to retry.'; })
            .finally(function () { box.removeAttribute('aria-busy'); });
    }
    document.addEventListener('shown.bs.tab', function (e) {
        var pane = document.querySelector(e.target.getAttribute('data-bs-target') || '#nim-none');
        if (pane && pane.hasAttribute('data-nim-fragment')) { loadFragment(pane); }
    });
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.tab-pane.active[data-nim-fragment], [data-nim-fragment]:not(.tab-pane)').forEach(loadFragment);
    });
    // Buttons that open another tab of the page (e.g. "View logs").
    document.addEventListener('click', function (e) {
        var go = e.target.closest('[data-nim-goto-tab]');
        if (!go || !window.bootstrap) { return; }
        var tab = document.querySelector('[data-bs-target="#' + go.getAttribute('data-nim-goto-tab') + '"]');
        if (tab) { bootstrap.Tab.getOrCreateInstance(tab).show(); }
    });

    // Containers dashboard: use per application and for the runtimes, filled in after the page is shown.
    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-nim-app-usage]');
        if (!root) { return; }
        var put = function (scope, sel, text) { var x = scope.querySelector(sel); if (x) { x.textContent = text; } };
        NimVor.fetchJson(root.getAttribute('data-nim-app-usage')).then(function (d) {
            ['cpu', 'memory', 'storage'].forEach(function (k) { put(root, '[data-usage="' + k + '"]', d[k]); });
            root.querySelectorAll('[data-app]').forEach(function (card) {
                var a = d.apps && d.apps[card.getAttribute('data-app')];
                if (a) { put(card, '[data-usage-cpu]', a.cpu); put(card, '[data-usage-memory]', a.memory); }
            });
            var line = root.querySelector('[data-usage-runtimes]');
            if (line) {
                line.replaceChildren();
                (d.runtimes.length ? d.runtimes : [{ name: 'No container runtime', version: '', reachable: false }]).forEach(function (r) {
                    var b = document.createElement('span');
                    b.className = 'badge me-2 ' + (r.reachable ? 'text-bg-success' : 'text-bg-danger');
                    b.textContent = r.name + (r.version ? ' ' + r.version : '') + (r.reachable ? ' · running' : ' · not answering');
                    line.appendChild(b);
                });
            }
        }).catch(function () {
            root.querySelectorAll('[data-usage]').forEach(function (x) { x.textContent = '—'; });
            put(root, '[data-usage-runtimes]', 'The use could not be read.');
        });
    });

    // Back and forward after background submits: load the address fully.
    window.addEventListener('popstate', function (e) {
        if (e.state && e.state.nim) { window.location.reload(); }
    });

    // Global search (Ctrl+K): filter the tools list; Enter opens the first.
    function paletteFilter(input) {
        var box = input.closest('[data-nim-palette]');
        var q = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        var shown = 0;
        box.querySelectorAll('[data-nim-palette-item]').forEach(function (a) {
            var text = a.getAttribute('data-search') || '';
            var ok = q.every(function (w) { return text.indexOf(w) !== -1; });
            a.classList.toggle('d-none', !ok);
            a.classList.remove('is-first');
            if (ok) { shown++; }
        });
        box.querySelectorAll('[data-nim-palette-group]').forEach(function (g) {
            var n = g.nextElementSibling, any = false;
            while (n && n.hasAttribute('data-nim-palette-item')) { if (!n.classList.contains('d-none')) { any = true; } n = n.nextElementSibling; }
            g.classList.toggle('d-none', !any);
        });
        var first = box.querySelector('[data-nim-palette-item]:not(.d-none)');
        if (first && q.length) { first.classList.add('is-first'); }
        box.querySelector('[data-nim-palette-empty]').classList.toggle('d-none', shown > 0);
    }
    document.addEventListener('input', function (e) {
        if (e.target.matches('[data-nim-palette-input]')) { paletteFilter(e.target); }
    });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
            var el = document.getElementById('nim-palette');
            if (el && window.bootstrap) { e.preventDefault(); bootstrap.Modal.getOrCreateInstance(el).show(); }
        }
        if (e.key === 'Enter' && e.target.matches('[data-nim-palette-input]')) {
            var first = e.target.closest('[data-nim-palette]').querySelector('[data-nim-palette-item]:not(.d-none)');
            if (first) { e.preventDefault(); window.location.href = first.href; }
        }
    });
    document.addEventListener('shown.bs.modal', function (e) {
        var input = e.target.querySelector && e.target.querySelector('[data-nim-palette-input]');
        if (input) { input.value = ''; paletteFilter(input); input.focus(); }
    });
    // Setup wizard: the profile's steps run one after another from here.
    // A step that starts a job returns its id; its log is shown and the step
    // is called again (after_job) when the job ends.
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('[data-nim-setup]');
        if (!form) { return; }
        var icons = { ok: 'bi-check-circle-fill text-success', skip: 'bi-check-circle text-success', fail: 'bi-x-circle-fill text-danger', running: 'bi-hourglass-split text-primary', '': 'bi-circle text-body-secondary' };
        var states = { ok: 'Done', skip: 'Already in place', fail: 'Failed', running: 'Running…', '': 'Not run' };
        function chosen() { var r = form.querySelector('input[name="profile"]:checked'); return r ? r.value : ''; }
        function showSteps() {
            form.querySelectorAll('[data-setup-steps]').forEach(function (ol) { ol.hidden = ol.getAttribute('data-setup-steps') !== chosen(); });
        }
        form.querySelectorAll('input[name="profile"]').forEach(function (r) { r.addEventListener('change', showSteps); });
        function setRow(row, status, detail) {
            row.setAttribute('data-status', status);
            row.querySelector('[data-step-icon]').className = 'bi mt-1 ' + (icons[status] || icons['']);
            row.querySelector('[data-step-state]').textContent = states[status] || status;
            if (detail !== undefined) { row.querySelector('[data-step-detail]').textContent = detail; }
        }
        function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
        // Follows a job's log in the step's row until it ends.
        function follow(row, jobId) {
            var log = row.querySelector('[data-step-log]');
            var btn = row.querySelector('[data-step-job]');
            btn.hidden = false;
            btn.onclick = function () { NimVor.showJob(jobId); };
            log.hidden = false;
            var offset = 0;
            function poll() {
                return NimVor.fetchJson('/jobs/' + jobId + '?offset=' + offset).then(function (res) {
                    if (res.log) {
                        log.textContent = (log.textContent + res.log).split('\n').slice(-12).join('\n');
                    }
                    offset = res.offset || offset;
                    if (res.done) { return; }
                    return sleep(2000).then(poll);
                }, function () { return sleep(4000).then(poll); });
            }
            return poll();
        }
        function runStep(params, row, afterJob, round) {
            var body = Object.assign({}, params, { step: row.getAttribute('data-step'), after_job: afterJob || '', round: round });
            return NimVor.fetchJson(form.getAttribute('data-step-url'), { method: 'POST', body: JSON.stringify(body) }).then(function (res) {
                var st = res.step;
                if (st.status === 'running') {
                    setRow(row, 'running', st.detail);
                    return follow(row, st.job_id).then(function () { return runStep(params, row, st.job_id, round + 1); });
                }
                setRow(row, st.status, st.detail);
                return st.status;
            });
        }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (form.getAttribute('data-running')) { return; }
            var params = {
                profile: chosen(),
                hostname: form.querySelector('[name="hostname"]').value.trim(),
                php: Array.prototype.map.call(form.querySelectorAll('input[name="php"]:checked'), function (c) { return c.value; }),
                third_party_repos: form.querySelector('[name="third_party_repos"]').checked
            };
            var summary = form.querySelector('[data-setup-summary]');
            if (params.php.length === 0) { summary.textContent = 'Choose at least one PHP version.'; return; }
            var rows = Array.prototype.slice.call(form.querySelectorAll('[data-setup-steps="' + params.profile + '"] [data-step]'));
            var run = form.querySelector('[data-setup-run]');
            form.setAttribute('data-running', '1');
            run.disabled = true;
            run.querySelector('.spinner-border').classList.remove('d-none');
            form.querySelectorAll('input').forEach(function (i) { i.disabled = true; });
            rows.forEach(function (r) {
                setRow(r, '', '');
                r.querySelector('[data-step-log]').hidden = true;
                r.querySelector('[data-step-log]').textContent = '';
                r.querySelector('[data-step-job]').hidden = true;
            });
            var failed = 0;
            var stopped = '';
            var chain = Promise.resolve();
            rows.forEach(function (row, i) {
                chain = chain.then(function () {
                    if (stopped) { return; }
                    summary.textContent = 'Step ' + (i + 1) + ' of ' + rows.length + ': ' + row.querySelector('.fw-medium').textContent + '…';
                    setRow(row, 'running', '');
                    return runStep(params, row, '', 0).then(function (st) {
                        if (st === 'fail') { failed++; }
                    }, function (err) {
                        failed++;
                        setRow(row, 'fail', err.message);
                        // Refused (permissions, invalid options): stop here.
                        if (err.details && !err.details.code) { stopped = err.message; }
                    });
                });
            });
            chain.then(function () {
                run.querySelector('.spinner-border').classList.add('d-none');
                form.removeAttribute('data-running');
                summary.textContent = stopped !== '' ? 'Stopped: ' + stopped
                    : (failed === 0 ? 'The setup finished: every step is done or was already in place.' : 'The setup finished; ' + failed + ' step(s) failed. Fix the cause (see each step) and run it again: finished steps are skipped.');
                form.querySelector('[data-setup-reload]').hidden = false;
            });
        });
    });
    // Tweak Settings: search every tab at once, or only the changed settings.
    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-nim-tweak]');
        if (!root) { return; }
        var search = root.querySelector('[data-nim-tweak-search]');
        var changedOnly = root.querySelector('[data-nim-tweak-changed]');
        var count = root.querySelector('[data-nim-tweak-count]');
        function apply() {
            var words = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
            var filtering = words.length > 0 || changedOnly.checked;
            root.classList.toggle('nim-tweak-filtering', filtering);
            var total = 0;
            root.querySelectorAll('[data-nim-tweak-pane]').forEach(function (pane) {
                var n = 0;
                pane.querySelectorAll('[data-setting]').forEach(function (row) {
                    var hay = row.getAttribute('data-search');
                    var ok = words.every(function (w) { return hay.indexOf(w) !== -1; }) && (!changedOnly.checked || row.getAttribute('data-changed') === '1');
                    row.classList.toggle('d-none', !ok);
                    if (ok) { n++; }
                });
                pane.classList.toggle('nim-tweak-nomatch', n === 0);
                var tab = root.querySelector('[data-bs-target="#' + pane.id + '"] [data-nim-tweak-tabcount]');
                if (tab) { tab.textContent = n; }
                total += n;
            });
            root.querySelector('[data-nim-tweak-empty]').classList.toggle('d-none', !filtering || total > 0);
            count.textContent = filtering ? total + ' setting(s) match' : '';
        }
        search.addEventListener('input', apply);
        changedOnly.addEventListener('change', apply);
    });
    // Dashboard widgets: each is loaded on its own after the page (so a slow measurement never holds the
    // page back), refreshed at its own pace while the tab is visible, and refreshed on request.
    document.addEventListener('DOMContentLoaded', function () {
        var hosts = document.querySelectorAll('[data-widget-host]');
        if (!hosts.length) { return; }
        function load(host, quiet) {
            var url = host.getAttribute('data-widget-url');
            if (!url || host.getAttribute('data-busy') === '1') { return Promise.resolve(); }
            host.setAttribute('data-busy', '1');
            var btn = host.querySelector('[data-widget-refresh]');
            if (btn) { btn.disabled = true; }
            return NimVor.fetchJson(url).then(function (res) {
                host.innerHTML = res.html;
                // Widgets with charts draw them once their markup is in the page (assets/js/charts.js).
                document.dispatchEvent(new CustomEvent('nim:widget-loaded', { detail: host }));
            }).catch(function () {
                if (!quiet) {
                    var card = host.querySelector('[data-widget]');
                    if (card) { card.setAttribute('data-state', 'error'); }
                    var body = host.querySelector('.card-body');
                    if (body) { body.textContent = 'This widget could not be loaded. Use the refresh button to try again.'; }
                    var b2 = host.querySelector('[data-widget-refresh]');
                    if (b2) { b2.disabled = false; }
                }
            }).then(function () { host.removeAttribute('data-busy'); });
        }
        // The first loads go through a small queue: the widgets on screen first, and at most four at a time, so the
        // server (a handful of PHP workers) is never asked for twenty-odd things at once and the visible cards fill
        // in quickly. Every widget still loads.
        var queue = [], running = 0, MAX_AT_ONCE = 4;
        function pump() {
            while (running < MAX_AT_ONCE && queue.length) {
                running++;
                load(queue.shift(), false).then(function () { running--; pump(); });
            }
        }
        // A widget far below the screen is not refreshed in the background: it is refreshed when it comes near.
        function nearScreen(host) {
            var r = host.getBoundingClientRect();
            return r.bottom > -400 && r.top < (window.innerHeight || 800) + 400;
        }
        var lazy = [];
        hosts.forEach(function (host) {
            if (host.hasAttribute('data-widget-lazy')) { lazy.push(host); }
            var every = parseInt(host.getAttribute('data-refresh') || '0', 10);
            if (every > 0) {
                // Never faster than every ten seconds, and not while the tab is in the background or the widget is far off screen.
                setInterval(function () { if (!document.hidden && !document.querySelector('[data-widgets].is-arranging') && nearScreen(host)) { load(host, true); } }, Math.max(10, every) * 1000);
            }
        });
        lazy.sort(function (a, b) { return (nearScreen(b) ? 1 : 0) - (nearScreen(a) ? 1 : 0); });
        queue = lazy;
        pump();
        document.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-widget-refresh]') : null;
            if (!b) { return; }
            var host = b.closest('[data-widget-host]');
            if (host) { e.preventDefault(); load(host, false); }
        });
    });

    // Arrange the dashboard: drag a widget to move it, drag its right edge (or use the arrow keys on that
    // edge) to change its width. Widths snap to the sizes the grid offers; every change is saved at once.
    document.addEventListener('DOMContentLoaded', function () {
        var grid = document.querySelector('[data-widgets][data-arrange-url]');
        if (!grid) { return; }
        var bar = document.querySelector('[data-arrange-bar]');
        var SIZES = ['sm', 'md', 'half', 'lg', 'full'];
        var dragging = null;
        function hosts() { return Array.prototype.slice.call(grid.querySelectorAll('[data-widget-host]')); }
        function sizeOf(host) { return host.getAttribute('data-size') || 'md'; }
        function setSize(host, size) {
            SIZES.forEach(function (z) { host.classList.remove('nim-span-' + z); });
            host.classList.add('nim-span-' + size);
            host.setAttribute('data-size', size);
            host.querySelectorAll('[data-size-set]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-size-set') === size ? 'true' : 'false'); });
        }
        function save() {
            var order = [], sizes = {};
            hosts().forEach(function (h) { var id = h.getAttribute('data-widget-host'); order.push(id); sizes[id] = sizeOf(h); });
            NimVor.fetchJson(grid.getAttribute('data-arrange-url'), { method: 'POST', body: JSON.stringify({ order: order, sizes: sizes }) })
                .then(function () { NimVor.toast('Dashboard layout saved.', 'success'); })
                .catch(function () { NimVor.toast('The layout could not be saved. Try again.', 'danger'); });
        }
        function addHandle(host) {
            var h = document.createElement('button');
            h.type = 'button';
            h.className = 'nim-resize-handle';
            h.setAttribute('data-resize-handle', '');
            h.setAttribute('aria-label', 'Width of ' + (host.getAttribute('data-title') || 'widget') + ': use the left and right arrow keys');
            h.title = 'Drag to change the width';
            h.setAttribute('data-arrange-ui', '');
            host.appendChild(h);
            // Width buttons as well: an edge cannot be dragged further than the screen, and they work by touch.
            var g = document.createElement('div');
            g.className = 'nim-size-picker';
            g.setAttribute('data-arrange-ui', '');
            g.setAttribute('role', 'group');
            g.setAttribute('aria-label', 'Width of ' + (host.getAttribute('data-title') || 'widget'));
            [['sm', 'S', 'Small'], ['md', 'M', 'Medium'], ['half', 'H', 'Half'], ['lg', 'L', 'Large'], ['full', 'Full', 'Full width']].forEach(function (z) {
                var b = document.createElement('button');
                b.type = 'button';
                b.textContent = z[1];
                b.title = z[2];
                b.setAttribute('data-size-set', z[0]);
                b.setAttribute('aria-pressed', sizeOf(host) === z[0] ? 'true' : 'false');
                g.appendChild(b);
            });
            host.appendChild(g);
        }
        function arrange(on) {
            grid.classList.toggle('is-arranging', on);
            if (bar) { bar.classList.toggle('d-none', !on); }
            document.querySelectorAll('[data-arrange-toggle][aria-pressed]').forEach(function (b) { b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
            hosts().forEach(function (host) {
                host.draggable = on;
                if (on) { host.tabIndex = 0; addHandle(host); }
                else {
                    host.removeAttribute('tabindex');
                    host.querySelectorAll(':scope > [data-arrange-ui]').forEach(function (n) { n.remove(); });
                }
            });
        }
        document.addEventListener('click', function (e) {
            if (!e.target.closest) { return; }
            if (e.target.closest('[data-arrange-toggle]')) { arrange(!grid.classList.contains('is-arranging')); return; }
            var pick = e.target.closest('[data-size-set]');
            if (pick && grid.contains(pick)) {
                var host = pick.closest('[data-widget-host]');
                if (host && sizeOf(host) !== pick.getAttribute('data-size-set')) { setSize(host, pick.getAttribute('data-size-set')); save(); }
            }
        });

        // Moving: the dragged widget follows the pointer through the grid, the order is saved when it is dropped.
        grid.addEventListener('dragstart', function (e) {
            var host = e.target.closest ? e.target.closest('[data-widget-host]') : null;
            if (!host || !grid.classList.contains('is-arranging')) { return; }
            dragging = host;
            host.classList.add('is-dragging');
            if (e.dataTransfer) { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', host.getAttribute('data-widget-host')); }
        });
        grid.addEventListener('dragover', function (e) {
            if (!dragging) { return; }
            e.preventDefault();
            var over = e.target.closest ? e.target.closest('[data-widget-host]') : null;
            if (!over || over === dragging) { return; }
            var r = over.getBoundingClientRect();
            var sideBySide = r.width < grid.clientWidth * 0.9;
            var after = sideBySide ? e.clientX > r.left + r.width / 2 : e.clientY > r.top + r.height / 2;
            var ref = after ? over.nextElementSibling : over;
            if (ref !== dragging && dragging.nextElementSibling !== ref) { grid.insertBefore(dragging, ref); }
        });
        grid.addEventListener('drop', function (e) { if (dragging) { e.preventDefault(); } });
        grid.addEventListener('dragend', function () {
            if (!dragging) { return; }
            dragging.classList.remove('is-dragging');
            dragging = null;
            save();
        });

        // Keyboard: Alt + arrow keys on a widget move it; the arrow keys on its edge change the width.
        grid.addEventListener('keydown', function (e) {
            if (!grid.classList.contains('is-arranging')) { return; }
            var handle = e.target.closest ? e.target.closest('[data-resize-handle]') : null;
            var host = e.target.closest ? e.target.closest('[data-widget-host]') : null;
            if (!host) { return; }
            var key = e.key;
            if (handle && (key === 'ArrowLeft' || key === 'ArrowRight')) {
                e.preventDefault();
                var i = SIZES.indexOf(sizeOf(host)) + (key === 'ArrowRight' ? 1 : -1);
                if (i >= 0 && i < SIZES.length) { setSize(host, SIZES[i]); save(); }
            } else if (!handle && e.altKey && (key === 'ArrowLeft' || key === 'ArrowUp' || key === 'ArrowRight' || key === 'ArrowDown')) {
                e.preventDefault();
                var back = key === 'ArrowLeft' || key === 'ArrowUp';
                var other = back ? host.previousElementSibling : host.nextElementSibling;
                if (other && other.hasAttribute('data-widget-host')) {
                    grid.insertBefore(host, back ? other : other.nextElementSibling);
                    host.focus();
                    save();
                }
            }
        });

        // Resizing: the width follows the pointer and snaps to the nearest size the grid knows.
        var resizing = null;
        grid.addEventListener('pointerdown', function (e) {
            var handle = e.target.closest ? e.target.closest('[data-resize-handle]') : null;
            if (!handle) { return; }
            resizing = { host: handle.parentNode, handle: handle, changed: false };
            resizing.host.draggable = false;
            if (handle.setPointerCapture) { handle.setPointerCapture(e.pointerId); }
            e.preventDefault();
        });
        grid.addEventListener('pointermove', function (e) {
            if (!resizing) { return; }
            var left = resizing.host.getBoundingClientRect().left;
            var f = (e.clientX - left) / grid.clientWidth;
            var size = f < 0.29 ? 'sm' : (f < 0.42 ? 'md' : (f < 0.58 ? 'half' : (f < 0.8 ? 'lg' : 'full')));
            if (size !== sizeOf(resizing.host)) { setSize(resizing.host, size); resizing.changed = true; }
        });
        function endResize() {
            if (!resizing) { return; }
            var r = resizing;
            resizing = null;
            r.host.draggable = grid.classList.contains('is-arranging');
            if (r.changed) { save(); }
        }
        grid.addEventListener('pointerup', endResize);
        grid.addEventListener('pointercancel', endResize);
    });

    // Customize the dashboard: the rows move up and down; the order they are in when saved is the order kept.
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-customize-move]') : null;
        if (!b) { return; }
        var row = b.closest('[data-customize-row]');
        if (!row) { return; }
        var up = parseInt(b.getAttribute('data-customize-move'), 10) < 0;
        var other = up ? row.previousElementSibling : row.nextElementSibling;
        if (other) { row.parentNode.insertBefore(row, up ? other : other.nextSibling); }
    });
})();

/* Database server settings: performance profiles fill the form (nothing is saved until "Save settings"),
   customized fields are marked, restart-only changes are listed and risky ones are explained before saving. */
(function () {
    var SEL = '[data-nim-db-settings]';
    function bytes(v) {
        var m = /^(\d+)\s*([KMGT]?)B?$/i.exec(String(v).trim());
        if (!m) { return null; }
        return parseInt(m[1], 10) * ({ '': 1, K: 1024, M: 1048576, G: 1073741824, T: 1099511627776 })[m[2].toUpperCase()];
    }
    function same(kind, a, b) {
        if (kind === 'size') { var x = bytes(a), y = bytes(b); return x !== null && y !== null && x === y; }
        return String(a).trim().toLowerCase() === String(b).trim().toLowerCase();
    }
    function controls(form) { return Array.prototype.slice.call(form.querySelectorAll('[data-nim-db-key]')); }
    function profileValues(form) {
        var cur = form.querySelector('[data-nim-db-profile][aria-pressed="true"]');
        if (!cur) { return null; }
        try { return { name: cur.getAttribute('data-nim-db-profile-name'), values: JSON.parse(cur.getAttribute('data-nim-db-profile')) }; } catch (x) { return null; }
    }
    function allProfiles(form) {
        return Array.prototype.slice.call(form.querySelectorAll('[data-nim-db-profile]')).map(function (b) {
            try { return { btn: b, name: b.getAttribute('data-nim-db-profile-name'), values: JSON.parse(b.getAttribute('data-nim-db-profile')) }; } catch (x) { return null; }
        }).filter(Boolean);
    }
    function ramOf(form) { return parseInt(form.getAttribute('data-nim-db-ram') || '0', 10) || 0; }
    function fmt(n) { return n >= 1073741824 ? (Math.round(n / 107374182.4) / 10) + ' GB' : Math.round(n / 1048576) + ' MB'; }

    function refresh(form) {
        var cs = controls(form);
        cs.forEach(function (c) { if (c.dataset.nimInit === undefined) { c.dataset.nimInit = c.value; } });
        var profiles = allProfiles(form);
        // Which profile is the form showing? The one chosen last, or one the form matches exactly.
        var active = profileValues(form);
        var matched = profiles.filter(function (p) {
            return Object.keys(p.values).every(function (k) {
                var c = form.querySelector('[data-nim-db-key="' + k + '"]');
                return c && same(c.getAttribute('data-nim-db-kind'), c.value, p.values[k]);
            });
        })[0];
        if (!active && matched) { active = matched; }
        profiles.forEach(function (p) { p.btn.setAttribute('aria-pressed', active && active.name === p.name ? 'true' : 'false'); p.btn.classList.toggle('active', !!(active && active.name === p.name)); });
        var custom = 0;
        var changed = [], restart = [], risks = [];
        var ram = ramOf(form);
        cs.forEach(function (c) {
            var k = c.getAttribute('data-nim-db-key'), kind = c.getAttribute('data-nim-db-kind');
            var row = c.closest('.row'), badge = row ? row.querySelector('[data-nim-db-custom]') : null, rec = row ? row.querySelector('[data-nim-db-rec]') : null;
            var inP = active && Object.prototype.hasOwnProperty.call(active.values, k);
            var differs = inP && !same(kind, c.value, active.values[k]);
            if (differs) { custom++; }
            if (badge) { badge.classList.toggle('d-none', !differs); }
            if (rec) { rec.textContent = inP ? ('· ' + active.name + ': ' + active.values[k] + (differs ? ' (you changed it)' : '')) : ''; }
            c.classList.toggle('nim-db-custom', !!differs);
            var now = c.value.trim();
            if (now !== '' && !same(kind, now, c.dataset.nimInit || '')) {
                var label = c.getAttribute('data-nim-db-label') || k;
                changed.push(k);
                if (c.hasAttribute('data-nim-db-restart')) { restart.push(label); }
                if (k === 'innodb_flush_log_at_trx_commit' && now !== '1') { risks.push(label + ' = ' + now + ': a crash or power cut can lose up to a second of committed transactions.'); }
                if (k === 'skip_name_resolve' && now.toUpperCase() === 'ON') { risks.push('Skipping host name lookups: database users defined with a host name (not an IP address) stop matching.'); }
                if (k === 'innodb_buffer_pool_size' && ram > 0) {
                    var b = bytes(now);
                    if (b !== null && b > 0.6 * ram) { risks.push('A buffer pool of ' + fmt(b) + ' is more than 60% of this server\'s ' + fmt(ram) + ' of memory; PHP-FPM, Nginx, mail and the system get less, and the server may start swapping.'); }
                }
                if (k === 'max_connections') {
                    var have = parseInt((c.getAttribute('placeholder') || '').replace(/\D/g, ''), 10), want = parseInt(now, 10);
                    if (have > 0 && want < have) { risks.push('Fewer connections (' + want + ' instead of ' + have + '): applications that need more will get "Too many connections" errors.'); }
                }
            }
        });
        var st = form.querySelector('[data-nim-db-profile-status]');
        if (st) {
            st.textContent = !active ? 'No profile selected: the values below are set by hand.'
                : 'Selected profile: ' + active.name + (custom > 0 ? ' · customized (' + custom + (custom === 1 ? ' value differs' : ' values differ') + ' from the profile)' : ' · the form has the profile\'s values');
        }
        var note = form.querySelector('[data-nim-db-restart-note]');
        if (note) {
            note.classList.toggle('d-none', restart.length === 0);
            var span = note.querySelector('span');
            if (span) { span.textContent = 'These changes take effect only after the database server restarts: ' + restart.join(', ') + '. Tick "Restart the database server now" below to apply them straight away, or restart it later.'; }
        }
        var rs = form.querySelector('[name="restart"]');
        if (rs && rs.checked) { risks.push('The database server will be restarted: every connection drops for a few seconds. If it does not come back, the previous settings are restored.'); }
        if (risks.length) { form.setAttribute('data-nim-confirm', 'Please confirm. ' + risks.map(function (r) { return '• ' + r; }).join(' ')); } else { form.removeAttribute('data-nim-confirm'); }
        form.dataset.nimDbChanged = String(changed.length);
        delete form.dataset.nimConfirmed; // a new edit is asked about again
    }
    function init(root) {
        (root || document).querySelectorAll(SEL).forEach(refresh);
    }

    document.addEventListener('click', function (e) {
        var rb = e.target.closest ? e.target.closest('[data-nim-db-reset]') : null;
        if (rb) {
            var row = rb.closest('.row'), c = row.querySelector('[data-nim-db-key]'), flag = row.querySelector('[data-nim-db-reset-flag]');
            if (c) { c.value = ''; }
            if (flag) { flag.value = '1'; }
            rb.classList.add('d-none');
            var f0 = rb.closest(SEL); if (f0) { refresh(f0); }
            return;
        }
        var b = e.target.closest ? e.target.closest('[data-nim-db-profile]') : null;
        if (!b) { return; }
        var form = b.closest('form');
        var values;
        try { values = JSON.parse(b.getAttribute('data-nim-db-profile') || '{}'); } catch (x) { return; }
        var n = 0;
        form.querySelectorAll('[data-nim-db-profile]').forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
        Object.keys(values).forEach(function (k) {
            var f = form.querySelector('[name="settings[' + k + ']"]');
            if (!f || f.disabled) { return; }
            if (f.value !== values[k]) { f.value = values[k]; n++; }
            var flag = f.closest('.row') && f.closest('.row').querySelector('[data-nim-db-reset-flag]');
            if (flag) { flag.value = '0'; }
        });
        refresh(form);
        var st = form.querySelector('[data-nim-db-profile-status]');
        if (st && n === 0) { st.textContent += ' (nothing needed to change)'; }
    });
    function onEdit(e) {
        var form = e.target.closest ? e.target.closest(SEL) : null;
        if (!form) { return; }
        var c = e.target;
        if (c.matches && c.matches('[data-nim-db-key]')) {
            var flag = c.closest('.row').querySelector('[data-nim-db-reset-flag]');
            if (flag) { flag.value = (c.tagName === 'SELECT' && c.value === '' && (c.dataset.nimInit || '') !== '') ? '1' : '0'; }
            // Editing a field by hand ends the "profile just applied" state for that field only; the status is recomputed.
        }
        refresh(form);
    }
    document.addEventListener('input', onEdit);
    document.addEventListener('change', onEdit);
    document.addEventListener('nim:modal-loaded', function (e) { init(e.detail); });
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { init(); }); } else { init(); }
})();

// Containers: the dashboard that refreshes itself, the figures of one container, and a log that can follow itself.
// Everything is keyed off data-nim-* attributes (the page sends a strict Content-Security-Policy).
(function () {
    'use strict';
    function visible() { return document.visibilityState !== 'hidden'; }
    function every(seconds, fn) {
        fn();
        return window.setInterval(function () { if (visible()) { fn(); } }, seconds * 1000);
    }
    function bytes(n) {
        n = Number(n) || 0;
        var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
        while (n >= 1000 && i < u.length - 1) { n /= 1000; i++; }
        return (i === 0 ? String(Math.round(n)) : n.toFixed(1)) + ' ' + u[i];
    }

    // Dashboard fragment: HTML from the panel itself, refreshed while the tab is visible.
    function initOverview(box) {
        var url = box.getAttribute('data-nim-overview');
        function load() {
            fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error('The overview could not be read.')); })
                .then(function (html) { box.innerHTML = html; box.removeAttribute('aria-busy'); })
                .catch(function (e) { box.textContent = e.message; box.removeAttribute('aria-busy'); });
        }
        every(30, load);
    }

    // Figures of one running container.
    function initStats(box) {
        var url = box.getAttribute('data-nim-stats');
        var status = box.querySelector('[data-nim-stats-status]');
        function put(k, text) { var el = box.querySelector('[data-nim-stat="' + k + '"]'); if (el) { el.textContent = text; } }
        function load() {
            NimVor.fetchJson(url).then(function (res) {
                var s = res.data && res.data.stats;
                if (!s) { if (status) { status.textContent = 'not running'; } return; }
                put('cpu', Number(s.cpu_percent || 0).toFixed(1) + ' %');
                put('mem', bytes(s.mem_bytes) + (s.mem_limit_bytes ? ' of ' + bytes(s.mem_limit_bytes) : ''));
                put('net', bytes(s.net_rx_bytes) + ' / ' + bytes(s.net_tx_bytes));
                put('block', bytes(s.block_read_bytes) + ' / ' + bytes(s.block_write_bytes));
                put('pids', String(s.pids || 0));
                var m = box.querySelector('[data-nim-stat-meter]');
                if (m) { m.value = Math.min(100, Number(s.mem_percent || 0)); }
                if (status) { status.textContent = 'updated ' + new Date().toLocaleTimeString(); }
            }).catch(function (e) { if (status) { status.textContent = e.message; } });
        }
        every(5, load);
    }

    // A log that follows itself. Lines are kept (at most 2000), new ones are asked for from the last timestamp on, and the
    // line at the boundary is not added twice. It stops by itself after ten minutes.
    var TS = /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z/;
    function initLog(box) {
        var out = box.querySelector('[data-nim-livelog-out]');
        var live = box.querySelector('[data-nim-livelog-live]');
        var filter = box.querySelector('[data-nim-livelog-filter]');
        var count = box.querySelector('[data-nim-livelog-lines]');
        var service = box.querySelector('[data-nim-livelog-service]');
        var level = box.querySelector('[data-nim-livelog-level]');
        // Containers write free text, so the level is read from the words in the line.
        var LEVELS = { error: /\b(error|fatal|panic|crit(ical)?|emerg|alert)\b/i, warning: /\b(error|fatal|panic|crit(ical)?|emerg|alert|warn(ing)?)\b/i };
        var link = box.querySelector('[data-nim-livelog-download]');
        var status = box.querySelector('[data-nim-livelog-status]');
        var base = box.getAttribute('data-url');
        var download = box.getAttribute('data-download');
        var lines = out.textContent ? out.textContent.replace(/\n$/, '').split('\n') : [];
        var timer = null, started = 0;

        function stamp(line) { var m = TS.exec(line); return m ? m[0] : ''; }
        function last() { for (var i = lines.length - 1; i >= 0; i--) { var t = stamp(lines[i]); if (t) { return t; } } return ''; }
        function query(extra) {
            var p = ['tail=' + encodeURIComponent(count.value)];
            if (service && service.value) { p.push('service=' + encodeURIComponent(service.value)); }
            if (extra) { p.push(extra); }
            return p.join('&');
        }
        function setLink() {
            var p = ['tail=2000'];
            if (service && service.value) { p.push('service=' + encodeURIComponent(service.value)); }
            link.setAttribute('href', download.split('?')[0] + '?' + p.join('&'));
        }
        function draw(follow) {
            var needle = filter.value.toLowerCase();
            var wanted = level ? LEVELS[level.value] : null;
            var shown = needle || wanted ? lines.filter(function (l) { return (!needle || l.toLowerCase().indexOf(needle) !== -1) && (!wanted || wanted.test(l)); }) : lines;
            var atEnd = out.scrollTop + out.clientHeight >= out.scrollHeight - 24;
            out.textContent = shown.join('\n');
            if (follow && atEnd) { out.scrollTop = out.scrollHeight; }
            status.textContent = lines.length === 0 ? 'Nothing written yet.' : (needle || wanted ? shown.length + ' of ' + lines.length + ' lines match.' : '');
        }
        function reload() {
            NimVor.fetchJson(base + '?' + query()).then(function (res) {
                var text = (res.data && res.data.log) || '';
                lines = text ? text.replace(/\n$/, '').split('\n') : [];
                draw(true);
            }).catch(function (e) { status.textContent = e.message; });
        }
        function poll() {
            if (!visible()) { return; }
            if (Date.now() - started > 10 * 60 * 1000) { live.checked = false; stop(); status.textContent = 'Stopped following after ten minutes. Switch Live on to continue.'; return; }
            var since = last();
            if (!since) { reload(); return; }
            NimVor.fetchJson(base + '?' + query('since=' + encodeURIComponent(since))).then(function (res) {
                var text = (res.data && res.data.log) || '';
                if (!text) { return; }
                // The runtime repeats the line at the boundary; skip what is already shown.
                var seen = {};
                for (var i = lines.length - 1; i >= 0 && i > lines.length - 200; i--) { seen[lines[i]] = true; }
                var added = text.replace(/\n$/, '').split('\n').filter(function (l) { return l !== '' && !seen[l] && stamp(l) >= since; });
                if (added.length === 0) { return; }
                lines = lines.concat(added);
                if (lines.length > 2000) { lines = lines.slice(lines.length - 2000); }
                draw(true);
            }).catch(function (e) { status.textContent = e.message; });
        }
        function stop() { if (timer) { window.clearInterval(timer); timer = null; } }
        live.addEventListener('change', function () {
            stop();
            if (live.checked) { started = Date.now(); timer = window.setInterval(poll, 3000); poll(); }
        });
        filter.addEventListener('input', function () { draw(false); });
        if (level) { level.addEventListener('change', function () { draw(false); }); }
        count.addEventListener('change', reload);
        if (service) { service.addEventListener('change', function () { setLink(); reload(); }); }
        out.scrollTop = out.scrollHeight;
        // Leaving the page (or its being replaced) ends the polling.
        window.addEventListener('pagehide', stop);
    }

    function init() {
        document.querySelectorAll('[data-nim-overview]').forEach(initOverview);
        document.querySelectorAll('[data-nim-stats]').forEach(initStats);
        document.querySelectorAll('[data-nim-livelog]').forEach(initLog);
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();

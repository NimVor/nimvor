// NimVor website. No inline scripts: the Content-Security-Policy only allows this file.
(function () {
    'use strict';

    var header = document.querySelector('.site-header');
    var toggle = document.querySelector('[data-nav-toggle]');
    if (header && toggle) {
        toggle.addEventListener('click', function () {
            var open = header.classList.toggle('open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // Dropdowns open on hover and keyboard focus through CSS; a tap or Enter also toggles them.
    document.querySelectorAll('.has-menu > button').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            var item = btn.parentElement;
            var open = item.classList.toggle('open');
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });
    document.addEventListener('click', function () {
        document.querySelectorAll('.has-menu.open').forEach(function (m) {
            m.classList.remove('open');
            var b = m.querySelector('button');
            if (b) { b.setAttribute('aria-expanded', 'false'); }
        });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.has-menu.open').forEach(function (m) { m.classList.remove('open'); });
        }
    });

    // Add-video form: show the YouTube field or the file fields, whichever is chosen.
    var sources = document.querySelectorAll('[data-video-source]');
    if (sources.length) {
        var showPane = function () {
            var chosen = document.querySelector('[data-video-source]:checked');
            var which = chosen ? chosen.value : 'youtube';
            document.querySelectorAll('[data-video-pane]').forEach(function (pane) {
                pane.hidden = pane.getAttribute('data-video-pane') !== which;
            });
        };
        sources.forEach(function (r) { r.addEventListener('change', showPane); });
        showPane();
    }

    // Copy buttons: data-copy holds the text, or data-copy-target names the element to copy.
    document.querySelectorAll('[data-copy]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var text = btn.getAttribute('data-copy');
            var done = function () {
                var label = btn.querySelector('.label');
                var old = label ? label.textContent : '';
                btn.classList.add('done');
                if (label) { label.textContent = 'Copied'; }
                setTimeout(function () {
                    btn.classList.remove('done');
                    if (label) { label.textContent = old; }
                }, 1800);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done, function () {});
            } else {
                // Plain HTTP or an old browser: select the text in a temporary field and copy it.
                var ta = document.createElement('textarea');
                ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
                document.body.appendChild(ta); ta.select();
                try { if (document.execCommand('copy')) { done(); } } catch (e) { /* the text stays selectable */ }
                document.body.removeChild(ta);
            } else {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); done(); } catch (err) { /* nothing to do */ }
                document.body.removeChild(ta);
            }
        });
    });

    // A destructive button asks first (data-confirm holds the question).
    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            if (!window.confirm(f.getAttribute('data-confirm'))) { e.preventDefault(); }
        });
    });

    // Submitting a form once: the button is disabled so a double click cannot send it twice.
    document.querySelectorAll('form[data-once]').forEach(function (f) {
        f.addEventListener('submit', function () {
            f.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
        });
    });
})();

// Documentation pages: a copy button on every code block, and the table of contents follows the reading position.
(function () {
    'use strict';
    var body = document.querySelector('[data-doc-body]');
    if (!body) { return; }

    body.querySelectorAll('pre.codeblock').forEach(function (pre) {
        if (pre.closest('#install-builder')) { return; } // the builder has its own copy button
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'copy-code';
        btn.textContent = 'Copy';
        btn.addEventListener('click', function () {
            var text = pre.hasAttribute('data-copy') ? pre.getAttribute('data-copy') : (pre.querySelector('code') ? pre.querySelector('code').textContent : pre.textContent);
            var done = function () {
                btn.classList.add('done');
                btn.textContent = 'Copied';
                setTimeout(function () { btn.classList.remove('done'); btn.textContent = 'Copy'; }, 1800);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done, function () {});
            }
        });
        pre.appendChild(btn);
    });

    var links = document.querySelectorAll('.doc-toc a');
    if (!links.length || !('IntersectionObserver' in window)) { return; }
    var byId = {};
    links.forEach(function (a) { byId[a.getAttribute('href').slice(1)] = a; });
    var obs = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (en.isIntersecting && byId[en.target.id]) {
                links.forEach(function (a) { a.classList.remove('on'); });
                byId[en.target.id].classList.add('on');
            }
        });
    }, { rootMargin: '0px 0px -75% 0px' });
    body.querySelectorAll('h2[id], h3[id]').forEach(function (h) { obs.observe(h); });
})();

// The documentation menu starts closed on a phone, so the page itself is the first thing seen.
(function () {
    'use strict';
    var menu = document.querySelector('details.doc-menu');
    if (menu && window.matchMedia && window.matchMedia('(max-width: 800px)').matches) {
        menu.removeAttribute('open');
    }
})();

// The tagline above the footer plays once, when it scrolls into view. Without script (or with reduced motion) it is simply shown.
(function () {
    'use strict';
    var el = document.querySelector('[data-tagline]');
    if (!el) { return; }
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduce || !('IntersectionObserver' in window)) { return; }
    el.classList.add('is-armed');
    var obs = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (en.isIntersecting) { el.classList.add('is-in'); obs.disconnect(); }
        });
    }, { threshold: 0.4 });
    obs.observe(el);
})();

// Sections below the fold ease in as they are scrolled to. Anything already on screen is left alone, so nothing flashes.
(function () {
    'use strict';
    if (!('IntersectionObserver' in window)) { return; }
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
    var sel = '.section-head, .grid > *, .rows > .row-cell, .list-row, .step, .cta-band, .split > *, .stat-list > *, .table-wrap, .doc-body > h2';
    var vh = window.innerHeight || 800;
    var targets = [];
    document.querySelectorAll('main ' + sel).forEach(function (el) {
        if (el.closest('.tagline, .builder, form')) { return; }
        if (el.getBoundingClientRect().top < vh) { return; }
        targets.push(el);
    });
    if (!targets.length) { return; }
    var obs = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (en.isIntersecting) {
                var el = en.target;
                el.classList.add('in'); obs.unobserve(el);
                window.setTimeout(function () { el.classList.remove('rv', 'in'); el.style.transitionDelay = ''; }, 1400);
            }
        });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    targets.forEach(function (el) {
        var sib = el.parentElement ? Array.prototype.indexOf.call(el.parentElement.children, el) : 0;
        el.style.transitionDelay = Math.min(sib, 5) * 90 + 'ms';
        el.classList.add('rv');
        obs.observe(el);
    });
})();

// Supported-services carousel: the arrows scroll the row by most of its width; the row itself also scrolls by touch and keyboard.
(function () {
    'use strict';
    document.querySelectorAll('[data-carousel]').forEach(function (box) {
        var track = box.querySelector('[data-carousel-track]');
        if (!track) { return; }
        function by(dir) { track.scrollBy({ left: dir * Math.max(160, track.clientWidth * 0.8), behavior: 'smooth' }); }
        var prev = box.querySelector('[data-carousel-prev]');
        var next = box.querySelector('[data-carousel-next]');
        if (prev) { prev.addEventListener('click', function () { by(-1); }); }
        if (next) { next.addEventListener('click', function () { by(1); }); }
    });
})();

// Filterable tile lists: a search box and category chips narrow the tiles; groups with no match are hidden.
(function () {
    'use strict';
    document.querySelectorAll('[data-filter]').forEach(function (bar) {
        var input = bar.querySelector('[data-filter-input]');
        var chips = bar.querySelectorAll('[data-filter-chip]');
        var scope = bar.parentNode;
        var groups = scope.querySelectorAll('[data-filter-group]');
        var empty = scope.querySelector('[data-filter-empty]');
        var active = '';
        function apply() {
            var q = (input.value || '').trim().toLowerCase();
            var shown = 0;
            groups.forEach(function (g) {
                var inGroup = active === '' || g.getAttribute('data-filter-group') === active;
                var n = 0;
                g.querySelectorAll('[data-filter-item]').forEach(function (item) {
                    var hit = inGroup && (q === '' || (item.getAttribute('data-name') || '').indexOf(q) !== -1);
                    item.hidden = !hit;
                    if (hit) { n++; }
                });
                g.hidden = n === 0;
                shown += n;
            });
            if (empty) { empty.hidden = shown !== 0; }
        }
        input.addEventListener('input', apply);
        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                active = chip.getAttribute('data-filter-chip') || '';
                chips.forEach(function (c) { c.classList.toggle('is-on', c === chip); });
                apply();
            });
        });
    });
})();

// Guide tabs (alternative configurations): arrows, Home and End move between tabs; the choice is remembered for the page.
(function () {
    'use strict';
    document.querySelectorAll('[data-tabs]').forEach(function (box) {
        var tabs = Array.prototype.slice.call(box.querySelectorAll('[role="tab"]'));
        var panels = Array.prototype.slice.call(box.querySelectorAll('[role="tabpanel"]'));
        function show(i, focus) {
            tabs.forEach(function (t, k) { t.setAttribute('aria-selected', k === i ? 'true' : 'false'); t.tabIndex = k === i ? 0 : -1; });
            panels.forEach(function (p, k) { p.hidden = k !== i; });
            if (focus) { tabs[i].focus(); }
        }
        tabs.forEach(function (t, i) {
            t.addEventListener('click', function () { show(i, false); });
            t.addEventListener('keydown', function (ev) {
                var n = tabs.length, at = i;
                if (ev.key === 'ArrowRight') { at = (i + 1) % n; } else if (ev.key === 'ArrowLeft') { at = (i + n - 1) % n; } else if (ev.key === 'Home') { at = 0; } else if (ev.key === 'End') { at = n - 1; } else { return; }
                ev.preventDefault(); show(at, true);
            });
        });
        show(0, false);
    });
})();

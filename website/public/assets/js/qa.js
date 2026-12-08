/* Questions and answers: instant search with highlighting, category filter, animated accordion, deep links, feedback.
   Everything works without this file except search, filtering and voting: the answers are plain <details>. */
(function () {
    'use strict';
    var root = document.querySelector('[data-qa-root]');
    var top = document.querySelector('[data-qa]');
    if (!root || !top) { return; }

    var input = top.querySelector('[data-qa-input]');
    var form = top.querySelector('[data-qa-form]');
    var clear = top.querySelector('[data-qa-clear]');
    var status = top.querySelector('[data-qa-status]');
    var popular = top.querySelector('[data-qa-popular]');
    var empty = root.querySelector('[data-qa-empty]');
    var items = Array.prototype.slice.call(root.querySelectorAll('[data-qa-item]'));
    var blocks = Array.prototype.slice.call(root.querySelectorAll('[data-qa-block]'));
    var navLinks = Array.prototype.slice.call(root.querySelectorAll('[data-qa-cat]'));
    var total = items.length;
    // the text a question is found by: its words, its answer (commands included), its notes, its category and its keywords
    items.forEach(function (it, i) {
        var parts = [];
        ['.qa-q', '.qa-answer', '.qa-meta', '.qa-related'].forEach(function (sel) { var n = it.querySelector(sel); if (n) { parts.push(n.textContent); } });
        parts.push(it.getAttribute('data-cat-title') || '', it.getAttribute('data-keywords') || '');
        it.__hay = parts.join(' ').replace(/\s+/g, ' ').toLowerCase();
        it.__title = (it.querySelector('.qa-q').textContent || '').toLowerCase();
        it.__idx = i;
    });
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var category = '';
    var query = '';
    var timer = null;

    // ---------- helpers ----------
    function esc(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
    function terms(q) { return q.toLowerCase().split(/\s+/).filter(function (t) { return t.length > 0; }); }
    function blockOf(item) { return item.closest('[data-qa-block]'); }

    function unmark(el) {
        var marks = el.querySelectorAll('mark.qa-hit');
        for (var i = 0; i < marks.length; i++) { marks[i].replaceWith(document.createTextNode(marks[i].textContent)); }
        if (marks.length) { el.normalize(); }
    }
    function mark(el, list) {
        if (!list.length) { return; }
        var re = new RegExp('(' + list.map(esc).join('|') + ')', 'gi');
        var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {
            acceptNode: function (n) {
                var p = n.parentNode;
                if (!n.nodeValue || !n.nodeValue.trim()) { return NodeFilter.FILTER_REJECT; }
                if (p.closest('button, script, style, mark')) { return NodeFilter.FILTER_REJECT; }
                return NodeFilter.FILTER_ACCEPT;
            }
        });
        var nodes = [];
        while (walker.nextNode()) { nodes.push(walker.currentNode); }
        nodes.forEach(function (n) {
            re.lastIndex = 0;
            if (!re.test(n.nodeValue)) { return; }
            var frag = document.createDocumentFragment();
            n.nodeValue.split(re).forEach(function (part, i) {
                if (i % 2 === 1) { var m = document.createElement('mark'); m.className = 'qa-hit'; m.textContent = part; frag.appendChild(m); }
                else if (part) { frag.appendChild(document.createTextNode(part)); }
            });
            n.parentNode.replaceChild(frag, n);
        });
    }
    function snippet(item, list) {
        var text = item.querySelector('.qa-answer').textContent.replace(/\s+/g, ' ').trim();
        var at = -1;
        for (var i = 0; i < list.length && at < 0; i++) { at = text.toLowerCase().indexOf(list[i]); }
        if (at < 0) { return ''; }
        var from = Math.max(0, at - 70);
        return (from > 0 ? '…' : '') + text.slice(from, from + 190) + (from + 190 < text.length ? '…' : '');
    }

    // ---------- accordion ----------
    function animate(details, open) {
        var panel = details.querySelector('.qa-panel');
        if (reduce || !details.animate) { details.open = open; return; }
        if (details.__anim) { details.__anim.cancel(); }
        var sum = details.querySelector('summary');
        if (open) {
            details.open = true;
            var h = panel.offsetHeight;
            panel.style.overflow = 'hidden';
            details.__anim = panel.animate([{ height: '0px', opacity: 0 }, { height: h + 'px', opacity: 1 }], { duration: 240, easing: 'cubic-bezier(.2,.8,.2,1)' });
            details.__anim.onfinish = details.__anim.oncancel = function () { panel.style.overflow = ''; details.__anim = null; };
        } else {
            var start = panel.offsetHeight;
            panel.style.overflow = 'hidden';
            details.__anim = panel.animate([{ height: start + 'px', opacity: 1 }, { height: '0px', opacity: 0 }], { duration: 200, easing: 'ease-in' });
            details.__anim.onfinish = function () { details.open = false; panel.style.overflow = ''; details.__anim = null; };
            details.__anim.oncancel = function () { panel.style.overflow = ''; };
        }
        void sum;
    }
    root.addEventListener('click', function (e) {
        var s = e.target.closest('summary');
        if (!s || !root.contains(s)) { return; }
        e.preventDefault();
        var d = s.parentNode;
        animate(d, !d.open);
    });

    // ---------- filtering ----------
    function apply() {
        var list = terms(query);
        var shown = 0;
        var perCat = {};
        items.forEach(function (it) {
            var b = blockOf(it);
            var slug = b.getAttribute('data-qa-block');
            var inCat = category === '' || category === slug;
            var hay = it.__hay;
            var hit = list.every(function (t) { return hay.indexOf(t) !== -1; });
            var match = hit;
            var visible = match && inCat;
            it.hidden = !visible;
            if (match) { perCat[slug] = (perCat[slug] || 0) + 1; }
            var q = it.querySelector('.qa-q');
            var ans = it.querySelector('.qa-answer');
            var sn = it.querySelector('[data-qa-snippet]');
            unmark(q); unmark(ans);
            if (visible) {
                shown++;
                if (list.length) {
                    mark(q, list); mark(ans, list);
                    var text = snippet(it, list);
                    sn.textContent = text;
                    sn.hidden = text === '';
                    if (text) { mark(sn, list); }
                } else { sn.hidden = true; sn.textContent = ''; }
            } else { sn.hidden = true; }
        });
        // best matches first inside each category: the whole phrase, then the words in the question, then how often they occur
        var phrase = query.trim().toLowerCase();
        items.forEach(function (it) {
            var sc = 0;
            if (list.length) {
                if (it.__title.indexOf(phrase) !== -1) { sc += 100; }
                if (list.every(function (t) { return it.__title.indexOf(t) !== -1; })) { sc += 50; }
                if (it.__hay.indexOf(phrase) !== -1) { sc += 30; }
                list.forEach(function (t) { sc += Math.min(10, it.__hay.split(t).length - 1); });
            }
            it.__score = sc;
        });
        blocks.forEach(function (b) {
            var wrap = b.querySelector('.qa-list');
            Array.prototype.slice.call(wrap.children)
                .sort(function (x, y) { return (list.length ? y.__score - x.__score : 0) || x.__idx - y.__idx; })
                .forEach(function (el) { wrap.appendChild(el); });
        });
        var container = blocks[0].parentNode;
        blocks.forEach(function (b, i) {
            b.__idx = i;
            b.__best = 0;
            Array.prototype.forEach.call(b.querySelectorAll('[data-qa-item]'), function (it) { var ok = list.every(function (t) { return it.__hay.indexOf(t) !== -1; }); if (ok && it.__score > b.__best) { b.__best = it.__score; } });
        });
        blocks.slice().sort(function (x, y) { return (list.length ? y.__best - x.__best : 0) || x.__idx - y.__idx; }).forEach(function (b) { container.appendChild(b); });
        // a short list of matches opens by itself so the answer is in view; a long one stays closed with an excerpt
        if (list.length) {
            var open = shown <= 3;
            items.forEach(function (it) { if (!it.hidden) { it.querySelector('details').open = open; } });
        }
        blocks.forEach(function (b) {
            var any = b.querySelector('[data-qa-item]:not([hidden])');
            b.hidden = !any;
        });
        navLinks.forEach(function (a) {
            var slug = a.getAttribute('data-qa-cat');
            var n = a.querySelector('[data-qa-count]');
            if (n) { n.textContent = slug === '' ? (list.length ? Object.keys(perCat).reduce(function (s, k) { return s + perCat[k]; }, 0) : total) : (list.length ? (perCat[slug] || 0) : n.getAttribute('data-total') || n.textContent); }
            var on = slug === category;
            a.classList.toggle('is-on', on);
            if (on) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); }
            a.classList.toggle('is-zero', list.length > 0 && slug !== '' && !perCat[slug]);
        });
        root.classList.toggle('is-searching', list.length > 0);
        if (popular) { popular.hidden = list.length > 0 || category !== ''; }
        empty.hidden = shown !== 0;
        clear.hidden = query === '';
        var where = category === '' ? '' : ' in ' + (navLinks.filter(function (a) { return a.getAttribute('data-qa-cat') === category; })[0].querySelector('span').textContent);
        status.textContent = list.length
            ? (shown === 0 ? 'No answers match “' + query.trim() + '”' + where : shown + (shown === 1 ? ' answer matches “' : ' answers match “') + query.trim() + '”' + where)
            : (category === '' ? total + ' answers in ' + blocks.length + ' categories' : shown + (shown === 1 ? ' answer' : ' answers') + where);
    }
    // remember each category's own count so clearing a search restores it
    navLinks.forEach(function (a) { var n = a.querySelector('[data-qa-count]'); if (n) { n.setAttribute('data-total', n.textContent); } });

    function url() {
        try {
            var u = new URL(window.location.href);
            if (query.trim() === '') { u.searchParams.delete('q'); } else { u.searchParams.set('q', query.trim()); }
            history.replaceState(null, '', u.pathname + u.search + u.hash);
        } catch (e) { /* the address stays as it is */ }
    }
    function setCategory(slug, scroll) {
        category = slug;
        apply();
        if (scroll) { root.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' }); }
    }

    input.addEventListener('input', function () {
        query = input.value;
        clearTimeout(timer);
        timer = setTimeout(function () { apply(); url(); }, 60);
    });
    form.addEventListener('submit', function (e) { e.preventDefault(); apply(); url(); });
    clear.addEventListener('click', function () { input.value = ''; query = ''; apply(); url(); input.focus(); });
    input.addEventListener('keydown', function (e) { if (e.key === 'Escape' && input.value !== '') { e.preventDefault(); input.value = ''; query = ''; apply(); url(); } });
    document.addEventListener('keydown', function (e) {
        if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); input.focus(); input.select(); }
    });

    navLinks.forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            var slug = a.getAttribute('data-qa-cat');
            setCategory(slug, window.innerWidth < 900);
            try { history.replaceState(null, '', window.location.pathname + window.location.search + (slug ? '#' + slug : '')); } catch (x) { /* ignore */ }
        });
    });

    // ---------- deep links: #question-id, #category, an old topic anchor ----------
    function openById(id, instant) {
        var el = id ? document.getElementById(id) : null;
        if (!el) { return false; }
        if (el.classList.contains('qa-alias')) { el = el.closest('[data-qa-block]'); }
        if (el.matches('[data-qa-block]')) {
            query = ''; input.value = '';
            setCategory(el.getAttribute('data-qa-block'), false);
            el.scrollIntoView({ behavior: 'instant', block: 'start' });
            return true;
        }
        if (!el.matches('[data-qa-item]')) { return false; }
        if (query !== '' || category !== '') { query = ''; input.value = ''; category = ''; apply(); }
        var d = el.querySelector('details');
        if (!d.open) { instant ? (d.open = true) : animate(d, true); }
        el.scrollIntoView({ behavior: instant || reduce ? 'instant' : 'smooth', block: 'center' });
        el.classList.add('is-flash');
        setTimeout(function () { el.classList.remove('is-flash'); }, 1800);
        return true;
    }
    document.addEventListener('click', function (e) {
        var j = e.target.closest('[data-qa-jump]');
        if (!j) { return; }
        e.preventDefault();
        try { history.replaceState(null, '', window.location.pathname + window.location.search + '#' + j.getAttribute('data-qa-jump')); } catch (x) { /* ignore */ }
        openById(j.getAttribute('data-qa-jump'), false);
    });
    window.addEventListener('hashchange', function () { openById(window.location.hash.slice(1), false); });

    // ---------- feedback ----------
    var KEY = 'nimvor-qa-votes';
    var votes = {};
    try { votes = JSON.parse(window.localStorage.getItem(KEY) || '{}') || {}; } catch (e) { votes = {}; }
    function remember(id, v) { votes[id] = v; try { window.localStorage.setItem(KEY, JSON.stringify(votes)); } catch (e) { /* not kept */ } }
    function show(box, helpful, text) {
        var btns = box.querySelectorAll('[data-vote]');
        for (var i = 0; i < btns.length; i++) {
            btns[i].disabled = true;
            btns[i].setAttribute('aria-pressed', btns[i].getAttribute('data-vote') === (helpful ? '1' : '0') ? 'true' : 'false');
        }
        var msg = box.querySelector('.qa-vote-msg');
        msg.textContent = text;
        if (!helpful && text.indexOf('Thank') === 0) {
            var a = document.createElement('a'); a.href = '/support/contact'; a.textContent = 'Tell us what was missing.';
            msg.appendChild(document.createTextNode(' ')); msg.appendChild(a);
        }
    }
    Array.prototype.forEach.call(root.querySelectorAll('[data-qa-vote]'), function (box) {
        box.hidden = false;
        var id = box.getAttribute('data-qa-vote');
        if (id in votes) { show(box, votes[id] === 1, 'Thank you for your answer.'); }
    });
    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-vote]');
        if (!b) { return; }
        var box = b.closest('[data-qa-vote]');
        var id = box.getAttribute('data-qa-vote');
        var helpful = b.getAttribute('data-vote') === '1';
        box.querySelector('.qa-vote-msg').textContent = 'Sending…';
        fetch('/api/v1/qa/feedback', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: id, helpful: helpful }), credentials: 'omit' })
            .then(function (r) {
                if (r.ok) { remember(id, helpful ? 1 : 0); show(box, helpful, 'Thank you for your answer.'); }
                else if (r.status === 429) { remember(id, helpful ? 1 : 0); show(box, helpful, 'You have already answered this one today.'); }
                else { box.querySelector('.qa-vote-msg').textContent = 'Your answer could not be saved. Please try again later.'; }
            })
            .catch(function () { box.querySelector('.qa-vote-msg').textContent = 'Your answer could not be saved. Please try again later.'; });
    });

    // copy the link of an answer
    root.addEventListener('click', function (e) {
        var l = e.target.closest('[data-qa-copy-link]');
        if (!l) { return; }
        var href = window.location.origin + window.location.pathname + l.getAttribute('href');
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(href).catch(function () {}); }
        try { history.replaceState(null, '', window.location.pathname + window.location.search + l.getAttribute('href')); } catch (x) { /* ignore */ }
        e.preventDefault();
        l.classList.add('is-done'); setTimeout(function () { l.classList.remove('is-done'); }, 1200);
    });

    // ---------- start ----------
    var q0 = '';
    try { q0 = new URL(window.location.href).searchParams.get('q') || ''; } catch (e) { q0 = ''; }
    if (q0) { input.value = q0; query = q0; }
    apply();
    if (window.location.hash.length > 1) {
        openById(window.location.hash.slice(1), true);
        // fonts and the open answer move things a little: settle on the question once the page has loaded
        window.addEventListener('load', function () { var el = document.getElementById(window.location.hash.slice(1)); if (el && el.matches('[data-qa-item]')) { el.scrollIntoView({ behavior: 'instant', block: 'center' }); } });
    }
})();

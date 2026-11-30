// NimVor code editor page (File Manager). The editor engine (CodeMirror 6, public/assets/vendor/code-editor/) loads when
// this page opens; the File Manager's own pages never load it. All file access goes through the File Manager's API
// (the agent confines every path to the website); nothing here is trusted for security. Text from files is only ever
// put into the page with textContent.
(function () {
    'use strict';
    var root = document.getElementById('nim-ce');
    if (!root) { return; }
    var cfg = {
        api: root.dataset.api, download: root.dataset.download, phpinfo: root.dataset.phpinfo, prefsUrl: root.dataset.prefsUrl, editUrl: root.dataset.editUrl,
        back: root.dataset.back, files: root.dataset.files, domain: root.dataset.domain, docroot: root.dataset.docroot, php: root.dataset.php, site: root.dataset.site
    };
    var prefs = JSON.parse(root.dataset.prefs || '{}');
    var historyCfg = JSON.parse(root.dataset.history || '{}');
    var $ = function (sel, ctx) { return (ctx || root).querySelector(sel); };
    var $$ = function (sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); };
    var LARGE = 1024 * 1024;

    // ---- small helpers -------------------------------------------------------------------------------------------
    function h(tag, attrs, kids) {
        var el = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'class') { el.className = attrs[k]; } else if (k === 'text') { el.textContent = attrs[k]; } else if (k.slice(0, 2) === 'on') { el.addEventListener(k.slice(2), attrs[k]); } else { el.setAttribute(k, attrs[k]); }
        });
        [].concat(kids || []).forEach(function (c) { if (c != null) { el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
        return el;
    }
    function icon(name) { return h('i', { class: 'bi bi-' + name }); }
    function fmtSize(n) { var u = ['B', 'KB', 'MB']; var i = 0; while (n >= 1024 && i < 2) { n /= 1024; i++; } return (i ? n.toFixed(1) : n) + ' ' + u[i]; }
    function base(p) { return p.split('/').pop(); }
    function dir(p) { return p.indexOf('/') < 0 ? '' : p.slice(0, p.lastIndexOf('/')); }
    function join(a, b) { return a ? a + '/' + b : b; }
    function store(key, val) { try { if (val === undefined) { return JSON.parse(localStorage.getItem('nimce.' + cfg.site + '.' + key) || 'null'); } localStorage.setItem('nimce.' + cfg.site + '.' + key, JSON.stringify(val)); } catch (e) { /* private window: nothing is remembered */ } return null; }
    function call(op, params) {
        return NimVor.fetchJson(cfg.api, { method: 'POST', body: JSON.stringify(Object.assign({ op: op }, params || {})) }).then(function (r) { return r.data; });
    }
    function errText(err) { var d = err.details || {}; return (d.message || err.message || 'Something went wrong') + (d.details ? ' — ' + d.details : ''); }
    function fail(err) { NimVor.toast(errText(err), 'danger'); }
    function debounce(fn, ms) { var t; return function () { var a = arguments; clearTimeout(t); t = setTimeout(function () { fn.apply(null, a); }, ms); }; }
    var modalEl = document.getElementById('nim-ce-modal'), modalBody = $('[data-ce-modal]', modalEl.parentNode.parentNode) || modalEl.querySelector('[data-ce-modal]');
    var modal = null;
    function showModal(title, body, footer, opts) {
        opts = opts || {};
        var dlg = modalEl.querySelector('.modal-dialog');
        dlg.className = 'modal-dialog modal-dialog-scrollable ' + (opts.size || 'modal-lg');
        var close = h('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal', 'aria-label': 'Close' });
        modalBody.replaceChildren(h('div', { class: 'modal-header' }, [h('h5', { class: 'modal-title', text: title }), close]), h('div', { class: 'modal-body' }, body), footer ? h('div', { class: 'modal-footer' }, footer) : null);
        modal = modal || new bootstrap.Modal(modalEl);
        modal.show();
        return modal;
    }
    function hideModal() { if (modal) { modal.hide(); } }
    function ask(title, message, okLabel, danger) {
        return new Promise(function (resolve) {
            var done = false;
            var ok = h('button', { type: 'button', class: 'btn btn-' + (danger ? 'danger' : 'primary'), text: okLabel || 'OK', onclick: function () { done = true; hideModal(); resolve(true); } });
            showModal(title, [].concat(message), [h('button', { type: 'button', class: 'btn btn-outline-secondary', 'data-bs-dismiss': 'modal', text: 'Cancel' }), ok], { size: '' });
            modalEl.addEventListener('hidden.bs.modal', function once() { modalEl.removeEventListener('hidden.bs.modal', once); if (!done) { resolve(false); } });
        });
    }
    function promptText(title, label, value, okLabel) {
        return new Promise(function (resolve) {
            var done = false;
            var input = h('input', { class: 'form-control', type: 'text', value: value || '', 'aria-label': label });
            var ok = function () { done = true; hideModal(); resolve(input.value.trim()); };
            input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); ok(); } });
            showModal(title, [h('label', { class: 'form-label', text: label }), input], [h('button', { type: 'button', class: 'btn btn-outline-secondary', 'data-bs-dismiss': 'modal', text: 'Cancel' }), h('button', { type: 'button', class: 'btn btn-primary', text: okLabel || 'OK', onclick: ok })], { size: '' });
            modalEl.addEventListener('shown.bs.modal', function once() { modalEl.removeEventListener('shown.bs.modal', once); input.focus(); input.select(); });
            modalEl.addEventListener('hidden.bs.modal', function once() { modalEl.removeEventListener('hidden.bs.modal', once); if (!done) { resolve(null); } });
        });
    }

    // ---- state ---------------------------------------------------------------------------------------------------
    var CM = null;                     // the editor module
    var docs = [];                     // open files
    var panes = [{ ed: null, doc: null }, { ed: null, doc: null }];
    var focusPane = 0, splitOn = false, splitRows = false, syncScroll = false;
    var phpInfo = null;
    var saving = false;

    function docByPath(p) { return docs.filter(function (d) { return d.path === p; })[0] || null; }
    function active() { return panes[focusPane].doc; }
    function dirty(d) { return !!d && !d.readOnlyView && d.state && d.state.doc.toString() !== d.saved; }
    function valueOf(d) { var ed = paneOf(d); return ed ? ed.ed.getValue() : (d.state ? d.state.doc.toString() : ''); }
    function paneOf(d) { for (var i = 0; i < panes.length; i++) { if (panes[i].doc === d) { return panes[i]; } } return null; }
    function eolOf(text) { return /\r\n/.test(text) && !/(^|[^\r])\n/.test(text) ? 'crlf' : 'lf'; }

    // ---- boot ----------------------------------------------------------------------------------------------------
    var modPromise = import(root.dataset.module).then(function (m) { CM = m; return m; });
    modPromise.then(function () {
        [0, 1].forEach(function (i) {
            panes[i].ed = CM.createEditor($('[data-ce-editor="' + i + '"]'), {
                prefs: prefs,
                on: {
                    change: function () { var d = panes[i].doc; if (d) { d.state = panes[i].ed.getState(); d.lint = null; refresh(); scheduleAutoSave(d); } },
                    cursor: function (c) { if (i === focusPane) { setPos(c); } },
                    save: function (as) { focusPane = i; as ? saveAs() : saveDoc(panes[i].doc, false); },
                    command: function (name) { focusPane = i; runCommand(name); }
                }
            });
            $('[data-ce-pane-host="' + i + '"]').addEventListener('mousedown', function () { setFocus(i); });
        });
        var want = root.dataset.path;
        return want ? openFile(want, {}) : null;
    }).then(function () { loadTree(''); renderRecent(); }).catch(function (err) { NimVor.toast('The editor could not start: ' + (err && err.message), 'danger'); });
    fetch(cfg.phpinfo, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (r) { phpInfo = r.data && r.data.php ? r.data : null; refresh(); }).catch(function () { phpInfo = null; });

    function setFocus(i) {
        focusPane = i;
        $$('.nim-ce-pane').forEach(function (p, k) { p.classList.toggle('is-focus', splitOn && k === i); });
        refresh();
    }

    // ---- opening, saving -----------------------------------------------------------------------------------------
    function note(i, nodes) {
        var n = $('[data-ce-note="' + i + '"]');
        n.classList.toggle('d-none', !nodes);
        n.replaceChildren.apply(n, nodes || []);
    }
    function show(d, pane) {
        pane = pane == null ? focusPane : pane;
        // A file can be in one pane only: showing it in the other moves it.
        panes.forEach(function (p, k) { if (p.doc === d && k !== pane) { p.doc = d === panes[pane].doc ? p.doc : null; if (k !== pane) { p.doc = null; note(k, null); } } });
        if (panes[pane].doc && panes[pane].doc !== d && panes[pane].doc.state) { panes[pane].doc.state = panes[pane].ed.getState(); }
        panes[pane].doc = d;
        focusPane = pane;
        if (d.state) { panes[pane].ed.setState(d.state); panes[pane].ed.setReadOnly(d.readOnlyView); }
        $$('.nim-ce-pane').forEach(function (p, k) { p.classList.toggle('is-focus', splitOn && k === pane); });
        if (d.message) { note(pane, d.message()); } else { note(pane, null); }
        d.lastShown = Date.now();
        if (d.state && !d.langLoaded) { d.langLoaded = true; panes[pane].ed.setLanguage(d.lang).then(function () { d.state = panes[pane].ed.getState(); }); }
        refresh(); renderCrumbs(); revealInTree(d.path, true);
        if (d.state) { panes[pane].ed.focus(); }
    }
    function openFile(path, opts) {
        opts = opts || {};
        var existing = docByPath(path);
        if (existing) { show(existing); if (opts.line) { panes[focusPane].ed.goto(opts.line, opts.col); } return Promise.resolve(existing); }
        var d = { path: path, name: base(path), lang: CM.languageIdFor(path), saved: '', mtime: null, size: 0, readOnlyView: false, state: null, loading: true, eol: 'lf' };
        docs.push(d);
        show(d); refresh();
        return call('read', { path: path }).then(function (f) {
            d.loading = false; d.mtime = f.mtime; d.size = f.size;
            if (f.binary || f.too_big) {
                d.message = function () { return noteBox(f.binary ? 'This is a binary file and cannot be edited as text.' : 'This file is larger than 2 MB, so it is not opened for editing.', f.too_big); };
                d.unopenable = true;
                refresh(); show(d); return d;
            }
            if (f.size > LARGE) {
                return ask('Large file', ['This file is ' + fmtSize(f.size) + '. Editing very large files can be slow in the browser.', h('div', { class: 'mt-2', text: 'Open it read-only (fast), or edit it anyway?' })], 'Edit anyway').then(function (edit) { d.readOnlyView = !edit; return finishOpen(d, f, opts); });
            }
            return finishOpen(d, f, opts);
        }).catch(function (err) { closeDoc(d, true); fail(err); return null; });
    }
    function finishOpen(d, f, opts) {
        d.eol = eolOf(f.content);
        d.saved = d.eol === 'crlf' ? f.content : f.content;
        d.state = panes[focusPane].ed.newState(f.content, d.lang, d.readOnlyView, d.eol);
        d.langLoaded = false;
        d.message = null;
        show(d);
        if (opts.line) { panes[focusPane].ed.goto(opts.line, opts.col); }
        rememberRecent(d.path);
        return d;
    }
    function noteBox(text, tooBig) {
        var kids = [h('p', { text: text })];
        var a = h('a', { class: 'btn btn-sm btn-outline-secondary me-2', href: cfg.download + '?path=' + encodeURIComponent(active() ? active().path : ''), text: 'Download' });
        kids.push(a);
        if (tooBig) { kids.push(h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary', text: 'View the first 512 KB (read-only)', onclick: viewPart })); }
        return kids;
    }
    function viewPart() {
        var d = active();
        if (!d) { return; }
        call('download', { path: d.path, offset: 0 }).then(function () { return null; }).catch(function () { return null; });
        // files.download is a chunked binary read (base64): decode the first chunk as text.
        NimVor.fetchJson(cfg.api, { method: 'POST', body: JSON.stringify({ op: 'download', path: d.path, offset: 0 }) }).then(function (r) {
            var bin = atob(r.data.data), bytes = new Uint8Array(Math.min(bin.length, 512 * 1024));
            for (var i = 0; i < bytes.length; i++) { bytes[i] = bin.charCodeAt(i); }
            var text = new TextDecoder('utf-8', { fatal: false }).decode(bytes);
            d.readOnlyView = true; d.message = null; d.unopenable = false; d.partial = true;
            d.saved = text; d.state = panes[focusPane].ed.newState(text, d.lang, true, 'lf'); d.langLoaded = false;
            show(d);
        }).catch(fail);
    }
    function setPos(c) {
        $('[data-ce-pos]').textContent = 'Ln ' + c.line + ', Col ' + c.col + (c.selected ? ' (' + c.selected + ' selected' + (c.cursors > 1 ? ', ' + c.cursors + ' cursors' : '') + ')' : '');
    }

    function lintBefore(d) {
        if (!cfg.php || d.lang !== 'php' || prefs.php_validate === 'off') { return Promise.resolve(true); }
        return runLint(d, true).then(function (res) {
            var errs = res ? res.issues.filter(function (i) { return i.severity === 'error'; }) : [];
            if (!errs.length || prefs.php_validate === 'warn') { return true; }
            return ask('PHP syntax error', [h('p', { text: 'PHP ' + (res.php_version || cfg.php) + ' found a syntax error. Saving it can break the website.' }), issueList(errs)], 'Save anyway', true);
        });
    }
    function saveDoc(d, closeAfter, force) {
        if (!d || !d.state || d.readOnlyView || saving) { return Promise.resolve(false); }
        saving = true; setState('Saving…');
        return lintBefore(d).then(function (go) {
            if (!go) { saving = false; setState('Not saved'); return false; }
            var content = valueOf(d);
            return call('write', { path: d.path, content: content, expected_mtime: force ? undefined : d.mtime }).then(function (r) {
                d.mtime = r.mtime; d.size = r.size; d.saved = content; d.state = (paneOf(d) ? paneOf(d).ed.getState() : d.state);
                saving = false; setState('Saved ' + new Date().toLocaleTimeString()); refresh(); hideBanner();
                if (closeAfter) { closeDoc(d, true); }
                return true;
            });
        }).catch(function (err) {
            saving = false; refresh();
            if (err.status === 409) { conflict(d, closeAfter); return false; }
            setState('Save failed'); fail(err); return false;
        });
    }
    var autoTimer = null;
    function scheduleAutoSave(d) {
        if (!prefs.auto_save || !d || d.readOnlyView || !d.mtime) { return; }
        clearTimeout(autoTimer);
        autoTimer = setTimeout(function () { if (dirty(d) && !saving) { saveDoc(d, false); } }, 1500);
    }
    function saveAll() {
        var list = docs.filter(dirty);
        return list.reduce(function (p, d) { return p.then(function () { return saveDoc(d, false); }); }, Promise.resolve()).then(function () { if (list.length) { NimVor.toast('Saved ' + list.length + ' file' + (list.length === 1 ? '' : 's') + '.', 'success'); } });
    }
    function saveAs() {
        var d = active();
        if (!d || !d.state) { return; }
        promptText('Save as', 'Path of the new file', d.path, 'Save').then(function (to) {
            if (!to) { return; }
            to = to.replace(/^\/+/, '');
            call('list', { path: dir(to) }).then(function (list) {
                var taken = list.some(function (e) { return e.name === base(to); });
                return taken ? ask('Replace a file?', to + ' already exists. Saving over it keeps its old content in the file history.', 'Replace', true) : true;
            }).then(function (ok) {
                if (!ok) { return null; }
                var content = valueOf(d);
                return call('write', { path: to, content: content }).then(function () { return openFile(to, {}); });
            }).catch(fail);
        });
    }

    // Someone (or the website itself) changed the file since it was opened.
    function conflict(d, closeAfter) {
        var mine = valueOf(d);
        var compare = h('button', { type: 'button', class: 'btn btn-outline-secondary', text: 'Compare changes', onclick: function () { compareDisk(d, mine); } });
        var reload = h('button', { type: 'button', class: 'btn btn-outline-primary', text: 'Reload from disk', onclick: function () { hideModal(); reloadFromDisk(d, true); } });
        var force = h('button', { type: 'button', class: 'btn btn-danger', text: 'Save my version anyway', onclick: function () { hideModal(); saveDoc(d, closeAfter, true); } });
        showModal('This file changed on the server', [
            h('p', { text: d.path + ' was changed after you opened it (by someone else, a deployment or the website itself). Your changes have not been saved and are still in the editor.' }),
            h('ul', { class: 'small mb-0' }, [
                h('li', { text: 'Reload from disk: loads the server\'s version; your version stays in a new tab so nothing is lost.' }),
                h('li', { text: 'Compare changes: see the differences first.' }),
                h('li', { text: 'Save my version anyway: overwrites the server\'s version (it is kept in the file history).' })
            ])
        ], [compare, reload, force], { size: '' });
    }
    function compareDisk(d, mine) {
        call('read', { path: d.path }).then(function (f) {
            var host = h('div', { class: 'nim-ce-merge' });
            var mergeHolder = { m: null };
            var body = [h('div', { class: 'small text-body-secondary mb-2', text: 'Left: the version on the server now. Right: your version in the editor.' }), host];
            showModal('Compare: ' + d.path, body, [h('button', { type: 'button', class: 'btn btn-outline-secondary', text: 'Back', onclick: function () { conflict(d, false); } }), h('button', { type: 'button', class: 'btn btn-outline-primary', text: 'Reload from disk', onclick: function () { hideModal(); reloadFromDisk(d, true); } }), h('button', { type: 'button', class: 'btn btn-danger', text: 'Save my version anyway', onclick: function () { hideModal(); saveDoc(d, false, true); } })], { size: 'modal-xl' });
            modalEl.addEventListener('shown.bs.modal', function once() { modalEl.removeEventListener('shown.bs.modal', once); mergeHolder.m = CM.createMerge(host, f.content, mine, prefs.theme, false); });
            modalEl.addEventListener('hidden.bs.modal', function once() { modalEl.removeEventListener('hidden.bs.modal', once); if (mergeHolder.m) { mergeHolder.m.destroy(); } });
        }).catch(fail);
    }
    function reloadFromDisk(d, keepMine) {
        var mine = valueOf(d);
        call('read', { path: d.path }).then(function (f) {
            if (f.binary || f.too_big) { NimVor.toast('The file on the server cannot be opened as text.', 'danger'); return; }
            if (keepMine && mine !== d.saved) {
                var copy = { path: d.path + ' (my version)', name: base(d.path) + ' (my version)', lang: d.lang, saved: '', mtime: null, size: 0, readOnlyView: false, state: null, eol: d.eol, copyOf: d.path };
                copy.state = panes[focusPane].ed.newState(mine, d.lang, false, d.eol);
                docs.push(copy);
            }
            d.mtime = f.mtime; d.size = f.size; d.saved = f.content; d.eol = eolOf(f.content);
            d.state = panes[focusPane].ed.newState(f.content, d.lang, d.readOnlyView, d.eol); d.langLoaded = false;
            show(d); hideBanner();
            NimVor.toast(keepMine && mine !== f.content ? 'Reloaded. Your version is in the tab "(my version)".' : 'Reloaded from the server.', 'success');
        }).catch(fail);
    }

    // The file may be changed on the server while it is open: looked at when the window gets focus again.
    function checkDisk() {
        var d = active();
        if (!d || !d.mtime || d.copyOf || d.readOnlyView || saving) { return; }
        call('list', { path: dir(d.path) }).then(function (list) {
            var e = list.filter(function (x) { return x.name === base(d.path); })[0];
            if (!e) { banner('This file was deleted or renamed on the server. Saving it will create it again.', []); return; }
            if (e.mtime !== d.mtime && e.mtime !== new Date(d.mtime).toISOString().replace('.000Z', 'Z') && new Date(e.mtime).getTime() !== new Date(d.mtime).getTime()) {
                banner('This file changed on the server.', [
                    h('button', { type: 'button', class: 'btn btn-sm btn-outline-primary', text: 'Reload', onclick: function () { reloadFromDisk(d, dirty(d)); } }),
                    h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Compare', onclick: function () { compareDisk(d, valueOf(d)); } }),
                    h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Keep mine', onclick: hideBanner })
                ]);
            }
        }).catch(function () { /* not critical */ });
    }
    window.addEventListener('focus', checkDisk);
    function banner(text, buttons) { var b = $('[data-ce-banner]'); b.classList.remove('d-none'); b.replaceChildren.apply(b, [h('span', { text: text })].concat(buttons)); }
    function hideBanner() { $('[data-ce-banner]').classList.add('d-none'); }

    // ---- closing -------------------------------------------------------------------------------------------------
    function closeDoc(d, force) {
        var go = function () {
            var i = docs.indexOf(d);
            if (i < 0) { return; }
            docs.splice(i, 1);
            panes.forEach(function (p, k) {
                if (p.doc === d) {
                    p.doc = null; note(k, null);
                    var next = docs.filter(function (x) { return !paneOf(x); })[0] || docs[Math.max(0, i - 1)] || null;
                    if (next && next !== d && !paneOf(next)) { show(next, k); } else if (k === 0 && !next) { p.ed.setState(p.ed.newState('', 'text', true, 'lf')); }
                }
            });
            refresh(); renderCrumbs();
        };
        if (force || !dirty(d)) { go(); return; }
        ask('Unsaved changes', d.path + ' has changes that are not saved.', 'Discard changes', true).then(function (ok) { if (ok) { go(); } });
    }
    function closeMany(list) {
        var unsaved = list.filter(dirty);
        if (!unsaved.length) { list.forEach(function (d) { closeDoc(d, true); }); return; }
        ask('Unsaved changes', unsaved.length + ' of these files have changes that are not saved: ' + unsaved.map(function (d) { return d.name; }).join(', ') + '.', 'Discard and close', true).then(function (ok) { if (ok) { list.forEach(function (d) { closeDoc(d, true); }); } });
    }
    window.addEventListener('beforeunload', function (e) { if (docs.some(dirty)) { e.preventDefault(); e.returnValue = ''; } });
    var closeLink = $('[data-fe-close]', document);
    if (closeLink) { closeLink.addEventListener('click', function (e) { if (docs.some(dirty)) { e.preventDefault(); ask('Unsaved changes', 'Some files have changes that are not saved.', 'Leave without saving', true).then(function (ok) { if (ok) { window.onbeforeunload = null; window.removeEventListener('beforeunload', arguments.callee); window.location.href = closeLink.href; } }); } }); }

    // ---- rendering the tabs, status bar, breadcrumbs -------------------------------------------------------------
    function setState(t) { var s = $('[data-ce-state]'); s.textContent = t; s.className = 'ms-auto ' + (/failed|Not saved/.test(t) ? 'text-danger' : (/Unsaved/.test(t) ? 'text-warning-emphasis' : 'text-success')); }
    function refresh() {
        var tabs = $('[data-ce-tabs]');
        tabs.replaceChildren.apply(tabs, docs.map(function (d) {
            var isActive = panes.some(function (p) { return p.doc === d; });
            var el = h('div', { class: 'nim-ce-tab' + (isActive && panes[focusPane].doc === d ? ' is-active' : ''), role: 'tab', title: d.path, tabindex: '0', draggable: 'true' }, [
                dirty(d) ? h('span', { class: 'nim-ce-dot', title: 'Unsaved changes' }) : null,
                h('span', { class: 'nim-ce-name', text: d.name }),
                h('button', { type: 'button', 'aria-label': 'Close ' + d.name, title: 'Close', onclick: function (e) { e.stopPropagation(); closeDoc(d, false); } }, [icon('x-lg')])
            ]);
            el.addEventListener('click', function () { show(d, paneOf(d) ? panes.indexOf(paneOf(d)) : focusPane); });
            el.addEventListener('auxclick', function (e) { if (e.button === 1) { e.preventDefault(); closeDoc(d, false); } });
            el.addEventListener('contextmenu', function (e) { e.preventDefault(); tabMenu(d, e); });
            el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { show(d); } });
            return el;
        }));
        var d = active();
        var any = docs.some(dirty);
        $('[data-ce-save]', document).disabled = !d || !dirty(d);
        $('[data-ce-saveclose]', document).disabled = !d || !dirty(d);
        $('[data-ce-lang]').textContent = d ? (CM ? (CM.LANGUAGES.filter(function (l) { return l.id === d.lang; })[0] || { label: 'Plain text' }).label : '') : '—';
        var phpEl = $('[data-ce-php]');
        phpEl.textContent = d && d.lang === 'php' && cfg.php ? 'PHP ' + cfg.php + (d.lint ? ' · checked with ' + (d.lint.php_version || d.lint.binary) : '') + (phpInfo ? ' · ' + phpInfo.pm + ' pool' : '') : '';
        $('[data-ce-eol]').textContent = d ? (d.eol === 'crlf' ? 'CRLF' : 'LF') : '';
        $('[data-ce-indent]').textContent = prefs.insert_spaces === false ? 'Tabs: ' + prefs.tab_size : 'Spaces: ' + prefs.tab_size;
        $('[data-ce-ro]').classList.toggle('d-none', !(d && d.readOnlyView));
        if (d && d.state) { setState(dirty(d) ? 'Unsaved changes' : (d.copyOf ? 'Not saved to a file yet' : 'Saved')); } else { setState(''); }
        document.title = (any ? '● ' : '') + (d ? d.name + ' · ' : '') + 'Editor · ' + cfg.domain;
        var pv = $('[data-ce-preview]', document);
        if (pv) { pv.disabled = !d || !previewUrl(d); }
        renderMore();
    }
    function renderCrumbs() {
        var d = active(), c = $('[data-ce-crumbs]');
        if (!d) { c.replaceChildren(); return; }
        var parts = d.path.split('/'), acc = '', kids = [h('a', { text: cfg.domain, onclick: function () { loadTree(''); } })];
        parts.forEach(function (p, i) {
            acc = acc ? acc + '/' + p : p;
            var here = acc;
            kids.push(h('span', { text: ' › ' }));
            kids.push(i === parts.length - 1 ? h('span', { class: 'text-body', text: p }) : h('a', { text: p, onclick: function () { expandTo(here); } }));
        });
        c.replaceChildren.apply(c, kids);
    }
    function tabMenu(d, ev) {
        var items = [['Close', function () { closeDoc(d, false); }], ['Close others', function () { closeMany(docs.filter(function (x) { return x !== d; })); }], ['Close all', function () { closeMany(docs.slice()); }], ['Copy path', function () { navigator.clipboard && navigator.clipboard.writeText(d.path); }]];
        floatMenu(ev.clientX, ev.clientY, items);
    }
    function floatMenu(x, y, items) {
        var old = document.getElementById('nim-ce-ctx'); if (old) { old.remove(); }
        var ul = h('ul', { id: 'nim-ce-ctx', class: 'dropdown-menu show', style: '' });
        ul.style.position = 'fixed'; ul.style.left = x + 'px'; ul.style.top = y + 'px'; ul.style.zIndex = '1080';
        items.forEach(function (it) { ul.appendChild(h('li', {}, [h('button', { type: 'button', class: 'dropdown-item', text: it[0], onclick: function () { ul.remove(); it[1](); } })])); });
        document.body.appendChild(ul);
        setTimeout(function () { document.addEventListener('click', function once() { document.removeEventListener('click', once); ul.remove(); }); }, 0);
    }

    // ---- the file tree -------------------------------------------------------------------------------------------
    var tree = $('[data-ce-tree]');
    var expanded = {};                 // path -> true
    var cache = {};                    // path -> entries
    var selectedDir = '';
    function loadTree() {
        expanded[''] = true;
        return listDir('').then(renderTree);
    }
    function listDir(p, force) {
        if (cache[p] && !force) { return Promise.resolve(cache[p]); }
        return call('list', { path: p }).then(function (entries) { cache[p] = entries; return entries; }).catch(function (err) { fail(err); return []; });
    }
    function renderTree() {
        var out = [];
        (function walk(p, depth) {
            (cache[p] || []).forEach(function (e) {
                var full = join(p, e.name), isDir = e.type === 'dir';
                var d = docByPath(full), cur = active() && active().path === full;
                var node = h('div', { class: 'nim-ce-node' + (cur ? ' is-active' : ''), role: 'treeitem', tabindex: '0', title: full, draggable: isDir ? 'false' : 'true' }, [
                    h('span', { style: '' }),
                    icon(isDir ? (expanded[full] ? 'chevron-down' : 'chevron-right') : 'file-earmark-code'),
                    h('span', { class: 'nim-ce-name', text: e.name }),
                    d && dirty(d) ? h('span', { class: 'nim-ce-dot', title: 'Unsaved' }) : null,
                    h('span', { class: 'nim-ce-acts' }, [
                        isDir ? h('button', { type: 'button', title: 'New file here', 'aria-label': 'New file in ' + e.name, onclick: function (ev) { ev.stopPropagation(); newItem(full, false); } }, [icon('file-earmark-plus')]) : null,
                        h('button', { type: 'button', title: 'Rename', 'aria-label': 'Rename ' + e.name, onclick: function (ev) { ev.stopPropagation(); renameItem(full); } }, [icon('pencil')]),
                        h('button', { type: 'button', title: 'Delete', 'aria-label': 'Delete ' + e.name, onclick: function (ev) { ev.stopPropagation(); deleteItem(full, isDir); } }, [icon('trash')])
                    ])
                ]);
                node.firstChild.style.display = 'inline-block'; node.firstChild.style.width = (depth * 0.9 + 0.4) + 'rem';
                node.addEventListener('click', function () {
                    if (isDir) { selectedDir = full; toggleDir(full); } else { selectedDir = p; openFile(full, {}); }
                });
                node.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); node.click(); } });
                if (!isDir) { node.addEventListener('dragstart', function (ev) { ev.dataTransfer.setData('text/x-nim-path', full); ev.dataTransfer.effectAllowed = 'copy'; }); }
                out.push(node);
                if (isDir && expanded[full]) { walk(full, depth + 1); }
            });
        })('', 0);
        tree.replaceChildren.apply(tree, out.length ? out : [h('div', { class: 'p-2 text-body-secondary small', text: 'This folder is empty.' })]);
    }
    function toggleDir(p) {
        if (expanded[p]) { delete expanded[p]; renderTree(); return; }
        expanded[p] = true;
        listDir(p).then(renderTree);
    }
    function expandTo(p) {
        var parts = p.split('/'), acc = '', chain = [];
        parts.forEach(function (x) { acc = join(acc, x); chain.push(acc); });
        return chain.reduce(function (pr, d) { return pr.then(function () { expanded[d] = true; return listDir(d); }); }, listDir('')).then(renderTree);
    }
    function revealInTree(path, quiet) { if (path.indexOf('/') > 0 && !(quiet && !cache[dir(path)])) { expandTo(dir(path)).then(function () { var n = $('.nim-ce-node.is-active', tree); if (n && n.scrollIntoView) { n.scrollIntoView({ block: 'nearest' }); } }); } else { renderTree(); } }
    function refreshTree() { var keys = Object.keys(expanded); Promise.all(keys.map(function (k) { return listDir(k, true); })).then(renderTree); }
    function newItem(parentDir, isFolder) {
        parentDir = parentDir == null ? (selectedDir || (active() ? dir(active().path) : '')) : parentDir;
        promptText(isFolder ? 'New folder' : 'New file', 'Name, inside ' + (parentDir || 'the website folder'), '', 'Create').then(function (name) {
            if (!name) { return; }
            var p = join(parentDir, name.replace(/^\/+/, ''));
            var go = isFolder ? call('mkdir', { path: p }) : call('write', { path: p, content: '' });
            go.then(function () { expanded[parentDir] = true; return Promise.all([listDir(parentDir, true), dir(p) !== parentDir ? listDir(dir(p), true) : null]); }).then(function () { renderTree(); if (!isFolder) { openFile(p, {}); } }).catch(fail);
        });
    }
    function renameItem(p) {
        promptText('Rename', 'New name for ' + base(p), base(p), 'Rename').then(function (name) {
            if (!name || name === base(p)) { return; }
            var to = join(dir(p), name);
            call('rename', { from: p, to: to }).then(function () {
                docs.forEach(function (d) { if (d.path === p) { d.path = to; d.name = name; d.lang = CM.languageIdFor(to); d.langLoaded = false; if (paneOf(d)) { show(d); } } });
                return listDir(dir(p), true);
            }).then(function () { renderTree(); refresh(); NimVor.toast('Renamed. Earlier versions of the file stay with its old name.', 'success'); }).catch(fail);
        });
    }
    function deleteItem(p, isDir) {
        ask('Delete ' + (isDir ? 'folder' : 'file'), p + (isDir ? ' and everything in it' : '') + ' will be moved to the website\'s trash, where it can be restored from the File Manager.', 'Delete', true).then(function (ok) {
            if (!ok) { return; }
            call('delete', { paths: [p] }).then(function () {
                docs.filter(function (d) { return d.path === p || d.path.indexOf(p + '/') === 0; }).forEach(function (d) { closeDoc(d, true); });
                return listDir(dir(p), true);
            }).then(renderTree).catch(fail);
        });
    }
    $('[data-ce-newfile]').addEventListener('click', function () { newItem(null, false); });
    $('[data-ce-newfolder]').addEventListener('click', function () { newItem(null, true); });
    $('[data-ce-refresh]').addEventListener('click', refreshTree);
    $('[data-ce-reveal]').addEventListener('click', function () { var d = active(); if (d) { revealInTree(d.path, false); } });
    // The side panel is as wide as the user drags it.
    (function () {
        var side = $('[data-ce-side]'), grip = $('[data-ce-resize]'), w = store('sidew');
        if (w) { side.style.width = w + 'px'; }
        grip.addEventListener('mousedown', function (e) {
            e.preventDefault();
            var move = function (ev) { var nw = Math.max(160, Math.min(window.innerWidth * 0.4, ev.clientX - root.getBoundingClientRect().left)); side.style.width = nw + 'px'; };
            var up = function () { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); store('sidew', parseInt(side.style.width, 10)); };
            document.addEventListener('mousemove', move); document.addEventListener('mouseup', up);
        });
        grip.addEventListener('keydown', function (e) { if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { var nw = Math.max(160, side.offsetWidth + (e.key === 'ArrowRight' ? 20 : -20)); side.style.width = nw + 'px'; store('sidew', nw); } });
    })();
    $$('[data-ce-sidetab]').forEach(function (b) { b.addEventListener('click', function () { sideTab(b.dataset.ceSidetab); }); });
    function sideTab(name) {
        $$('[data-ce-sidetab]').forEach(function (b) { b.classList.toggle('active', b.dataset.ceSidetab === name); });
        $$('[data-ce-pane]', $('[data-ce-side]')).forEach(function (p) { p.classList.toggle('d-none', p.dataset.cePane !== name); });
        if (name === 'search') { $('[name=q]', $('[data-ce-searchform]')).focus(); }
    }
    // Dropping a file from the tree onto an editor opens it there.
    $$('[data-ce-pane-host]').forEach(function (host) {
        host.addEventListener('dragover', function (e) { if ((e.dataTransfer.types || []).indexOf('text/x-nim-path') >= 0) { e.preventDefault(); } });
        host.addEventListener('drop', function (e) {
            var p = e.dataTransfer.getData('text/x-nim-path');
            if (!p) { return; }
            e.preventDefault();
            var i = parseInt(host.dataset.cePaneHost, 10);
            if (i === 1 && !splitOn) { toggleSplit(false); }
            focusPane = i;
            openFile(p, {});
        });
    });

    // Recently opened files and folders (kept in this browser only).
    function rememberRecent(p) {
        var r = store('recent') || [];
        r = [p].concat(r.filter(function (x) { return x !== p; })).slice(0, 15);
        store('recent', r); renderRecent();
    }
    function renderRecent() {
        var r = store('recent') || [], box = $('[data-ce-recent]');
        if (!r.length) { box.replaceChildren(); return; }
        var dirs = [], seen = {};
        r.forEach(function (p) { var d = dir(p); if (d && !seen[d]) { seen[d] = true; dirs.push(d); } });
        box.replaceChildren.apply(box, [h('div', { class: 'fw-semibold mb-1', text: 'Recent files' })].concat(r.slice(0, 6).map(function (p) { return h('a', { title: p, text: p, onclick: function () { openFile(p, {}); } }); }),
            dirs.length ? [h('div', { class: 'fw-semibold mt-2 mb-1', text: 'Recent folders' })].concat(dirs.slice(0, 4).map(function (p) { return h('a', { title: p, text: p + '/', onclick: function () { sideTab('explorer'); expandTo(p); } }); })) : []));
    }

    // ---- quick open and the command palette ----------------------------------------------------------------------
    var overlay = $('[data-ce-overlay]'), pinput = $('[data-ce-pinput]'), plist = $('[data-ce-plist]');
    var pal = { mode: null, items: [], sel: 0, seq: 0 };
    function openPalette(mode) {
        pal.mode = mode; pal.sel = 0; pal.items = [];
        overlay.classList.remove('d-none');
        pinput.value = mode === 'command' ? '' : '';
        pinput.placeholder = mode === 'command' ? 'Type a command…' : 'Type a file name or path (add :line to jump)…';
        pinput.focus();
        palRefresh();
    }
    function closePalette() { overlay.classList.add('d-none'); pal.mode = null; var p = panes[focusPane]; if (p.doc && p.ed) { p.ed.focus(); } }
    function palRender() {
        plist.replaceChildren.apply(plist, pal.items.map(function (it, i) {
            var el = h('div', { class: 'nim-ce-pitem' + (i === pal.sel ? ' is-sel' : ''), role: 'option' }, [h('span', { text: it.label }), it.hint ? h('small', { text: it.hint }) : null]);
            el.addEventListener('mousedown', function (e) { e.preventDefault(); pal.sel = i; palChoose(); });
            return el;
        }));
        if (!pal.items.length) { plist.replaceChildren(h('div', { class: 'p-3 text-body-secondary small', text: pal.mode === 'command' ? 'No command matches.' : 'No file matches yet.' })); }
        var s = $('.is-sel', plist); if (s && s.scrollIntoView) { s.scrollIntoView({ block: 'nearest' }); }
    }
    var serverSearch = debounce(function (q, seq) {
        call('search', { path: '', query: q }).then(function (r) {
            if (seq !== pal.seq || pal.mode !== 'file') { return; }
            var have = {}; pal.items.forEach(function (i) { have[i.path] = true; });
            (r.results || []).filter(function (x) { return x.type === 'file' && !have[x.path]; }).slice(0, 80).forEach(function (x) { pal.items.push({ label: base(x.path), hint: x.path, path: x.path }); });
            palRender();
        }).catch(function () { /* the open files are still listed */ });
    }, 200);
    function palRefresh() {
        var raw = pinput.value.trim();
        if (pal.mode === 'command') {
            var q = raw.toLowerCase();
            pal.items = commands().filter(function (c) { return !q || c.label.toLowerCase().indexOf(q) >= 0; }).map(function (c) { return { label: c.label, hint: c.key || '', run: c.run }; });
            pal.sel = 0; palRender(); return;
        }
        var line = 0, m = /^(.*?):(\d+)$/.exec(raw);
        if (m) { raw = m[1]; line = parseInt(m[2], 10); }
        var q2 = raw.toLowerCase(), recent = store('recent') || [];
        var pool = [], seen = {};
        docs.map(function (d) { return d.path; }).concat(recent).forEach(function (p) { if (!seen[p]) { seen[p] = true; pool.push(p); } });
        pal.items = pool.filter(function (p) { return !q2 || p.toLowerCase().indexOf(q2) >= 0; }).slice(0, 30).map(function (p) { return { label: base(p), hint: p + (docByPath(p) ? ' (open)' : ''), path: p, line: line }; });
        pal.sel = 0; palRender();
        if (q2.length >= 2) { pal.seq++; serverSearch(raw, pal.seq); pal.items.forEach(function (i) { i.line = line; }); }
    }
    function palChoose() {
        var it = pal.items[pal.sel];
        if (!it) { return; }
        closePalette();
        if (it.run) { setTimeout(it.run, 0); } else { openFile(it.path, { line: it.line || 0 }); }
    }
    pinput.addEventListener('input', function () { palRefresh(); if (pal.mode === 'file') { var m = /:(\d+)$/.exec(pinput.value); pal.items.forEach(function (i) { i.line = m ? parseInt(m[1], 10) : 0; }); } });
    pinput.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); pal.sel = Math.min(pal.items.length - 1, pal.sel + 1); palRender(); } else if (e.key === 'ArrowUp') { e.preventDefault(); pal.sel = Math.max(0, pal.sel - 1); palRender(); } else if (e.key === 'Enter') { e.preventDefault(); palChoose(); } else if (e.key === 'Escape') { e.preventDefault(); closePalette(); }
    });
    overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) { closePalette(); } });

    // ---- commands ------------------------------------------------------------------------------------------------
    function ed() { return panes[focusPane].ed; }
    function commands() {
        var d = active();
        return [
            { label: 'Save', key: 'Ctrl+S', run: function () { saveDoc(active(), false); } },
            { label: 'Save as…', key: 'Ctrl+Shift+S', run: saveAs },
            { label: 'Save all', run: saveAll },
            { label: 'Save and close', run: function () { saveDoc(active(), true); } },
            { label: 'Format document', key: 'Alt+Shift+F', run: format },
            { label: 'PHP syntax check', run: function () { checkSyntax(); } },
            { label: 'Find and replace in this file', key: 'Ctrl+F', run: function () { ed().openFind(); } },
            { label: 'Go to line…', key: 'Ctrl+G', run: function () { ed().gotoLineDialog(); } },
            { label: 'Search in all files', key: 'Ctrl+Shift+F', run: function () { sideTab('search'); } },
            { label: 'Quick open a file', key: 'Ctrl+P', run: function () { openPalette('file'); } },
            { label: 'Show file history', run: showHistory },
            { label: 'Preview the page', run: preview },
            { label: 'Split editor to the right', run: function () { toggleSplit(false); } },
            { label: 'Split editor below', run: function () { toggleSplit(true); } },
            { label: 'Close the split editor', run: closeSplit },
            { label: 'Keep split editors scrolled together: ' + (syncScroll ? 'off' : 'on'), run: function () { syncScroll = !syncScroll; } },
            { label: 'Close this tab', run: function () { if (active()) { closeDoc(active(), false); } } },
            { label: 'Close other tabs', run: function () { closeMany(docs.filter(function (x) { return x !== active(); })); } },
            { label: 'Close all tabs', run: function () { closeMany(docs.slice()); } },
            { label: 'Reload this file from the server', run: function () { if (active()) { reloadFromDisk(active(), dirty(active())); } } },
            { label: 'Toggle read-only for this file', run: toggleReadOnly },
            { label: 'Toggle word wrap', run: function () { setPref({ word_wrap: !prefs.word_wrap }); } },
            { label: 'Toggle minimap', run: function () { setPref({ minimap: !prefs.minimap }); } },
            { label: 'Toggle sticky scroll', run: function () { setPref({ sticky_scroll: prefs.sticky_scroll === false }); } },
            { label: 'Theme: follow the panel', run: function () { setPref({ theme: 'auto' }); } },
            { label: 'Theme: light', run: function () { setPref({ theme: 'light' }); } },
            { label: 'Theme: dark', run: function () { setPref({ theme: 'dark' }); } },
            { label: 'Increase font size', run: function () { setPref({ font_size: Math.min(28, prefs.font_size + 1) }); } },
            { label: 'Decrease font size', run: function () { setPref({ font_size: Math.max(10, prefs.font_size - 1) }); } },
            { label: 'Change language of this file…', run: pickLanguage },
            { label: 'Open the terminal', run: function () { window.open(root.parentNode.querySelector('a[href$="/terminal"]').href, '_blank', 'noopener'); } },
            { label: 'Editor settings…', run: showSettings },
            { label: 'Keyboard shortcuts', run: showShortcuts },
            { label: 'PHP information…', run: showPhpInfo }
        ].filter(function (c) { return d || !/format|syntax|history|preview|read-only|language|Reload|Save/i.test(c.label); });
    }
    function runCommand(name) {
        var map = { quickopen: function () { openPalette('file'); }, palette: function () { openPalette('command'); }, searchfiles: function () { sideTab('search'); }, format: format };
        if (map[name]) { map[name](); }
    }
    function renderMore() {
        var ul = $('[data-ce-more]', document);
        if (!ul) { return; }
        var items = [['Save all', saveAll], ['Save as…', saveAs], ['Go to line…', function () { ed().gotoLineDialog(); }], ['Command palette', function () { openPalette('command'); }], ['Quick open…', function () { openPalette('file'); }],
            ['Split right', function () { toggleSplit(false); }], ['Split below', function () { toggleSplit(true); }], ['Close split', closeSplit], ['PHP information', showPhpInfo], ['Keyboard shortcuts', showShortcuts], ['Editor settings', showSettings]];
        ul.replaceChildren.apply(ul, items.map(function (it) { return h('li', {}, [h('button', { type: 'button', class: 'dropdown-item', text: it[0], onclick: it[1] })]); }));
    }
    $('[data-ce-save]', document).addEventListener('click', function () { saveDoc(active(), false); });
    $('[data-ce-saveclose]', document).addEventListener('click', function () { saveDoc(active(), true); });
    $('[data-ce-format]', document).addEventListener('click', format);
    $('[data-ce-lint]', document).addEventListener('click', function () { checkSyntax(); });
    $('[data-ce-find]', document).addEventListener('click', function () { if (active()) { ed().openFind(); } });
    $('[data-ce-history]', document).addEventListener('click', showHistory);
    $('[data-ce-preview]', document).addEventListener('click', preview);
    $('[data-ce-lang]').addEventListener('click', pickLanguage);
    $('[data-ce-shortcuts]').addEventListener('click', showShortcuts);
    $('[data-ce-settings]').addEventListener('click', showSettings);
    $('[data-ce-eol]').addEventListener('click', function () {
        var d = active(); if (!d || !d.state || d.readOnlyView) { return; }
        var to = d.eol === 'crlf' ? 'lf' : 'crlf', text = valueOf(d);
        d.eol = to; d.state = ed().newState(text, d.lang, false, to); d.langLoaded = false; show(d);
        NimVor.toast('Line endings will be ' + (to === 'crlf' ? 'Windows (CRLF)' : 'Unix (LF)') + ' when you save.', 'secondary');
    });
    $('[data-ce-indent]').addEventListener('click', function () {
        var sizes = [2, 4, 8], next = prefs.insert_spaces === false ? { insert_spaces: true, tab_size: 2 } : (prefs.tab_size === 2 ? { tab_size: 4 } : (prefs.tab_size === 4 ? { tab_size: 8 } : { insert_spaces: false, tab_size: 4 }));
        void sizes; setPref(next);
    });
    // Keys that must not reach the browser even when no editor has the focus (Ctrl+S saves the page, Ctrl+P prints it).
    window.addEventListener('keydown', function (e) {
        var mod = e.ctrlKey || e.metaKey, k = (e.key || '').toLowerCase();
        if (!mod) { if (e.key === 'Escape' && pal.mode) { closePalette(); } return; }
        if (k === 's' && !e.altKey) { e.preventDefault(); e.stopPropagation(); e.shiftKey ? saveAs() : saveDoc(active(), false); } else if (k === 'p' && !e.altKey) { e.preventDefault(); e.stopPropagation(); openPalette(e.shiftKey ? 'command' : 'file'); } else if (k === 'f' && e.shiftKey) { e.preventDefault(); sideTab('search'); }
    }, true);

    // ---- formatting and syntax check -----------------------------------------------------------------------------
    function format() {
        var d = active();
        if (!d || !d.state || d.readOnlyView) { return; }
        var text = valueOf(d), out = null, what = '';
        if (d.lang === 'json') {
            try { out = JSON.stringify(JSON.parse(text), null, prefs.insert_spaces === false ? '\t' : prefs.tab_size) + '\n'; what = 'JSON formatted'; } catch (e) { NimVor.toast('This is not valid JSON yet, so it cannot be formatted: ' + e.message, 'warning'); return; }
        } else {
            // No code formatter is installed on the server (and NimVor does not install one globally), so this only tidies whitespace.
            out = text.split('\n').map(function (l) { return l.replace(/[ \t]+$/, ''); }).join('\n').replace(/\n*$/, '\n');
            what = 'Whitespace tidied (trailing spaces removed, one newline at the end)';
            if (d.lang === 'php') { what += '. A PHP code formatter (PHP-CS-Fixer, PHPCBF) is not installed on this server'; }
        }
        if (out === text) { NimVor.toast('Nothing to change.', 'secondary'); return; }
        var p = panes[focusPane].ed;
        p.view.dispatch({ changes: { from: 0, to: p.view.state.doc.length, insert: out } }); // one step: Ctrl+Z undoes it
        NimVor.toast(what + '. Ctrl+Z undoes it.', 'success');
    }
    function runLint(d, quiet) {
        if (!cfg.php) { if (!quiet) { NimVor.toast('This website does not run PHP.', 'warning'); } return Promise.resolve(null); }
        return call('lint', { content: valueOf(d) }).then(function (res) {
            d.lint = res;
            var p = paneOf(d); if (p) { p.ed.setDiagnostics(res.issues); }
            showProblems(d, res);
            refresh();
            return res;
        }).catch(function (err) { if (!quiet) { fail(err); } showProblems(d, { issues: [{ severity: 'error', message: errText(err), line: 0 }], php_version: cfg.php }); return null; });
    }
    function checkSyntax() {
        var d = active();
        if (!d || !d.state) { return; }
        if (d.lang !== 'php') { NimVor.toast('The syntax check is for PHP files.', 'secondary'); return; }
        runLint(d, false).then(function (res) { if (res) { NimVor.toast(res.ok ? 'No syntax errors found by PHP ' + (res.php_version || cfg.php) + '.' : res.issues.length + ' problem' + (res.issues.length === 1 ? '' : 's') + ' found by PHP ' + (res.php_version || cfg.php) + '.', res.ok ? 'success' : 'warning'); } });
    }
    function issueList(list) {
        return h('div', { class: 'small' }, list.map(function (i) { return h('div', {}, [h('strong', { text: (i.line ? 'Line ' + i.line + ': ' : '') }), document.createTextNode(i.message)]); }));
    }
    function showProblems(d, res) {
        var box = $('[data-ce-problems]');
        if (!res.issues.length) { box.classList.add('d-none'); return; }
        box.classList.remove('d-none');
        box.replaceChildren.apply(box, [h('div', { class: 'px-3 py-1 fw-semibold d-flex' }, [h('span', { text: 'Problems — PHP ' + (res.php_version || cfg.php) + (res.binary ? ' (' + res.binary + ')' : '') }), h('button', { type: 'button', class: 'btn-close ms-auto', 'aria-label': 'Close problems', onclick: function () { box.classList.add('d-none'); } })])].concat(res.issues.map(function (i) {
            var el = h('div', { class: 'nim-ce-prob' }, [h('span', { class: i.severity === 'error' ? 'text-danger' : 'text-warning-emphasis', text: i.severity === 'error' ? '●' : '▲' }), h('span', { text: (i.line ? 'Line ' + i.line + ': ' : '') + i.message })]);
            el.addEventListener('click', function () { if (i.line) { panes[focusPane].ed.goto(i.line, 1); } });
            return el;
        })));
    }
    var lintSoon = debounce(function () { var d = active(); if (d && d.lang === 'php' && prefs.php_validate !== 'off' && !d.readOnlyView && d.state) { runLint(d, true); } }, 1200);
    root.addEventListener('keyup', function (e) { if (e.target.closest && e.target.closest('.nim-ce-editor') && cfg.php) { lintSoon(); } });

    // ---- history -------------------------------------------------------------------------------------------------
    function showHistory() {
        var d = active();
        if (!d || !d.mtime || d.copyOf) { NimVor.toast('This file has no saved history yet.', 'secondary'); return; }
        call('history_list', { path: d.path }).then(function (r) {
            var versions = r.versions || [];
            var host = h('div', { class: 'nim-ce-merge d-none' }), list = h('div', { class: 'list-group mb-3' }), actions = h('div', { class: 'd-flex gap-2 mb-2 d-none' }), mergeRef = { m: null };
            if (!versions.length) { list.appendChild(h('div', { class: 'text-body-secondary', text: 'There are no earlier versions yet. A version is kept each time the file is saved from the editor.' })); }
            versions.forEach(function (v) {
                var item = h('button', { type: 'button', class: 'list-group-item list-group-item-action d-flex justify-content-between', onclick: function () { choose(v, item); } }, [h('span', { text: new Date(v.time).toLocaleString() }), h('span', { class: 'text-body-secondary', text: fmtSize(v.size) })]);
                list.appendChild(item);
            });
            function choose(v, item) {
                $$('.list-group-item', list).forEach(function (x) { x.classList.remove('active'); }); item.classList.add('active');
                call('history_read', { path: d.path, id: v.id }).then(function (c) {
                    if (c.binary) { NimVor.toast('That version is not text.', 'warning'); return; }
                    host.classList.remove('d-none'); actions.classList.remove('d-none');
                    if (mergeRef.m) { mergeRef.m.destroy(); host.replaceChildren(); }
                    mergeRef.m = CM.createMerge(host, c.content, valueOf(d), prefs.theme, false);
                    actions.replaceChildren(
                        h('span', { class: 'small text-body-secondary align-self-center', text: 'Left: the version from ' + new Date(v.time).toLocaleString() + '. Right: the file in the editor now.' }),
                        h('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary ms-auto', text: 'Download this version', onclick: function () { var a = h('a', { href: URL.createObjectURL(new Blob([c.content], { type: 'text/plain' })), download: d.name + '.' + v.id }); document.body.appendChild(a); a.click(); a.remove(); } }),
                        h('button', { type: 'button', class: 'btn btn-sm btn-danger', text: 'Restore this version', onclick: function () { restore(v); } })
                    );
                }).catch(fail);
            }
            function restore(v) {
                var extra = dirty(d) ? ' You have unsaved changes in the editor; they will be replaced.' : '';
                ask('Restore this version?', 'The file will be replaced by the version from ' + new Date(v.time).toLocaleString() + '. The current content is kept as a version first, so the restore can be undone.' + extra, 'Restore', true).then(function (ok) {
                    if (!ok) { return; }
                    call('history_restore', { path: d.path, id: v.id }).then(function () { hideModal(); return call('read', { path: d.path }); }).then(function (f) {
                        d.mtime = f.mtime; d.size = f.size; d.saved = f.content; d.eol = eolOf(f.content); d.state = ed().newState(f.content, d.lang, d.readOnlyView, d.eol); d.langLoaded = false; show(d);
                        NimVor.toast('Restored.', 'success');
                    }).catch(fail);
                });
            }
            showModal('History of ' + d.name, [h('p', { class: 'small text-body-secondary', text: 'Up to ' + (historyCfg.keep || 10) + ' versions are kept for ' + (historyCfg.days || 7) + ' days (an administrator sets this). A version is kept each time the file is saved from the editor, replaced in files or restored.' }), list, actions, host], null, { size: 'modal-xl' });
            modalEl.addEventListener('hidden.bs.modal', function once() { modalEl.removeEventListener('hidden.bs.modal', once); if (mergeRef.m) { mergeRef.m.destroy(); } });
        }).catch(fail);
    }

    // ---- search in files -----------------------------------------------------------------------------------------
    var sform = $('[data-ce-searchform]'), sresults = $('[data-ce-results]');
    $('[name=scope]', sform).addEventListener('change', function (e) { $('[name=dir]', sform).classList.toggle('d-none', e.target.value !== 'custom'); });
    function splitList(s) { return s.split(',').map(function (x) { return x.trim(); }).filter(Boolean); }
    function formOpts() {
        var f = sform.elements;
        return { query: f.q.value, replacement: f.r.value, case: f.case.checked, word: f.word.checked, regex: f.regex.checked, include: splitList(f.include.value), exclude: splitList(f.exclude.value), scope: f.scope.value, dir: f.dir.value.trim().replace(/^\/+|\/+$/g, '') };
    }
    function scopePath(o) {
        var d = active();
        if (o.scope === 'site') { return ''; }
        if (o.scope === 'docroot') { return cfg.docroot; }
        if (o.scope === 'dir') { return d ? dir(d.path) : cfg.docroot; }
        if (o.scope === 'custom') { return o.dir; }
        return null;
    }
    function localMatches(o, list) {
        var flags = o.case ? 'g' : 'gi', src = o.regex ? o.query : o.query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        if (o.word) { src = '\\b(?:' + src + ')\\b'; }
        var re; try { re = new RegExp(src, flags); } catch (e) { NimVor.toast('Not a valid regular expression: ' + e.message, 'warning'); return null; }
        return list.map(function (d) {
            var lines = valueOf(d).split('\n'), ms = [], count = 0;
            lines.forEach(function (t, i) { re.lastIndex = 0; var m = re.exec(t); if (m) { var all = t.match(re) || []; count += all.length; if (ms.length < 50) { ms.push({ line: i + 1, text: t.slice(0, 300), start: m.index, end: m.index + m[0].length }); } } });
            return { path: d.path, count: count, matches: ms };
        }).filter(function (f) { return f.count > 0; });
    }
    var lastResult = null;
    function search(preview) {
        var o = formOpts();
        if (!o.query) { return; }
        sresults.replaceChildren(h('div', { class: 'p-2 text-body-secondary', text: 'Searching…' }));
        if (o.scope === 'file' || o.scope === 'open') {
            var list = o.scope === 'file' ? [active()].filter(Boolean) : docs.filter(function (d) { return d.state; });
            var files = localMatches(o, list);
            if (files) { renderResults({ files: files, total: files.reduce(function (n, f) { return n + f.count; }, 0), local: true }, o, preview); }
            return;
        }
        var params = { path: scopePath(o), query: o.query, case: o.case, word: o.word, regex: o.regex, include: o.include, exclude: o.exclude };
        if (preview) { params.replacement = o.replacement; }
        call(preview ? 'replace' : 'grep', params).then(function (r) { renderResults(r, o, preview); }).catch(function (err) { sresults.replaceChildren(h('div', { class: 'p-2 text-danger', text: errText(err) })); });
    }
    sform.addEventListener('submit', function (e) { e.preventDefault(); search(false); });
    $('[data-ce-replacepreview]').addEventListener('click', function () { if (!formOpts().query) { return; } search(true); });
    function renderResults(r, o, preview) {
        lastResult = r;
        var kids = [h('div', { class: 'px-1 py-1 text-body-secondary' }, [document.createTextNode(r.total + ' match' + (r.total === 1 ? '' : 'es') + ' in ' + r.files.length + ' file' + (r.files.length === 1 ? '' : 's') + (r.truncated ? ' (stopped at the limit: narrow the search)' : '') + (r.visited ? ', ' + r.visited + ' files looked at' : '') + '.')])];
        var checks = [];
        if (preview) {
            var bar = h('div', { class: 'd-flex gap-1 px-1 py-1' });
            var all = h('button', { type: 'button', class: 'btn btn-sm btn-danger flex-grow-1', text: 'Replace in selected files', onclick: function () { applyReplace(o, r, checks); } });
            bar.appendChild(all);
            kids.push(h('div', { class: 'px-1 small text-body-secondary', text: 'Nothing has been changed yet. Tick the files to change; each file\'s earlier content is kept in its history.' }));
            kids.push(bar);
        }
        r.files.forEach(function (f) {
            var head = h('div', { class: 'nim-ce-rfile' });
            if (preview && !r.local) { var cb = h('input', { type: 'checkbox', checked: 'checked', 'aria-label': 'Replace in ' + f.path }); cb.addEventListener('click', function (e) { e.stopPropagation(); }); checks.push({ cb: cb, path: f.path }); head.appendChild(cb); }
            head.appendChild(h('span', { text: f.path + ' ' }));
            head.appendChild(h('span', { class: 'badge text-bg-secondary', text: f.count }));
            head.addEventListener('click', function () { openFile(f.path, { line: (f.matches[0] || {}).line }); });
            kids.push(head);
            f.matches.forEach(function (m) {
                var line = h('div', { class: 'nim-ce-rline', title: f.path + ':' + m.line }, [h('span', { class: 'text-body-secondary', text: m.line + '  ' })]);
                var t = m.text, s = Math.max(0, Math.min(m.start, t.length)), e = Math.max(s, Math.min(m.end, t.length));
                line.appendChild(document.createTextNode(t.slice(0, s))); line.appendChild(h('mark', { text: t.slice(s, e) })); line.appendChild(document.createTextNode(t.slice(e)));
                line.addEventListener('click', function () { openFile(f.path, { line: m.line, col: m.start + 1 }); });
                kids.push(line);
            });
        });
        if (!r.files.length) { kids.push(h('div', { class: 'p-2 text-body-secondary', text: 'No matches.' })); }
        sresults.replaceChildren.apply(sresults, kids);
        if (preview && r.local) {
            kids.splice(2, 2, h('div', { class: 'px-1 small text-body-secondary', text: 'In open files the replacement changes the editor only; save the files to keep it.' }));
        }
    }
    function applyReplace(o, r, checks) {
        if (r.local) { return replaceLocal(o); }
        var chosen = checks.filter(function (c) { return c.cb.checked; }).map(function (c) { return c.path; });
        if (!chosen.length) { NimVor.toast('No files are ticked.', 'secondary'); return; }
        var unsaved = docs.filter(function (d) { return dirty(d) && chosen.indexOf(d.path) >= 0; });
        ask('Replace in ' + chosen.length + ' file' + (chosen.length === 1 ? '' : 's') + '?', ['"' + o.query + '" will be replaced by "' + o.replacement + '" in the ticked files. Each file\'s earlier content is kept in its history (File history in the editor).'].concat(unsaved.length ? ['Unsaved changes in ' + unsaved.map(function (d) { return d.name; }).join(', ') + ' are not part of this and will be reported as changed on the server.'] : []), 'Replace', true).then(function (ok) {
            if (!ok) { return; }
            call('replace', { path: scopePath(o), query: o.query, replacement: o.replacement, case: o.case, word: o.word, regex: o.regex, include: o.include, exclude: o.exclude, selected: chosen, apply: true }).then(function (res) {
                var done = res.files.filter(function (f) { return f.replaced; }).length, bad = res.files.filter(function (f) { return f.error; });
                NimVor.toast('Replaced in ' + done + ' file' + (done === 1 ? '' : 's') + (bad.length ? '; ' + bad.length + ' could not be changed (' + bad[0].error + ')' : '') + '.', bad.length ? 'warning' : 'success');
                docs.filter(function (d) { return !dirty(d) && res.files.some(function (f) { return f.replaced && f.path === d.path; }); }).forEach(function (d) { reloadFromDisk(d, false); });
                search(false);
            }).catch(fail);
        });
    }
    function replaceLocal(o) {
        var flags = o.case ? 'g' : 'gi', src = o.regex ? o.query : o.query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        if (o.word) { src = '\\b(?:' + src + ')\\b'; }
        var re = new RegExp(src, flags), n = 0;
        (o.scope === 'file' ? [active()] : docs.filter(function (d) { return d.state && !d.readOnlyView; })).forEach(function (d) {
            if (!d) { return; }
            var text = valueOf(d), out = text.replace(re, function () { n++; return o.regex ? arguments[0].replace(new RegExp(src, o.case ? '' : 'i'), o.replacement) : o.replacement; });
            if (out !== text) { if (paneOf(d)) { paneOf(d).ed.replaceAll(out); d.state = paneOf(d).ed.getState(); } else { d.state = d.state.update({ changes: { from: 0, to: d.state.doc.length, insert: out } }).state; } }
        });
        refresh(); NimVor.toast(n + ' replacement' + (n === 1 ? '' : 's') + ' made in the editor. Save the files to keep them.', 'success');
    }

    // ---- preview, language, split, PHP info, settings, shortcuts -------------------------------------------------
    function previewUrl(d) {
        if (!d || !cfg.docroot && d.path.indexOf('/') < 0 && false) { return null; }
        var rel = cfg.docroot ? (d.path.indexOf(cfg.docroot + '/') === 0 ? d.path.slice(cfg.docroot.length + 1) : null) : d.path;
        if (rel === null || d.copyOf) { return null; }
        return /\.(php|phtml|html?|xhtml|css|js|json|svg|txt|md|xml)$/i.test(rel) ? 'https://' + cfg.domain + '/' + rel.split('/').map(encodeURIComponent).join('/').replace(/^index\.(php|html?)$/i, '') : null;
    }
    function preview() {
        var d = active(), url = previewUrl(d);
        if (!d) { return; }
        if (!url) { NimVor.toast('Only saved files inside the website\'s document root (' + (cfg.docroot || 'the site folder') + ') can be previewed.', 'secondary'); return; }
        if (dirty(d)) { NimVor.toast('The preview shows the saved file; this one has unsaved changes.', 'warning'); }
        // The live website, on its own hostname and HTTPS settings: nothing is run by the editor. Pages that need a login or are
        // restricted show what a visitor would see.
        window.open(url, '_blank', 'noopener');
    }
    function pickLanguage() {
        var d = active(); if (!d || !d.state) { return; }
        overlay.classList.remove('d-none'); pal.mode = 'language'; pinput.value = ''; pinput.placeholder = 'Language of this file…'; pinput.focus();
        var all = CM.LANGUAGES;
        var refreshList = function () { var q = pinput.value.toLowerCase(); pal.items = all.filter(function (l) { return !q || l.label.toLowerCase().indexOf(q) >= 0; }).map(function (l) { return { label: l.label, hint: l.id === d.lang ? 'current' : '', run: function () { d.lang = l.id; d.langLoaded = false; ed().setLanguage(l.id).then(function () { d.state = ed().getState(); d.langLoaded = true; refresh(); }); } }; }); pal.sel = 0; palRender(); };
        refreshList();
        pinput.oninput = function () { refreshList(); };
        var restore = function () { pinput.oninput = null; overlay.removeEventListener('transitionend', restore); };
        overlay.addEventListener('mousedown', function once() { overlay.removeEventListener('mousedown', once); restore(); });
    }
    pinput.addEventListener('input', function () { /* the palette modes set their own handlers */ });
    function toggleSplit(rows) {
        var d = active();
        splitRows = rows; $('[data-ce-panes]').classList.toggle('is-rows', rows);
        if (splitOn) { return; }
        splitOn = true;
        $('[data-ce-pane-host="1"]').classList.remove('d-none');
        // The second pane takes another open file, or the same file as a separate view when there is only one.
        var other = docs.filter(function (x) { return x !== d && x.state; })[0];
        if (other) { show(other, 1); } else { note(1, [h('p', { class: 'text-body-secondary', text: 'Open another file here: drag one from the tree, or use Ctrl+P.' })]); focusPane = 1; panes[1].ed.setState(panes[1].ed.newState('', 'text', true, 'lf')); }
        setFocus(1);
    }
    function closeSplit() {
        if (!splitOn) { return; }
        var d = panes[1].doc;
        panes[1].doc = null; note(1, null); splitOn = false;
        $('[data-ce-pane-host="1"]').classList.add('d-none');
        if (d && d.state) { d.state = panes[1].ed.getState(); if (!paneOf(d)) { show(d, 0); } }
        setFocus(0);
    }
    function toggleReadOnly() { var d = active(); if (!d || !d.state) { return; } d.readOnlyView = !d.readOnlyView; ed().setReadOnly(d.readOnlyView); refresh(); }
    // Scrolling the two panes together (optional).
    [0, 1].forEach(function (i) {
        var host = $('[data-ce-editor="' + i + '"]');
        host.addEventListener('scroll', function (e) {
            if (!syncScroll || !splitOn || !e.target.classList || !e.target.classList.contains('cm-scroller')) { return; }
            var other = panes[1 - i].ed && panes[1 - i].ed.view.scrollDOM;
            if (other) { other.scrollTop = e.target.scrollTop; }
        }, true);
    });
    function showPhpInfo() {
        if (!cfg.php) { NimVor.toast('This website does not run PHP.', 'secondary'); return; }
        var i = phpInfo;
        var rows = [['PHP version of this website (its PHP-FPM pool)', cfg.php], ['Syntax is checked with', i ? i.binary + ' (CLI of the same version)' : 'php' + cfg.php], ['Process manager', i ? i.pm + (i.max_children ? ', at most ' + i.max_children + ' processes' : '') : '…'], ['Memory limit', i && i.memory_limit_mb ? i.memory_limit_mb + ' MB' : '…'], ['Maximum execution time', i && i.max_execution_seconds ? i.max_execution_seconds + ' s' : '…'], ['Security profile', i && i.profile ? i.profile : 'not set']];
        var tbl = h('table', { class: 'table table-sm' }, [h('tbody', {}, rows.map(function (r) { return h('tr', {}, [h('th', { class: 'fw-normal', text: r[0] }), h('td', { text: r[1] })]); }))]);
        var ext = h('div', { class: 'small' }, [h('div', { class: 'fw-semibold', text: 'Enabled extensions (' + (i ? i.extensions.length : 0) + ')' }), h('div', { class: 'text-body-secondary', text: i ? i.extensions.join(', ') : '…' })]);
        showModal('PHP information', [h('p', { class: 'small text-body-secondary', text: 'The editor never changes PHP settings. They are under Website → PHP & settings. The syntax check runs php -l of this version as the website\'s own account, on the text in the editor, and never runs the code.' }), tbl, ext], null, { size: '' });
    }
    function setPref(p) {
        Object.assign(prefs, p);
        panes.forEach(function (pn) { if (pn.ed) { pn.ed.applyPrefs(prefs); } });
        refresh();
        NimVor.fetchJson(cfg.prefsUrl, { method: 'POST', body: JSON.stringify({ prefs: prefs }) }).then(function (r) { Object.assign(prefs, r.data); }).catch(function () { NimVor.toast('The setting could not be saved; it applies until you leave the page.', 'warning'); });
    }
    function showSettings() {
        var f = h('form', { class: 'row g-3' });
        function sel(name, label, opts) { var s = h('select', { class: 'form-select form-select-sm', name: name }, opts.map(function (o) { return h('option', { value: o[0], text: o[1] }); })); s.value = String(prefs[name]); return h('div', { class: 'col-md-6' }, [h('label', { class: 'form-label small', text: label }), s]); }
        function num(name, label, min, max) { return h('div', { class: 'col-md-6' }, [h('label', { class: 'form-label small', text: label }), h('input', { class: 'form-control form-control-sm', type: 'number', name: name, min: min, max: max, value: prefs[name] })]); }
        function chk(name, label) { var c = h('input', { class: 'form-check-input', type: 'checkbox', name: name }); c.checked = !!prefs[name]; return h('div', { class: 'col-md-6' }, [h('label', { class: 'form-check' }, [c, h('span', { class: 'form-check-label small', text: ' ' + label })])]); }
        [sel('theme', 'Theme', [['auto', 'Follow the panel'], ['light', 'Light'], ['dark', 'Dark']]), num('font_size', 'Font size (px)', 10, 28), sel('font_family', 'Font', [['mono', 'Panel monospace'], ['system', 'System monospace'], ['code', 'Fira Code / JetBrains Mono if installed']]), sel('tab_size', 'Tab size', [['2', '2'], ['4', '4'], ['8', '8']]),
            chk('insert_spaces', 'Insert spaces when Tab is pressed'), chk('word_wrap', 'Wrap long lines'), chk('minimap', 'Minimap'), chk('sticky_scroll', 'Sticky scroll (enclosing class/function headers)'), chk('line_numbers', 'Line numbers'), chk('fold_gutter', 'Code folding'),
            chk('auto_save', 'Save automatically 1.5 seconds after typing stops'), chk('format_on_save', 'Format when saving (JSON; tidies whitespace elsewhere)'),
            sel('php_validate', 'PHP syntax check before saving', [['before', 'Check and ask when it fails'], ['warn', 'Check and show problems, never block'], ['off', 'Save without checking']])].forEach(function (x) { f.appendChild(x); });
        var save = h('button', { type: 'button', class: 'btn btn-primary', text: 'Save settings', onclick: function () {
            var out = {};
            $$('input,select', f).forEach(function (el) { out[el.name] = el.type === 'checkbox' ? el.checked : (el.type === 'number' || el.name === 'tab_size' ? parseInt(el.value, 10) : el.value); });
            hideModal(); setPref(out);
        } });
        showModal('Editor settings', [h('p', { class: 'small text-body-secondary', text: 'Saved with your account, for every website.' }), f], [h('button', { type: 'button', class: 'btn btn-outline-secondary', 'data-bs-dismiss': 'modal', text: 'Cancel' }), save], { size: '' });
    }
    function showShortcuts() {
        var rows = [['Ctrl+S', 'Save'], ['Ctrl+Shift+S', 'Save as'], ['Ctrl+F', 'Find in this file'], ['Ctrl+H', 'Find and replace'], ['Ctrl+G', 'Go to line'], ['Ctrl+P', 'Quick open a file (name:line jumps to a line)'], ['Ctrl+Shift+P', 'Command palette'], ['Ctrl+Shift+F', 'Search in all files'], ['Ctrl+Z / Ctrl+Shift+Z', 'Undo / redo'], ['Ctrl+/', 'Toggle comment'], ['Alt+Shift+F', 'Format document'], ['Ctrl+D', 'Select next occurrence'], ['Ctrl+Alt+↑ / ↓', 'Add a cursor above / below'], ['Alt+click', 'Add a cursor'], ['Tab / Shift+Tab', 'Indent / outdent'], ['Ctrl+] / Ctrl+[', 'Indent / outdent line'], ['Alt+↑ / ↓', 'Move line up / down'], ['Ctrl+Shift+K', 'Delete line'], ['Ctrl+Space', 'Complete'], ['Ctrl+Shift+[ / ]', 'Fold / unfold'], ['Esc', 'Close dialogs and search']];
        showModal('Keyboard shortcuts', [h('p', { class: 'small text-body-secondary', text: 'On a Mac use Cmd instead of Ctrl.' }), h('table', { class: 'table table-sm' }, [h('tbody', {}, rows.map(function (r) { return h('tr', {}, [h('td', {}, [h('span', { class: 'nim-ce-kbd', text: r[0] })]), h('td', { text: r[1] })]); }))])], null, { size: '' });
    }
    // Format on save: JSON is reformatted, everything else only has its whitespace tidied; PHP is never rewritten silently.
    var origSave = saveDoc;
    saveDoc = function (d, closeAfter, force) {
        if (d && prefs.format_on_save && d.state && !d.readOnlyView && !panesBusy) {
            panesBusy = true;
            try { if (paneOf(d)) { var keep = focusPane; focusPane = panes.indexOf(paneOf(d)); if (d.lang === 'json' || d.lang !== 'php') { format(); } focusPane = keep; } } finally { panesBusy = false; }
        }
        return origSave(d, closeAfter, force);
    };
    var panesBusy = false;
    refresh();
})();

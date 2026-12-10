(function () {
    'use strict';
    function $(id) { return document.getElementById(id); }
    function el(tag, text, cls) { var e = document.createElement(tag); if (text !== undefined) { e.textContent = text; } if (cls) { e.className = cls; } return e; }
    function say(node, text, kind) { node.textContent = text; node.className = 'msg' + (kind ? ' ' + kind : ''); }
    function post(url, body) {
        return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
            .then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.error || 'The request failed.'); } return d; }); });
    }
    function row(dl, k, v) { dl.appendChild(el('dt', k)); dl.appendChild(el('dd', v)); }

    fetch('/api/config', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (c) {
        $('site').value = c.site || 'https://nimvor.com';
        $('keyPath').value = c.keyPath || '';
        if (c.tokenFromEnvironment) { $('tokenHint').textContent = '(taken from the PLUGIN_SIGNER_TOKEN environment variable; leave empty)'; }
    });

    function render(d) {
        var box = $('plugins');
        box.textContent = '';
        $('keyLine').textContent = 'You will sign with the public key ' + d.publicKey + ' (compare it with the key your panels trust).';
        if (!d.plugins || d.plugins.length === 0) { box.appendChild(el('p', 'No plugin is approved yet.', 'muted')); $('signing').classList.add('hidden'); }
        (d.plugins || []).forEach(function (p) {
            var c = el('div', undefined, 'plugin');
            var h = el('h3', p.title + ' ' + p.version);
            h.appendChild(el('span', p.listed ? 'already published' : 'NEW', 'badge' + (p.listed ? '' : ' new')));
            c.appendChild(h);
            c.appendChild(el('p', p.description));
            var dl = el('dl');
            row(dl, 'Name', p.name); row(dl, 'Author', p.author || '-'); row(dl, 'Licence', p.license);
            row(dl, 'Size', p.size + ' bytes'); row(dl, 'SHA-256', p.sha256);
            if (p.min_nimvor) { row(dl, 'Needs NimVor', p.min_nimvor + ' or newer'); }
            var en = p.entry || {};
            if (en.category) { row(dl, 'Category', en.category); }
            row(dl, 'Price', en.price_usd > 0 ? '$' + Number(en.price_usd).toFixed(2) + ' USD (paid)' : 'Free');
            if (en.auth_fields && en.auth_fields.length) { row(dl, 'Authentication form', en.auth_fields.map(function (f) { return f.label + ' (' + f.name + ', ' + f.type + (f.required ? '' : ', optional') + ')'; }).join('; ')); }
            if (en.icon) { row(dl, 'Icon', 'yes'); }
            if (en.screenshots && en.screenshots.length) { row(dl, 'Screenshots', String(en.screenshots.length)); }
            if (p.homepage) { row(dl, 'Code', p.homepage); }
            row(dl, 'Download address', p.download);
            c.appendChild(dl);
            if (p.changelog) { c.appendChild(el('strong', 'What is new')); c.appendChild(el('pre', p.changelog)); }
            var det = el('details'); det.appendChild(el('summary', 'Files (' + (p.files || []).length + ')')); det.appendChild(el('pre', (p.files || []).join('\n')));
            c.appendChild(det);
            var a = el('a', 'Save this archive to read its code'); a.href = '/api/archive?p=' + encodeURIComponent(p.name + '@' + p.version);
            c.appendChild(a);
            box.appendChild(c);
        });
        $('review').classList.remove('hidden');
        if (d.plugins && d.plugins.length) { $('signing').classList.remove('hidden'); }
        $('confirm').value = ''; say($('signMsg'), '');
    }

    $('load').addEventListener('click', function () {
        var b = $('load'); b.disabled = true; say($('loadMsg'), 'Downloading and checking every approved archive…');
        post('/api/load', { site: $('site').value, token: $('token').value, keyPath: $('keyPath').value })
            .then(function (d) {
                d.plugins = d.plugins || [];
                say($('loadMsg'), d.plugins.length === 0 ? 'The key and the site are fine, but no plugin is approved yet.' : d.plugins.length + ' approved plugin(s) loaded and checked.', 'ok');
                render(d);
            })
            .catch(function (e) { say($('loadMsg'), e.message, 'error'); $('review').classList.add('hidden'); $('signing').classList.add('hidden'); })
            .then(function () { b.disabled = false; });
    });

    $('sign').addEventListener('click', function () {
        var b = $('sign'); b.disabled = true; say($('signMsg'), 'Signing and publishing…');
        post('/api/sign', { confirm: $('confirm').value })
            .then(function (d) { say($('signMsg'), 'Published ' + d.count + ' plugin(s): ' + d.url, 'ok'); $('confirm').value = ''; })
            .catch(function (e) { say($('signMsg'), e.message, 'error'); })
            .then(function () { b.disabled = false; });
    });
}());

// Resource usage → Current usage: polls GET /resources/live/data and draws one row per website. Text is set with
// textContent only (no HTML from the data). The sample is not stored; pausing stops the polling.
(function () {
    'use strict';
    var root = document.querySelector('[data-res-live]');
    if (!root) { return; }
    var url = root.getAttribute('data-url');
    var body = root.querySelector('[data-res-body]');
    var note = root.querySelector('[data-res-note]');
    var everySel = root.querySelector('[data-res-every]');
    var topSel = root.querySelector('[data-res-top]');
    var search = root.querySelector('[data-res-search]');
    var filterSel = root.querySelector('[data-res-filter]');
    var count = root.querySelector('[data-res-count]');
    var pauseBtn = root.querySelector('[data-res-pause]');
    var state = { rows: [], sort: 'status', dir: -1, paused: false, left: 0, timer: 0, busy: false, at: 0 };

    function size(n) {
        if (n === null || n === undefined) { return '—'; }
        var u = ['B', 'KB', 'MB', 'GB'], i = 0;
        while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
        return (i === 0 || n >= 100 ? n.toFixed(0) : n.toFixed(1)) + ' ' + u[i];
    }
    function pct(v) { return v === null || v === undefined ? '—' : (v >= 10 ? v.toFixed(0) : v.toFixed(1)) + '%'; }
    function num(v) { return v === null || v === undefined ? '—' : String(v); }
    function cell(tr, text, cls, title) {
        var td = document.createElement('td');
        if (cls) { td.className = cls; }
        if (title) { td.title = title; }
        td.textContent = text;
        tr.appendChild(td);
        return td;
    }
    var rank = { limit: 2, near: 1, ok: 0 };
    function key(r, k) {
        switch (k) {
            case 'io': return r.read_bps === null ? null : r.read_bps + r.write_bps;
            case 'status': return rank[r.status] * 1000 + (r.cpu || 0);
            case 'domain': return r.domain;
            default: return r[k];
        }
    }
    function visible() {
        var q = (search.value || '').trim().toLowerCase();
        var f = filterSel.value;
        var rows = state.rows.filter(function (r) {
            if (q && r.domain.toLowerCase().indexOf(q) < 0 && String(r.owner || '').toLowerCase().indexOf(q) < 0) { return false; }
            if (f === 'problems' && r.status === 'ok') { return false; }
            if (f === 'limit' && r.status !== 'limit') { return false; }
            return true;
        });
        rows.sort(function (a, b) {
            var x = key(a, state.sort), y = key(b, state.sort);
            if (x === null || x === undefined) { x = state.sort === 'domain' ? '' : -1; }
            if (y === null || y === undefined) { y = state.sort === 'domain' ? '' : -1; }
            return (x < y ? -1 : x > y ? 1 : a.domain < b.domain ? -1 : 1) * state.dir;
        });
        var top = parseInt(topSel.value, 10);
        return top > 0 ? rows.slice(0, top) : rows;
    }
    function draw() {
        var rows = visible();
        body.replaceChildren();
        if (rows.length === 0) {
            var tr0 = document.createElement('tr');
            cell(tr0, state.rows.length === 0 ? 'No websites to show.' : 'No website matches.', 'text-body-secondary').colSpan = 11;
            body.appendChild(tr0);
            return;
        }
        rows.forEach(function (r) {
            var tr = document.createElement('tr');
            var td = document.createElement('td');
            var a = document.createElement('a');
            a.href = '/sites/' + r.id + '/resources';
            a.textContent = r.domain;
            td.appendChild(a);
            if (r.owner) { var o = document.createElement('div'); o.className = 'small nim-muted'; o.textContent = r.owner; td.appendChild(o); }
            tr.appendChild(td);
            cell(tr, pct(r.cpu), 'text-end');
            cell(tr, size(r.mem), 'text-end');
            var memTxt = !r.has_slice ? '—' : size(r.acct_mem) + (r.mem_limit ? ' / ' + size(r.mem_limit) + ' (' + pct(r.acct_mem_pct) + ')' : ' (no limit)');
            cell(tr, memTxt, 'text-end' + (r.acct_mem_pct !== null && r.acct_mem_pct >= 90 ? ' text-warning fw-semibold' : ''), r.shared > 1 ? 'Shared by ' + r.shared + ' websites of this account' : '');
            cell(tr, r.read_bps === null ? '—' : size(r.read_bps) + '/s r · ' + size(r.write_bps) + '/s w', 'text-end');
            cell(tr, num(r.iops), 'text-end', r.shared > 1 ? 'Account total, shared by ' + r.shared + ' websites' : '');
            cell(tr, r.io_wait === null || r.io_wait === undefined ? '—' : pct(r.io_wait), 'text-end' + (r.io_wait >= 20 ? ' text-warning fw-semibold' : ''));
            cell(tr, r.tasks === null ? '—' : r.tasks + (r.task_limit ? ' / ' + r.task_limit : ''), 'text-end');
            var w = r.workers === null ? '—' : (r.busy !== null ? r.busy + ' busy / ' : '') + r.workers + (r.max_children ? ' (max ' + r.max_children + ')' : '');
            cell(tr, w, 'text-end');
            cell(tr, r.rpm === null ? '—' : String(r.rpm), 'text-end');
            var st = document.createElement('td');
            var i = document.createElement('i');
            i.className = r.status === 'limit' ? 'bi bi-exclamation-octagon-fill text-danger' : (r.status === 'near' ? 'bi bi-exclamation-triangle-fill text-warning' : 'bi bi-check-circle text-success');
            i.setAttribute('aria-hidden', 'true');
            st.appendChild(i);
            var lab = document.createElement('span');
            lab.className = 'ms-1 small';
            lab.textContent = r.status === 'limit' ? 'Limit hit' : (r.status === 'near' ? 'Near limit' : 'OK');
            st.appendChild(lab);
            if (r.reasons.length) { st.title = r.reasons.join('; '); }
            tr.appendChild(st);
            body.appendChild(tr);
        });
    }
    function say(text, bad) { note.textContent = text; note.className = 'small mt-2' + (bad ? ' text-danger' : ' nim-muted'); }
    function load() {
        if (state.busy) { return; }
        state.busy = true;
        fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
            .then(function (x) {
                if (!x.ok || !x.d.success) { say((x.d.error && x.d.error.message) || 'The usage could not be read.', true); return; }
                state.rows = x.d.rows; state.at = x.d.at;
                draw();
                say(x.d.warming ? 'First sample taken: rates (CPU, disk, requests, IOPS) appear with the next refresh.' : 'Sample of ' + new Date(x.d.at * 1000).toLocaleTimeString() + ' · ' + x.d.interval.toFixed(1) + ' s since the previous one · ' + state.rows.length + ' website' + (state.rows.length === 1 ? '' : 's'));
            })
            .catch(function () { say('The usage could not be read. Check the connection.', true); })
            .then(function () { state.busy = false; });
    }
    function reset() { state.left = parseInt(everySel.value, 10) || 10; count.textContent = state.paused ? 'paused' : String(state.left); }
    function tick() {
        if (state.paused || document.hidden) { return; }
        state.left -= 1;
        if (state.left <= 0) { load(); reset(); } else { count.textContent = String(state.left); }
    }
    root.querySelector('[data-res-refresh]').addEventListener('click', function () { load(); reset(); });
    pauseBtn.addEventListener('click', function () {
        state.paused = !state.paused;
        pauseBtn.setAttribute('aria-pressed', state.paused ? 'true' : 'false');
        pauseBtn.querySelector('span').textContent = state.paused ? 'Unpause' : 'Pause';
        pauseBtn.querySelector('i').className = 'bi me-1 ' + (state.paused ? 'bi-play-fill' : 'bi-pause-fill');
        reset();
        if (!state.paused) { load(); }
    });
    everySel.addEventListener('change', reset);
    [topSel, filterSel].forEach(function (e) { e.addEventListener('change', draw); });
    search.addEventListener('input', draw);
    root.querySelectorAll('th[data-sort]').forEach(function (th) {
        th.addEventListener('click', function () {
            var k = th.getAttribute('data-sort');
            state.dir = state.sort === k ? -state.dir : (k === 'domain' ? 1 : -1);
            state.sort = k;
            draw();
        });
    });
    reset();
    load();
    state.timer = window.setInterval(tick, 1000);
})();

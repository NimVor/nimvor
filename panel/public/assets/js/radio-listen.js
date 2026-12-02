/* "Listen" buttons on the radio pages: plays one station at a time, from the panel's own address (the stream is
 * forwarded by Nginx), and never starts by itself. */
(function () {
    'use strict';
    var audio = null;
    var current = null;

    function label(btn, playing) {
        var icon = btn.querySelector('i');
        var text = btn.querySelector('span');
        if (icon) { icon.className = 'bi ' + (playing === 'loading' ? 'bi-hourglass-split' : (playing ? 'bi-stop-fill' : 'bi-play-fill')) + (text ? ' me-1' : ''); }
        if (text) { text.textContent = playing === 'loading' ? 'Connecting…' : (playing ? 'Stop' : 'Listen'); }
        btn.setAttribute('aria-pressed', playing === true ? 'true' : 'false');
    }
    function stop() {
        if (audio) {
            audio.pause();
            audio.removeAttribute('src'); // a live stream is dropped, not paused
            audio.load();
        }
        if (current) { label(current, false); }
        current = null;
    }
    function notify(text) {
        if (window.NimVor && typeof window.NimVor.toast === 'function') { window.NimVor.toast(text); }
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-radio-listen]');
        if (!btn) { return; }
        var wasThis = current === btn;
        stop();
        if (wasThis) { return; }
        if (!audio) { audio = new Audio(); audio.preload = 'none'; }
        current = btn;
        label(btn, 'loading');
        audio.onplaying = function () { label(btn, true); };
        audio.onerror = function () { if (current === btn) { notify((btn.getAttribute('data-radio-name') || 'The station') + ' cannot be played right now.'); stop(); } };
        audio.src = btn.getAttribute('data-radio-listen') + '?t=' + Date.now();
        var p = audio.play();
        if (p && p.catch) { p.catch(function (err) { if (err && err.name !== 'AbortError' && current === btn) { notify('Your browser did not start the stream.'); stop(); } }); }
    });
}());

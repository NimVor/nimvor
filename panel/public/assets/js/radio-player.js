/* The public radio player. Plays the stream the page names (never autoplays), shows connection state and refreshes
 * the on-air state and listener count from the status document every 20 seconds while the page is visible. */
(function () {
    'use strict';
    if (window.top === window.self) { document.documentElement.classList.add('radio-standalone'); }
    var root = document.querySelector('[data-radio-player]');
    if (!root) { return; }
    var playBtn = root.querySelector('[data-radio-play]');
    var badge = root.querySelector('[data-radio-badge]');
    var listeners = root.querySelector('[data-radio-listeners]');
    var bitrate = root.querySelector('[data-radio-bitrate]');
    var message = root.querySelector('[data-radio-message]');
    var volume = root.querySelector('[data-radio-volume]');
    var audio = null;
    var state = 'idle'; // idle | loading | playing

    function setState(next) {
        state = next;
        root.classList.toggle('radio-loading', next === 'loading');
        root.classList.toggle('radio-playing', next === 'playing');
        playBtn.setAttribute('aria-label', next === 'playing' ? 'Pause' : 'Play');
    }
    function fail(text) {
        message.textContent = text;
        stop();
    }
    function stop() {
        if (audio) {
            audio.pause();
            audio.removeAttribute('src'); // a live stream has to be dropped, not paused, or the browser keeps downloading it
            audio.load();
        }
        setState('idle');
    }
    function play() {
        message.textContent = '';
        if (!audio) {
            audio = new Audio();
            audio.preload = 'none';
            audio.addEventListener('playing', function () { message.textContent = ''; setState('playing'); });
            audio.addEventListener('waiting', function () { if (state !== 'idle') { setState('loading'); } });
            audio.addEventListener('error', function () {
                if (state !== 'idle') { fail(badge.classList.contains('is-online') ? 'The stream cannot be played right now. Try again in a moment.' : 'This station is off air right now. Try again later.'); }
            });
            audio.addEventListener('stalled', function () { if (state === 'loading') { message.textContent = 'Connecting…'; } });
        }
        if (volume) { audio.volume = Number(volume.value) / 100; }
        audio.src = root.getAttribute('data-stream') + '?t=' + Date.now();
        setState('loading');
        var p = audio.play();
        if (p && p.catch) {
            p.catch(function (e) {
                if (e && e.name !== 'AbortError') {
                    fail(badge.classList.contains('is-online') ? 'Your browser did not start the stream. Press play again.' : 'This station is off air right now. Try again later.');
                }
            });
        }
    }
    playBtn.addEventListener('click', function () { if (state === 'idle') { play(); } else { stop(); } });
    if (volume) {
        volume.addEventListener('input', function () { if (audio) { audio.volume = Number(volume.value) / 100; } });
    }

    function apply(d) {
        badge.textContent = d.online ? 'On air' : 'Offline';
        badge.classList.toggle('is-online', !!d.online);
        if (listeners) { listeners.textContent = d.listeners === null || d.listeners === undefined ? '' : d.listeners + ' listening'; }
        if (bitrate) { bitrate.textContent = d.bitrate ? d.bitrate + ' kbps' : ''; }
    }
    function poll() {
        if (document.hidden) { return; }
        fetch(root.getAttribute('data-status'), { cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) { if (d) { apply(d); } })
            .catch(function () { /* keep what is shown */ });
    }
    setInterval(poll, 20000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
}());

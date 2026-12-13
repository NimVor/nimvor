/* NimVor client area: sends a quick-action form to the platform, which calls the module function named in data-fn. */
(function () {
    'use strict';
    var box = document.getElementById('nv-result');
    function say(ok, text) {
        if (!box) { return; }
        box.hidden = false;
        box.className = 'nv-result alert ' + (ok ? 'alert-success' : 'alert-danger');
        box.textContent = text; // textContent: a password or a message from the panel is never read as markup
    }
    document.querySelectorAll('.nv-form').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var btn = form.querySelector('button');
            var data = new URLSearchParams(new FormData(form));
            data.set('action', 'productdetails');
            data.set('modop', 'custom');
            data.set('a', form.getAttribute('data-fn'));
            if (btn) { btn.disabled = true; }
            fetch('clientarea.php', {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'}, body: data.toString()})
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var ok = j.success === true || j.status === 'success';
                    say(ok, ok ? (j.message || 'Done.') : (j.errorMsg || j.message || 'That did not work.'));
                    if (ok) { form.reset(); }
                })
                .catch(function () { say(false, 'The request could not be sent. Try again.'); })
                .then(function () { if (btn) { btn.disabled = false; } });
        });
    });
}());

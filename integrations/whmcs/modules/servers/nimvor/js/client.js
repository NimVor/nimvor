/* NimVor client area (WHMCS): sends a quick-action form to the module function named in data-fn, with WHMCS's CSRF token. */
(function () {
    'use strict';
    var box = document.getElementById('nv-result');
    var tokenField = document.getElementById('nv-token');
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
            if (tokenField) { data.set('token', tokenField.value); }
            if (btn) { btn.disabled = true; }
            var url = 'clientarea.php?action=productdetails&id=' + encodeURIComponent(form.getAttribute('data-service')) + '&modop=custom&a=' + encodeURIComponent(form.getAttribute('data-fn'));
            fetch(url, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'}, body: data.toString()})
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var ok = j.success === true;
                    say(ok, ok ? (j.message || 'Done.') : (j.errorMsg || 'That did not work.'));
                    if (ok) { form.reset(); }
                })
                .catch(function () { say(false, 'The request could not be sent. Try again.'); })
                .then(function () { if (btn) { btn.disabled = false; } });
        });
    });
}());

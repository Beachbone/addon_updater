/* Addon Updater – Backend: Filter „nur Updates“, Rückfrage und Ladeanzeige bei Aktionen. */
document.addEventListener('DOMContentLoaded', function () {
    var tool = document.querySelector('.addon_updater-tool');
    if (!tool) {
        return;
    }
    var cb = document.getElementById('au-only-updates');
    if (cb) {
        cb.addEventListener('change', function () {
            var rows = document.querySelectorAll('#au-table tbody tr.au-row');
            for (var i = 0; i < rows.length; i++) {
                rows[i].hidden = cb.checked && !rows[i].classList.contains('au-row-update');
            }
        });
    }

    var busy = false;
    var forms = tool.querySelectorAll('form[data-busy]');
    for (var j = 0; j < forms.length; j++) {
        forms[j].addEventListener('submit', function (e) {
            if (busy) {                                   // something is already running
                e.preventDefault();
                return;
            }
            var ask = this.getAttribute('data-confirm');
            if (ask && !window.confirm(ask)) {
                e.preventDefault();
                return;
            }
            busy = true;
            var text = this.getAttribute('data-busy');
            // the clicked button: core spinner instead of its icon, busy text
            var btn = e.submitter || this.querySelector('button[type="submit"]');
            if (btn) {
                var label = btn.querySelector('.au-sr-only');
                btn.textContent = '';
                var sp = document.createElement('span');
                sp.className = 'cp-spinner';
                sp.setAttribute('aria-hidden', 'true');
                btn.appendChild(sp);
                btn.appendChild(document.createTextNode(' ' + text));
                if (label) {
                    btn.appendChild(label);
                }
                btn.setAttribute('aria-busy', 'true');
            }
            // all other actions stay off until the page comes back (buttons carry no form data)
            var all = tool.querySelectorAll('button');
            for (var k = 0; k < all.length; k++) {
                if (all[k] !== btn) {
                    all[k].disabled = true;
                }
            }
            if (btn) {
                // disable the clicked one after the browser has taken the submission
                setTimeout(function () { btn.disabled = true; }, 0);
            }
            var box = document.getElementById('au-busy');
            if (box) {
                box.querySelector('.au-busy-text').textContent = text;
                box.hidden = false;
            }
        });
    }
    // back/forward cache: a page restored from it must not stay locked
    window.addEventListener('pageshow', function (ev) {
        if (ev.persisted) {
            window.location.reload();
        }
    });
});

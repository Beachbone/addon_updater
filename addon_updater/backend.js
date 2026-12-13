/* Addon Updater – Backend: Filter „nur Updates“ und Rückfrage vor dem Aktualisieren. */
document.addEventListener('DOMContentLoaded', function () {
    var cb = document.getElementById('au-only-updates');
    if (cb) {
        cb.addEventListener('change', function () {
            var rows = document.querySelectorAll('#au-table tbody tr.au-row');
            for (var i = 0; i < rows.length; i++) {
                rows[i].hidden = cb.checked && !rows[i].classList.contains('au-row-update');
            }
        });
    }
    var forms = document.querySelectorAll('.addon_updater-tool form[data-confirm]');
    for (var j = 0; j < forms.length; j++) {
        forms[j].addEventListener('submit', function (e) {
            if (!window.confirm(this.getAttribute('data-confirm'))) {
                e.preventDefault();
            }
        });
    }
});

(function () {
    'use strict';
    document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
    if (document.body.dataset.autoprint === '1') { window.addEventListener('load', function () { window.print(); }); }
}());

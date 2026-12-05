/*
 * Product form (0011): when the cost price is changed on an existing product,
 * show the reason/confirmation box and ask in the shared confirm dialog before
 * saving. The server enforces the same rule (reason + confirm_cost_change).
 */
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('product-form');
        if (!form || form.dataset.originalCost === undefined || form.dataset.originalCost === '') { return; }
        var cost = form.querySelector('[data-cost-input]');
        var block = document.getElementById('price-change-block');
        var box = form.querySelector('input[name="confirm_cost_change"]');
        if (!cost || !block) { return; }
        var original = parseFloat(form.dataset.originalCost);
        var changed = function () { var v = parseFloat(cost.value); return !isNaN(v) && Math.round(v * 100) !== Math.round(original * 100); };
        var sync = function () {
            var c = changed();
            if (block.dataset.hideUntilCostChange === '1') { block.hidden = !c; }
            if (c) {
                form.setAttribute('data-confirm', 'Change the cost price from ' + original.toFixed(2) + ' to ' + parseFloat(cost.value).toFixed(2)
                    + '? It is the default for future purchases only. Past sales, purchases, receipts, reports and the cost of stock already on hand stay as they are.');
                form.setAttribute('data-confirm-title', 'Confirm new cost price');
                form.setAttribute('data-confirm-button', 'Save new cost');
                form.setAttribute('data-confirm-variant', 'primary');
            } else {
                form.removeAttribute('data-confirm');
            }
        };
        cost.addEventListener('input', sync);
        document.addEventListener('ngc:confirmed', function (e) {
            if (e.detail && e.detail.form === form && box && changed()) { box.checked = true; }
        });
        sync();
    });
})();

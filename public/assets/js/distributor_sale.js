/*
 * Distributor downstream sale form (0011). Progressive enhancement only: the
 * form works without this script and the server recomputes every amount.
 *  - product lists show only the chosen distributor's stock;
 *  - picking a product fills the selling price with the suggested retail price
 *    (when empty) and shows how many units the distributor holds;
 *  - line totals, subtotal, total (and cost/profit for roles that see margins)
 *    update live, in whole centavos (no floating-point sums);
 *  - lines can be added and removed.
 */
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('ds-form');
        if (!form) { return; }
        var body = document.getElementById('ds-lines-body');
        var tpl = document.getElementById('ds-line-template');
        var addBtn = document.getElementById('ds-add-line');
        var dist = form.querySelector('[name="distributor_id"]');
        var discount = document.getElementById('field-discount');
        var peso = window.ngcMoney ? window.ngcMoney(2) : { format: function (v) { return Number(v).toFixed(2); } };
        var next = body.querySelectorAll('tr').length + 1000;

        // "12.34" -> 1234; invalid -> null. Exact, string based.
        var cents = function (v) {
            v = String(v === undefined || v === null ? '' : v).replace(/,/g, '').trim();
            if (v === '') { return 0; }
            var m = /^(\d+)(?:\.(\d{1,2}))?$/.exec(v);
            if (!m) { return null; }
            return parseInt(m[1], 10) * 100 + parseInt(((m[2] || '') + '00').slice(0, 2), 10);
        };
        // Cost has 4 decimals: "96.6667" -> units of 1/10,000.
        var costUnits = function (v) {
            var m = /^(\d+)(?:\.(\d{1,4}))?$/.exec(String(v || '').trim());
            return m ? parseInt(m[1], 10) * 10000 + parseInt(((m[2] || '') + '0000').slice(0, 4), 10) : 0;
        };
        var money = function (c) { return peso.format(c / 100); };

        var filterOptions = function (select) {
            var d = dist ? dist.value : '';
            select.querySelectorAll('optgroup').forEach(function (g) {
                var show = d !== '' && g.dataset.distributor === d;
                g.hidden = !show;
                g.disabled = !show;
            });
            var opt = select.selectedOptions[0];
            if (opt && opt.value !== '' && opt.dataset.distributor !== d) { select.value = ''; }
        };

        var recalc = function () {
            var sub = 0, cost = 0, ok = true;
            body.querySelectorAll('tr.ds-line').forEach(function (tr) {
                var sel = tr.querySelector('.ds-product');
                var opt = sel.selectedOptions[0];
                var held = tr.querySelector('.ds-held');
                var out = tr.querySelector('.ds-line-total');
                var qtyIn = tr.querySelector('.ds-qty');
                var qty = /^\d+$/.test(qtyIn.value) ? parseInt(qtyIn.value, 10) : 0;
                if (!opt || opt.value === '') { held.textContent = '—'; out.textContent = '—'; return; }
                var h = parseInt(opt.dataset.held || '0', 10);
                held.textContent = h.toLocaleString();
                held.classList.toggle('text-red-600', qty > h);
                qtyIn.max = String(h);
                var price = cents(tr.querySelector('.ds-unit-price').value);
                var disc = cents(tr.querySelector('.ds-discount').value);
                if (price === null || disc === null || disc > qty * price || qty > h) {
                    out.textContent = qty > h ? 'Only ' + h + ' held' : 'Check amounts';
                    out.classList.add('text-red-600');
                    ok = false;
                    return;
                }
                out.classList.remove('text-red-600');
                var line = qty * price - disc;
                out.textContent = money(line);
                sub += line;
                if (opt.dataset.cost !== undefined) {
                    cost += Math.floor((qty * costUnits(opt.dataset.cost) * 2 + 100) / 200);   // ROUND(qty × cost, 2), half-up
                }
            });
            var od = cents(discount ? discount.value : '');
            var total = od === null || od > sub ? null : sub - od;
            document.getElementById('ds-subtotal').textContent = money(sub);
            document.getElementById('ds-total').textContent = total === null ? 'Check discount' : money(total);
            var c = document.getElementById('ds-cost');
            var p = document.getElementById('ds-profit');
            if (c && p) {
                c.textContent = money(cost);
                p.textContent = total === null ? '—' : money(total - cost);
            }
            return ok && total !== null;
        };

        var wire = function (tr) {
            var sel = tr.querySelector('.ds-product');
            filterOptions(sel);
            sel.addEventListener('change', function () {
                var opt = sel.selectedOptions[0];
                var price = tr.querySelector('.ds-unit-price');
                if (opt && opt.value !== '' && price.value === '' && opt.dataset.srp) { price.value = opt.dataset.srp; }
                var qty = tr.querySelector('.ds-qty');
                if (opt && opt.value !== '' && qty.value === '') { qty.value = '1'; }
                recalc();
            });
            tr.querySelectorAll('input').forEach(function (i) { i.addEventListener('input', recalc); });
            tr.querySelector('.ds-remove').addEventListener('click', function () {
                if (body.querySelectorAll('tr.ds-line').length > 1) {
                    tr.remove();
                } else {
                    tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
                    sel.value = '';
                }
                recalc();
            });
        };

        body.querySelectorAll('tr.ds-line').forEach(wire);
        if (dist) {
            dist.addEventListener('change', function () {
                body.querySelectorAll('.ds-product').forEach(filterOptions);
                recalc();
            });
        }
        if (discount) { discount.addEventListener('input', recalc); }
        if (addBtn && tpl) {
            addBtn.hidden = false;
            addBtn.addEventListener('click', function () {
                body.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__I__/g, String(next++)));
                var tr = body.lastElementChild;
                wire(tr);
                tr.querySelector('.ds-product').focus();
                recalc();
            });
        }
        recalc();
    });
})();

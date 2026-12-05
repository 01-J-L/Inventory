/*
 * Naturganic Inventory - small progressive enhancements (no inline scripts: CSP).
 * Every feature here is optional; pages and forms work without JavaScript.
 *
 *  - sidebar drawer on small screens and the user menu
 *  - toasts: one-time messages
 *  - [data-confirm] forms: ask in the shared dialog before submitting
 *  - submit buttons: show a spinner and block double submission
 *  - canvas[data-chart]: draws a Chart.js line/bar chart from a JSON block
 */
(function () {
    'use strict';

    // Money formatting with the currency symbol from System Settings (<meta name="currency-symbol">).
    window.ngcMoney = function (decimals) {
        var meta = document.querySelector('meta[name="currency-symbol"]');
        var symbol = meta && meta.content ? meta.content : '\u20B1';
        var nf = new Intl.NumberFormat('en-PH', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
        return { format: function (v) { v = Number(v) || 0; return (v < 0 ? '\u2212' : '') + symbol + nf.format(Math.abs(v)); } };
    };

    document.addEventListener('DOMContentLoaded', function () {
        // [data-copy="#input"]: copy a read-only value (one-time passwords and links).
        document.querySelectorAll('[data-copy]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = document.querySelector(btn.getAttribute('data-copy'));
                if (!target) { return; }
                target.select();
                var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 2000); };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(target.value).then(done, function () { document.execCommand('copy'); done(); });
                } else {
                    document.execCommand('copy');
                    done();
                }
            });
        });

        // ---------- Sidebar drawer ----------
        var sidebar = document.getElementById('sidebar');
        var sidebarBackdrop = document.getElementById('sidebar-backdrop');
        var sidebarToggles = document.querySelectorAll('[data-sidebar-toggle]');
        var setSidebar = function (open) {
            if (!sidebar) { return; }
            sidebar.classList.toggle('is-open', open);
            if (sidebarBackdrop) { sidebarBackdrop.hidden = !open; }
            document.body.classList.toggle('overflow-hidden', open);
            sidebarToggles.forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
        };
        sidebarToggles.forEach(function (btn) {
            btn.addEventListener('click', function () { setSidebar(!sidebar.classList.contains('is-open')); });
        });
        document.querySelectorAll('[data-sidebar-close]').forEach(function (el) {
            el.addEventListener('click', function () { setSidebar(false); });
        });
        if (sidebar) {
            // Keep the sidebar where the user left it across clicks and reloads.
            var sidebarScrollKey = 'ngc.sidebar.scrollTop';
            var saveSidebarScroll = function () {
                try { sessionStorage.setItem(sidebarScrollKey, String(sidebar.scrollTop)); } catch (e) {}
            };
            var restoreSidebarScroll = function () {
                try {
                    var saved = sessionStorage.getItem(sidebarScrollKey);
                    if (saved !== null) { sidebar.scrollTop = parseInt(saved, 10) || 0; }
                } catch (e) {}
            };
            restoreSidebarScroll();
            sidebar.addEventListener('scroll', saveSidebarScroll, { passive: true });
            sidebar.querySelectorAll('a').forEach(function (a) {
                a.addEventListener('click', function () {
                    saveSidebarScroll();
                    if (window.innerWidth < 1024) { setSidebar(false); }
                });
            });
            window.addEventListener('pageshow', restoreSidebarScroll);
        }

        // ---------- User menu ----------
        var dropdowns = [];
        document.querySelectorAll('[data-dropdown]').forEach(function (wrap) {
            var toggle = wrap.querySelector('[data-dropdown-toggle]');
            var menu = wrap.querySelector('[data-dropdown-menu]');
            if (!toggle || !menu) { return; }
            var close = function () { menu.hidden = true; toggle.setAttribute('aria-expanded', 'false'); };
            dropdowns.push(close);
            toggle.addEventListener('click', function (e) {
                e.stopPropagation();
                var willOpen = menu.hidden;
                dropdowns.forEach(function (fn) { fn(); });
                if (willOpen) { menu.hidden = false; toggle.setAttribute('aria-expanded', 'true'); }
            });
            menu.addEventListener('click', function (e) { e.stopPropagation(); });
        });
        document.addEventListener('click', function () { dropdowns.forEach(function (fn) { fn(); }); });

        // Escape closes the drawer, menus and dialog.
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') { return; }
            setSidebar(false);
            dropdowns.forEach(function (fn) { fn(); });
            closeConfirm();
        });

        // ---------- Toasts ----------
        document.querySelectorAll('[data-toast]').forEach(function (toast) {
            var remove = function () {
                toast.classList.add('is-hiding');
                setTimeout(function () { toast.remove(); }, 200);
            };
            var close = toast.querySelector('[data-toast-close]');
            if (close) { close.addEventListener('click', remove); }
            if (toast.getAttribute('data-toast-autohide') !== 'false') {
                setTimeout(remove, 6000);
            }
        });

        // ---------- Confirmation dialog ----------
        var modalEl = document.getElementById('confirmModal');
        var pendingForm = null;
        var lastSubmitter = null;
        var okBtn = document.getElementById('confirmModalOk');
        var closeConfirm = function () {
            if (!modalEl || modalEl.hidden) { return; }
            modalEl.hidden = true;
            modalEl.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('overflow-hidden');
            pendingForm = null;
            if (lastSubmitter) { lastSubmitter.focus(); lastSubmitter = null; }
        };
        window.ngcCloseConfirm = closeConfirm;
        if (modalEl && okBtn) {
            document.addEventListener('submit', function (e) {
                var form = e.target;
                if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) { return; }
                if (form.dataset.confirmed === '1') { return; }
                e.preventDefault();
                pendingForm = form;
                lastSubmitter = e.submitter || form.querySelector('button[type="submit"]');
                document.getElementById('confirmModalTitle').textContent = form.dataset.confirmTitle || 'Please confirm';
                document.getElementById('confirmModalBody').textContent = form.dataset.confirm;
                okBtn.textContent = form.dataset.confirmButton || 'Confirm';
                okBtn.className = 'btn btn-' + (form.dataset.confirmVariant || 'danger');
                modalEl.hidden = false;
                modalEl.setAttribute('aria-hidden', 'false');
                document.body.classList.add('overflow-hidden');
                okBtn.focus();
            }, true);
            okBtn.addEventListener('click', function () {
                if (!pendingForm) { closeConfirm(); return; }
                var form = pendingForm;
                form.dataset.confirmed = '1';
                modalEl.hidden = true;
                modalEl.setAttribute('aria-hidden', 'true');
                document.body.classList.remove('overflow-hidden');
                pendingForm = null;
                document.dispatchEvent(new CustomEvent('ngc:confirmed', { detail: { form: form } }));
                if (form.requestSubmit) { form.requestSubmit(lastSubmitter || undefined); } else { form.submit(); }
            });
            modalEl.querySelectorAll('[data-confirm-cancel]').forEach(function (el) {
                el.addEventListener('click', closeConfirm);
            });
        }

        // ---------- Loading state + double-submit protection ----------
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!(form instanceof HTMLFormElement) || e.defaultPrevented || form.method.toLowerCase() === 'get') { return; }
            if (form.dataset.submitting === '1') { e.preventDefault(); return; }
            form.dataset.submitting = '1';
            var btn = e.submitter || form.querySelector('button[type="submit"]');
            if (btn) {
                btn.classList.add('is-loading');
                btn.setAttribute('aria-busy', 'true');
                var spinner = document.createElement('span');
                spinner.className = 'spinner-border';
                spinner.setAttribute('aria-hidden', 'true');
                btn.prepend(spinner);
            }
            window.addEventListener('pageshow', function () {
                form.dataset.submitting = '';
                if (btn) {
                    btn.classList.remove('is-loading');
                    btn.removeAttribute('aria-busy');
                    var s = btn.querySelector('.spinner-border');
                    if (s) { s.remove(); }
                }
            }, { once: true });
        });

        // Print buttons
        document.querySelectorAll('[data-print]').forEach(function (btn) {
            btn.addEventListener('click', function () { window.print(); });
        });

        // Show cost field only for incoming stock on the adjustment form
        var adjType = document.getElementById('field-type');
        var costRow = document.getElementById('unit-cost-row');
        var adjProduct = document.getElementById('field-product-id');
        var adjQty = document.getElementById('field-qty');
        var adjName = document.getElementById('adjust-detail-name');
        var adjSku = document.getElementById('adjust-detail-sku');
        var adjStock = document.getElementById('adjust-detail-stock');
        var adjUnit = document.getElementById('adjust-detail-unit');
        var adjProjected = document.getElementById('adjust-projected');
        var adjFormula = document.getElementById('adjust-projection-formula');
        var adjWarning = document.getElementById('adjust-negative-warning');
        var adjNumber = new Intl.NumberFormat('en-PH');
        if (adjType && costRow) {
            var syncAdjustment = function () {
                var opt = adjProduct && adjProduct.selectedIndex >= 0 ? adjProduct.options[adjProduct.selectedIndex] : null;
                var decrease = adjType.value === 'adjustment_out';
                var counting = adjType.value === 'count';
                var stock = opt && /^\d+$/.test(opt.dataset.stock || '') ? parseInt(opt.dataset.stock, 10) : null;
                var qty = adjQty && /^\d+$/.test(adjQty.value.trim()) ? parseInt(adjQty.value.trim(), 10) : null;
                var unit = opt && opt.dataset.unit ? opt.dataset.unit : '';
                costRow.hidden = decrease || counting;
                if (adjName) { adjName.textContent = opt && opt.dataset.name ? opt.dataset.name : 'No product selected'; }
                if (adjSku) { adjSku.textContent = opt && opt.dataset.sku ? opt.dataset.sku : '\u2014'; }
                if (adjStock) { adjStock.textContent = stock === null ? '\u2014' : adjNumber.format(stock); }
                if (adjUnit) { adjUnit.textContent = unit || '\u2014'; }
                if (!adjProjected || !adjFormula || !adjWarning) { return; }
                adjProjected.classList.remove('text-red-600');
                if (stock === null) {
                    adjProjected.textContent = '\u2014';
                    adjFormula.textContent = 'Choose a product and quantity.';
                    adjWarning.hidden = true;
                    return;
                }
                if (qty === null) {
                    adjProjected.textContent = adjNumber.format(stock);
                    adjFormula.textContent = 'Enter a quantity.';
                    adjWarning.hidden = true;
                    return;
                }
                if (counting) {
                    var variance = stock - qty;
                    adjProjected.textContent = adjNumber.format(qty);
                    adjFormula.textContent = 'Expected ' + adjNumber.format(stock) + ', counted ' + adjNumber.format(qty)
                        + ': variance ' + (variance > 0 ? '+' : '') + adjNumber.format(variance)
                        + (variance > 0 ? ' (missing)' : variance < 0 ? ' (extra)' : ' (matches; nothing to record)');
                    adjWarning.hidden = true;
                    return;
                }
                var projected = decrease ? stock - qty : stock + qty;
                adjProjected.textContent = adjNumber.format(projected);
                adjFormula.textContent = adjNumber.format(stock) + (decrease ? ' \u2212 ' : ' + ') + adjNumber.format(qty) + ' = ' + adjNumber.format(projected) + (unit ? ' ' + unit : '');
                adjWarning.hidden = projected >= 0;
                adjProjected.classList.toggle('text-red-600', projected < 0);
            };
            adjType.addEventListener('change', syncAdjustment);
            if (adjProduct) { adjProduct.addEventListener('change', syncAdjustment); }
            if (adjQty) { adjQty.addEventListener('input', syncAdjustment); }
            syncAdjustment();
        }

        // Purchase entry: add/remove lines, live totals (the server recomputes everything)
        var poForm = document.getElementById('purchase-form');
        if (poForm) {
            var poBody = document.getElementById('po-lines-body');
            var poTpl = document.getElementById('po-line-template');
            var poAdd = document.getElementById('po-add-line');
            var poDisc = document.getElementById('field-discount');
            var poSub = document.getElementById('po-subtotal');
            var poTotal = document.getElementById('po-total');
            var poNext = 1000;
            var pesoFmt = window.ngcMoney(2);
            var stockFmt = new Intl.NumberFormat('en-PH');
            var toCents = function (v) {
                v = String(v || '').replace(/,/g, '').trim();
                if (!/^\d+(\.\d{0,2})?$/.test(v)) { return null; }
                var parts = v.split('.');
                return parseInt(parts[0], 10) * 100 + parseInt(((parts[1] || '') + '00').slice(0, 2), 10);
            };
            var poRecalc = function () {
                var sub = 0;
                poBody.querySelectorAll('.po-line').forEach(function (tr) {
                    var q = tr.querySelector('.po-qty').value.trim();
                    var c = toCents(tr.querySelector('.po-unit-cost').value);
                    var d = toCents(tr.querySelector('.po-discount').value) || 0;
                    var out = tr.querySelector('.po-line-total');
                    var select = tr.querySelector('.po-product');
                    var opt = select && select.selectedIndex >= 0 ? select.options[select.selectedIndex] : null;
                    var stock = opt && /^\d+$/.test(opt.dataset.stock || '') ? parseInt(opt.dataset.stock, 10) : null;
                    var currentOut = tr.querySelector('.po-current-stock');
                    var projectedOut = tr.querySelector('.po-projected-stock');
                    if (currentOut) { currentOut.textContent = stock === null ? '\u2014' : stockFmt.format(stock); }
                    if (projectedOut) {
                        if (stock === null || !/^\d+$/.test(q)) {
                            projectedOut.textContent = stock === null ? '\u2014' : stockFmt.format(stock);
                            projectedOut.classList.remove('text-red-600');
                        } else {
                            var projected = stock + parseInt(q, 10);
                            projectedOut.textContent = stockFmt.format(projected);
                            projectedOut.classList.toggle('text-red-600', projected < 0);
                        }
                    }
                    if (/^\d+$/.test(q) && c !== null) {
                        var t = parseInt(q, 10) * c - d;
                        out.textContent = pesoFmt.format(t / 100);
                        out.classList.toggle('text-red-600', t < 0);
                        sub += Math.max(0, t);
                    } else {
                        out.textContent = '\u2014';
                    }
                });
                var disc = toCents(poDisc.value) || 0;
                poSub.textContent = pesoFmt.format(sub / 100);
                poTotal.textContent = pesoFmt.format((sub - disc) / 100);
                poTotal.classList.toggle('text-red-600', sub - disc < 0);
            };
            poBody.addEventListener('input', poRecalc);
            poDisc.addEventListener('input', poRecalc);
            poBody.addEventListener('change', function (e) {
                if (!e.target.classList.contains('po-product')) { return; }
                var opt = e.target.selectedOptions[0];
                var cost = e.target.closest('tr').querySelector('.po-unit-cost');
                if (opt && opt.dataset.cost && cost.value === '') { cost.value = opt.dataset.cost; }
                poRecalc();
            });
            poBody.addEventListener('click', function (e) {
                var btn = e.target.closest('.po-remove');
                if (!btn) { return; }
                var tr = btn.closest('tr');
                if (poBody.querySelectorAll('.po-line').length > 1) {
                    tr.remove();
                } else {
                    tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
                    tr.querySelector('select').value = '';
                }
                poRecalc();
            });
            if (poAdd) {
                poAdd.hidden = false;
                poAdd.addEventListener('click', function () {
                    poBody.insertAdjacentHTML('beforeend', poTpl.innerHTML.replace(/__I__/g, String(poNext++)));
                    poBody.lastElementChild.querySelector('select').focus();
                    poRecalc();
                });
            }
            poRecalc();
        }

        // ---------- Charts ----------
        if (window.Chart) {
            document.querySelectorAll('canvas[data-chart]').forEach(function (canvas) {
                var source = document.getElementById(canvas.dataset.chart);
                if (!source) { return; }
                var cfg;
                try { cfg = JSON.parse(source.textContent); } catch (err) { return; }
                var peso = window.ngcMoney(0);
                new window.Chart(canvas, {
                    type: cfg.type || 'line',
                    data: {
                        labels: cfg.labels,
                        datasets: [{
                            label: cfg.label,
                            data: cfg.values,
                            borderColor: '#2e6b45',
                            backgroundColor: cfg.type === 'bar' ? 'rgba(46,107,69,.75)' : 'rgba(46,107,69,.12)',
                            fill: cfg.type !== 'bar',
                            tension: .3,
                            cubicInterpolationMode: 'monotone',
                            pointRadius: 2,
                            borderWidth: 2
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { display: false },
                            tooltip: { callbacks: { label: function (ctx) { return cfg.money ? peso.format(ctx.parsed.y) : ctx.parsed.y; } } }
                        },
                        scales: {
                            y: { beginAtZero: true, ticks: { callback: function (v) { return cfg.money ? peso.format(v) : v; } }, grid: { color: '#edf1ee' } },
                            x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } }
                        }
                    }
                });
            });
        }
    });
})();

/*
 * Point of sale screen (redesigned December 2026).
 *
 * Everything here is a preview: SaleService recalculates prices, discounts,
 * totals, stock and payment on the server and refuses the sale if anything
 * differs. Money is handled in whole centavos (integers), never floats.
 *
 * The cart is remembered per user AND per business (MAIN / KMB), so a cart
 * started in one business never appears in the other.
 */
(function () {
    'use strict';

    var form = document.getElementById('pos-form');
    if (!form) { return; }

    var dataNode = document.getElementById('pos-data');
    var data = JSON.parse((dataNode && dataNode.textContent) || '{}');
    var products = data.products || [];
    var byId = {};
    products.forEach(function (p) { byId[p.id] = p; });

    var el = function (id) { return document.getElementById(id); };
    var search = el('pos-search');
    var results = el('pos-results');
    var chips = el('pos-categories');
    var cartBody = el('pos-cart-body');
    var cartEmpty = el('pos-cart-empty');
    var submit = el('pos-submit');
    var orderDisc = el('field-order_discount');
    var amountPaid = el('field-amount_paid');
    var tendered = el('field-amount_tendered');
    var account = el('field-financial_account_id');
    var distSelect = el('field-distributor_id');
    var distSearch = el('pos-distributor-search');
    var distResults = el('pos-distributor-results');
    var distSelected = el('pos-distributor-selected');
    var distError = el('pos-distributor-error');
    var reference = el('field-reference_no');
    var quick = el('pos-quick');
    var money = window.ngcMoney(2);
    var storageKey = 'ngc.pos.cart.' + (data.business || 'MAIN') + '.' + (data.userId || 0);
    var cart = [];
    var category = '';
    var lastTotal = 0;

    var cents = function (v) {
        v = String(v === undefined || v === null ? '' : v).replace(/,/g, '').trim();
        if (!/^\d+(\.\d{0,2})?$/.test(v)) { return null; }
        var parts = v.split('.');
        return parseInt(parts[0], 10) * 100 + parseInt(((parts[1] || '') + '00').slice(0, 2), 10);
    };
    var fmt = function (c) { return money.format(c / 100); };
    var plain = function (c) { return (Math.floor(c / 100)) + '.' + ('0' + (c % 100)).slice(-2); };
    var escapeHtml = function (s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    };
    var initials = function (name) {
        var words = String(name || '').replace(/[^A-Za-z0-9 ]/g, ' ').trim().split(/\s+/);
        return ((words[0] || '?').charAt(0) + (words[1] ? words[1].charAt(0) : '')).toUpperCase();
    };
    var customerType = function () {
        var r = form.querySelector('input[name="customer_type"]:checked');
        return r ? r.value : 'walk_in';
    };
    var method = function () {
        var m = form.querySelector('input[name="payment_method"]:checked');
        return m ? m.value : 'cash';
    };
    var isDistributor = function () { return customerType() === 'distributor'; };
    var inCart = function (id) {
        return cart.reduce(function (n, line) { return line.id === id ? n + line.qty : n; }, 0);
    };

    // ------------------------------------------------------------ saved cart
    var readState = function () {
        var saved = null;
        try { saved = JSON.parse(window.localStorage.getItem(storageKey) || 'null'); } catch (e) { saved = null; }
        return saved && typeof saved === 'object' ? saved : {};
    };
    var initialState = function () {
        if (data.rejected) {
            return {
                cart: data.oldItems || [], customerType: data.oldCustomerType || 'walk_in', customerName: data.oldCustomerName || '',
                distributorId: data.oldDistributorId || '', orderDiscount: data.oldOrderDiscount || '', amountPaid: data.oldAmountPaid || '',
                amountTendered: data.oldAmountTendered || '', paymentMethod: data.oldPaymentMethod || '', referenceNo: data.oldReferenceNo || '',
                financialAccountId: data.oldFinancialAccountId || '', remarks: data.oldRemarks || ''
            };
        }
        var s = readState();
        return {
            cart: s.cart || [], customerType: s.customerType || data.oldCustomerType || 'walk_in', customerName: s.customerName || '',
            distributorId: s.distributorId || '', orderDiscount: s.orderDiscount || '', amountPaid: s.amountPaid || '',
            amountTendered: s.amountTendered || '', paymentMethod: s.paymentMethod || data.oldPaymentMethod || '', referenceNo: s.referenceNo || '',
            financialAccountId: s.financialAccountId || '', remarks: s.remarks || ''
        };
    };
    var normalizeCart = function (items) {
        var out = [];
        (Array.isArray(items) ? items : []).forEach(function (item) {
            if (!item || typeof item !== 'object') { return; }
            var id = parseInt(item.id !== undefined ? item.id : item.product_id, 10);
            var p = byId[id];
            if (!p || p.stock <= 0) { return; }          // not sold here (other business) or out of stock
            if (out.some(function (line) { return line.id === id; })) { return; }
            var q = parseInt(item.qty, 10);
            if (isNaN(q) || q < 1) { q = 1; }
            var discount = item.discount === undefined || item.discount === null ? '' : String(item.discount);
            out.push({ id: id, qty: Math.min(q, p.stock), discount: discount });
        });
        return out;
    };
    var persist = function () {
        try {
            window.localStorage.setItem(storageKey, JSON.stringify({
                cart: cart.map(function (line) { return { id: line.id, qty: line.qty, discount: line.discount }; }),
                customerType: customerType(), customerName: el('field-customer_name').value, distributorId: distSelect.value,
                orderDiscount: orderDisc.value, amountPaid: amountPaid.value, amountTendered: tendered.value, paymentMethod: method(),
                referenceNo: reference.value, financialAccountId: account ? account.value : '', remarks: el('field-remarks').value
            }));
        } catch (e) { return; }
    };
    var clearPersisted = function () {
        try { window.localStorage.removeItem(storageKey); } catch (e) { return; }
    };

    // ------------------------------------------------------------ distributors
    var renderDistResults = function () {
        var q = distSearch.value.trim().toLowerCase();
        var list = (data.distributors || []).filter(function (d) {
            return q === '' || d.name.toLowerCase().indexOf(q) !== -1;
        }).slice(0, 40);
        if (list.length === 0) {
            distResults.innerHTML = '<p class="px-3 py-2 text-sm text-slate-500">No distributor matches "' + escapeHtml(distSearch.value) + '".</p>';
            return;
        }
        distResults.innerHTML = list.map(function (d) {
            var active = String(d.id) === distSelect.value;
            return '<button type="button" role="listitem" class="pos-dist' + (active ? ' is-active' : '') + '" data-id="' + d.id + '">'
                + '<span class="min-w-0"><span class="block truncate font-semibold">' + escapeHtml(d.name) + '</span>'
                + (d.direct ? '<span class="block text-xs text-slate-500">direct</span>' : '') + '</span>'
                + '<span class="text-right text-xs">' + (d.balanceLabel ? '<span class="block text-amber-700">owes ' + escapeHtml(d.balanceLabel) + '</span>' : '')
                + '<span class="block text-slate-500">' + (d.credit ? 'credit allowed' : 'pay in full') + '</span></span></button>';
        }).join('');
    };
    var renderDistSelected = function () {
        var opt = distSelect.selectedOptions[0];
        distSelected.textContent = opt && opt.value ? 'Selected: ' + opt.text.trim() : 'No distributor selected';
    };
    var setSelectedDistributor = function (id) {
        var value = String(id === undefined || id === null ? '' : id);
        var found = Array.prototype.some.call(distSelect.options, function (o) { return o.value === value; });
        distSelect.value = found ? value : '';
        distSearch.value = '';
        renderDistResults();
        renderDistSelected();
    };

    // ------------------------------------------------------------ product grid
    var matches = function (p, q) {
        return q === '' || p.name.toLowerCase().indexOf(q) !== -1 || String(p.sku).toLowerCase().indexOf(q) !== -1
            || (p.barcode && String(p.barcode).toLowerCase().indexOf(q) !== -1);
    };
    var renderResults = function () {
        var q = search.value.trim().toLowerCase();
        var list = products.filter(function (p) {
            return matches(p, q) && (category === '' || p.category === category);
        }).slice(0, 120);
        if (list.length === 0) {
            results.innerHTML = products.length === 0 ? '' : '<p class="pos-empty">No product matches'
                + (q ? ' "' + escapeHtml(search.value) + '"' : '') + (category ? ' in ' + escapeHtml(category) : '') + '.</p>';
            return;
        }
        results.innerHTML = list.map(function (p) {
            var left = p.stock - inCart(p.id);
            var state = left <= 0 ? 'out' : (p.stock <= (p.reorder || 0) ? 'low' : 'ok');
            var stockText = left <= 0 ? (p.stock > 0 ? 'All in cart' : 'Out of stock') : left + ' left';
            return '<button type="button" class="pos-card is-' + state + '" role="listitem" data-id="' + p.id + '"' + (left <= 0 ? ' disabled' : '')
                + ' aria-label="Add ' + escapeHtml(p.name) + ', ' + escapeHtml(fmt(cents(p.price))) + ', ' + escapeHtml(stockText) + '">'
                + '<span class="pos-card-thumb" aria-hidden="true">' + escapeHtml(initials(p.name)) + '</span>'
                + '<span class="pos-card-name">' + escapeHtml(p.name) + '</span>'
                + '<span class="pos-card-sku">' + escapeHtml(p.sku) + '</span>'
                + '<span class="pos-card-foot"><span class="pos-card-price">' + fmt(cents(p.price)) + '</span>'
                + '<span class="pos-stock is-' + state + '">' + escapeHtml(stockText) + '</span></span>'
                + '</button>';
        }).join('');
    };

    // ------------------------------------------------------------ totals
    var recalc = function () {
        var sub = 0;
        var problems = false;
        var items = 0;
        cartBody.querySelectorAll('li[data-index]').forEach(function (li) {
            var line = cart[parseInt(li.dataset.index, 10)];
            var p = line && byId[line.id];
            if (!p) { return; }
            items += line.qty;
            var gross = line.qty * cents(p.price);
            var d = line.discount === '' ? 0 : cents(line.discount);
            var out = li.querySelector('[data-line-total]');
            var input = li.querySelector('.pos-disc');
            if (d === null || d > gross) {
                out.textContent = 'Check discount';
                out.classList.add('text-red-600');
                if (input) { input.classList.add('input-error'); }
                problems = true;
                return;
            }
            out.classList.remove('text-red-600');
            if (input) { input.classList.remove('input-error'); }
            out.textContent = fmt(gross - d);
            sub += gross - d;
        });
        var od = orderDisc.value === '' ? 0 : cents(orderDisc.value);
        if (od === null || od > sub) {
            problems = true;
            od = 0;
            orderDisc.classList.add('input-error');
        } else {
            orderDisc.classList.remove('input-error');
        }
        var total = sub - od;
        lastTotal = total;
        var dist = isDistributor();
        var paid = total;
        var amount = null;
        if (dist && amountPaid.value !== '') {
            amount = cents(amountPaid.value);
            paid = amount === null ? 0 : amount;
            if (amount === null || amount > total) {
                problems = true;
                amountPaid.classList.add('input-error');
            } else {
                amountPaid.classList.remove('input-error');
            }
        } else {
            amountPaid.classList.remove('input-error');
        }
        if (!dist) { paid = total; }

        el('pos-subtotal').textContent = fmt(sub);
        el('pos-total').textContent = fmt(total);
        el('pos-full').textContent = fmt(total);
        el('pos-paid').textContent = fmt(paid);
        el('pos-balance-row').hidden = !dist;
        if (dist) { el('pos-balance').textContent = fmt(Math.max(0, total - paid)); }
        el('pos-count').textContent = String(items);
        el('pos-mobile-count').textContent = String(items);
        el('pos-mobile-total').textContent = fmt(total);
        el('pos-mobile-bar').hidden = cart.length === 0;

        el('payment-details').hidden = paid <= 0 && cart.length > 0;
        var m = method();
        el('tendered-row').hidden = m !== 'cash';
        el('reference-row').hidden = m === 'cash';

        var change = el('pos-change');
        var changeRow = el('pos-change-row');
        changeRow.classList.remove('is-short', 'is-ok');
        if (m === 'cash' && tendered.value !== '' && paid > 0) {
            var t = cents(tendered.value);
            if (t === null || t < paid) {
                change.textContent = 'Short by ' + fmt(paid - (t || 0));
                changeRow.classList.add('is-short');
                tendered.classList.add('input-error');
                problems = true;
            } else {
                change.textContent = fmt(t - paid);
                changeRow.classList.add('is-ok');
                tendered.classList.remove('input-error');
            }
        } else {
            change.textContent = '—';
            tendered.classList.remove('input-error');
        }
        if (paid > 0 && m !== 'cash' && reference.value.trim() === '') {
            problems = true;
            reference.classList.add('input-error');
        } else {
            reference.classList.remove('input-error');
        }
        if (dist && distSelect.value === '') { problems = true; }
        if (dist && amount !== null && amount < total) {
            var opt = distSelect.selectedOptions[0];
            if (opt && opt.dataset.credit === '0') { problems = true; }
        }
        if (distError) { distError.hidden = !(dist && distSelect.value === ''); }
        renderDistSelected();
        renderQuick(paid, m);
        submit.disabled = cart.length === 0 || problems;
        submit.textContent = cart.length === 0 ? 'Complete sale' : 'Complete sale · ' + fmt(total);
    };

    // Quick cash amounts: exact, then the next round bills above the amount due.
    var renderQuick = function (due, m) {
        if (!quick) { return; }
        if (m !== 'cash' || due <= 0) { quick.innerHTML = ''; return; }
        var options = [due];
        [10000, 20000, 50000, 100000].forEach(function (step) {
            var v = Math.ceil(due / step) * step;
            if (v > due && options.indexOf(v) === -1 && options.length < 4) { options.push(v); }
        });
        quick.innerHTML = options.map(function (v, i) {
            return '<button type="button" class="pos-quick-btn" data-amount="' + plain(v) + '">' + (i === 0 ? 'Exact' : fmt(v)) + '</button>';
        }).join('');
    };

    // ------------------------------------------------------------ cart
    var renderCart = function () {
        cartBody.innerHTML = cart.map(function (line, i) {
            var p = byId[line.id];
            var atMax = line.qty >= p.stock;
            return '<li class="pos-line" data-index="' + i + '">'
                + '<input type="hidden" name="items[' + i + '][product_id]" value="' + p.id + '">'
                + '<input type="hidden" name="items[' + i + '][expected_price]" value="' + escapeHtml(p.price) + '">'
                + '<div class="pos-line-main"><div class="min-w-0"><div class="pos-line-name">' + escapeHtml(p.name) + '</div>'
                + '<div class="pos-line-meta">' + fmt(cents(p.price)) + (p.unit ? ' / ' + escapeHtml(p.unit) : '') + ' · ' + escapeHtml(p.sku) + '</div></div>'
                + '<output class="pos-line-total" data-line-total></output></div>'
                + '<div class="pos-line-controls">'
                + '<div class="pos-stepper"><button type="button" data-act="dec" aria-label="One less ' + escapeHtml(p.name) + '">−</button>'
                + '<input type="number" name="items[' + i + '][qty]" value="' + line.qty + '" min="1" max="' + p.stock + '" step="1" inputmode="numeric" aria-label="Quantity of ' + escapeHtml(p.name) + '">'
                + '<button type="button" data-act="inc" aria-label="One more ' + escapeHtml(p.name) + '"' + (atMax ? ' disabled' : '') + '>+</button></div>'
                + '<label class="pos-line-disc"><span>Disc.</span><input type="number" class="form-input pos-disc" name="items[' + i + '][discount]" value="' + escapeHtml(line.discount)
                + '" min="0" step="0.01" placeholder="0.00" inputmode="decimal" aria-label="Discount on ' + escapeHtml(p.name) + '"></label>'
                + '<button type="button" class="pos-remove" data-act="remove" aria-label="Remove ' + escapeHtml(p.name) + '">' + '×' + '</button>'
                + '</div>'
                + (atMax ? '<div class="pos-line-note">All ' + p.stock + ' in stock are in this order.</div>' : '')
                + '</li>';
        }).join('');
        cartEmpty.hidden = cart.length > 0;
        recalc();
        renderResults();
    };

    var add = function (id) {
        var p = byId[id];
        if (!p) { return; }
        var line = cart.find(function (l) { return l.id === id; });
        if (line) {
            if (line.qty < p.stock) { line.qty++; }
        } else if (p.stock > 0) {
            cart.push({ id: id, qty: 1, discount: '' });
        }
        renderCart();
        persist();
    };

    // ------------------------------------------------------------ events
    results.addEventListener('click', function (e) {
        var b = e.target.closest('.pos-card');
        if (b && !b.disabled) { add(parseInt(b.dataset.id, 10)); }
    });
    if (chips) {
        chips.addEventListener('click', function (e) {
            var b = e.target.closest('[data-category]');
            if (!b) { return; }
            category = b.dataset.category;
            chips.querySelectorAll('[data-category]').forEach(function (c) {
                var on = c === b;
                c.classList.toggle('is-active', on);
                c.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            renderResults();
        });
    }
    search.addEventListener('input', renderResults);
    search.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        var q = search.value.trim().toLowerCase();
        if (q === '') { return; }
        var exact = products.find(function (p) { return String(p.sku).toLowerCase() === q || (p.barcode && String(p.barcode).toLowerCase() === q); });
        var found = products.filter(function (p) { return matches(p, q); });
        var pick = exact || (found.length === 1 ? found[0] : null);
        if (pick) { add(pick.id); search.value = ''; renderResults(); }
    });

    distSearch.addEventListener('input', renderDistResults);
    distSearch.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        var first = distResults.querySelector('[data-id]');
        if (first) { first.click(); }
    });
    distResults.addEventListener('click', function (e) {
        var b = e.target.closest('[data-id]');
        if (!b) { return; }
        setSelectedDistributor(b.dataset.id);
        syncCustomer();
        persist();
    });

    cartBody.addEventListener('click', function (e) {
        var b = e.target.closest('[data-act]');
        if (!b) { return; }
        var i = parseInt(b.closest('li').dataset.index, 10);
        var line = cart[i];
        var p = byId[line.id];
        if (b.dataset.act === 'inc' && line.qty < p.stock) { line.qty++; }
        if (b.dataset.act === 'dec') { if (line.qty > 1) { line.qty--; } else { cart.splice(i, 1); } }
        if (b.dataset.act === 'remove') { cart.splice(i, 1); }
        renderCart();
        persist();
    });
    cartBody.addEventListener('change', function (e) {
        var li = e.target.closest('li');
        if (!li || !e.target.name || e.target.name.indexOf('[qty]') === -1) { return; }
        var line = cart[parseInt(li.dataset.index, 10)];
        var p = byId[line.id];
        var q = parseInt(e.target.value, 10);
        line.qty = isNaN(q) || q < 1 ? 1 : Math.min(q, p.stock);   // never more than in stock
        renderCart();
        persist();
    });
    cartBody.addEventListener('input', function (e) {
        var li = e.target.closest('li');
        if (li && e.target.classList.contains('pos-disc')) {
            cart[parseInt(li.dataset.index, 10)].discount = e.target.value;
            recalc();
            persist();
        }
    });
    if (quick) {
        quick.addEventListener('click', function (e) {
            var b = e.target.closest('[data-amount]');
            if (!b) { return; }
            tendered.value = b.dataset.amount;
            recalc();
            persist();
        });
    }

    var syncCustomer = function () {
        var dist = isDistributor();
        el('walk-in-fields').hidden = dist;
        el('distributor-fields').hidden = !dist;
        el('amount-paid-row').hidden = !dist;
        if (!dist) { amountPaid.value = ''; }
        var opt = distSelect.selectedOptions[0];
        var credit = opt && opt.dataset.credit === '1';
        el('credit-help').textContent = !opt || opt.value === '' ? 'Choose the distributor first.'
            : credit ? 'Blank = paid in full. Enter less, or 0, to put the rest on the distributor\'s account.'
            : 'This distributor must pay in full (no credit).';
        recalc();
    };

    var accountFor = { cash: 'cash', gcash: 'ewallet', bank_transfer: 'bank', cheque: 'bank' };
    var syncMethod = function (userChanged) {
        if (userChanged && account) {
            var want = accountFor[method()];
            var opt = Array.prototype.find.call(account.options, function (o) { return o.dataset.type === want; });
            if (opt) { account.value = opt.value; }
        }
        recalc();
    };

    form.querySelectorAll('input[name="customer_type"]').forEach(function (r) {
        r.addEventListener('change', function () { syncCustomer(); persist(); });
    });
    form.querySelectorAll('input[name="payment_method"]').forEach(function (r) {
        r.addEventListener('change', function () { syncMethod(true); persist(); });
    });
    [orderDisc, amountPaid, tendered, reference, el('field-customer_name'), el('field-remarks')].forEach(function (i) {
        i.addEventListener('input', function () { recalc(); persist(); });
    });
    if (account) { account.addEventListener('change', function () { recalc(); persist(); }); }
    el('pos-pay-full').addEventListener('click', function () { amountPaid.value = ''; recalc(); persist(); });

    el('pos-clear').addEventListener('click', function () {
        cart = [];
        orderDisc.value = '';
        tendered.value = '';
        clearPersisted();
        renderCart();
        search.focus();
    });

    form.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target !== submit) { e.preventDefault(); }
    });
    form.addEventListener('submit', function (e) {
        if (form.dataset.submitting === '1') { return; }
        recalc();
        if (submit.disabled) { e.preventDefault(); }
    });
    document.addEventListener('ngc:confirmed', function (e) {
        if (e.detail && e.detail.form === form) { clearPersisted(); }
    });

    // ------------------------------------------------------------ start
    var state = initialState();
    cart = normalizeCart(state.cart);
    el('field-customer_name').value = state.customerName || '';
    orderDisc.value = state.orderDiscount || '';
    amountPaid.value = state.amountPaid || '';
    tendered.value = state.amountTendered || '';
    reference.value = state.referenceNo || '';
    el('field-remarks').value = state.remarks || '';

    var chosenCustomer = null;
    form.querySelectorAll('input[name="customer_type"]').forEach(function (r) {
        if (r.value === state.customerType && !r.disabled) { chosenCustomer = r; }
    });
    (chosenCustomer || el('ct-walk')).checked = true;

    var chosenMethod = null;
    form.querySelectorAll('input[name="payment_method"]').forEach(function (r) {
        if (r.value === state.paymentMethod) { chosenMethod = r; }
    });
    chosenMethod = chosenMethod || form.querySelector('input[name="payment_method"]');
    if (chosenMethod) { chosenMethod.checked = true; }

    setSelectedDistributor(state.distributorId);
    if (account) {
        var hasAccount = Array.prototype.some.call(account.options, function (o) { return o.value === String(state.financialAccountId || ''); });
        account.value = hasAccount ? String(state.financialAccountId) : (account.options.length ? account.options[0].value : '');
    }
    syncCustomer();
    renderCart();
    persist();
}());

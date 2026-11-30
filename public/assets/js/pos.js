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
    var money = window.ngcMoney(2);
    var storageKey = 'ngc.pos.cart.' + (data.userId || 0);
    var cart = [];

    var cents = function (v) {
        v = String(v === undefined || v === null ? '' : v).replace(/,/g, '').trim();
        if (!/^\d+(\.\d{0,2})?$/.test(v)) { return null; }
        var parts = v.split('.');
        return parseInt(parts[0], 10) * 100 + parseInt(((parts[1] || '') + '00').slice(0, 2), 10);
    };
    var fmt = function (c) { return money.format(c / 100); };
    var escapeHtml = function (s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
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

    var readState = function () {
        var saved = null;
        try { saved = JSON.parse(window.localStorage.getItem(storageKey) || 'null'); } catch (e) { saved = null; }
        return saved && typeof saved === 'object' ? saved : {};
    };
    var initialState = function () {
        if (data.rejected) {
            return {
                cart: data.oldItems || [],
                customerType: data.oldCustomerType || 'walk_in',
                customerName: data.oldCustomerName || '',
                distributorId: data.oldDistributorId || '',
                orderDiscount: data.oldOrderDiscount || '',
                amountPaid: data.oldAmountPaid || '',
                amountTendered: data.oldAmountTendered || '',
                paymentMethod: data.oldPaymentMethod || '',
                referenceNo: data.oldReferenceNo || '',
                financialAccountId: data.oldFinancialAccountId || '',
                remarks: data.oldRemarks || ''
            };
        }
        var saved = readState();
        return {
            cart: saved.cart || [],
            customerType: saved.customerType || data.oldCustomerType || 'walk_in',
            customerName: saved.customerName || data.oldCustomerName || '',
            distributorId: saved.distributorId || data.oldDistributorId || '',
            orderDiscount: saved.orderDiscount || data.oldOrderDiscount || '',
            amountPaid: saved.amountPaid || data.oldAmountPaid || '',
            amountTendered: saved.amountTendered || data.oldAmountTendered || '',
            paymentMethod: saved.paymentMethod || data.oldPaymentMethod || '',
            referenceNo: saved.referenceNo || data.oldReferenceNo || '',
            financialAccountId: saved.financialAccountId || data.oldFinancialAccountId || '',
            remarks: saved.remarks || data.oldRemarks || ''
        };
    };
    var normalizeCart = function (items) {
        var out = [];
        (Array.isArray(items) ? items : []).forEach(function (item) {
            if (!item || typeof item !== 'object') { return; }
            var id = parseInt(item.id !== undefined ? item.id : item.product_id, 10);
            var p = byId[id];
            if (!p || p.stock <= 0) { return; }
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
                customerType: customerType(),
                customerName: el('field-customer_name').value,
                distributorId: distSelect.value,
                orderDiscount: orderDisc.value,
                amountPaid: amountPaid.value,
                amountTendered: tendered.value,
                paymentMethod: method(),
                referenceNo: reference.value,
                financialAccountId: account.value,
                remarks: el('field-remarks').value
            }));
        } catch (e) {
            return;
        }
    };
    var clearPersisted = function () {
        try { window.localStorage.removeItem(storageKey); } catch (e) { return; }
    };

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
            return '<button type="button" role="listitem" class="flex w-full items-start justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm hover:bg-slate-50' + (active ? ' bg-brand-50' : '') + '" data-id="' + d.id + '">'
                + '<span class="min-w-0"><span class="block font-semibold text-slate-900">' + escapeHtml(d.name) + '</span>'
                + (d.direct ? '<span class="block text-xs text-slate-500">direct</span>' : '') + '</span>'
                + '<span class="text-right text-xs">' + (d.balanceLabel ? '<span class="block text-amber-700">owes ' + escapeHtml(d.balanceLabel) + '</span>' : '')
                + (d.credit ? '<span class="block text-slate-500">credit allowed</span>' : '<span class="block text-slate-500">pay in full</span>') + '</span></button>';
        }).join('');
    };
    var renderDistSelected = function () {
        var opt = distSelect.selectedOptions[0];
        distSelected.textContent = opt && opt.value ? 'Selected: ' + opt.text : 'No distributor selected';
    };
    var setSelectedDistributor = function (id) {
        var value = String(id === undefined || id === null ? '' : id);
        var found = false;
        Array.prototype.forEach.call(distSelect.options, function (o) {
            if (o.value === value) { found = true; }
        });
        distSelect.value = found ? value : '';
        distSearch.value = '';
        renderDistResults();
        renderDistSelected();
    };

    var renderResults = function () {
        var q = search.value.trim().toLowerCase();
        var list = products.filter(function (p) {
            if (q === '') { return true; }
            return p.name.toLowerCase().indexOf(q) !== -1 || p.sku.toLowerCase().indexOf(q) !== -1
                || (p.barcode && p.barcode.toLowerCase().indexOf(q) !== -1);
        }).slice(0, 40);
        if (list.length === 0) {
            results.innerHTML = '<p class="text-sm text-slate-500">No product matches "' + escapeHtml(search.value) + '".</p>';
            return;
        }
        results.innerHTML = list.map(function (p) {
            var inCart = cart.reduce(function (n, line) { return line.id === p.id ? n + line.qty : n; }, 0);
            var left = p.stock - inCart;
            return '<button type="button" class="pos-product" role="listitem" data-id="' + p.id + '"' + (left <= 0 ? ' disabled' : '') + '>'
                + '<span class="pos-product-name">' + escapeHtml(p.name) + '</span>'
                + '<span class="pos-product-meta">' + escapeHtml(p.sku) + (p.category ? ' · ' + escapeHtml(p.category) : '') + '</span>'
                + '<span class="pos-product-price">' + fmt(cents(p.price)) + '</span>'
                + '<span class="pos-product-stock' + (left <= 0 ? ' text-red-600' : '') + '">' + (left <= 0 ? 'Out of stock' : left + ' in stock') + '</span>'
                + '</button>';
        }).join('');
    };

    var recalc = function () {
        var sub = 0;
        var problems = false;
        cartBody.querySelectorAll('tr').forEach(function (tr, i) {
            var line = cart[i];
            if (!line) { return; }
            var p = byId[line.id];
            if (!p) { return; }
            var gross = line.qty * cents(p.price);
            var d = line.discount === '' ? 0 : cents(line.discount);
            var out = tr.querySelector('[data-line-total]');
            var input = tr.querySelector('.pos-disc');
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
        el('pos-change-label').hidden = dist;
        el('pos-change-row').hidden = dist;
        el('pos-balance-label').hidden = !dist;
        el('pos-balance-row').hidden = !dist;
        if (dist) {
            el('pos-balance').textContent = fmt(Math.max(0, total - paid));
        }

        el('payment-details').hidden = paid <= 0;
        var m = method();
        el('tendered-row').hidden = m !== 'cash';
        el('reference-row').hidden = m === 'cash';

        var change = el('pos-change');
        if (!dist && m === 'cash' && tendered.value !== '') {
            var t = cents(tendered.value);
            if (t === null || t < paid) {
                change.textContent = 'Short by ' + fmt(paid - (t || 0));
                change.classList.add('text-red-600');
                tendered.classList.add('input-error');
                problems = true;
            } else {
                change.textContent = fmt(t - paid);
                change.classList.remove('text-red-600');
                tendered.classList.remove('input-error');
            }
        } else {
            change.textContent = '—';
            change.classList.remove('text-red-600');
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
        submit.disabled = cart.length === 0 || problems;
        submit.textContent = cart.length === 0 ? 'Complete sale' : 'Complete sale · ' + fmt(total);
    };

    var renderCart = function () {
        cartBody.innerHTML = cart.map(function (line, i) {
            var p = byId[line.id];
            return '<tr data-index="' + i + '">'
                + '<td class="col-product"><div class="font-semibold">' + escapeHtml(p.name) + '</div><div class="text-xs text-slate-500">' + fmt(cents(p.price)) + ' · ' + escapeHtml(p.sku) + ' · ' + p.stock + ' in stock</div>'
                + '<input type="hidden" name="items[' + i + '][product_id]" value="' + p.id + '">'
                + '<input type="hidden" name="items[' + i + '][expected_price]" value="' + escapeHtml(p.price) + '"></td>'
                + '<td class="col-qty text-center"><div class="pos-qty flex items-center justify-center">'
                + '<button type="button" class="btn btn-secondary btn-sm" data-act="dec" aria-label="One less">−</button>'
                + '<input type="number" class="form-input text-center" name="items[' + i + '][qty]" value="' + line.qty + '" min="1" max="' + p.stock + '" step="1" inputmode="numeric" aria-label="Quantity of ' + escapeHtml(p.name) + '">'
                + '<button type="button" class="btn btn-secondary btn-sm" data-act="inc" aria-label="One more"' + (line.qty >= p.stock ? ' disabled' : '') + '>+</button></div>'
                + (line.qty >= p.stock ? '<div class="mt-1 text-xs text-amber-700">All ' + p.stock + ' in stock</div>' : '') + '</td>'
                + '<td class="col-money num"><input type="number" class="form-input pos-disc text-right" name="items[' + i + '][discount]" value="' + escapeHtml(line.discount) + '" min="0" step="0.01" placeholder="0.00" aria-label="Discount on ' + escapeHtml(p.name) + '"></td>'
                + '<td class="col-money num"><output class="font-semibold" data-line-total></output></td>'
                + '<td class="col-remove num"><button type="button" class="btn btn-danger btn-sm" data-act="remove" aria-label="Remove ' + escapeHtml(p.name) + '">×</button></td>'
                + '</tr>';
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

    results.addEventListener('click', function (e) {
        var b = e.target.closest('.pos-product');
        if (b && !b.disabled) { add(parseInt(b.dataset.id, 10)); search.focus(); }
    });
    search.addEventListener('input', renderResults);
    search.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault();
        var q = search.value.trim().toLowerCase();
        if (q === '') { return; }
        var exact = products.find(function (p) { return p.sku.toLowerCase() === q || (p.barcode && p.barcode.toLowerCase() === q); });
        var matches = products.filter(function (p) {
            return p.name.toLowerCase().indexOf(q) !== -1 || p.sku.toLowerCase().indexOf(q) !== -1 || (p.barcode && p.barcode.toLowerCase().indexOf(q) !== -1);
        });
        var pick = exact || (matches.length === 1 ? matches[0] : null);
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
    distSelect.addEventListener('change', function () {
        setSelectedDistributor(distSelect.value);
        syncCustomer();
        persist();
    });

    cartBody.addEventListener('click', function (e) {
        var b = e.target.closest('[data-act]');
        if (!b) { return; }
        var i = parseInt(b.closest('tr').dataset.index, 10);
        var line = cart[i];
        var p = byId[line.id];
        if (b.dataset.act === 'inc' && line.qty < p.stock) { line.qty++; }
        if (b.dataset.act === 'dec') { line.qty > 1 ? line.qty-- : cart.splice(i, 1); }
        if (b.dataset.act === 'remove') { cart.splice(i, 1); }
        renderCart();
        persist();
    });
    cartBody.addEventListener('change', function (e) {
        var tr = e.target.closest('tr');
        if (!tr) { return; }
        var line = cart[parseInt(tr.dataset.index, 10)];
        var p = byId[line.id];
        if (e.target.name && e.target.name.indexOf('[qty]') !== -1) {
            var q = parseInt(e.target.value, 10);
            line.qty = isNaN(q) || q < 1 ? 1 : Math.min(q, p.stock);
            renderCart();
            persist();
        }
    });
    cartBody.addEventListener('input', function (e) {
        var tr = e.target.closest('tr');
        if (tr && e.target.classList.contains('pos-disc')) {
            cart[parseInt(tr.dataset.index, 10)].discount = e.target.value;
            recalc();
            persist();
        }
    });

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
    if (account) {
        account.addEventListener('change', function () { recalc(); persist(); });
    }
    el('pos-pay-full').addEventListener('click', function () {
        amountPaid.value = '';
        recalc();
        persist();
    });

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
    if (!chosenCustomer) { chosenCustomer = el('ct-walk'); }
    if (chosenCustomer) { chosenCustomer.checked = true; }

    var chosenMethod = null;
    form.querySelectorAll('input[name="payment_method"]').forEach(function (r) {
        if (r.value === state.paymentMethod) { chosenMethod = r; }
    });
    if (!chosenMethod) { chosenMethod = form.querySelector('input[name="payment_method"]'); }
    if (chosenMethod) { chosenMethod.checked = true; }

    setSelectedDistributor(state.distributorId);
    if (account) {
        var hasAccount = false;
        Array.prototype.forEach.call(account.options, function (o) {
            if (o.value === String(state.financialAccountId || '')) { hasAccount = true; }
        });
        account.value = hasAccount ? String(state.financialAccountId) : (account.options.length ? account.options[0].value : '');
    }
    syncCustomer();
    renderCart();
    persist();
}());

#!/usr/bin/env python3
"""
Browser test: the redesigned point of sale and the MAIN / KMB workspaces.

Runs real sales through the user interface in Chrome (Playwright) at desktop,
tablet and phone sizes, and checks every result in the database: stock moved
only in the workspace the sale was made in, the cart is kept per workspace,
duplicate clicks save one sale, change and credit are right.

Needs: a QA database (name ending in _qa) served at BASE, an Admin account
(QA_ADMIN / QA_PASSWORD) and the KMB products created by the QA setup script.

    DB_DATABASE=naturganic_pos_qa python3 tests/browser/pos_workspace_test.py
"""
import asyncio
import os
import subprocess
import sys

from playwright.async_api import async_playwright

BASE = os.environ.get('BASE', 'http://127.0.0.1:8080')
DB = os.environ.get('DB_DATABASE', 'naturganic_pos_qa')
USER = os.environ.get('QA_ADMIN', 'smoke_admin')
PASSWORD = os.environ.get('QA_PASSWORD', 'Smoke-Pass-2026x')
CHROME = os.environ.get('CHROME', '/usr/bin/google-chrome')
OUT = os.environ.get('SHOTS', '/home/claude/out/shots_rev')
if not DB.endswith('_qa'):
    sys.exit('Refusing to run against a database whose name does not end in _qa.')

results = []


def check(name, ok, detail=''):
    results.append(ok)
    print(('  ✓ ' if ok else '  ✗ ') + name + ('' if ok or not detail else f'  [{detail}]'))


def sql(q):
    out = subprocess.run(['mysql', '-ungc', '-psandboxpw', '-h127.0.0.1', DB, '-N', '-e', q],
                         capture_output=True, text=True).stdout.strip()
    return out


def stock(name):
    return int(sql(f"SELECT stock_qty FROM products WHERE name = '{name}'") or -1)


def orders():
    return int(sql('SELECT COUNT(*) FROM sales_orders'))


async def login(ctx):
    p = await ctx.new_page()
    errors = []
    p.on('pageerror', lambda e: errors.append(str(e)))
    await p.goto(BASE + '/adminowner')
    await p.fill('#field-identifier', USER)
    await p.fill('#field-password', PASSWORD)
    await p.click('button[type=submit]')
    await p.wait_for_load_state('networkidle')
    return p, errors


async def switch(p, code):
    current = (await p.locator('#biz-current').inner_text()).strip()
    if current == code:
        return
    await p.click('[data-workspace-switcher] [data-dropdown-toggle]')
    await p.click(f'[data-workspace-switch] input[value="{code}"] ~ button')
    await p.wait_for_load_state('networkidle')


async def clear_cart(p):
    if await p.locator('#pos-clear').is_visible():
        await p.click('#pos-clear')
    else:
        await p.evaluate("document.getElementById('pos-clear').click()")


async def complete(p, double=False):
    """Clicks Complete sale and confirms in the dialog (twice, quickly, when double)."""
    await p.click('#pos-submit')
    await p.wait_for_selector('#confirmModalOk', state='visible')
    if double:
        # Two clicks on OK and one more submit, in the same instant (an impatient double tap).
        await p.evaluate("""() => { const b = document.getElementById('confirmModalOk'); b.click(); b.click();
            const f = document.getElementById('pos-form'); try { f.requestSubmit(); } catch (e) {} }""")
    else:
        await p.click('#confirmModalOk')
    try:
        await p.wait_for_url('**/sales/*', timeout=15000)
    except Exception:
        pass   # a refused sale stays on /pos with the reason; the checks below report it
    await p.wait_for_load_state('networkidle')


async def main():
    async with async_playwright() as pw:
        br = await pw.chromium.launch(executable_path=CHROME)

        # ------------------------------------------------------------ desktop, MAIN
        print('Desktop 1440 px: MAIN walk-in cash sale')
        ctx = await br.new_context(viewport={'width': 1440, 'height': 900})
        p, errors = await login(ctx)
        check('Admin signs in at /adminowner and gets a dashboard', p.url.rstrip('/') == BASE, p.url)
        await switch(p, 'MAIN')
        await p.goto(BASE + '/pos')
        await clear_cart(p)
        tea, soap, coffee = 'SAMPLE Herbal Tea 100g', 'SAMPLE Organic Soap', 'KMB Coffee Beans 250g'
        s_tea, s_soap, s_coffee = stock(tea), stock(soap), stock(coffee)
        n0 = orders()
        names = await p.locator('.pos-product .pos-product-name').all_inner_texts()
        check('MAIN POS lists MAIN products only', tea in names and coffee not in names, str(names))
        await p.click(f'.pos-product:has-text("{tea}")')
        await p.click(f'.pos-product:has-text("{tea}")')
        await p.click(f'.pos-product:has-text("{soap}")')
        check('two cart lines, tea quantity 2', await p.locator('.pos-line').count() == 2
              and await p.input_value('input[name="items[0][qty]"]') == '2')
        await p.click('.pos-line:has-text("Organic Soap") [data-act="remove"]')
        check('remove a line', await p.locator('.pos-line').count() == 1)
        await p.click('.pos-line [data-act="inc"]')
        await p.click('.pos-line [data-act="dec"]')
        check('increase / decrease quantity', await p.input_value('input[name="items[0][qty]"]') == '2')
        await p.fill('#pos-barcode', 'NO-SUCH-CODE')
        await p.press('#pos-barcode', 'Enter')
        check('unknown barcode is reported, nothing added', 'No product with barcode' in await p.inner_text('#pos-scan-status')
              and await p.locator('.pos-line').count() == 1)
        await p.fill('#pos-barcode', 'KMB-BC-0001')
        await p.press('#pos-barcode', 'Enter')
        check('a KMB barcode is not found in MAIN', await p.locator('.pos-line').count() == 1)
        await p.fill('#pos-search', 'organic soap')
        check('search filters the cards', await p.locator('.pos-product').count() == 1)
        await p.fill('#pos-search', '')
        chips = p.locator('.pos-chip')
        if await chips.count() > 1:
            await chips.nth(1).click()
            check('category chip filters the cards', await p.locator('.pos-product').count() >= 1
                  and await chips.nth(1).get_attribute('aria-pressed') == 'true')
            await chips.nth(0).click()
        await p.fill('input[name="items[0][discount]"]', '10')
        await p.fill('#field-order_discount', '5')
        total = (await p.inner_text('#pos-total')).strip()
        check('discounts: 2 x 150 - 10 - 5 = 285.00', total.endswith('285.00'), total)
        await p.fill('#field-amount_tendered', '200')
        check('short cash is flagged and the sale cannot be completed', 'Short by' in await p.inner_text('#pos-change')
              and await p.is_disabled('#pos-submit'))
        await p.fill('#field-amount_tendered', '500')
        check('change 500 - 285 = 215.00', (await p.inner_text('#pos-change')).strip().endswith('215.00'))
        check('cart and Complete sale are visible without scrolling',
              await p.evaluate("(() => { const r = document.getElementById('pos-submit').getBoundingClientRect(); return r.bottom <= innerHeight && r.top >= 0; })()"))
        await p.screenshot(path=f'{OUT}/pos_flow_desktop_main.png')
        await complete(p, double=True)
        check('double confirm saves exactly one sale', orders() == n0 + 1, f'{orders() - n0} saved')
        last = sql("SELECT CONCAT(b.code, ' ', o.total, ' ', o.amount_paid) FROM sales_orders o JOIN businesses b ON b.id = o.business_id ORDER BY o.id DESC LIMIT 1")
        check('the sale is MAIN\'s, total 285.00, paid in full', last == 'MAIN 285.00 285.00', last)
        check('MAIN stock deducted (tea -2), soap and KMB stock unchanged',
              (stock(tea), stock(soap), stock(coffee)) == (s_tea - 2, s_soap, s_coffee), f'{stock(tea)} {stock(soap)} {stock(coffee)}')
        check('receipt page opens after the sale', '/sales/' in p.url and await p.locator('text=285.00').count() > 0, p.url)

        # ------------------------------------------------------------ cart kept per workspace
        print('Cart per workspace')
        await p.goto(BASE + '/pos')
        await p.click(f'.pos-product:has-text("{soap}")')
        await switch(p, 'KMB')
        check('switching with a cart asks nothing (the cart is kept)', await p.locator('#biz-current').inner_text() == 'KMB')
        await p.goto(BASE + '/pos')
        names = await p.locator('.pos-product .pos-product-name').all_inner_texts()
        check('KMB POS lists KMB products only', coffee in names and tea not in names, str(names))
        check('the MAIN cart does not appear in KMB', await p.locator('.pos-line').count() == 0)

        # ------------------------------------------------------------ KMB GCash sale by barcode
        print('Desktop: KMB GCash sale by barcode')
        n0, s_coffee, s_tea = orders(), stock(coffee), stock(tea)
        await p.fill('#pos-barcode', 'KMB-BC-0001')
        await p.press('#pos-barcode', 'Enter')
        check('barcode adds the KMB product', await p.locator('.pos-line').count() == 1
              and 'Added' in await p.inner_text('#pos-scan-status'))
        await p.click('.pos-methods label:has-text("GCash")')
        check('GCash needs a reference number first', await p.is_disabled('#pos-submit'))
        await p.fill('#field-reference_no', 'GC-QA-1')
        await complete(p)
        last = sql("SELECT CONCAT(b.code, ' ', o.order_number, ' ', o.total) FROM sales_orders o JOIN businesses b ON b.id = o.business_id ORDER BY o.id DESC LIMIT 1")
        check('the sale is KMB\'s, numbered KMB-..., 180.00', orders() == n0 + 1 and last.startswith('KMB KMB-SO-') and last.endswith(' 180.00'), last)
        check('only KMB stock moved', (stock(coffee), stock(tea)) == (s_coffee - 1, s_tea))
        pay = sql("SELECT CONCAT(p.payment_method, ' ', p.reference_no, ' ', a.name, ' ', b.code) FROM payments p JOIN financial_accounts a ON a.id = p.financial_account_id JOIN businesses b ON b.id = a.business_id ORDER BY p.id DESC LIMIT 1")
        check('payment recorded in a KMB account', pay.endswith(' KMB') and 'GC-QA-1' in pay, pay)
        await switch(p, 'MAIN')
        await p.goto(BASE + '/pos')
        check('back in MAIN, the MAIN cart is restored', await p.locator('.pos-line:has-text("Organic Soap")').count() == 1)

        # ------------------------------------------------------------ distributor partial payment (MAIN)
        print('Desktop: MAIN distributor sale on credit')
        await clear_cart(p)
        n0 = orders()
        bal0 = sql("SELECT COALESCE(SUM(o.total - o.amount_paid), 0) FROM sales_orders o JOIN distributors d ON d.id = o.distributor_id WHERE d.name = 'LANCE' AND o.status <> 'voided'")
        await p.click('.pos-segment label:has-text("Distributor")')
        await p.fill('#pos-distributor-search', 'LANCE')
        await p.click('#pos-distributor-results [data-id]')
        await p.click(f'.pos-product:has-text("{soap}")')
        await p.fill('#field-amount_paid', '40')
        bal = (await p.inner_text('#pos-balance')).strip()
        await complete(p)
        row = sql("SELECT CONCAT(o.total, ' ', o.amount_paid, ' ', d.name, ' ', b.code) FROM sales_orders o JOIN distributors d ON d.id = o.distributor_id JOIN businesses b ON b.id = o.business_id ORDER BY o.id DESC LIMIT 1")
        bal1 = sql("SELECT COALESCE(SUM(o.total - o.amount_paid), 0) FROM sales_orders o JOIN distributors d ON d.id = o.distributor_id WHERE d.name = 'LANCE' AND o.status <> 'voided'")
        check('distributor sale saved with 40.00 paid, rest on account', orders() == n0 + 1 and ' 40.00 LANCE MAIN' in row, row)
        unpaid = float(row.split()[0]) - 40 if row else -1
        check('the screen showed the remaining balance before saving (total - 40.00)', bal.endswith(f'{unpaid:,.2f}'), f'{bal} vs {unpaid:,.2f}')
        check('LANCE\'s balance grew by the unpaid part', round(float(bal1) - float(bal0), 2) == round(float(row.split()[0]) - 40, 2), f'{bal0} -> {bal1}')
        check('no JavaScript errors on desktop', errors == [], '; '.join(errors))
        await ctx.close()

        # ------------------------------------------------------------ tablet and phone
        for label, w, h in [('Tablet 820 px', 820, 1100), ('Phone 390 px', 390, 844), ('Small phone 320 px', 320, 640)]:
            print(f'{label}: walk-in cash sale through the cart sheet')
            ctx = await br.new_context(viewport={'width': w, 'height': h}, has_touch=w < 1024)
            p, errors = await login(ctx)
            await switch(p, 'MAIN')
            await p.goto(BASE + '/pos')
            await clear_cart(p)
            n0, s_tea = orders(), stock(tea)
            check('no sideways scrolling', await p.evaluate('document.documentElement.scrollWidth - innerWidth') == 0)
            check('cart is a closed sheet; bottom bar shows', not await p.locator('#pos-cart').is_visible() and await p.locator('[data-cart-open]').is_visible())
            await p.click(f'.pos-product:has-text("{tea}")')
            check('bottom bar shows count and total', '1 item' in await p.inner_text('#pos-mobile-count')
                  and (await p.inner_text('#pos-mobile-total')).strip().endswith('150.00'))
            await p.click('[data-cart-open]')
            await p.wait_for_timeout(300)
            check('the sheet opens with the cart', await p.locator('#pos-cart').is_visible() and await p.locator('.pos-line').count() == 1)
            box = await p.locator('#pos-submit').bounding_box()
            check('Complete sale reachable on screen', box is not None and box['y'] + box['height'] <= h, str(box))
            small = await p.evaluate("Math.min(...[...document.querySelectorAll('#pos-cart button, .pos-product')].filter(e => e.offsetParent).map(e => e.getBoundingClientRect().height))")
            check('touch targets at least 32 px tall', small >= 32, str(small))
            await p.fill('#field-amount_tendered', '200')
            await complete(p)
            check('sale saved, stock deducted by 1', orders() == n0 + 1 and stock(tea) == s_tea - 1, f'{orders() - n0} {stock(tea)}')
            await p.goto(BASE + '/pos')
            await p.screenshot(path=f"{OUT}/pos_flow_{w}.png")
            check('no JavaScript errors', errors == [], '; '.join(errors))
            await ctx.close()

        # ------------------------------------------------------------ unsaved-work guard on another page
        print('Workspace switch guard')
        ctx = await br.new_context(viewport={'width': 1280, 'height': 900})
        p, errors = await login(ctx)
        await switch(p, 'MAIN')
        await p.goto(BASE + '/products/create')
        await p.fill('#field-name', 'Half-typed product')
        await p.click('[data-workspace-switcher] [data-dropdown-toggle]')
        await p.click('[data-workspace-switch] button')
        await p.wait_for_selector('#confirmModalOk', state='visible')
        check('an edited form asks before switching', 'Switch workspace?' in await p.inner_text('#confirmModalTitle'))
        await p.click('button[data-confirm-cancel]')
        check('cancel keeps the workspace and the typed text', await p.locator('#biz-current').inner_text() == 'MAIN'
              and await p.input_value('#field-name') == 'Half-typed product')
        audit = sql("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.switched'")
        await p.click('[data-workspace-switcher] [data-dropdown-toggle]')
        await p.click('[data-workspace-switch] button')
        await p.click('#confirmModalOk')
        await p.wait_for_load_state('networkidle')
        check('confirming switches to KMB and is audited', await p.locator('#biz-current').inner_text() == 'KMB'
              and int(sql("SELECT COUNT(*) FROM audit_logs WHERE action = 'business.switched'")) == int(audit) + 1)
        await switch(p, 'MAIN')
        # While another form is on its way, the switcher is locked (no switch can race the save).
        await p.goto(BASE + '/products/create')
        # A dispatched submit event runs the page's handlers but does not send the form.
        await p.evaluate("""() => { const f = document.querySelector('main form[method="post"]');
            f.dataset.submitting = ''; f.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); }""")
        locked = await p.evaluate("document.querySelector('[data-workspace-switcher] [data-dropdown-toggle]').disabled")
        check('while a form is being sent, the switcher is locked', locked)
        await ctx.close()
        await br.close()

    print(f"\n{sum(results)} passed, {len(results) - sum(results)} failed")
    sys.exit(0 if all(results) else 1)


asyncio.run(main())

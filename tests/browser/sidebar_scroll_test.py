# Browser test for the sidebar scroll position (Playwright + Chrome).
# Usage: pip install playwright && python tests/browser/sidebar_scroll_test.py  (edit BASE and the login below)

import asyncio
from playwright.async_api import async_playwright
BASE='http://127.0.0.1:8080'
async def main():
    async with async_playwright() as p:
        br = await p.chromium.launch(executable_path='/usr/bin/google-chrome', args=['--no-sandbox'])
        res=[]; errs=[]
        def ok(name, cond, detail=''): res.append(cond); print(('  PASS ' if cond else '  FAIL ')+name+(f'  [{detail}]' if detail and not cond else ''))
        ctx = await br.new_context(viewport={'width':1366,'height':620})
        pg = await ctx.new_page(); pg.on('pageerror', lambda e: errs.append(str(e))); pg.on('console', lambda m: errs.append(m.text) if m.type=='error' else None)
        await pg.goto(BASE+'/adminowner'); await pg.fill('#field-identifier','old_admin'); await pg.fill('#field-password','Old-Owner-2026!'); await pg.click('button[type=submit]'); await pg.wait_for_load_state('networkidle')
        st = lambda: pg.evaluate("document.getElementById('sidebar').scrollTop")
        maxs = await pg.evaluate("(s=>s.scrollHeight-s.clientHeight)(document.getElementById('sidebar'))")
        print('desktop: sidebar scrollable by', maxs, 'px')
        await pg.evaluate("document.getElementById('sidebar').scrollTop = 400"); await pg.wait_for_timeout(150)
        await pg.reload(); await pg.wait_for_load_state('networkidle')
        ok('refresh keeps the menu position (400)', abs(await st()-400) <= 2, await st())
        await pg.click('#sidebar a:has-text("Product cost history")'); await pg.wait_for_load_state('networkidle')
        ok('opening another page from the menu keeps the position', abs(await st()-400) <= 2, await st())
        vis = await pg.evaluate("(()=>{const s=document.getElementById('sidebar').getBoundingClientRect(),a=document.querySelector('#sidebar .nav-link.active').getBoundingClientRect();return a.top>=s.top&&a.bottom<=s.bottom})()")
        ok('the current page is highlighted and visible in the menu', vis)
        ok('the page itself starts at the top (main content not affected)', await pg.evaluate('window.scrollY') == 0)
        await pg.evaluate("document.getElementById('sidebar').scrollTop = 999"); await pg.wait_for_timeout(150)
        bottom = await st()
        await pg.click('#sidebar a:has-text("Settings")'); await pg.wait_for_load_state('networkidle')
        ok('scrolled to the bottom, opened Settings: still at the bottom', abs(await st()-bottom) <= 2, f'{await st()} vs {bottom}')
        await pg.go_back(); await pg.wait_for_load_state('networkidle')
        ok('browser Back keeps the position', abs(await st()-bottom) <= 2, await st())
        await pg.go_forward(); await pg.wait_for_load_state('networkidle')
        ok('browser Forward keeps the position', abs(await st()-bottom) <= 2, await st())
        # a page whose active item would be hidden at the saved position: scroll menu to top, open a bottom item via URL
        await pg.evaluate("document.getElementById('sidebar').scrollTop = 0"); await pg.wait_for_timeout(150)
        await pg.goto(BASE+'/health'); await pg.wait_for_load_state('networkidle')
        vis = await pg.evaluate("(()=>{const a=document.querySelector('#sidebar .nav-link.active'); if(!a) return 'no active'; const s=document.getElementById('sidebar').getBoundingClientRect(),r=a.getBoundingClientRect();return r.top>=s.top&&r.bottom<=s.bottom})()")
        ok('opening a page by address brings its (hidden) menu item into view', vis is True, vis)
        # main content scrolling is independent
        await pg.goto(BASE+'/reports'); await pg.wait_for_load_state('networkidle'); before = await st()
        await pg.mouse.move(900, 400); await pg.mouse.wheel(0, 600); await pg.wait_for_timeout(300)
        ok('scrolling the page does not move the menu', abs(await st()-before) <= 2 and await pg.evaluate('window.scrollY') > 0)
        # mobile drawer
        m = await br.new_context(viewport={'width':390,'height':700}, storage_state=await ctx.storage_state(), is_mobile=True, has_touch=True)
        mp = await m.new_page(); mp.on('pageerror', lambda e: errs.append('mobile: '+str(e)))
        await mp.goto(BASE+'/'); await mp.wait_for_load_state('networkidle')
        await mp.click('[data-sidebar-toggle]'); await mp.wait_for_timeout(300)
        await mp.evaluate("document.getElementById('sidebar').scrollTop = 300"); await mp.wait_for_timeout(150)
        await mp.click('#sidebar a:has-text("Distributor inventory")'); await mp.wait_for_load_state('networkidle')
        await mp.click('[data-sidebar-toggle]'); await mp.wait_for_timeout(300)
        ms = await mp.evaluate("document.getElementById('sidebar').scrollTop")
        ok('mobile: reopening the menu on the next page keeps the position', abs(ms-300) <= 2, ms)
        ok('desktop and mobile positions are kept separately', await mp.evaluate("sessionStorage.getItem('ngc.sidebar.scroll.mobile')") is not None)
        await mp.screenshot(path='/home/claude/shots/20_mobile_menu.png')
        ok('no JavaScript errors', errs == [], '; '.join(errs[:3]))
        print(f"{sum(res)} passed, {len(res)-sum(res)} failed")
        await br.close()
asyncio.run(main())

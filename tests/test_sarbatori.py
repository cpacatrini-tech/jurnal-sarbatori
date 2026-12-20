"""Test de capăt la capăt pentru jurnalul meselor de sărbători (Playwright).

Rulare: python3 tests/test_sarbatori.py http://127.0.0.1:8098 PAROLA_ADMIN
Nu-l rula pe serverul de producție: creează participanți și date de test.
"""
import asyncio, re
from playwright.async_api import async_playwright
import sys
B=(sys.argv[1] if len(sys.argv)>1 else 'http://127.0.0.1:8098').rstrip('/')
PAROLA=sys.argv[2] if len(sys.argv)>2 else PAROLA
async def main():
    async with async_playwright() as p:
        br=await p.chromium.launch(); errs=[]
        a=await (await br.new_context(viewport={'width':1200,'height':900})).new_page()
        await a.goto(B+'/admin/index.php'); await a.fill('input[name=parola]','admin-test-123'); await a.click('text=Intră')
        if await a.locator('text=Aplică migrațiile').count(): await a.click('text=Aplică migrațiile')
        cfg_ok = await a.locator('text=app.config.json e în regulă').count()
        print('config valid în panou:', bool(cfg_ok))
        if not cfg_ok: print(await a.inner_text('main'))
        await a.goto(B+'/admin/index.php?p=participanti'); await a.fill('input[name=numar]','2'); await a.fill('input[name=grup]','autoetnografie'); await a.click('text=Generează coduri')
        codes=re.findall(r'[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}', await a.inner_text('main')); code=codes[0]
        c=await br.new_context(viewport={'width':390,'height':844},is_mobile=True,has_touch=True,locale='ro-RO')
        pg=await c.new_page(); pg.on('pageerror',lambda e:errs.append(str(e))); pg.on('console',lambda m: errs.append(m.text) if m.type=='error' else None)
        await pg.goto(B+'/'); await pg.fill('#cod',code); await pg.click('text=Intră')
        await pg.wait_for_selector('#acord'); await pg.screenshot(path='/tmp/s1.png',full_page=True)
        await pg.check('#acord'); await pg.click('text=Continui'); await pg.wait_for_selector('.tip-nou')
        await pg.wait_for_timeout(500); await pg.screenshot(path='/tmp/s2.png',full_page=True)
        # masa: show_if ascuns la început
        await pg.click('.tip-nou >> nth=0')
        hidden0=await pg.locator('[data-field=ce_s_a_schimbat]').is_hidden()
        await pg.click('text="Crăciunul"'); await pg.click('text=La părinți sau la socri'); await pg.fill('#f_cati','9')
        await pg.click('text=Mama sau soacra'); await pg.click('text=Fiecare a adus ceva')
        await pg.fill('#f_feluri','Sarmale cu mămăligă, cozonac, salată de boeuf, friptură de porc, țuică.')
        await pg.click('text=Puțin diferită')
        shown=await pg.locator('[data-field=ce_s_a_schimbat]').is_visible()
        await pg.fill('#f_ce_s_a_schimbat','Anul ăsta a gătit și fratele meu, prima dată.')
        await pg.click('text=Bucuria de a fi împreună'); await pg.click('text=Nostalgie')
        await pg.screenshot(path='/tmp/s3.png',full_page=True)
        await pg.click('text=Salvează'); await pg.wait_for_selector('.tip-nou'); await pg.wait_for_timeout(600)
        # online: azi nimic → fără alte câmpuri
        await pg.click('.tip-nou >> nth=2')
        h1=await pg.locator('[data-field=platforma]').is_hidden()
        await pg.click('text=Da, ceva mi-a atras atenția'); v1=await pg.locator('[data-field=platforma]').is_visible()
        await pg.click('text=Azi nimic'); h2=await pg.locator('[data-field=platforma]').is_hidden()
        await pg.screenshot(path='/tmp/s4.png',full_page=True)
        await pg.click('text=Salvează'); await pg.wait_for_selector('.tip-nou'); await pg.wait_for_timeout(600)
        # notează acum
        await pg.click('.tip-nou >> nth=1'); await pg.click('text=Pregătiri sau gătit'); await pg.fill('#f_text','Am pus aluatul de cozonac la crescut.'); await pg.click('text=Salvează'); await pg.wait_for_selector('.tip-nou'); await pg.wait_for_timeout(800)
        await pg.screenshot(path='/tmp/s5.png',full_page=True)
        dict_btn=await pg.evaluate("!!(window.SpeechRecognition||window.webkitSpeechRecognition)")
        print('show_if ascuns→vizibil:',hidden0,shown,'| online ascuns/vizibil/ascuns:',h1,v1,h2,'| dictare disponibilă în Chromium de test:',dict_btn)
        csv=(await (await a.request.get(B+'/admin/index.php?p=export&tip=masa&format=csv')).body()).decode('utf-8-sig')
        print('CSV masa:\n',csv[:600])
        csv2=(await (await a.request.get(B+'/admin/index.php?p=export&tip=online&format=csv')).body()).decode('utf-8-sig')
        print('CSV online:\n',csv2[:300])
        print('erori:',[e for e in errs if 'fonts' not in e])
        await br.close()
asyncio.run(main())

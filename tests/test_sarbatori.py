"""Test de capăt la capăt pentru jurnalul meselor de sărbători (Playwright, telefon emulat).

Rulare: python3 tests/test_sarbatori.py http://127.0.0.1:8098 PAROLA_ADMIN
Nu-l rula pe serverul de producție: creează participanți și date de test.
"""
import asyncio
import re
import sys

from playwright.async_api import async_playwright

B = (sys.argv[1] if len(sys.argv) > 1 else 'http://127.0.0.1:8098').rstrip('/')
PAROLA = sys.argv[2] if len(sys.argv) > 2 else 'admin-test-123'
rez = []


def check(nume, ok, detaliu=''):
    rez.append(ok)
    print(('OK   ' if ok else 'EȘEC ') + nume + (f'  [{detaliu}]' if detaliu and not ok else ''))


async def main():
    async with async_playwright() as p:
        br = await p.chromium.launch()
        erori = []
        a = await (await br.new_context(viewport={'width': 1200, 'height': 900})).new_page()
        await a.goto(B + '/admin/index.php')
        await a.fill('input[name=parola]', PAROLA)
        await a.click('text=Intră')
        if await a.locator('text=Aplică migrațiile').count():
            await a.click('text=Aplică migrațiile')
        check('panou: app.config.json valid', await a.locator('text=app.config.json e în regulă').count() > 0)
        await a.goto(B + '/admin/index.php?p=participanti')
        await a.fill('input[name=numar]', '1')
        await a.fill('input[name=grup]', 'test')
        await a.click('text=Generează coduri')
        coduri = re.findall(r'\b[A-Z0-9]{3}-[A-Z0-9]{3}\b', await a.inner_text('main'))
        check('cod de participant scurt (6 caractere)', len(coduri) == 1, str(coduri))

        c = await br.new_context(viewport={'width': 390, 'height': 844}, is_mobile=True, has_touch=True, locale='ro-RO')
        pg = await c.new_page()
        pg.on('pageerror', lambda e: erori.append(str(e)))
        await pg.goto(B + '/')
        await pg.fill('#cod', coduri[0].lower())
        await pg.click('text=Intră')
        await pg.wait_for_selector('#acord')
        await pg.check('#acord')
        await pg.click('text=Continui')
        await pg.wait_for_selector('text=Despre tine')
        check('„Despre tine” apare o dată, după acord', await pg.locator('[data-field=gen]').count() == 1)
        await pg.click('[data-field=varsta] >> text=30–44')
        await pg.click('[data-field=locuiesti] >> text=Cu copii')
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('text=Încă un pas')
        check('ecranul de început: instalare și memento', await pg.locator('.install-card').count() == 1 and await pg.locator('.push-card').count() == 1)
        await pg.screenshot(path='/tmp/t_setup.png', full_page=True)
        await pg.click('text=Gata, mergi la jurnal')
        await pg.wait_for_selector('.tip-nou')
        check('ecranul principal fără cardurile de instalare și memento', await pg.locator('.install-card, .push-card').count() == 0)
        await pg.reload()
        await pg.wait_for_selector('.tip-nou')
        check('ecranul de început nu mai apare a doua oară', await pg.locator('text=Încă un pas').count() == 0)
        await pg.wait_for_timeout(400)
        etichete = await pg.eval_on_selector_all('.tip-nou strong', 'e=>e.map(x=>x.textContent)')
        check('ordinea: Pregătiri, Descrie o masă, Am văzut online, Seara', etichete == ['Pregătiri', 'Descrie o masă', 'Am văzut online', 'Seara, pe scurt'], str(etichete))
        check('profil pe ecranul principal, fără calendar', await pg.locator('.memento').count() == 0 and await pg.locator('.profil-card').count() == 1)
        await pg.screenshot(path='/tmp/t_acasa.png', full_page=True)

        # Masa: ocazia propusă după dată, alcool condiționat, opțiuni exclusive
        await pg.click('.tip-nou >> nth=1')
        bifat = await pg.eval_on_selector('[data-field=ocazia]', 'e=>[...e.querySelectorAll("input")].findIndex(i=>i.checked)')
        check('ocazia e propusă după dată', bifat >= 0, str(bifat))
        check('textele au cel puțin 2 rânduri (în afară de descrierea pozei)', await pg.eval_on_selector_all('#app input:not([type]):not([id$=_descriere]), #app input[type=text]:not([id$=_descriere])', 'e=>e.length') == 0)
        check('întrebările despre alcool sunt ascunse la început', await pg.locator('[data-field=alcool_loc]').is_hidden())
        await pg.click('[data-field=moment] >> text=Cină')
        check('localitatea apare doar pentru „Altă localitate”', await pg.locator('[data-field=localitate]').is_hidden())
        await pg.click('[data-field=loc_oras] >> text=Altă localitate')
        await pg.fill('#f_localitate', 'Brașov')
        ordine = await pg.eval_on_selector_all('.formular .camp', 'e=>e.map(x=>x.dataset.field)')
        check('fotografia e printre primele întrebări', ordine.index('foto') < ordine.index('unde'), str(ordine[:4]))
        check('fără generații, proveniență, post, sursa alcoolului', not any(x in ordine for x in ['generatii', 'provenienta', 'post', 'alcool_sursa', 'cati', 'cand', 'nou_ce']))
        check('contorul de răspunsuri', 'răspunse' in await pg.inner_text('.bara-salvare .contor'))
        # ciorna: ieșim din formular și revenim
        await pg.click('.bara-sus .inapoi')
        await pg.wait_for_selector('.tip-nou')
        await pg.click('.tip-nou >> nth=1')
        check('ciorna se păstrează', await pg.input_value('#f_localitate') == 'Brașov')
        await pg.click('[data-field=unde] >> text=La hotel, pensiune sau cabană')
        await pg.click('[data-field=gatit] >> text=Gazdele (pensiune, prieteni)')
        await pg.click('[data-field=regim] >> text=Vegetarian sau vegan')
        await pg.fill('#f_feluri', 'Ciorbă de burtă, sarmale, cozonac cu nucă.')
        await pg.click('[data-field=bauturi] >> text=Vin fiert')
        check('alcoolul deschide întrebările lui', await pg.locator('[data-field=alcool_loc]').is_visible())
        await pg.click('[data-field=alcool_loc] >> text=Doar pentru un toast')
        await pg.click('[data-field=in_timpul] >> text=Am discutat')
        await pg.click('[data-field=in_timpul] >> text=Doar am mâncat')
        sel = await pg.eval_on_selector_all('[data-field=in_timpul] input:checked', 'e=>e.length')
        check('„Doar am mâncat” le debifează pe celelalte', sel == 1, str(sel))
        await pg.click('[data-field=emotii] >> text=Bucurie')
        await pg.click('[data-field=emotii] >> text=Nostalgie')
        await pg.screenshot(path='/tmp/t_masa.png', full_page=True)
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('.tip-nou')
        fulgi = await pg.locator('.fulg').count()
        check('ninsoarea apare după salvare', fulgi > 0, str(fulgi))
        await pg.wait_for_timeout(500)

        # Seara și pregătirile
        check('capitolul completat azi apare colorat', await pg.locator('.tip-nou.azi').count() == 1 and '✓ azi: 1' in await pg.inner_text('.tip-nou.azi'))
        await pg.click('.tip-nou >> nth=3')
        await pg.click('[data-field=ziua] .puncte label >> nth=3')
        await pg.fill('#f_cel_mai_bun', 'Sarmalele mamei')
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('.tip-nou')
        await pg.click('.tip-nou >> nth=0')
        await pg.click('[data-field=ce] >> text=Copt (cozonac, prăjituri)')
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('.tip-nou')
        await pg.wait_for_timeout(800)

        # Datele mele: mementoul se poate porni sau opri de aici
        await pg.click('text=Datele mele')
        check('„Datele mele” are secțiunea Memento seara', await pg.locator('text=Memento seara').count() == 1)
        await pg.click('.bara-sus .inapoi')
        await pg.wait_for_selector('.tip-nou')

        # Profilul
        await pg.click('.profil-card')
        txt = await pg.inner_text('#app')
        check('profilul arată masa, localitatea, emoțiile și felul zilei', all(x in txt for x in ['Mese descrise', 'Brașov', 'Bucurie', 'Sarmalele mamei']), txt[:300])
        await pg.screenshot(path='/tmp/t_profil.png', full_page=True)

        csv = (await (await a.request.get(B + '/admin/index.php?p=export&tip=masa&format=csv')).body()).decode('utf-8-sig')
        check('exportul are coloanele noi', all(x in csv.splitlines()[0] for x in ['loc_oras', 'localitate', 'regim_vegetarian', 'bauturi_vin_fiert', 'alcool_loc', 'emotii_nostalgie']))
        check('fără erori în pagină', not erori, str(erori))
        await br.close()
    print(f'\n{sum(rez)}/{len(rez)} verificări trecute.')
    sys.exit(0 if all(rez) else 1)

asyncio.run(main())

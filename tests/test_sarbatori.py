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
        await a.goto(B + '/admin/index.php?p=participanti')
        check('codul se vede și după ce închizi pagina', coduri[0] in await a.inner_text('main'))
        await a.click('button:has-text("Marchează dat")')
        check('codul poate fi marcat „Dat”', await a.locator('.stare.dat').count() == 1)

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
        await pg.wait_for_selector('.card-principal')
        check('ecranul principal fără cardurile de instalare și memento', await pg.locator('.install-card, .push-card').count() == 0)
        await pg.reload()
        await pg.wait_for_selector('.card-principal')
        check('ecranul de început nu mai apare a doua oară', await pg.locator('text=Încă un pas').count() == 0)
        placi = await pg.eval_on_selector_all('.placa .placa-text', 'e=>e.map(x=>x.textContent.trim())')
        check('celelalte capitole: Pregătiri, Online, Revezi ziua', placi == ['Pregătiri și cumpărături', 'Ce ai văzut online?', 'Revizuiește ziua de azi'], str(placi))
        check('prima pagină: ziua, acțiunea principală, activitatea, profilul', all([await pg.locator('.zi-mare').count() == 1, 'Notează masa' in await pg.inner_text('.card-principal'), await pg.locator('.activitate .zi').count() == 7, await pg.locator('.profil-mic .cerc').count() == 1]))
        await pg.screenshot(path='/tmp/t_acasa.png', full_page=True)

        # 1. Notează masa: pasul 1 (fotografie, ocazie, moment), apoi „Mai departe”
        await pg.click('.card-principal')
        await pg.wait_for_selector('[data-field=moment]')
        campuri = await pg.eval_on_selector_all('.formular .camp:not([hidden])', 'e=>e.map(x=>x.dataset.field)')
        check('pasul 1: felul mesei, descrierea, fotografia, evenimentul', campuri == ['moment', 'descriere', 'foto', 'ocazia'], str(campuri))
        check('descrierea are dictare', await pg.locator('[data-field=descriere] .dicteaza').count() == 1)
        await pg.fill('#f_descriere', 'Prânz la pensiune, cu toată familia.')
        check('fotografia: buton pentru cameră și buton pentru galerie', await pg.locator('[data-field=foto] input[capture]').count() == 1 and await pg.locator('[data-field=foto] .foto-buton').count() == 2)
        from PIL import Image as _I
        _I.new('RGB', (640, 480), (190, 120, 70)).save('/tmp/test_masa.jpg')
        await pg.set_input_files('[data-field=foto] input:not([capture])', '/tmp/test_masa.jpg')
        await pg.wait_for_selector('[data-field=foto] .foto img')
        check('bara de pași: 1 din 5', await pg.locator('.pasi i').count() == 5 and await pg.locator('.pasi i.plin').count() == 1)
        bifat = await pg.eval_on_selector('[data-field=ocazia]', 'e=>[...e.querySelectorAll("input")].findIndex(i=>i.checked)')
        check('ocazia e propusă după dată', bifat >= 0, str(bifat))
        check('fără „Salvează acum / completez mai târziu”', await pg.locator('text=completez mai târziu').count() == 0 and await pg.locator('text=Gata, atât').count() == 1)
        await pg.click('[data-field=moment] >> text=Prânz')
        await pg.click('text=Mai departe')

        # 2. Locul și oamenii
        await pg.wait_for_selector('[data-field=unde]')
        check('pasul 2 din 5', await pg.locator('.pasi i.plin').count() == 2)
        check('nu se propune „la fel” când nu există o masă anterioară', await pg.locator('.la-fel').count() == 0)
        check('localitatea apare doar pentru „Altă localitate”', await pg.locator('[data-field=localitate]').is_hidden())
        await pg.click('[data-field=loc_oras] >> text=Altă localitate')
        await pg.fill('#f_localitate', 'Brașov')
        await pg.click('[data-field=unde] >> text=La hotel, pensiune sau cabană')
        await pg.click('[data-field=cine] >> text=Copiii')
        await pg.click('[data-field=gatit] >> text=Gazdele (pensiune, prieteni)')
        await pg.click('text=Mai departe')

        # 3. Mâncarea
        await pg.wait_for_selector('#f_feluri')
        check('textele au cel puțin 2 rânduri', await pg.eval_on_selector_all('#app input:not([type]):not([id$=_descriere]), #app input[type=text]:not([id$=_descriere])', 'e=>e.length') == 0)
        await pg.fill('#f_feluri', 'Ciorbă de burtă, sarmale, cozonac cu nucă.')
        await pg.click('[data-field=regim] >> text=Vegetarian sau vegan')
        await pg.click('text=Mai departe')

        # 4. Băuturile, cu alcoolul condiționat
        await pg.wait_for_selector('[data-field=bauturi]')
        check('întrebarea despre alcool e ascunsă la început', await pg.locator('[data-field=alcool_loc]').is_hidden())
        await pg.click('[data-field=bauturi] >> text=Sucuri acidulate (cola, fanta)')
        check('sucurile acidulate nu deschid întrebarea despre alcool', await pg.locator('[data-field=alcool_loc]').is_hidden())
        await pg.click('[data-field=bauturi] >> text=Vin')
        check('alcoolul deschide întrebarea lui', await pg.locator('[data-field=alcool_loc]').is_visible())
        await pg.click('[data-field=alcool_loc] >> text=Doar pentru un toast')
        await pg.click('text=Mai departe')

        # 5. Cum a fost; „Gata” la final
        await pg.wait_for_selector('[data-field=in_timpul]')
        await pg.click('[data-field=in_timpul] >> text=Am discutat')
        await pg.click('[data-field=in_timpul] >> text=Doar am mâncat')
        sel = await pg.eval_on_selector_all('[data-field=in_timpul] input:checked', 'e=>e.length')
        check('„Doar am mâncat” le debifează pe celelalte', sel == 1, str(sel))
        check('la întrebările cu mai multe răspunsuri scrie „Poți bifa mai multe”', 'Poți bifa mai multe' in await pg.inner_text('[data-field=emotii]'))
        check('ultimul pas: „Gata”, fără „Gata, atât”', await pg.locator('text=Gata, atât').count() == 0)
        await pg.click('[data-field=emotii] >> text=Bucurie')
        await pg.click('[data-field=emotii] >> text=Nostalgie')
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('#toast.vizibil')
        check('după salvare: prima pagină și mesajul „Gata, am salvat prânzul de azi.”', 'Gata, am salvat prânzul de azi.' in await pg.inner_text('#toast') and await pg.locator('.card-principal').count() == 1)

        # A doua masă: doar pasul 1, apoi „Gata, atât”
        await pg.click('.card-principal')
        await pg.wait_for_selector('[data-field=moment]')
        await pg.click('[data-field=moment] >> text=Cină')
        await pg.click('text=Gata, atât')
        await pg.wait_for_selector('.rand-masa >> nth=1')
        check('mesele de azi: prânzul complet, cina cu „Continuă”', await pg.locator('.rand-masa').count() == 2 and await pg.locator('.rand-masa >> nth=0 >> .rand-dreapta.gata').count() == 1 and 'Continuă' in await pg.inner_text('.rand-masa >> nth=1'))

        # Același fel de masă, a doua oară azi: se continuă, nu se dublează
        await pg.click('.card-principal')
        await pg.wait_for_selector('[data-field=moment]')
        await pg.click('[data-field=moment] >> text=Prânz')
        await pg.click('text=Gata, atât')
        await pg.wait_for_selector('.rand-masa')
        await pg.wait_for_timeout(400)
        check('prânzul notat din nou nu apare de două ori', await pg.locator('.rand-masa').count() == 2)
        check('„Continuă” spune cât mai e', 'Mai ai' in await pg.inner_text('.rand-masa >> nth=1'))

        # Corectarea unei mese de azi și „Completezi la fel…?”
        await pg.click('.rand-masa >> nth=1')
        await pg.wait_for_selector('.la-fel')
        check('„Continuă” duce la primul pas necompletat (2 din 5)', await pg.locator('.pasi i.plin').count() == 2)
        await pg.click('.la-fel button')
        check('„Da, la fel” completează locul și oamenii', await pg.input_value('#f_localitate') == 'Brașov' and await pg.locator('[data-field=unde] input:checked').count() == 1)
        await pg.click('text=Gata, atât')
        await pg.wait_for_selector('.card-principal')
        await pg.wait_for_timeout(300)
        ogl = await pg.inner_text('.profil-mic')
        check('pe cardul profilului: unde au fost cele mai multe mese', 'la hotel, pensiune sau cabană (2 din 2)' in ogl, ogl)

        # 5. Seara: revedem ziua; pregătirile
        await pg.click('.placa >> nth=2')
        await pg.wait_for_selector('.revedere')
        check('seara arată ce s-a notat azi', await pg.locator('.revedere .rand-zi').count() == 2)
        check('fără „Un gând despre ziua de azi”', await pg.locator('[data-field=gand]').count() == 0)
        await pg.click('[data-field=ziua] .puncte label >> nth=3')
        await pg.fill('#f_cel_mai_bun', 'Sarmalele mamei')
        await pg.screenshot(path='/tmp/t_seara.png', full_page=True)
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('.placa')
        await pg.click('.placa >> nth=0')
        await pg.click('[data-field=ce] >> text=Copt (cozonac, prăjituri)')
        await pg.click('.bara-salvare button')
        await pg.wait_for_selector('.placa-sageata.gata')
        check('capitolele notate azi au bifă', await pg.locator('.placa-sageata.gata').count() == 2)
        await pg.wait_for_timeout(800)

        # Datele mele: mementoul se poate porni sau opri de aici
        await pg.click('button.eu')
        check('„Datele mele” are secțiunea Notificările zilnice', await pg.locator('text=Notificările zilnice').count() == 1)
        await pg.click('.bara-sus .inapoi')
        await pg.wait_for_selector('.card-principal')

        # Profilul
        await pg.click('.profil-mic')
        txt = await pg.inner_text('#app')
        check('profilul arată mesele, localitatea, emoțiile și felul zilei', all(x in txt for x in ['Mese descrise', 'Brașov', 'Bucurie', 'Sarmalele mamei']), txt[:300])
        await pg.screenshot(path='/tmp/t_profil.png', full_page=True)

        await a.goto(B + '/admin/index.php?p=participanti')
        check('după intrare, codul apare „A intrat”', await a.locator('.stare.intrat').count() == 1)

        # Panoul: pagina de analiză
        for v, txt in [('completare', 'Participant'), ('distributii', 'Ce eveniment sau ce zi e?'), ('galerie', 'Fotografii'), ('texte', 'Ciorbă de burtă'), ('participant', 'Alege un participant')]:
            await a.goto(B + '/admin/index.php?p=analiza&v=' + v)
            check(f'analiza „{v}” se deschide', txt in await a.inner_text('main'))
        await a.goto(B + '/admin/index.php?p=analiza&v=galerie')
        check('galeria are fotografia mesei', await a.locator('.galerie img').count() >= 1)
        await a.goto(B + '/admin/index.php?p=analiza&v=distributii&tip=masa&f=moment&val=2')
        check('filtrul pe un răspuns (doar prânzurile)', 'Doar înregistrările' in await a.inner_text('main'))
        await a.goto(B + '/admin/index.php?p=analiza&v=completare')
        await a.click('table.grila a >> nth=0')
        check('cronologia unui participant', 'Prânz la pensiune' in await a.inner_text('main'))
        texte = (await (await a.request.get(B + '/admin/index.php?p=analiza&v=export-texte')).body()).decode('utf-8-sig')
        check('exportul de texte pentru NVivo/MAXQDA', texte.splitlines()[0].startswith('participant,data,ora,tip,ocazia') and 'Ciorbă de burtă' in texte)

        x = await (await a.request.get(B + '/admin/index.php?p=export&format=xlsx')).body()
        open('/tmp/test_toate.xlsx', 'wb').write(x)
        import openpyxl
        wb = openpyxl.load_workbook('/tmp/test_toate.xlsx')
        check('Excel: foile Participanți, capitolele și Texte', wb.sheetnames == ['Participanți', 'Pregătiri și cumpărături', 'Descrie o masă', 'Ce ai văzut online', 'Revizuiește ziua de azi', 'Texte'], str(wb.sheetnames))
        pr = [[c.value for c in r] for r in wb['Participanți'].iter_rows()]
        check('Excel: participantul cu vârsta și numărul de mese', pr[1][0].startswith('P') and '30–44' in pr[1] and 'Nr. descrie o masă' in pr[0], str(pr[:2]))
        ms = [[c.value for c in r] for r in wb['Descrie o masă'].iter_rows()]
        check('Excel: mesele cu etichete (Prânz, Brașov)', len(ms) == 3 and 'Prânz' in ms[1] and 'Brașov' in ms[1], str(ms[1][:8]))
        sr = [[c.value for c in r] for r in wb['Revizuiește ziua de azi'].iter_rows()]
        check('Excel: nota de seară e număr', isinstance(sr[1][3], (int, float)), str(sr[1]))

        csv = (await (await a.request.get(B + '/admin/index.php?p=export&tip=masa&format=csv')).body()).decode('utf-8-sig')
        check('exportul are coloanele noi', all(x in csv.splitlines()[0] for x in ['loc_oras', 'localitate', 'regim_vegetarian', 'bauturi_acidulate', 'alcool_loc', 'emotii_nostalgie']))
        check('fără erori în pagină', not erori, str(erori))
        await br.close()
    print(f'\n{sum(rez)}/{len(rez)} verificări trecute.')
    sys.exit(0 if all(rez) else 1)

asyncio.run(main())

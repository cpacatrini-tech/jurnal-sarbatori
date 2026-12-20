# Mesele de sărbători

Jurnal etnografic al meselor de sărbători (22 decembrie 2026 – 7 ianuarie 2027), cercetare doctorală, Universitatea din București. Construit cu șablonul `app-studio`.

Pornită din șablonul `app-studio`. Se publică automat la `https://cultresearch.ro/aicult/sarbatori/` la fiecare push pe `main`.

- **Aplicația:** `https://cultresearch.ro/aicult/sarbatori/`
- **Panoul de administrare:** `https://cultresearch.ro/aicult/sarbatori/admin/`
- **Ce colectează și cum:** `public/app.config.json`
- **Fișa aplicației:** `docs/fisa.md`

## Configurare (o singură dată)

În GitHub → Settings → Secrets and variables → Actions:

- **Secrets:** `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `APP_SECRET`, `ADMIN_PASSWORD`, opțional `ANTHROPIC_API_KEY`;
- **Variables:** `TABLE_PREFIX`, `SERVER_DIR`, opțional `MAIL_FROM` și `AI_MODEL`.

După prima publicare: intră în panou → „Bază de date” → „Aplică migrațiile”.

## Testare locală

```bash
(cd public && php -S 127.0.0.1:8098)
python3 tests/test_sarbatori.py http://127.0.0.1:8098 <parola-admin-de-test>
```

E nevoie de un `public/config.php` local, care nu intră în git. Pașii completi sunt în skill-ul `stack-cult` din pluginul `app-studio`.

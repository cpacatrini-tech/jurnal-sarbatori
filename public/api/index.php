<?php
// API-ul aplicației. Rutele se dau prin ?r=..., ca să meargă fără rescrieri de URL.
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/ai.php';
require dirname(__DIR__) . '/lib/push.php';

security_headers();

$route = (string)($_GET['r'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    switch ("$method $route") {

        // Definiția publică a aplicației: ce vede interfața. Fără secrete.
        case 'GET config':
            $def = app_def();
            json_out([
                'app' => $def['app'],
                'auth' => $def['auth'] ?? ['mode' => 'code'],
                'consent' => $def['consent'],
                'entry_types' => $def['entry_types'],
                'ai' => ['enabled' => ai_enabled(), 'label' => $def['ai']['label'] ?? 'Întreabă'],
                'profile' => $def['profile'] ?? null,
                'reminder' => isset($def['reminder'], $def['app']['period']) ? [
                    'button' => $def['reminder']['button'] ?? null,
                    'time' => $def['reminder']['time'] ?? '20:00',
                    'title' => $def['reminder']['title'] ?? ($def['app']['name'] ?? ''),
                    'text' => $def['reminder']['text'] ?? '',
                    'slots' => array_map(fn($x) => ['id' => $x['id'] ?? '', 'time' => $x['time'] ?? '', 'title' => $x['title'] ?? null, 'text' => $x['text'] ?? ''], reminder_slots()),
                    'summary' => $def['reminder']['summary'] ?? null,
                    'push' => !empty($def['reminder']['push']) && push_supported(),
                    'calendar' => ($def['reminder']['calendar'] ?? true) !== false,
                ] : null,
            ]);

        case 'POST auth/code':
            if (!rate_limit('code', 10, 900)) {
                fail(429, 'Prea multe încercări. Încearcă din nou peste 15 minute.');
            }
            $in = json_in();
            $code = normalize_code((string)($in['code'] ?? ''));
            if (strlen($code) !== code_length()) {
                fail(400, 'Codul are ' . code_length() . ' caractere.');
            }
            $user = q_one('SELECT * FROM ' . t('users') . ' WHERE code_hash = ? AND deleted_at IS NULL', [secret_hash($code)]);
            if (!$user) {
                fail(401, 'Cod necunoscut. Verifică-l și încearcă din nou.');
            }
            json_out(['token' => issue_session((int)$user['id'])]);

        case 'POST auth/email/request':
            if (!rate_limit('email_req', 5, 900)) {
                fail(429, 'Prea multe cereri. Încearcă din nou peste 15 minute.');
            }
            $email = strtolower(trim((string)(json_in()['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                fail(400, 'Adresa de email nu pare corectă.');
            }
            $code = (string)random_int(100000, 999999);
            q('INSERT INTO ' . t('login_codes') . ' (email, code_hash, created_at, expires_at) VALUES (?, ?, ?, ?)',
                [$email, secret_hash($email . '|' . $code), now_utc(), gmdate('Y-m-d H:i:s', time() + 900)]);
            if (!send_login_email($email, $code)) {
                fail(500, 'Nu am putut trimite emailul. Încearcă din nou.');
            }
            json_out(['sent' => true]);

        case 'POST auth/email/verify':
            if (!rate_limit('email_ver', 20, 900)) {
                fail(429, 'Prea multe încercări. Încearcă din nou peste 15 minute.');
            }
            $in = json_in();
            $email = strtolower(trim((string)($in['email'] ?? '')));
            $code = preg_replace('/\D/', '', (string)($in['code'] ?? '')) ?? '';
            $row = q_one('SELECT * FROM ' . t('login_codes') . ' WHERE email = ? AND used_at IS NULL AND expires_at > ?
                          ORDER BY id DESC LIMIT 1', [$email, now_utc()]);
            if (!$row || (int)$row['attempts'] >= 5) {
                fail(401, 'Codul a expirat. Cere unul nou.');
            }
            if (!hash_equals($row['code_hash'], secret_hash($email . '|' . $code))) {
                q('UPDATE ' . t('login_codes') . ' SET attempts = attempts + 1 WHERE id = ?', [(int)$row['id']]);
                fail(401, 'Cod greșit.');
            }
            q('UPDATE ' . t('login_codes') . ' SET used_at = ? WHERE id = ?', [now_utc(), (int)$row['id']]);
            $user = find_or_create_email_user($email);
            json_out(['token' => issue_session((int)$user['id'])]);

        case 'POST auth/logout':
            q('DELETE FROM ' . t('sessions') . ' WHERE token_hash = ?', [secret_hash(session_token())]);
            json_out(['ok' => true]);

        case 'GET me':
            $user = require_user();
            $c = active_consent((int)$user['id']);
            json_out([
                'pseudonym' => $user['pseudonym'],
                'email' => $user['email'],
                'consent' => [
                    'accepted' => $c !== null,
                    'version' => $c['version'] ?? null,
                    'current' => $c !== null && $c['version'] === consent_version(),
                ],
            ]);

        case 'POST consent':
            $user = require_user();
            $in = json_in();
            if (($in['version'] ?? '') !== consent_version() || empty($in['accept'])) {
                fail(400, 'Acordul trebuie dat pentru versiunea curentă a textului.');
            }
            q('UPDATE ' . t('consents') . ' SET withdrawn_at = ? WHERE user_id = ? AND withdrawn_at IS NULL', [now_utc(), (int)$user['id']]);
            q('INSERT INTO ' . t('consents') . ' (user_id, version, accepted_at) VALUES (?, ?, ?)', [(int)$user['id'], consent_version(), now_utc()]);
            json_out(['ok' => true]);

        case 'POST consent/withdraw':
            $user = require_user();
            q('UPDATE ' . t('consents') . ' SET withdrawn_at = ? WHERE user_id = ? AND withdrawn_at IS NULL', [now_utc(), (int)$user['id']]);
            json_out(['ok' => true]);

        case 'GET entries':
            $user = require_user();
            require_consent($user);
            $rows = q_all('SELECT id, client_uuid, type, data, created_at FROM ' . t('entries') . '
                           WHERE user_id = ? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 500', [(int)$user['id']]);
            foreach ($rows as &$r) {
                $r['data'] = json_decode($r['data'], true);
                $r['created_at'] = $r['created_at'] . 'Z';
            }
            json_out(['entries' => $rows]);

        case 'POST entries':
            $user = require_user();
            require_consent($user);
            $in = json_in();
            $uuid = (string)($in['client_uuid'] ?? '');
            if (!preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
                fail(400, 'Identificator lipsă.');
            }
            $existing = q_one('SELECT id, type, created_at FROM ' . t('entries') . ' WHERE user_id = ? AND client_uuid = ? AND deleted_at IS NULL', [(int)$user['id'], $uuid]);
            // "update": true completează o înregistrare existentă (de exemplu, detaliile unei mese notate în grabă).
            // Se poate doar în 36 de ore de la creare; altfel cererea se tratează ca un duplicat.
            $isUpdate = $existing && !empty($in['update']) && $existing['type'] === (string)($in['type'] ?? '')
                && strtotime($existing['created_at'] . ' UTC') > time() - 36 * 3600;
            if ($existing && !$isUpdate) {
                json_out(['id' => (int)$existing['id'], 'duplicate' => true]);
            }
            $type = entry_type((string)($in['type'] ?? ''));
            if (!$type) {
                fail(400, 'Tip de înregistrare necunoscut.');
            }
            [$data, $errors] = validate_entry($type, is_array($in['data'] ?? null) ? $in['data'] : []);
            if ($errors) {
                fail(422, 'Unele câmpuri nu sunt completate corect.', ['fields' => $errors]);
            }
            foreach ($type['fields'] as $f) {
                if ($f['type'] === 'photo' && !empty($data[$f['id']])) {
                    $ids = $data[$f['id']];
                    $marks = implode(',', array_fill(0, count($ids), '?'));
                    $owned = q_one('SELECT COUNT(*) AS n FROM ' . t('files') . " WHERE user_id = ? AND id IN ($marks)",
                        array_merge([(int)$user['id']], $ids));
                    if ((int)$owned['n'] !== count($ids)) {
                        fail(400, 'Fotografie necunoscută.');
                    }
                }
            }
            if ($isUpdate) {
                q('UPDATE ' . t('entries') . ' SET data = ?, received_at = ? WHERE id = ?',
                    [json_encode($data, JSON_UNESCAPED_UNICODE), now_utc(), (int)$existing['id']]);
                json_out(['id' => (int)$existing['id'], 'updated' => true]);
            }
            $created = strtotime((string)($in['created_at'] ?? '')) ?: time();
            $created = min($created, time() + 300);
            q('INSERT INTO ' . t('entries') . ' (user_id, client_uuid, type, data, created_at, received_at) VALUES (?, ?, ?, ?, ?, ?)',
                [(int)$user['id'], strtolower($uuid), $type['id'], json_encode($data, JSON_UNESCAPED_UNICODE),
                    gmdate('Y-m-d H:i:s', $created), now_utc()]);
            json_out(['id' => last_id()], 201);

        case 'POST entries/delete':
            $user = require_user();
            $id = (int)(json_in()['id'] ?? 0);
            $row = q_one('SELECT data FROM ' . t('entries') . ' WHERE id = ? AND user_id = ?', [$id, (int)$user['id']]);
            if (!$row) {
                fail(404, 'Înregistrare inexistentă.');
            }
            delete_entry_files((int)$user['id'], json_decode($row['data'], true) ?: []);
            q('DELETE FROM ' . t('entries') . ' WHERE id = ?', [$id]);
            json_out(['ok' => true]);

        case 'POST upload':
            $user = require_user();
            require_consent($user);
            if (!rate_limit('upload', 60, 3600)) {
                fail(429, 'Prea multe fotografii într-o oră.');
            }
            $f = $_FILES['photo'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                fail(400, 'Fotografia nu a ajuns pe server.');
            }
            $maxBytes = (int)cfg('max_upload_bytes', 8 * 1024 * 1024);
            if ($f['size'] > $maxBytes) {
                fail(413, 'Fotografia e prea mare.');
            }
            $info = @getimagesize($f['tmp_name']);
            $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!$info || !isset($types[$info['mime']])) {
                fail(415, 'Sunt acceptate doar imagini JPG, PNG sau WEBP.');
            }
            $name = bin2hex(random_bytes(16)) . '.' . $types[$info['mime']];
            if (!move_uploaded_file($f['tmp_name'], storage_dir() . '/' . $name)) {
                fail(500, 'Fotografia nu a putut fi salvată.');
            }
            q('INSERT INTO ' . t('files') . ' (user_id, stored_name, mime, size, created_at) VALUES (?, ?, ?, ?, ?)',
                [(int)$user['id'], $name, $info['mime'], (int)$f['size'], now_utc()]);
            json_out(['id' => last_id()], 201);

        case 'GET file':
            $user = require_user();
            $row = q_one('SELECT * FROM ' . t('files') . ' WHERE id = ? AND user_id = ?', [(int)($_GET['id'] ?? 0), (int)$user['id']]);
            if (!$row) {
                fail(404, 'Fișier inexistent.');
            }
            send_file($row);

        case 'GET me/export':
            $user = require_user();
            $uid = (int)$user['id'];
            $entries = q_all('SELECT type, data, created_at FROM ' . t('entries') . ' WHERE user_id = ? ORDER BY created_at', [$uid]);
            foreach ($entries as &$e) {
                $e['data'] = json_decode($e['data'], true);
            }
            header('Content-Disposition: attachment; filename="datele-mele.json"');
            json_out([
                'aplicatie' => app_def()['app']['name'] ?? '',
                'participant' => $user['pseudonym'],
                'email' => $user['email'],
                'exportat_la' => now_utc() . 'Z',
                'acorduri' => q_all('SELECT version, accepted_at, withdrawn_at FROM ' . t('consents') . ' WHERE user_id = ?', [$uid]),
                'inregistrari' => $entries,
            ]);

        case 'POST me/delete':
            $user = require_user();
            if ((json_in()['confirm'] ?? '') !== 'STERGE') {
                fail(400, 'Confirmarea lipsește.');
            }
            delete_user_data((int)$user['id']);
            json_out(['ok' => true]);

        case 'POST ai':
            $user = require_user();
            require_consent($user);
            if (!ai_enabled()) {
                fail(404, 'Funcția AI nu este activă.');
            }
            $in = json_in();
            $text = trim((string)($in['text'] ?? ''));
            if ($text === '' || mb_strlen($text) > 2000) {
                fail(400, 'Scrie o întrebare de cel mult 2000 de caractere.');
            }
            if (!ai_quota_ok((int)$user['id'])) {
                fail(429, 'Ai atins limita de întrebări pentru azi.');
            }
            json_out(['answer' => ai_ask($text, mb_substr((string)($in['context'] ?? ''), 0, 4000))]);

        // Memento zilnic pentru calendarul telefonului (app.reminder + app.period). Merge pe orice telefon, fără server de notificări.
        case 'GET reminder.ics':
            $def = app_def();
            $rem = $def['reminder'] ?? null;
            $per = $def['app']['period'] ?? null;
            if (!$rem || !$per) {
                fail(404, 'Aplicația nu are memento.');
            }
            $tz = new DateTimeZone('Europe/Bucharest');
            $start = new DateTime($per['start'] . ' ' . ($rem['time'] ?? '20:00'), $tz);
            $end = new DateTime($per['end'] . ' ' . ($rem['time'] ?? '20:00'), $tz);
            $utc = fn(DateTime $d) => (clone $d)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
            $esc = fn(string $t) => str_replace(["\\", ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $t);
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $url = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
            $title = (string)($rem['title'] ?? ($def['app']['name'] ?? 'Jurnal'));
            $lines = [
                'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//app-studio//memento//RO', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
                'BEGIN:VEVENT',
                'UID:' . ($def['app']['slug'] ?? 'app') . '-memento@' . ($_SERVER['HTTP_HOST'] ?? 'app'),
                'DTSTAMP:' . gmdate('Ymd\THis\Z'),
                'DTSTART:' . $utc($start),
                'DURATION:PT10M',
                'RRULE:FREQ=DAILY;UNTIL=' . $utc($end),
                'SUMMARY:' . $esc($title),
                'DESCRIPTION:' . $esc(($rem['text'] ?? '') . ' ' . $url),
                'URL:' . $url,
                'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . $esc($title), 'TRIGGER:PT0M', 'END:VALARM',
                'END:VEVENT', 'END:VCALENDAR',
            ];
            header_remove('Content-Type');
            header('Content-Type: text/calendar; charset=utf-8');
            header('Content-Disposition: inline; filename="memento.ics"');
            echo implode("\r\n", $lines) . "\r\n";
            exit;

        // ---- Notificări push ----
        case 'GET push/key':
            if (empty(app_def()['reminder']['push']) || !push_supported()) {
                fail(404, 'Notificările nu sunt active.');
            }
            json_out(['key' => vapid_keys()['public']]);

        case 'POST push/subscribe':
            $user = require_user();
            require_consent($user);
            $in = json_in();
            $endpoint = (string)($in['endpoint'] ?? '');
            $host = (string)parse_url($endpoint, PHP_URL_HOST);
            // Doar serviciile de push ale browserelor (Google, Mozilla, Apple, Microsoft).
            if (strncmp($endpoint, 'https://', 8) !== 0 || strlen($endpoint) > 1000
                || !preg_match('/(^|\.)(googleapis\.com|mozilla\.com|mozaws\.net|push\.apple\.com|notify\.windows\.com)$/', $host)) {
                fail(400, 'Abonament invalid.');
            }
            q('INSERT INTO ' . t('push_subs') . ' (user_id, endpoint, endpoint_hash, created_at) VALUES (?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)',
                [(int)$user['id'], $endpoint, hash('sha256', $endpoint), now_utc()]);
            json_out(['ok' => true]);

        case 'POST push/unsubscribe':
            $user = require_user();
            $endpoint = (string)(json_in()['endpoint'] ?? '');
            q('DELETE FROM ' . t('push_subs') . ' WHERE user_id = ? AND endpoint_hash = ?', [(int)$user['id'], hash('sha256', $endpoint)]);
            json_out(['ok' => true]);

        // Apelat de Cron Jobs din cPanel, de exemplu în fiecare oră.
        case 'GET cron':
            if (!hash_equals(cron_key(), (string)($_GET['key'] ?? ''))) {
                fail(403, 'Cheie greșită.');
            }
            json_out(run_reminders());

        default:
            fail(404, 'Rută necunoscută.');
    }
} catch (Throwable $e) {
    error_log('API ' . $route . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    fail(500, 'A apărut o eroare pe server.');
}

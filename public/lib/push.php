<?php
// Notificări push (Web Push) fără conținut: telefonul primește doar „semnalul”, iar
// service worker-ul afișează textul mementoului. Fără conținut nu e nevoie de criptarea
// mesajului, doar de semnătura VAPID (ES256), pe care o face extensia openssl din PHP.
defined('APP') || exit;

function b64url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

function push_supported(): bool
{
    return extension_loaded('openssl') && in_array('prime256v1', openssl_get_curve_names() ?: [], true);
}

/**
 * Cheile VAPID ale aplicației. Se generează o singură dată, la prima folosire, și stau
 * în folderul protejat storage/. Dacă se pierd, abonamentele vechi nu mai primesc nimic.
 */
function vapid_keys(): array
{
    // Fișier .php care se oprește imediat: chiar dacă .htaccess n-ar funcționa, din browser nu se vede nimic.
    $file = storage_dir() . '/vapid.php';
    if (is_file($file)) {
        $raw = (string)file_get_contents($file);
        $k = json_decode(substr($raw, (int)strpos($raw, "\n") + 1), true);
        if (!empty($k['private_pem']) && !empty($k['public'])) {
            return $k;
        }
    }
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if ($key === false) {
        throw new RuntimeException('Nu pot genera cheile pentru notificări (openssl).');
    }
    openssl_pkey_export($key, $pem);
    $d = openssl_pkey_get_details($key)['ec'];
    $pub = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    $k = ['private_pem' => $pem, 'public' => b64url($pub), 'created_at' => now_utc()];
    file_put_contents($file, "<?php http_response_code(404); exit; ?>\n" . json_encode($k), LOCK_EX);
    @chmod($file, 0600);
    return $k;
}

/** Semnătura DER a openssl → formatul brut r||s (64 de octeți) cerut de JWT ES256. */
function der_to_raw(string $der): string
{
    $pos = 2;
    if (ord($der[1]) & 0x80) {
        $pos += ord($der[1]) & 0x7f;
    }
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = substr($der, $pos + 2, $len);
        $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}

function vapid_jwt(string $endpoint, array $keys): string
{
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $contact = (string)(app_def()['reminder']['contact'] ?? cfg('mail_from', 'no-reply@cultresearch.ro'));
    $head = b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $body = b64url(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:' . $contact]));
    $data = $head . '.' . $body;
    if (!openssl_sign($data, $der, $keys['private_pem'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Semnarea VAPID a eșuat.');
    }
    return $data . '.' . b64url(der_to_raw($der));
}

/** Trimite un semnal fără conținut. Întoarce codul HTTP (201 = trimis, 404/410 = abonament expirat). */
function send_push(string $endpoint): int
{
    $keys = vapid_keys();
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POSTFIELDS => '',
        CURLOPT_HTTPHEADER => [
            'TTL: 43200',
            'Urgency: normal',
            'Content-Length: 0',
            'Authorization: vapid t=' . vapid_jwt($endpoint, $keys) . ', k=' . $keys['public'],
        ],
    ]);
    curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $status;
}

/** Ziua de azi și ora curentă, în ora României. */
function local_now(): DateTime
{
    return new DateTime('now', new DateTimeZone('Europe/Bucharest'));
}

/**
 * Rulat de cron (de exemplu în fiecare oră). Trimite mementoul o dată pe zi, după ora
 * stabilită, doar celor care au acord activ și n-au notat nimic azi. Nu deranjează pe nimeni de două ori.
 */
function reminder_slots(): array
{
    $rem = app_def()['reminder'] ?? [];
    if (!empty($rem['slots']) && is_array($rem['slots'])) {
        return array_values($rem['slots']);
    }
    // Varianta veche: un singur memento, doar pentru cei care n-au notat nimic azi.
    return [['id' => 'zi', 'time' => $rem['time'] ?? '20:00', 'text' => $rem['text'] ?? '', 'skip' => 'any']];
}

/**
 * Trimite notificările zilei. reminder.slots = [{id, time, text, skip}], unde skip e:
 *  "none" = tuturor; "any" = doar celor care n-au notat nimic azi; "type:<id>" = doar celor fără o înregistrare de acel tip azi.
 * Fiecare notificare pleacă o singură dată pe zi, într-o fereastră de 3 ore de la ora ei.
 */
function run_reminders(bool $force = false, ?int $onlyUser = null): array
{
    $def = app_def();
    $per = $def['app']['period'] ?? null;
    $now = local_now();
    $today = $now->format('Y-m-d');
    $h = (int)$now->format('G');
    $res = ['azi' => $today, 'ora' => $h, 'trimise' => 0, 'sarite' => 0, 'expirate' => 0, 'erori' => 0];
    q('CREATE TABLE IF NOT EXISTS ' . t('push_sent') . ' (sub_id INT UNSIGNED NOT NULL, slot VARCHAR(20) NOT NULL, day DATE NOT NULL, PRIMARY KEY (sub_id, slot, day)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $slots = reminder_slots();
    $due = [];
    foreach ($slots as $sl) {
        $sh = (int)substr((string)($sl['time'] ?? '20:00'), 0, 2);
        if ($force || ($h >= $sh && $h < min(23, $sh + 3))) {
            $due[] = $sl;
        }
    }
    if ($force && $due) {
        // Testul: doar notificarea cea mai apropiată de ora de acum.
        $pick = $due[0];
        foreach ($due as $sl) {
            if ((int)substr((string)$sl['time'], 0, 2) <= $h) {
                $pick = $sl;
            }
        }
        $due = [$pick];
    }
    if (!$force) {
        if ($per && ($today < $per['start'] || $today > $per['end'])) {
            return $res + ['motiv' => 'în afara perioadei studiului'];
        }
        if (!$due) {
            return $res + ['motiv' => 'nu e ora niciunei notificări'];
        }
    }
    $start = (new DateTime($today . ' 00:00', new DateTimeZone('Europe/Bucharest')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $where = $onlyUser ? ' AND s.user_id = ' . (int)$onlyUser : '';
    $subs = q_all('SELECT s.* FROM ' . t('push_subs') . ' s JOIN ' . t('users') . ' u ON u.id = s.user_id
                   WHERE u.deleted_at IS NULL' . $where . ' AND EXISTS (SELECT 1 FROM ' . t('consents') . ' c WHERE c.user_id = u.id AND c.withdrawn_at IS NULL)');
    foreach ($due as $sl) {
        $slot = substr((string)($sl['id'] ?? 'zi'), 0, 20);
        $skip = (string)($sl['skip'] ?? 'any');
        foreach ($subs as $s) {
            if (!$force) {
                if (q_one('SELECT 1 FROM ' . t('push_sent') . ' WHERE sub_id = ? AND slot = ? AND day = ?', [(int)$s['id'], $slot, $today])) {
                    $res['sarite']++;
                    continue;
                }
                $skipIt = false;
                if ($skip === 'any') {
                    $skipIt = (bool)q_one('SELECT 1 FROM ' . t('entries') . ' WHERE user_id = ? AND received_at >= ? AND deleted_at IS NULL LIMIT 1', [(int)$s['user_id'], $start]);
                } elseif (str_starts_with($skip, 'type:')) {
                    $skipIt = (bool)q_one('SELECT 1 FROM ' . t('entries') . ' WHERE user_id = ? AND type = ? AND received_at >= ? AND deleted_at IS NULL LIMIT 1', [(int)$s['user_id'], substr($skip, 5), $start]);
                }
                if ($skipIt) {
                    $res['sarite']++;
                    continue;
                }
            }
            try {
                $code = send_push($s['endpoint']);
            } catch (Throwable $e) {
                error_log('push: ' . $e->getMessage());
                $code = 0;
            }
            if ($code === 404 || $code === 410) {
                q('DELETE FROM ' . t('push_subs') . ' WHERE id = ?', [(int)$s['id']]);
                $res['expirate']++;
            } elseif ($code >= 200 && $code < 300) {
                q('INSERT IGNORE INTO ' . t('push_sent') . ' (sub_id, slot, day) VALUES (?, ?, ?)', [(int)$s['id'], $slot, $today]);
                q('UPDATE ' . t('push_subs') . ' SET last_sent_day = ? WHERE id = ?', [$today, (int)$s['id']]);
                $res['trimise']++;
            } else {
                $res['erori']++;
                error_log('push: răspuns ' . $code . ' de la ' . parse_url($s['endpoint'], PHP_URL_HOST));
            }
        }
    }
    return $res;
}

/** Cheia din adresa apelată de cron: derivată din app_secret, deci nu e nevoie de încă o parolă. */
function cron_key(): string
{
    return substr(hash_hmac('sha256', 'cron-reminders', (string)cfg('app_secret')), 0, 24);
}

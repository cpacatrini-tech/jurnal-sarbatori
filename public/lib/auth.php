<?php
// Autentificare: cod de participant (fără email) sau cod primit pe email.
// Sesiunea se trimite în antetul X-Session-Token (Authorization e eliminat des pe găzduirea partajată).
defined('APP') || exit;

const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

function secret_hash(string $value): string
{
    return hash_hmac('sha256', $value, (string)cfg('app_secret'));
}

function normalize_code(string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
}

/** Lungimea codului: auth.code_length din app.config.json (6–16, implicit 12). */
function code_length(): int
{
    $n = (int)(app_def()['auth']['code_length'] ?? 12);
    return max(6, min(16, $n));
}

function new_participant_code(): string
{
    $chars = '';
    $max = strlen(CODE_ALPHABET) - 1;
    $len = code_length();
    for ($i = 0; $i < $len; $i++) {
        $chars .= CODE_ALPHABET[random_int(0, $max)];
    }
    // Grupe de 3 (până la 9 caractere) sau de 4, despărțite prin cratimă, ca să se citească ușor.
    return implode('-', str_split($chars, $len <= 9 ? 3 : 4));
}

function pseudonym_for(int $userId): string
{
    return 'P' . str_pad((string)$userId, 4, '0', STR_PAD_LEFT);
}

/** Cheia cu care se criptează codurile (derivată din app_secret). */
function code_key(): string
{
    return hash('sha256', 'cod-participant|' . (string)cfg('app_secret'), true);
}

/** Codul, criptat, ca administratorul să-l poată vedea din nou în panou. */
function code_encrypt(string $code): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($code, 'aes-256-gcm', code_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function code_decrypt(?string $enc): ?string
{
    $raw = $enc ? base64_decode($enc, true) : false;
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', code_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

/** Creează participanți cu cod. În baza de date: amprenta codului (pentru intrare) și codul criptat (pentru panou). */
function create_code_participants(int $count, string $group = ''): array
{
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $code = new_participant_code();
        q('INSERT INTO ' . t('users') . ' (code_hash, grp, created_at) VALUES (?, ?, ?)',
            [secret_hash(normalize_code($code)), $group !== '' ? $group : null, now_utc()]);
        $id = last_id();
        q('UPDATE ' . t('users') . ' SET pseudonym = ?, code_enc = ? WHERE id = ?', [pseudonym_for($id), code_encrypt($code), $id]);
        $out[] = ['pseudonym' => pseudonym_for($id), 'code' => $code];
    }
    return $out;
}

function find_or_create_email_user(string $email): array
{
    $email = strtolower(trim($email));
    $row = q_one('SELECT * FROM ' . t('users') . ' WHERE email = ? AND deleted_at IS NULL', [$email]);
    if ($row) {
        return $row;
    }
    q('INSERT INTO ' . t('users') . ' (email, created_at) VALUES (?, ?)', [$email, now_utc()]);
    $id = last_id();
    q('UPDATE ' . t('users') . ' SET pseudonym = ? WHERE id = ?', [pseudonym_for($id), $id]);
    return q_one('SELECT * FROM ' . t('users') . ' WHERE id = ?', [$id]);
}

function issue_session(int $userId): string
{
    $token = bin2hex(random_bytes(32));
    $days = (int)cfg('session_days', 180);
    q('INSERT INTO ' . t('sessions') . ' (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)',
        [secret_hash($token), $userId, now_utc(), gmdate('Y-m-d H:i:s', time() + $days * 86400)]);
    q('UPDATE ' . t('users') . ' SET last_seen_at = ? WHERE id = ?', [now_utc(), $userId]);
    return $token;
}

function session_token(): string
{
    return (string)($_SERVER['HTTP_X_SESSION_TOKEN'] ?? '');
}

function current_user(): ?array
{
    $token = session_token();
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $user = q_one('SELECT u.* FROM ' . t('sessions') . ' s JOIN ' . t('users') . ' u ON u.id = s.user_id
                  WHERE s.token_hash = ? AND s.expires_at > ? AND u.deleted_at IS NULL',
        [secret_hash($token), now_utc()]);
    // „Ultima vizită” din panou: actualizată cel mult o dată pe oră, ca să nu scriem la fiecare cerere.
    if ($user && (!$user['last_seen_at'] || strtotime($user['last_seen_at'] . ' UTC') < time() - 3600)) {
        q('UPDATE ' . t('users') . ' SET last_seen_at = ? WHERE id = ?', [now_utc(), (int)$user['id']]);
    }
    return $user;
}

function require_user(): array
{
    $user = current_user();
    if (!$user) {
        fail(401, 'Sesiunea a expirat. Intră din nou.');
    }
    return $user;
}

function consent_version(): string
{
    return (string)(app_def()['consent']['version'] ?? '1');
}

function active_consent(int $userId): ?array
{
    return q_one('SELECT * FROM ' . t('consents') . ' WHERE user_id = ? AND withdrawn_at IS NULL
                  ORDER BY accepted_at DESC LIMIT 1', [$userId]);
}

/** Datele se colectează doar cu acordul la versiunea curentă a textului de consimțământ. */
function require_consent(array $user): void
{
    $c = active_consent((int)$user['id']);
    if (!$c || $c['version'] !== consent_version()) {
        fail(403, 'Este nevoie de acordul tău înainte de a continua.', ['need_consent' => true]);
    }
}

function send_login_email(string $email, string $code): bool
{
    $app = app_def()['app']['name'] ?? 'Aplicație';
    $from = (string)cfg('mail_from', 'no-reply@cultresearch.ro');
    $subject = '=?UTF-8?B?' . base64_encode("Codul tău pentru $app") . '?=';
    $body = "Codul tău de intrare în $app este: $code\n\nCodul expiră în 15 minute. Dacă nu l-ai cerut tu, ignoră acest mesaj.";
    $headers = "From: $from\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0";
    if (cfg('mail_debug_file')) { // doar pentru testare locală
        file_put_contents((string)cfg('mail_debug_file'), "$email $code\n", FILE_APPEND);
        return true;
    }
    return mail($email, $subject, $body, $headers);
}

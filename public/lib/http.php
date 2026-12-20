<?php
// Răspunsuri JSON, antete de securitate, limitare de cereri.
defined('APP') || exit;

function security_headers(bool $json = true): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' blob: data:; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
}

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $status, string $message, array $extra = []): void
{
    json_out(['error' => $message] + $extra, $status);
}

function json_in(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 1048576);
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail(400, 'Cerere invalidă.');
    }
    return $data;
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** Identificator fără IP-ul în clar, ca să nu stocăm date personale inutile. */
function ip_key(): string
{
    return substr(hash_hmac('sha256', client_ip(), (string)cfg('app_secret')), 0, 32);
}

/**
 * Limitare simplă pe fereastră fixă. Întoarce false dacă limita a fost depășită.
 */
function rate_limit(string $bucket, int $max, int $windowSeconds): bool
{
    $key = substr($bucket . ':' . ip_key(), 0, 120);
    $window = (int)(time() / $windowSeconds);
    q('INSERT INTO ' . t('rate_limits') . ' (rkey, win, hits) VALUES (?, ?, 1)
       ON DUPLICATE KEY UPDATE hits = IF(win = VALUES(win), hits + 1, 1), win = VALUES(win)', [$key, $window]);
    $row = q_one('SELECT hits FROM ' . t('rate_limits') . ' WHERE rkey = ?', [$key]);
    return ((int)($row['hits'] ?? 0)) <= $max;
}

<?php
// Punctul comun de pornire pentru API și panoul de administrare.
// Compatibil PHP 8.1 (serverul Cult). Nu folosi funcții din 8.2+.
declare(strict_types=1);

define('APP', true);
define('APP_ROOT', dirname(__DIR__));

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('UTC');

$cfgFile = APP_ROOT . '/config.php';
if (!is_file($cfgFile)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Aplicația nu este configurată: lipsește config.php.";
    exit;
}
$GLOBALS['APP_CONFIG'] = require $cfgFile;

/** Valoare din config.php (secrete, conexiune, căi). */
function cfg(string $key, $default = null)
{
    return $GLOBALS['APP_CONFIG'][$key] ?? $default;
}

/** Definiția aplicației: tipuri de înregistrări, câmpuri, consimțământ. */
function app_def(): array
{
    static $def = null;
    if ($def === null) {
        $raw = file_get_contents(APP_ROOT . '/app.config.json');
        $def = json_decode((string)$raw, true, 64, JSON_THROW_ON_ERROR);
    }
    return $def;
}

/** Numele unui tabel, cu prefixul aplicației (mai multe aplicații pot împărți aceeași bază). */
function t(string $name): string
{
    $prefix = (string)cfg('table_prefix', 'app_');
    if (!preg_match('/^[a-z0-9_]{1,20}$/', $prefix)) {
        throw new RuntimeException('table_prefix invalid');
    }
    return '`' . $prefix . $name . '`';
}

function storage_dir(): string
{
    $dir = (string)cfg('storage_dir', APP_ROOT . '/storage');
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    return rtrim($dir, '/');
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

require __DIR__ . '/db.php';
require __DIR__ . '/http.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/schema.php';
require __DIR__ . '/data.php';

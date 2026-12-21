<?php
// Rulat de GitHub Actions la deploy: scrie public/config.php din variabilele de mediu (GitHub Secrets).
// Parola de administrare ajunge pe server doar ca hash.
declare(strict_types=1);

function env(string $name, bool $required = true): string
{
    $v = getenv($name);
    if (($v === false || $v === '') && $required) {
        fwrite(STDERR, "Lipsește secretul $name în GitHub (Settings → Secrets and variables → Actions).\n");
        exit(1);
    }
    return $v === false ? '' : $v;
}

$prefix = env('TABLE_PREFIX');
if (!preg_match('/^[a-z0-9_]{1,20}$/', $prefix)) {
    fwrite(STDERR, "TABLE_PREFIX poate avea doar litere mici, cifre și _ (ex: jurnal_).\n");
    exit(1);
}
$secret = env('APP_SECRET');
if (strlen($secret) < 16) {
    fwrite(STDERR, "APP_SECRET trebuie să aibă cel puțin 16 caractere aleatorii (de exemplu din Password Generator, în cPanel).\n");
    exit(1);
}

$config = [
    'db_host' => env('DB_HOST', false) ?: 'localhost',
    'db_name' => env('DB_NAME'),
    'db_user' => env('DB_USER'),
    'db_pass' => env('DB_PASSWORD'),
    'table_prefix' => $prefix,
    'app_secret' => $secret,
    'admin_password_hash' => password_hash(env('ADMIN_PASSWORD'), PASSWORD_DEFAULT),
    'mail_from' => env('MAIL_FROM', false) ?: 'no-reply@cultresearch.ro',
    'anthropic_api_key' => env('ANTHROPIC_API_KEY', false),
    'ai_model' => env('AI_MODEL', false) ?: 'claude-haiku-5-5',
    'max_upload_bytes' => 8388608,
    'session_days' => 180,
];

$php = "<?php\n// Generat automat la deploy. Nu edita pe server: modificările se pierd la următorul deploy.\nreturn "
    . var_export($config, true) . ";\n";
// storage_dir rămâne implicit: public/storage, protejat prin .htaccess.
file_put_contents(__DIR__ . '/../public/config.php', $php);
echo "config.php generat pentru prefixul $prefix\n";

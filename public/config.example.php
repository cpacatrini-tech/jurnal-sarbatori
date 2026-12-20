<?php
// Model pentru config.php. Fișierul real NU intră în git:
// îl generează deploy-ul din GitHub Secrets (scripts/make-config.php).
return [
    'db_host' => 'localhost',
    'db_name' => 'cultrelp_numebaza',
    'db_user' => 'cultrelp_utilizator',
    'db_pass' => '',
    'table_prefix' => 'exemplu_',          // unic pentru fiecare aplicație din aceeași bază
    'app_secret' => '',                     // șir lung aleatoriu; nu-l schimba după lansare
    'admin_password_hash' => '',            // password_hash() al parolei de administrare
    'storage_dir' => __DIR__ . '/storage',  // fotografiile; protejat prin .htaccess
    'mail_from' => 'no-reply@cultresearch.ro',
    'anthropic_api_key' => '',              // opțional, doar dacă aplicația folosește AI
    'ai_model' => 'claude-haiku-5-5',
    'max_upload_bytes' => 8388608,
    'session_days' => 180,
];

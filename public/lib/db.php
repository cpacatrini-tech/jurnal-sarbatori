<?php
// Acces la MariaDB prin mysqli, doar cu interogări pregătite.
defined('APP') || exit;

function db(): mysqli
{
    static $conn = null;
    if ($conn === null) {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn = new mysqli(
            (string)cfg('db_host', 'localhost'),
            (string)cfg('db_user'),
            (string)cfg('db_pass'),
            (string)cfg('db_name'),
            (int)cfg('db_port', 3306)
        );
        // Serverul are latin1 ca implicit: fără linia asta, ș și ț se strică.
        $conn->set_charset('utf8mb4');
        $conn->query("SET time_zone = '+00:00'");
    }
    return $conn;
}

function q(string $sql, array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if ($params) {
        $types = '';
        foreach ($params as $p) {
            $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
        }
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt;
}

function q_all(string $sql, array $params = []): array
{
    $res = q($sql, $params)->get_result();
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function q_one(string $sql, array $params = []): ?array
{
    $rows = q_all($sql, $params);
    return $rows[0] ?? null;
}

function q_exec(string $sql, array $params = []): int
{
    return q($sql, $params)->affected_rows;
}

function last_id(): int
{
    return (int)db()->insert_id;
}

/** Aplică migrațiile din migrations/ care n-au rulat încă. Întoarce lista aplicată. */
function run_migrations(): array
{
    db()->query('CREATE TABLE IF NOT EXISTS ' . t('migrations') . ' (
        name VARCHAR(100) PRIMARY KEY,
        applied_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $done = array_column(q_all('SELECT name FROM ' . t('migrations')), 'name');
    $files = glob(APP_ROOT . '/migrations/*.sql') ?: [];
    sort($files);
    $applied = [];
    $prefix = (string)cfg('table_prefix', 'app_');
    foreach ($files as $file) {
        $name = basename($file);
        if (in_array($name, $done, true)) {
            continue;
        }
        $sql = str_replace('{P}', $prefix, (string)file_get_contents($file));
        foreach (preg_split('/;\s*\n/', $sql) as $statement) {
            if (trim($statement) !== '') {
                db()->query($statement);
            }
        }
        q('INSERT INTO ' . t('migrations') . ' (name, applied_at) VALUES (?, ?)', [$name, now_utc()]);
        $applied[] = $name;
    }
    return $applied;
}

function pending_migrations(): array
{
    try {
        $done = array_column(q_all('SELECT name FROM ' . t('migrations')), 'name');
    } catch (mysqli_sql_exception $e) {
        $done = [];
    }
    $all = array_map('basename', glob(APP_ROOT . '/migrations/*.sql') ?: []);
    sort($all);
    return array_values(array_diff($all, $done));
}

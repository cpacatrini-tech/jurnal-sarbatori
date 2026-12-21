<?php
// Panoul cercetătorului: participanți, coduri, înregistrări, export, bază de date.
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/push.php';

security_headers(false);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('adm_' . preg_replace('/[^a-z0-9]/', '', (string)cfg('table_prefix', 'app')));
session_set_cookie_params([
    'lifetime' => 0,
    'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/',
    'secure' => $https,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

const IDLE_SECONDS = 8 * 3600;
const LOCAL_TZ = 'Europe/Bucharest';

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function local_time(?string $utc, string $fmt = 'd.m.Y H:i'): string
{
    if (!$utc) {
        return '';
    }
    $d = new DateTime($utc, new DateTimeZone('UTC'));
    $d->setTimezone(new DateTimeZone(LOCAL_TZ));
    return $d->format($fmt);
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function check_csrf(): void
{
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Formular expirat. Reîncarcă pagina.');
    }
}

function admin_log(string $action, string $detail = ''): void
{
    q('INSERT INTO ' . t('admin_log') . ' (action, detail, created_at) VALUES (?, ?, ?)', [$action, mb_substr($detail, 0, 500), now_utc()]);
}

function layout(string $title, string $body): void
{
    $app = h(app_def()['app']['name'] ?? 'Aplicație');
    $nav = '';
    if (!empty($_SESSION['admin'])) {
        foreach (['acasa' => 'Prezentare', 'participanti' => 'Participanți', 'inregistrari' => 'Înregistrări',
                     'export' => 'Export', 'notificari' => 'Notificări', 'baza' => 'Bază de date', 'jurnal' => 'Jurnal admin'] as $p => $label) {
            if ($p === 'notificari' && empty(app_def()['reminder']['push'])) {
                continue;
            }
            $cls = (($_GET['p'] ?? 'acasa') === $p) ? ' class="activ"' : '';
            $nav .= "<a href=\"?p=$p\"$cls>$label</a>";
        }
        $nav .= '<form method="post" action="?p=iesire" class="iesire">' . csrf() . '<button>Ieșire</button></form>';
    }
    echo "<!doctype html><html lang=\"ro\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">
<title>" . h($title) . " · $app</title><link rel=\"stylesheet\" href=\"admin.css\"><meta name=\"robots\" content=\"noindex\"></head>
<body><header><strong>$app</strong> · administrare<nav>$nav</nav></header><main><h1>" . h($title) . "</h1>$body</main></body></html>";
    exit;
}

$page = (string)($_GET['p'] ?? 'acasa');

// ---- Autentificare ----
if (!empty($_SESSION['admin']) && time() - (int)($_SESSION['seen'] ?? 0) > IDLE_SECONDS) {
    $_SESSION = [];
}
if (empty($_SESSION['admin'])) {
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'login') {
        check_csrf();
        $ok = true;
        try {
            $ok = rate_limit('admin', 10, 900);
        } catch (Throwable $e) {
            // Tabelele nu există încă: prima instalare.
        }
        if (!$ok) {
            $msg = 'Prea multe încercări. Așteaptă 15 minute.';
        } elseif (password_verify((string)($_POST['parola'] ?? ''), (string)cfg('admin_password_hash'))) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['seen'] = time();
            header('Location: ?p=acasa');
            exit;
        } else {
            $msg = 'Parolă greșită.';
        }
    }
    layout('Intrare', ($msg ? '<p class="eroare">' . h($msg) . '</p>' : '') .
        '<form method="post" action="?p=login" class="card">' . csrf() .
        '<label>Parola de administrare<input type="password" name="parola" autocomplete="current-password" required autofocus></label>
         <button>Intră</button></form>');
}
$_SESSION['seen'] = time();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
}

if ($page === 'iesire' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION = [];
    session_destroy();
    header('Location: ?p=login');
    exit;
}

// Prima instalare: dacă lipsesc tabelele, trimitem la pagina bazei de date.
if ($page !== 'baza' && pending_migrations()) {
    header('Location: ?p=baza');
    exit;
}

switch ($page) {

    case 'acasa':
        $users = q_one('SELECT COUNT(*) n, SUM(last_seen_at > ?) activi FROM ' . t('users') . ' WHERE deleted_at IS NULL',
            [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        $cons = q_one('SELECT COUNT(DISTINCT user_id) n FROM ' . t('consents') . ' WHERE withdrawn_at IS NULL');
        $byType = q_all('SELECT type, COUNT(*) n, MAX(created_at) ultima FROM ' . t('entries') . ' WHERE deleted_at IS NULL GROUP BY type');
        $days = q_all('SELECT DATE(received_at) zi, COUNT(*) n FROM ' . t('entries') . ' WHERE received_at > ? GROUP BY zi ORDER BY zi',
            [gmdate('Y-m-d H:i:s', time() - 14 * 86400)]);
        $labels = [];
        foreach (app_def()['entry_types'] as $tp) {
            $labels[$tp['id']] = $tp['label'];
        }
        $rows = '';
        foreach ($byType as $r) {
            $rows .= '<tr><td>' . h($labels[$r['type']] ?? $r['type']) . '</td><td class="num">' . (int)$r['n'] . '</td><td>' . h(local_time($r['ultima'])) . '</td></tr>';
        }
        $max = max(array_merge([1], array_map(fn($d) => (int)$d['n'], $days)));
        $bars = '';
        foreach ($days as $d) {
            // <meter> în loc de stiluri inline: politica de securitate (CSP) nu permite style="...".
            $bars .= '<div class="bara"><span>' . h(date('d.m', strtotime($d['zi']))) . '</span><meter min="0" max="' . $max . '" value="' . (int)$d['n'] . '"></meter><b>' . (int)$d['n'] . '</b></div>';
        }
        layout('Prezentare',
            '<div class="cifre"><div><b>' . (int)$users['n'] . '</b>participanți</div><div><b>' . (int)$cons['n'] . '</b>cu acord activ</div>
             <div><b>' . (int)$users['activi'] . '</b>activi în ultimele 7 zile</div></div>
             <h2>Înregistrări pe tipuri</h2><table><tr><th>Tip</th><th>Număr</th><th>Ultima</th></tr>' . ($rows ?: '<tr><td colspan="3">Încă nu există înregistrări.</td></tr>') . '</table>
             <h2>Înregistrări primite, ultimele 14 zile</h2><div class="bare">' . ($bars ?: '<p>Nimic încă.</p>') . '</div>');

    case 'participanti':
        $out = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['actiune'] ?? '') === 'coduri') {
            $n = max(1, min(500, (int)($_POST['numar'] ?? 0)));
            $grp = mb_substr(trim((string)($_POST['grup'] ?? '')), 0, 50);
            $codes = create_code_participants($n, $grp);
            admin_log('coduri_generate', "$n coduri" . ($grp ? ", grup $grp" : ''));
            $lines = "pseudonim,cod\n";
            $list = '';
            foreach ($codes as $c) {
                $lines .= "{$c['pseudonym']},{$c['code']}\n";
                $list .= '<tr><td>' . h($c['pseudonym']) . '</td><td><code>' . h($c['code']) . '</code></td></tr>';
            }
            $out = '<div class="atentie"><p><strong>Codurile apar o singură dată.</strong> Serverul nu le păstrează în clar. Descarcă-le sau copiază-le acum.</p>
                <a class="buton" download="coduri-participanti.csv" href="data:text/csv;charset=utf-8,' . rawurlencode($lines) . '">Descarcă CSV cu coduri</a>
                <table><tr><th>Pseudonim</th><th>Cod</th></tr>' . $list . '</table></div>';
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['actiune'] ?? '') === 'sterge') {
            $id = (int)($_POST['id'] ?? 0);
            if (($_POST['confirm'] ?? '') === 'da' && $id > 0) {
                delete_user_data($id);
                admin_log('participant_sters', pseudonym_for($id));
                $out = '<p class="ok">Datele participantului ' . h(pseudonym_for($id)) . ' au fost șterse.</p>';
            } else {
                $out = '<p class="eroare">Bifează confirmarea ca să ștergi.</p>';
            }
        }
        $users = q_all('SELECT u.*, (SELECT COUNT(*) FROM ' . t('entries') . ' e WHERE e.user_id = u.id) nr,
                        (SELECT version FROM ' . t('consents') . ' c WHERE c.user_id = u.id AND c.withdrawn_at IS NULL ORDER BY accepted_at DESC LIMIT 1) acord
                        FROM ' . t('users') . ' u WHERE u.deleted_at IS NULL ORDER BY u.id DESC LIMIT 1000');
        $rows = '';
        foreach ($users as $u) {
            $acord = $u['acord'] === null ? '<span class="gri">fără acord</span>' : ('v' . h($u['acord']) . ($u['acord'] === consent_version() ? '' : ' <span class="gri">(veche)</span>'));
            $rows .= '<tr><td>' . h($u['pseudonym']) . '</td><td>' . h($u['grp'] ?? '') . '</td><td>' . ($u['email'] ? h($u['email']) : '<span class="gri">cod</span>') . '</td>
                <td>' . $acord . '</td><td class="num">' . (int)$u['nr'] . '</td><td>' . h(local_time($u['last_seen_at'])) . '</td>
                <td><form method="post" class="inline">' . csrf() . '<input type="hidden" name="actiune" value="sterge"><input type="hidden" name="id" value="' . (int)$u['id'] . '">
                <label class="mic"><input type="checkbox" name="confirm" value="da"> confirm</label><button class="pericol">Șterge datele</button></form></td></tr>';
        }
        layout('Participanți', $out .
            '<form method="post" class="card rand">' . csrf() . '<input type="hidden" name="actiune" value="coduri">
             <label>Câte coduri noi<input type="number" name="numar" min="1" max="500" value="10"></label>
             <label>Grup (opțional)<input name="grup" maxlength="50" placeholder="ex: pilot, val 1"></label>
             <button>Generează coduri</button></form>
             <table><tr><th>Pseudonim</th><th>Grup</th><th>Intrare</th><th>Acord</th><th>Înreg.</th><th>Ultima vizită</th><th></th></tr>' .
            ($rows ?: '<tr><td colspan="7">Niciun participant.</td></tr>') . '</table>');

    case 'inregistrari':
        $type = (string)($_GET['tip'] ?? '');
        $typeDef = entry_type($type);
        $types = app_def()['entry_types'];
        $tabs = '';
        foreach ($types as $tp) {
            $tabs .= '<a class="' . ($tp['id'] === $type ? 'activ' : '') . '" href="?p=inregistrari&tip=' . h($tp['id']) . '">' . h($tp['label']) . '</a>';
        }
        if (!$typeDef) {
            layout('Înregistrări', '<div class="taburi">' . $tabs . '</div><p>Alege un tip.</p>');
        }
        $rows = q_all('SELECT e.*, u.pseudonym FROM ' . t('entries') . ' e JOIN ' . t('users') . ' u ON u.id = e.user_id
                       WHERE e.type = ? AND e.deleted_at IS NULL ORDER BY e.created_at DESC LIMIT 200', [$type]);
        $head = '<th>Participant</th><th>Data</th>';
        foreach ($typeDef['fields'] as $f) {
            $head .= '<th>' . h($f['label']) . '</th>';
        }
        $body = '';
        foreach ($rows as $r) {
            $d = json_decode($r['data'], true) ?: [];
            $body .= '<tr><td>' . h($r['pseudonym']) . '</td><td>' . h(local_time($r['created_at'])) . '</td>';
            foreach ($typeDef['fields'] as $f) {
                $v = $d[$f['id']] ?? null;
                if ($f['type'] === 'photo') {
                    $cell = '';
                    foreach ((array)$v as $fid) {
                        $cell .= '<a href="?p=fisier&id=' . (int)$fid . '" target="_blank" rel="noopener"><img src="?p=fisier&id=' . (int)$fid . '" alt="" class="mini"></a>';
                    }
                } elseif (in_array($f['type'], ['choice', 'multi'], true)) {
                    $map = [];
                    foreach ($f['options'] as $o) {
                        $map[(string)$o['value']] = $o['label'];
                    }
                    $cell = h(implode(', ', array_map(fn($x) => $map[(string)$x] ?? $x, (array)$v)));
                } elseif ($f['type'] === 'datetime' && is_string($v)) {
                    $cell = h(local_datetime($v));
                } elseif (is_bool($v)) {
                    $cell = $v ? 'Da' : 'Nu';
                } else {
                    $cell = h(is_array($v) ? implode(', ', $v) : (string)$v);
                }
                $body .= '<td>' . $cell . '</td>';
            }
            $body .= '</tr>';
        }
        layout('Înregistrări', '<div class="taburi">' . $tabs . '</div><p class="gri">Ultimele 200. Pentru analiză folosește exportul.</p>
            <div class="scroll"><table><tr>' . $head . '</tr>' . ($body ?: '<tr><td colspan="99">Nimic încă.</td></tr>') . '</table></div>');

    case 'fisier':
        $row = q_one('SELECT * FROM ' . t('files') . ' WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
        if (!$row) {
            http_response_code(404);
            exit('Fișier inexistent.');
        }
        send_file($row);

    case 'export':
        $type = (string)($_GET['tip'] ?? '');
        $fmt = (string)($_GET['format'] ?? '');
        $typeDef = entry_type($type);
        if ($typeDef && in_array($fmt, ['csv', 'sps'], true)) {
            export_type($typeDef, $fmt);
        }
        if ($fmt === 'json') {
            export_all_json();
        }
        $list = '';
        foreach (app_def()['entry_types'] as $tp) {
            $id = h($tp['id']);
            $list .= '<tr><td>' . h($tp['label']) . '</td><td><a class="buton" href="?p=export&tip=' . $id . '&format=csv">CSV</a>
                <a class="buton secundar" href="?p=export&tip=' . $id . '&format=sps">Sintaxă SPSS</a></td></tr>';
        }
        layout('Export', '<p>Exportul cuprinde doar participanții cu acord activ. Orele sunt în ora României.</p>
            <table><tr><th>Tip de înregistrare</th><th></th></tr>' . $list . '</table>
            <p><a class="buton secundar" href="?p=export&format=json">Toate datele, JSON</a></p>
            <div class="card"><h2>Cum deschizi în SPSS</h2><ol><li>Descarcă fișierul CSV și sintaxa SPSS în același folder.</li>
            <li>Deschide sintaxa în SPSS și schimbă linia <code>CD</code> cu folderul tău.</li><li>Rulează tot (Run → All). Variabilele vin cu etichete și valori.</li></ol></div>');

    case 'baza':
        $out = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['actiune'] ?? '') === 'migreaza') {
            $done = run_migrations();
            admin_log('migratii', implode(', ', $done));
            $out = '<p class="ok">Aplicate: ' . h($done ? implode(', ', $done) : 'nimic nou') . '</p>';
        }
        $pending = pending_migrations();
        $problems = check_app_def();
        $cfgList = $problems ? '<ul class="eroare">' . implode('', array_map(fn($p) => '<li>' . h($p) . '</li>', $problems)) . '</ul>' : '<p class="ok">app.config.json e în regulă.</p>';
        $storage = is_writable(storage_dir()) ? '<p class="ok">Folderul pentru fotografii poate fi scris.</p>' : '<p class="eroare">Folderul pentru fotografii nu poate fi scris.</p>';
        $prot = '<p class="gri">Verifică o dată, din browser, că <code>../storage/</code>, <code>../lib/</code> și <code>../config.php</code> dau „Forbidden”.</p>';
        layout('Bază de date', $out . ($pending
                ? '<div class="atentie"><p>Migrații de aplicat: ' . h(implode(', ', $pending)) . '</p><form method="post">' . csrf() . '<input type="hidden" name="actiune" value="migreaza"><button>Aplică migrațiile</button></form></div>'
                : '<p class="ok">Baza de date e la zi.</p>') . '<h2>Verificări</h2>' . $cfgList . $storage . $prot .
            '<p class="gri">PHP ' . h(PHP_VERSION) . ' · MariaDB ' . h(db()->server_info) . ' · versiunea acordului: ' . h(consent_version()) . '</p>');

    case 'notificari':
        $out = '';
        if (!push_supported()) {
            layout('Notificări', '<p class="eroare">Serverul nu are extensia PHP openssl cu curba prime256v1. Notificările push nu pot funcționa; rămâne mementoul din calendar.</p>');
        }
        $keys = vapid_keys();
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['actiune'] ?? '') === 'test') {
            $uid = (int)($_POST['user'] ?? 0);
            $r = run_reminders(true, $uid);
            admin_log('push_test', pseudonym_for($uid) . ': ' . json_encode($r));
            $out = $r['trimise'] ? '<p class="ok">Notificarea de test a plecat (' . (int)$r['trimise'] . ' telefon/telefoane). Ar trebui să apară în câteva secunde.</p>'
                : '<p class="eroare">Nu a plecat nimic: participantul nu are notificările pornite pe niciun telefon, sau serviciul de push a refuzat (vezi error_log).</p>';
        }
        $subs = q_all('SELECT u.id, u.pseudonym, COUNT(*) n, MAX(s.last_sent_day) ultima FROM ' . t('push_subs') . ' s JOIN ' . t('users') . ' u ON u.id = s.user_id
                       WHERE u.deleted_at IS NULL GROUP BY u.id, u.pseudonym ORDER BY u.id');
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/');
        $url = $base . '/api/index.php?r=cron&key=' . cron_key();
        $rows = '';
        $opts = '';
        foreach ($subs as $u) {
            $rows .= '<tr><td>' . h($u['pseudonym']) . '</td><td class="num">' . (int)$u['n'] . '</td><td>' . h($u['ultima'] ?? '—') . '</td></tr>';
            $opts .= '<option value="' . (int)$u['id'] . '">' . h($u['pseudonym']) . '</option>';
        }
        $rem = app_def()['reminder'] ?? [];
        layout('Notificări', $out . '<p>Mementoul pleacă zilnic după ora <b>' . h($rem['time'] ?? '20:00') . '</b> (ora României), în perioada studiului, doar către cei care au pornit notificările, au acord activ și <b>n-au notat nimic în ziua respectivă</b>. Nimeni nu-l primește de două ori în aceeași zi.</p>
            <div class="card"><h2>Pasul unic din cPanel: Cron Jobs</h2>
            <ol><li>În cPanel, deschide <b>Cron Jobs</b>.</li><li>La „Common Settings” alege <b>Once Per Hour (0 * * * *)</b>.</li>
            <li>La „Command” lipește rândul de mai jos și apasă <b>Add New Cron Job</b>.</li></ol>
            <p><code>wget -q -O /dev/null "' . h($url) . '"</code></p>
            <p class="gri">Rulează din oră în oră, dar trimite doar după ora mementoului și o singură dată pe zi. Adresa conține o cheie: nu o publica.</p></div>
            <h2>Telefoane cu notificările pornite</h2><table><tr><th>Participant</th><th>Telefoane</th><th>Ultimul memento</th></tr>' . ($rows ?: '<tr><td colspan="3">Încă niciunul.</td></tr>') . '</table>
            ' . ($opts ? '<form method="post" class="card rand" style="margin-top:16px">' . csrf() . '<input type="hidden" name="actiune" value="test"><label>Trimite acum un test către<select name="user">' . $opts . '</select></label><button>Trimite testul</button></form>' : '') . '
            <p class="gri">Cheia de semnare a fost creată la ' . h(local_time($keys['created_at'] ?? null)) . ' și stă în folderul protejat storage/.</p>');

    case 'jurnal':
        $rows = '';
        foreach (q_all('SELECT * FROM ' . t('admin_log') . ' ORDER BY id DESC LIMIT 200') as $r) {
            $rows .= '<tr><td>' . h(local_time($r['created_at'])) . '</td><td>' . h($r['action']) . '</td><td>' . h($r['detail']) . '</td></tr>';
        }
        layout('Jurnal admin', '<p class="gri">Exporturile, ștergerile și codurile generate rămân notate aici.</p><table><tr><th>Când</th><th>Acțiune</th><th>Detalii</th></tr>' . ($rows ?: '<tr><td colspan="3">Gol.</td></tr>') . '</table>');

    default:
        header('Location: ?p=acasa');
        exit;
}

function consented_where(): string
{
    return 'u.deleted_at IS NULL AND EXISTS (SELECT 1 FROM ' . t('consents') . ' c WHERE c.user_id = u.id AND c.withdrawn_at IS NULL)';
}

function export_type(array $type, string $fmt): void
{
    $cols = export_columns($type);
    $slug = (string)(app_def()['app']['slug'] ?? 'app');
    $file = "{$slug}_{$type['id']}";
    if ($fmt === 'sps') {
        admin_log('export_sps', $type['id']);
        header('Content-Type: text/plain; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"$file.sps\"");
        echo spss_syntax($type, $cols, "$file.csv");
        exit;
    }
    $rows = q_all('SELECT e.id, u.pseudonym, u.grp, e.data, e.created_at, e.received_at FROM ' . t('entries') . ' e
                   JOIN ' . t('users') . ' u ON u.id = e.user_id WHERE e.type = ? AND e.deleted_at IS NULL AND ' . consented_where() . '
                   ORDER BY u.id, e.created_at', [$type['id']]);
    admin_log('export_csv', $type['id'] . ': ' . count($rows) . ' rânduri');
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"$file.csv\"");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel citește corect diacriticele
    fputcsv($out, array_merge(['id', 'participant', 'grup', 'data_ora', 'primit_la'], array_column($cols, 'name')));
    foreach ($rows as $r) {
        $d = json_decode($r['data'], true) ?: [];
        $line = [$r['id'], $r['pseudonym'], $r['grp'] ?? '', local_time($r['created_at'], 'Y-m-d H:i'), local_time($r['received_at'], 'Y-m-d H:i')];
        foreach ($cols as $c) {
            $line[] = export_value($c, $d);
        }
        fputcsv($out, $line);
    }
    fclose($out);
    exit;
}

function spss_syntax(array $type, array $cols, string $csvName): string
{
    $q = fn(string $s) => "'" . str_replace("'", "''", $s) . "'";
    $vars = ["  id F8.0", "  participant A20", "  grup A50", "  data_ora A16", "  primit_la A16"];
    foreach ($cols as $c) {
        $width = 500;
        foreach ($type['fields'] as $f) {
            if ($f['id'] === $c['field'] && $f['type'] === 'longtext') {
                $width = 5000;
            }
        }
        $vars[] = '  ' . $c['name'] . ($c['kind'] === 'str' ? " A$width" : ($c['kind'] === 'datetime' ? ' A16' : ' F8.2'));
    }
    $s = "* Sintaxă generată de aplicație pentru tipul: {$type['label']}.\n";
    $s .= "* Schimbă folderul de mai jos cu cel în care ai salvat fișierul CSV.\n";
    $s .= "CD 'C:\\cale\\catre\\folder'.\n\n";
    $s .= "GET DATA /TYPE=TXT /FILE=" . $q($csvName) . " /ENCODING='UTF8'\n  /DELCASE=LINE /DELIMITERS=\",\" /QUALIFIER='\"'\n  /ARRANGEMENT=DELIMITED /FIRSTCASE=2\n  /VARIABLES=\n" . implode("\n", $vars) . ".\nCACHE.\nEXECUTE.\n\n";
    $s .= "VARIABLE LABELS\n  participant 'Participant (pseudonim)'\n  data_ora 'Data și ora înregistrării'\n  primit_la 'Primit pe server'";
    foreach ($cols as $c) {
        $s .= "\n  {$c['name']} " . $q(mb_substr($c['label'], 0, 250));
    }
    $s .= ".\n\n";
    foreach ($cols as $c) {
        if (!empty($c['values']) && $c['kind'] === 'num') {
            $s .= "VALUE LABELS {$c['name']}";
            foreach ($c['values'] as $v => $lab) {
                $s .= "\n  $v " . $q(mb_substr((string)$lab, 0, 120));
            }
            $s .= ".\n";
        }
    }
    $s .= "\n";
    foreach ($cols as $c) {
        if (!in_array($c['kind'], ['str', 'datetime'], true)) {
            $s .= "FORMATS {$c['name']} (F8." . ($c['kind'] === 'num' && empty($c['values']) ? '2' : '0') . ").\n";
        }
    }
    $s .= "EXECUTE.\n";
    return $s;
}

function export_all_json(): void
{
    admin_log('export_json', 'toate tipurile');
    $rows = q_all('SELECT e.id, u.pseudonym, u.grp, e.type, e.data, e.created_at, e.received_at FROM ' . t('entries') . ' e
                   JOIN ' . t('users') . ' u ON u.id = e.user_id WHERE e.deleted_at IS NULL AND ' . consented_where() . ' ORDER BY e.id');
    foreach ($rows as &$r) {
        $r['data'] = json_decode($r['data'], true);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . (app_def()['app']['slug'] ?? 'app') . '_toate.json"');
    echo json_encode(['exportat_la' => now_utc() . 'Z', 'definitie' => app_def()['entry_types'], 'inregistrari' => $rows],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

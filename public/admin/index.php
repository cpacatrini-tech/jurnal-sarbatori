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
        foreach (['acasa' => 'Prezentare', 'analiza' => 'Analiză', 'participanti' => 'Participanți', 'inregistrari' => 'Înregistrări',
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
        $act = (string)($_POST['actiune'] ?? '');
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'coduri') {
            $n = max(1, min(500, (int)($_POST['numar'] ?? 0)));
            $grp = mb_substr(trim((string)($_POST['grup'] ?? '')), 0, 50);
            create_code_participants($n, $grp);
            admin_log('coduri_generate', "$n coduri" . ($grp ? ", grup $grp" : ''));
            $out = '<p class="ok">Am generat ' . $n . ' coduri noi. Le găsești mai jos, marcate „Liber”.</p>';
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'dat') {
            $id = (int)($_POST['id'] ?? 0);
            $given = ($_POST['stare'] ?? '') === 'dat';
            q('UPDATE ' . t('users') . ' SET given_at = ? WHERE id = ?', [$given ? now_utc() : null, $id]);
            admin_log($given ? 'cod_dat' : 'cod_liber', pseudonym_for($id));
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'sterge') {
            $id = (int)($_POST['id'] ?? 0);
            if (($_POST['confirm'] ?? '') === 'da' && $id > 0) {
                delete_user_data($id);
                admin_log('participant_sters', pseudonym_for($id));
                $out = '<p class="ok">Participantul ' . h(pseudonym_for($id)) . ' a fost șters, cu tot cu datele lui.</p>';
            } else {
                $out = '<p class="eroare">Bifează confirmarea ca să ștergi.</p>';
            }
        }
        $users = q_all('SELECT u.*, (SELECT COUNT(*) FROM ' . t('entries') . ' e WHERE e.user_id = u.id) nr,
                        (SELECT version FROM ' . t('consents') . ' c WHERE c.user_id = u.id AND c.withdrawn_at IS NULL ORDER BY accepted_at DESC LIMIT 1) acord
                        FROM ' . t('users') . ' u WHERE u.deleted_at IS NULL ORDER BY u.id LIMIT 1000');
        $filter = (string)($_GET['arata'] ?? 'toate');
        $rows = '';
        $csv = "pseudonim,cod\n";
        $counts = ['liber' => 0, 'dat' => 0, 'intrat' => 0];
        foreach ($users as $u) {
            $code = $u['email'] ? null : code_decrypt($u['code_enc'] ?? null);
            $in = $u['last_seen_at'] !== null || (int)$u['nr'] > 0 || $u['acord'] !== null;
            $state = $in ? 'intrat' : ($u['given_at'] ? 'dat' : 'liber');
            $counts[$state]++;
            if ($state === 'liber' && $code) {
                $csv .= "{$u['pseudonym']},{$code}\n";
            }
            if ($filter !== 'toate' && $filter !== $state) {
                continue;
            }
            $label = ['liber' => '<span class="stare liber">Liber</span>', 'dat' => '<span class="stare dat">Dat</span>', 'intrat' => '<span class="stare intrat">A intrat</span>'][$state];
            $codeCell = $u['email'] ? h($u['email']) : ($code ? '<code class="cod">' . h($code) . '</code>' : '<span class="gri">nu se mai poate afișa (generat înainte)</span>');
            $toggle = $state === 'intrat' ? '' : '<form method="post" class="inline">' . csrf() . '<input type="hidden" name="actiune" value="dat"><input type="hidden" name="id" value="' . (int)$u['id'] . '">
                <input type="hidden" name="stare" value="' . ($state === 'dat' ? 'liber' : 'dat') . '"><button class="' . ($state === 'dat' ? 'secundar' : '') . '">' . ($state === 'dat' ? 'Marchează liber' : 'Marchează dat') . '</button></form>';
            $acord = $u['acord'] === null ? '<span class="gri">—</span>' : ('v' . h($u['acord']) . ($u['acord'] === consent_version() ? '' : ' <span class="gri">(veche)</span>'));
            $rows .= '<tr class="r-' . $state . '"><td>' . h($u['pseudonym']) . '</td><td>' . $codeCell . '</td><td>' . $label . ($u['given_at'] && $state === 'dat' ? '<br><span class="gri mic">' . h(local_time($u['given_at'], 'd.m H:i')) . '</span>' : '') . '</td><td>' . $toggle . '</td>
                <td>' . h($u['grp'] ?? '') . '</td><td>' . $acord . '</td><td class="num">' . (int)$u['nr'] . '</td><td>' . h(local_time($u['last_seen_at'])) . '</td>
                <td><form method="post" class="inline">' . csrf() . '<input type="hidden" name="actiune" value="sterge"><input type="hidden" name="id" value="' . (int)$u['id'] . '">
                <label class="mic"><input type="checkbox" name="confirm" value="da"> confirm</label><button class="pericol">Șterge</button></form></td></tr>';
        }
        $tabs = '';
        foreach (['toate' => 'Toate (' . count($users) . ')', 'liber' => 'Libere (' . $counts['liber'] . ')', 'dat' => 'Date (' . $counts['dat'] . ')', 'intrat' => 'Au intrat (' . $counts['intrat'] . ')'] as $k => $lab) {
            $tabs .= '<a class="' . ($k === $filter ? 'activ' : '') . '" href="?p=participanti&arata=' . $k . '">' . h($lab) . '</a>';
        }
        layout('Participanți', $out .
            '<form method="post" class="card rand">' . csrf() . '<input type="hidden" name="actiune" value="coduri">
             <label>Câte coduri noi<input type="number" name="numar" min="1" max="500" value="5"></label>
             <label>Grup (opțional)<input name="grup" maxlength="50" placeholder="ex: pilot, val 1"></label>
             <button>Generează coduri</button></form>
             <p class="gri">Când trimiți un cod cuiva, apasă „Marchează dat”. Când persoana intră în aplicație, codul trece singur la „A intrat”.
             Un cod liber pe care nu-l mai vrei se poate șterge.</p>
             <div class="taburi">' . $tabs . '</div>
             <div class="scroll"><table><tr><th>Pseudonim</th><th>Cod</th><th>Stare</th><th></th><th>Grup</th><th>Acord</th><th>Înreg.</th><th>Ultima vizită</th><th></th></tr>' .
            ($rows ?: '<tr><td colspan="9">Niciun participant aici.</td></tr>') . '</table></div>' .
            ($counts['liber'] ? '<p><a class="buton secundar" download="coduri-libere.csv" href="data:text/csv;charset=utf-8,' . rawurlencode($csv) . '">Descarcă codurile libere (CSV)</a></p>' : ''));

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

    case 'analiza':
        analysis_page();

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
        if ($fmt === 'xlsx') {
            export_excel();
        }
        $list = '';
        foreach (app_def()['entry_types'] as $tp) {
            $id = h($tp['id']);
            $list .= '<tr><td>' . h($tp['label']) . '</td><td><a class="buton" href="?p=export&tip=' . $id . '&format=csv">CSV</a>
                <a class="buton secundar" href="?p=export&tip=' . $id . '&format=sps">Sintaxă SPSS</a></td></tr>';
        }
        layout('Export', '<p>Exportul cuprinde doar participanții cu acord activ. Orele sunt în ora României.</p>
            <table><tr><th>Tip de înregistrare</th><th></th></tr>' . $list . '</table>
            <p><a class="buton" href="?p=export&format=xlsx">Toate datele, un singur fișier Excel</a>
               <a class="buton secundar" href="?p=export&format=json">Toate datele, JSON</a></p>
            <p class="gri">Fișierul Excel are o foaie pentru participanți (cu răspunsurile de la început), câte o foaie pentru fiecare capitol și o foaie cu toate textele. Răspunsurile apar cu etichete, nu cu coduri.</p>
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
        $slotList = '';
        foreach (reminder_slots() as $sl) {
            $skip = (string)($sl['skip'] ?? 'any');
            $who = $skip === 'none' ? 'tuturor celor cu notificările pornite' : ($skip === 'any' ? 'doar celor care n-au notat nimic azi' : 'doar celor care n-au completat azi „' . h((entry_type(substr($skip, 5)) ?? ['label' => substr($skip, 5)])['label']) . '”');
            $slotList .= '<li><b>' . h($sl['time'] ?? '') . '</b>: „' . h($sl['text'] ?? '') . '” — ' . $who . '</li>';
        }
        layout('Notificări', $out . '<p>Notificările zilnice (ora României), în perioada studiului, către cei care au pornit notificările și au acord activ. Fiecare pleacă o singură dată pe zi.</p><ul>' . $slotList . '</ul>
            <div class="card"><h2>Pasul unic din cPanel: Cron Jobs</h2>
            <ol><li>În cPanel, deschide <b>Cron Jobs</b>.</li><li>La „Common Settings” alege <b>Once Per Hour (0 * * * *)</b>.</li>
            <li>La „Command” lipește rândul de mai jos și apasă <b>Add New Cron Job</b>.</li></ol>
            <p><code>wget -q -O /dev/null "' . h($url) . '"</code></p>
            <p class="gri">Rulează din oră în oră, dar fiecare notificare pleacă doar după ora ei și o singură dată pe zi. Adresa conține o cheie: nu o publica.</p></div>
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

// ---------- Analiză (fără AI): completare, distribuții, galerie, cronologie, texte ----------

/** Etichetele opțiunilor unui câmp, după valoare. */
function option_map(array $f): array
{
    $m = [];
    foreach ($f['options'] ?? [] as $o) {
        $m[(string)$o['value']] = $o['label'];
    }
    if (($f['type'] ?? '') === 'boolean') {
        $m = ['1' => 'Da', '' => 'Nu', 'true' => 'Da', 'false' => 'Nu'];
    }
    return $m;
}

function field_text(array $f, $v): string
{
    if ($v === null || $v === '' || $v === []) {
        return '';
    }
    if (in_array($f['type'], ['choice', 'multi', 'boolean'], true)) {
        $m = option_map($f);
        return implode(', ', array_map(fn($x) => $m[is_bool($x) ? ($x ? 'true' : 'false') : (string)$x] ?? (string)$x, (array)$v));
    }
    if ($f['type'] === 'photo') {
        $n = count((array)$v);
        return $n === 1 ? '1 fotografie' : "$n fotografii";
    }
    return is_array($v) ? implode(', ', $v) : (string)$v;
}

/** Înregistrările participanților cu acord activ, decodate. */
function analysis_rows(?string $type = null, ?int $userId = null): array
{
    $where = consented_where() . ' AND e.deleted_at IS NULL';
    $args = [];
    if ($type) {
        $where .= ' AND e.type = ?';
        $args[] = $type;
    }
    if ($userId) {
        $where .= ' AND e.user_id = ?';
        $args[] = $userId;
    }
    $rows = q_all('SELECT e.id, e.user_id, e.type, e.data, e.created_at, u.pseudonym FROM ' . t('entries') . ' e JOIN ' . t('users') . " u ON u.id = e.user_id
                   WHERE $where ORDER BY e.created_at", $args);
    foreach ($rows as &$r) {
        $r['data'] = json_decode($r['data'], true) ?: [];
    }
    return $rows;
}

function analysis_page(): void
{
    $def = app_def();
    $types = [];
    foreach ($def['entry_types'] as $tp) {
        $types[$tp['id']] = $tp;
    }
    $v = (string)($_GET['v'] ?? 'completare');
    $tabs = '';
    foreach (['completare' => 'Completare', 'distributii' => 'Pe ocazii și răspunsuri', 'galerie' => 'Fotografii', 'texte' => 'Texte', 'participant' => 'Un participant'] as $k => $label) {
        $tabs .= '<a class="' . ($k === $v ? 'activ' : '') . '" href="?p=analiza&v=' . $k . '">' . h($label) . '</a>';
    }
    $tabs = '<div class="taburi">' . $tabs . '</div>';
    $primary = $types[$def['app']['primary'] ?? ''] ?? reset($types);

    if ($v === 'export-texte') {
        // Un rând pe răspuns text: se importă în NVivo, MAXQDA sau Atlas.ti ca tabel (cazuri = participanți).
        $slug = (string)($def['app']['slug'] ?? 'app');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $slug . '_texte.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $occ = $primary['title_field'] ?? null;
        fputcsv($out, ['participant', 'data', 'ora', 'tip', 'ocazia', 'momentul', 'intrebare', 'text']);
        foreach (analysis_rows() as $r) {
            $tp = $types[$r['type']] ?? null;
            if (!$tp || !empty($tp['setup'])) {
                continue;
            }
            $ocazia = '';
            $moment = '';
            foreach ($tp['fields'] as $f) {
                if ($f['id'] === 'ocazia') {
                    $ocazia = field_text($f, $r['data']['ocazia'] ?? null);
                }
                if ($occ && $f['id'] === $occ) {
                    $moment = field_text($f, $r['data'][$occ] ?? null);
                }
            }
            foreach ($tp['fields'] as $f) {
                if (!in_array($f['type'], ['text', 'longtext'], true)) {
                    continue;
                }
                $txt = trim((string)($r['data'][$f['id']] ?? ''));
                if ($txt === '') {
                    continue;
                }
                fputcsv($out, [$r['pseudonym'], local_time($r['created_at'], 'Y-m-d'), local_time($r['created_at'], 'H:i'), $tp['label'], $ocazia, $moment, $f['label'], $txt]);
            }
        }
        fclose($out);
        exit;
    }

    if ($v === 'completare') {
        $p = $def['app']['period'] ?? null;
        $tz = new DateTimeZone(LOCAL_TZ);
        $start = $p ? new DateTime($p['start'], $tz) : new DateTime('-13 days', $tz);
        $end = $p ? new DateTime($p['end'], $tz) : new DateTime('now', $tz);
        $today = new DateTime('today', $tz);
        $days = [];
        for ($d = clone $start; $d <= $end; $d->modify('+1 day')) {
            $days[] = $d->format('Y-m-d');
        }
        $users = q_all('SELECT u.id, u.pseudonym, u.last_seen_at FROM ' . t('users') . ' u WHERE ' . consented_where() . ' ORDER BY u.pseudonym');
        $grid = [];
        $byType = [];
        foreach (analysis_rows() as $r) {
            if (!empty($types[$r['type']]['setup'])) {
                continue;
            }
            $day = local_time($r['created_at'], 'Y-m-d');
            $grid[$r['user_id']][$day] = ($grid[$r['user_id']][$day] ?? 0) + 1;
            $byType[$r['user_id']][$r['type']] = ($byType[$r['user_id']][$r['type']] ?? 0) + 1;
        }
        $head = '<th>Participant</th>';
        foreach ($days as $d) {
            $head .= '<th class="zi">' . h(date('d.m', strtotime($d))) . '</th>';
        }
        $head .= '<th>Total</th>';
        foreach ($types as $tp) {
            if (empty($tp['setup'])) {
                $head .= '<th>' . h($tp['short_label'] ?? $tp['label']) . '</th>';
            }
        }
        $head .= '<th>Ultima zi cu ceva</th>';
        $body = '';
        foreach ($users as $u) {
            $row = '<td><a href="?p=analiza&v=participant&u=' . (int)$u['id'] . '">' . h($u['pseudonym']) . '</a></td>';
            $total = 0;
            $last = null;
            foreach ($days as $d) {
                $n = $grid[$u['id']][$d] ?? 0;
                $total += $n;
                if ($n) {
                    $last = $d;
                }
                $cls = $n ? 'plin' : ($d <= $today->format('Y-m-d') ? 'gol' : 'viitor');
                $row .= '<td class="zi ' . $cls . '">' . ($n ?: '') . '</td>';
            }
            $row .= '<td class="num">' . $total . '</td>';
            foreach ($types as $tp) {
                if (empty($tp['setup'])) {
                    $row .= '<td class="num">' . (int)($byType[$u['id']][$tp['id']] ?? 0) . '</td>';
                }
            }
            $quiet = $last === null || (new DateTime($last, $tz))->diff($today)->days >= 2;
            $row .= '<td' . ($quiet ? ' class="atentie"' : '') . '>' . ($last ? h(date('d.m', strtotime($last))) : 'nimic încă') . ($quiet ? ' · fără înregistrări de 2 zile' : '') . '</td>';
            $body .= '<tr>' . $row . '</tr>';
        }
        layout('Analiză', $tabs . '<p class="gri">Numărul de înregistrări pe zi, pentru fiecare participant cu acord activ. Galben: nicio înregistrare în ultimele 2 zile.</p>
            <div class="scroll"><table class="grila"><tr>' . $head . '</tr>' . ($body ?: '<tr><td colspan="99">Niciun participant cu acord încă.</td></tr>') . '</table></div>
            <p><a class="buton secundar" href="?p=analiza&v=export-texte">Descarcă textele pentru NVivo, MAXQDA sau Atlas.ti (CSV)</a></p>');
    }

    if ($v === 'distributii') {
        $tid = (string)($_GET['tip'] ?? $primary['id']);
        $tp = $types[$tid] ?? $primary;
        $filterField = (string)($_GET['f'] ?? '');
        $filterValue = $_GET['val'] ?? null;
        $rows = analysis_rows($tp['id']);
        $fdef = null;
        foreach ($tp['fields'] as $f) {
            if ($f['id'] === $filterField) {
                $fdef = $f;
            }
        }
        if ($fdef && $filterValue !== null) {
            $rows = array_values(array_filter($rows, fn($r) => in_array((string)$filterValue, array_map('strval', (array)($r['data'][$fdef['id']] ?? [])), true)));
        }
        $typeTabs = '';
        foreach ($types as $t2) {
            if (empty($t2['setup'])) {
                $typeTabs .= '<a class="' . ($t2['id'] === $tp['id'] ? 'activ' : '') . '" href="?p=analiza&v=distributii&tip=' . h($t2['id']) . '">' . h($t2['label']) . '</a>';
            }
        }
        $blocks = '';
        foreach ($tp['fields'] as $f) {
            if (!in_array($f['type'], ['choice', 'multi', 'boolean', 'scale'], true)) {
                continue;
            }
            $count = [];
            $answered = 0;
            foreach ($rows as $r) {
                $val = $r['data'][$f['id']] ?? null;
                if ($val === null || $val === '' || $val === []) {
                    continue;
                }
                $answered++;
                foreach ((array)$val as $x) {
                    $k = is_bool($x) ? ($x ? 'true' : 'false') : (string)$x;
                    $count[$k] = ($count[$k] ?? 0) + 1;
                }
            }
            arsort($count);
            $map = option_map($f);
            $max = max(array_merge([1], array_values($count)));
            $lines = '';
            foreach ($count as $k => $n) {
                $label = $f['type'] === 'scale' ? (string)$k : ($map[(string)$k] ?? (string)$k);
                $link = '?p=analiza&v=distributii&tip=' . h($tp['id']) . '&f=' . h($f['id']) . '&val=' . rawurlencode((string)$k);
                $lines .= '<div class="bara"><span><a href="' . $link . '" title="Arată doar aceste înregistrări">' . h($label) . '</a></span><meter min="0" max="' . $max . '" value="' . $n . '"></meter><b>' . $n . '</b></div>';
            }
            $blocks .= '<div class="card"><h2>' . h($f['label']) . '</h2><p class="gri">' . $answered . ' din ' . count($rows) . ' au răspuns' . ($f['type'] === 'multi' ? ' (se puteau bifa mai multe)' : '') . '</p><div class="bare">' . ($lines ?: '<p class="gri">Nimic încă.</p>') . '</div></div>';
        }
        $filterNote = '';
        if ($fdef && $filterValue !== null) {
            $map = option_map($fdef);
            $filterNote = '<p class="atentie">Doar înregistrările cu „' . h($fdef['label']) . '” = ' . h($map[(string)$filterValue] ?? (string)$filterValue) . ' (' . count($rows) . '). <a href="?p=analiza&v=distributii&tip=' . h($tp['id']) . '">Arată toate</a></p>';
        }
        layout('Analiză', $tabs . '<div class="taburi">' . $typeTabs . '</div>' . $filterNote .
            '<p class="gri">Apasă pe un răspuns ca să vezi doar înregistrările care îl au, de exemplu doar mesele de Crăciun.</p><div class="grila-carduri">' . $blocks . '</div>');
    }

    if ($v === 'galerie') {
        $items = '';
        foreach (analysis_rows() as $r) {
            $tp = $types[$r['type']] ?? null;
            if (!$tp) {
                continue;
            }
            $caption = [];
            foreach (['ocazia', $tp['title_field'] ?? ''] as $cf) {
                foreach ($tp['fields'] as $f) {
                    if ($cf && $f['id'] === $cf) {
                        $caption[] = field_text($f, $r['data'][$cf] ?? null);
                    }
                }
            }
            foreach ($tp['fields'] as $f) {
                if ($f['type'] !== 'photo') {
                    continue;
                }
                $desc = (string)($r['data'][$f['id'] . '_descriere'] ?? $r['data']['descriere'] ?? $r['data']['text'] ?? '');
                foreach ((array)($r['data'][$f['id']] ?? []) as $fid) {
                    $items .= '<figure><a href="?p=fisier&id=' . (int)$fid . '" target="_blank" rel="noopener"><img src="?p=fisier&id=' . (int)$fid . '" alt="" loading="lazy"></a>
                        <figcaption><b>' . h($r['pseudonym']) . '</b> · ' . h(local_time($r['created_at'], 'd.m H:i')) . '<br>' . h(implode(' · ', array_filter($caption))) .
                        ($desc !== '' ? '<br><i>' . h(mb_substr($desc, 0, 140)) . '</i>' : '') . '</figcaption></figure>';
                }
            }
        }
        layout('Analiză', $tabs . '<p class="gri">Toate fotografiile, în ordinea în care au fost făcute. Apasă pe una ca s-o vezi mare.</p><div class="galerie">' . ($items ?: '<p>Nicio fotografie încă.</p>') . '</div>');
    }

    if ($v === 'texte') {
        $tid = (string)($_GET['tip'] ?? $primary['id']);
        $tp = $types[$tid] ?? $primary;
        $typeTabs = '';
        foreach ($types as $t2) {
            if (empty($t2['setup'])) {
                $typeTabs .= '<a class="' . ($t2['id'] === $tp['id'] ? 'activ' : '') . '" href="?p=analiza&v=texte&tip=' . h($t2['id']) . '">' . h($t2['label']) . '</a>';
            }
        }
        $rows = analysis_rows($tp['id']);
        $blocks = '';
        foreach ($tp['fields'] as $f) {
            if (!in_array($f['type'], ['text', 'longtext'], true)) {
                continue;
            }
            $list = '';
            $words = [];
            foreach ($rows as $r) {
                $txt = trim((string)($r['data'][$f['id']] ?? ''));
                if ($txt === '') {
                    continue;
                }
                $list .= '<li><span class="gri">' . h($r['pseudonym']) . ' · ' . h(local_time($r['created_at'], 'd.m')) . '</span> ' . h($txt) . '</li>';
                foreach (preg_split('/[^\p{L}\-]+/u', mb_strtolower($txt)) as $w) {
                    if (mb_strlen($w) >= 4 && !in_array($w, ['pentru', 'care', 'este', 'sunt', 'fost', 'făcut', 'foarte', 'doar', 'mult', 'acasă', 'după', 'când', 'avut', 'mâncat'], true)) {
                        $words[$w] = ($words[$w] ?? 0) + 1;
                    }
                }
            }
            if ($list === '') {
                continue;
            }
            arsort($words);
            $top = '';
            foreach (array_slice($words, 0, 15, true) as $w => $n) {
                if ($n > 1) {
                    $top .= '<span class="eticheta">' . h($w) . ' · ' . $n . '</span> ';
                }
            }
            $blocks .= '<div class="card"><h2>' . h($f['label']) . '</h2>' . ($top ? '<p>Cuvinte care se repetă: ' . $top . '</p>' : '') . '<ul class="texte">' . $list . '</ul></div>';
        }
        layout('Analiză', $tabs . '<div class="taburi">' . $typeTabs . '</div>' . ($blocks ?: '<p>Niciun text încă.</p>') .
            '<p><a class="buton secundar" href="?p=analiza&v=export-texte">Descarcă toate textele (CSV)</a></p>');
    }

    // Un participant: cronologia lui
    $uid = (int)($_GET['u'] ?? 0);
    $users = q_all('SELECT u.id, u.pseudonym FROM ' . t('users') . ' u WHERE ' . consented_where() . ' ORDER BY u.pseudonym');
    $pick = '';
    foreach ($users as $u) {
        $pick .= '<a class="' . ($u['id'] == $uid ? 'activ' : '') . '" href="?p=analiza&v=participant&u=' . (int)$u['id'] . '">' . h($u['pseudonym']) . '</a>';
    }
    $timeline = '';
    if ($uid) {
        $lastDay = '';
        foreach (analysis_rows(null, $uid) as $r) {
            $tp = $types[$r['type']] ?? null;
            if (!$tp) {
                continue;
            }
            $day = local_time($r['created_at'], 'l, d.m');
            if ($day !== $lastDay) {
                $timeline .= '<h2>' . h(local_time($r['created_at'], 'd.m.Y')) . '</h2>';
                $lastDay = $day;
            }
            $items = '';
            foreach ($tp['fields'] as $f) {
                $txt = field_text($f, $r['data'][$f['id']] ?? null);
                if ($txt === '') {
                    continue;
                }
                if ($f['type'] === 'photo') {
                    $txt = '';
                    foreach ((array)$r['data'][$f['id']] as $fid) {
                        $txt .= '<a href="?p=fisier&id=' . (int)$fid . '" target="_blank" rel="noopener"><img src="?p=fisier&id=' . (int)$fid . '" alt="" class="mini"></a>';
                    }
                    $items .= '<dt>' . h($f['label']) . '</dt><dd>' . $txt . '</dd>';
                } else {
                    $items .= '<dt>' . h($f['label']) . '</dt><dd>' . h($txt) . '</dd>';
                }
            }
            $timeline .= '<div class="card"><b>' . h(local_time($r['created_at'], 'H:i')) . ' · ' . h($tp['label']) . '</b><dl>' . $items . '</dl></div>';
        }
    }
    layout('Analiză', $tabs . '<div class="taburi">' . ($pick ?: '<span>Niciun participant cu acord.</span>') . '</div>' . ($uid ? ($timeline ?: '<p>Nicio înregistrare încă.</p>') : '<p>Alege un participant.</p>'));
}

// ---------- Export Excel (.xlsx), fără biblioteci: un fișier zip cu foi XML ----------

function xlsx_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

function xlsx_sheet(array $rows): string
{
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>';
    foreach ($rows as $r => $row) {
        $x .= '<row r="' . ($r + 1) . '">';
        foreach (array_values($row) as $c => $v) {
            $ref = xlsx_col($c) . ($r + 1);
            $style = $r === 0 ? ' s="1"' : '';
            if (is_int($v) || is_float($v)) {
                $x .= '<c r="' . $ref . '"' . $style . '><v>' . $v . '</v></c>';
            } elseif ($v !== null && $v !== '') {
                $t = htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $x .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . $t . '</t></is></c>';
            }
        }
        $x .= '</row>';
    }
    return $x . '</sheetData></worksheet>';
}

/** Arhivă zip fără compresie (metoda „stored”), suficientă pentru .xlsx. */
function zip_stored(array $files): string
{
    $data = '';
    $central = '';
    $n = 0;
    foreach ($files as $name => $content) {
        $crc = crc32($content);
        $len = strlen($content);
        $head = pack('vvvvvVVVvv', 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0);
        $offset = strlen($data);
        $data .= "PK\x03\x04" . $head . $name . $content;
        $central .= "PK\x01\x02" . pack('v', 20) . $head . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
        $n++;
    }
    return $data . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($central), strlen($data), 0);
}

function xlsx_build(array $sheets): string
{
    $files = [];
    $wb = '';
    $rels = '';
    $ct = '';
    $i = 0;
    $used = [];
    foreach ($sheets as $name => $rows) {
        $i++;
        $clean = trim(mb_substr(trim(preg_replace('#\s+#u', ' ', preg_replace('#[\[\]:*?/\\\\]#', ' ', $name))), 0, 31));
        while (isset($used[mb_strtolower($clean)])) {
            $clean = mb_substr($clean, 0, 28) . ' ' . $i;
        }
        $used[mb_strtolower($clean)] = true;
        $files["xl/worksheets/sheet$i.xml"] = xlsx_sheet($rows);
        $wb .= '<sheet name="' . htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $ct . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wb . '</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>',
    ] + $files;
    return zip_stored($files);
}

/** Toate datele (participanți cu acord activ), cu etichete: o foaie pe capitol, participanții și textele. */
function export_excel(): void
{
    $def = app_def();
    $types = [];
    foreach ($def['entry_types'] as $tp) {
        $types[$tp['id']] = $tp;
    }
    $rows = analysis_rows();
    $users = q_all('SELECT u.id, u.pseudonym, u.created_at, (SELECT MIN(c.accepted_at) FROM ' . t('consents') . ' c WHERE c.user_id = u.id) acord FROM ' . t('users') . ' u WHERE ' . consented_where() . ' ORDER BY u.pseudonym');
    $byUser = [];
    $setupData = [];
    foreach ($rows as $r) {
        $byUser[$r['user_id']][$r['type']] = ($byUser[$r['user_id']][$r['type']] ?? 0) + 1;
        if (!empty($types[$r['type']]['setup'])) {
            $setupData[$r['user_id']][$r['type']] = $r['data'];
        }
    }
    // Participanții, cu răspunsurile de la început („Despre tine”).
    $head = ['Participant', 'Primul acord'];
    foreach ($types as $tp) {
        if (!empty($tp['setup'])) {
            foreach ($tp['fields'] as $f) {
                $head[] = $f['label'];
            }
        }
    }
    foreach ($types as $tp) {
        if (empty($tp['setup'])) {
            $head[] = 'Nr. ' . mb_strtolower($tp['short_label'] ?? $tp['label']);
        }
    }
    $sheet = [$head];
    foreach ($users as $u) {
        $line = [$u['pseudonym'], local_time($u['acord'], 'Y-m-d H:i')];
        foreach ($types as $tp) {
            if (!empty($tp['setup'])) {
                foreach ($tp['fields'] as $f) {
                    $line[] = field_text($f, $setupData[$u['id']][$tp['id']][$f['id']] ?? null);
                }
            }
        }
        foreach ($types as $tp) {
            if (empty($tp['setup'])) {
                $line[] = (int)($byUser[$u['id']][$tp['id']] ?? 0);
            }
        }
        $sheet[] = $line;
    }
    $sheets = ['Participanți' => $sheet];
    // Câte o foaie pe capitol.
    foreach ($types as $tp) {
        if (!empty($tp['setup'])) {
            continue;
        }
        $head = ['Participant', 'Data', 'Ora'];
        foreach ($tp['fields'] as $f) {
            $head[] = $f['label'];
        }
        $sheet = [$head];
        foreach ($rows as $r) {
            if ($r['type'] !== $tp['id']) {
                continue;
            }
            $line = [$r['pseudonym'], local_time($r['created_at'], 'Y-m-d'), local_time($r['created_at'], 'H:i')];
            foreach ($tp['fields'] as $f) {
                $v = $r['data'][$f['id']] ?? null;
                $line[] = ($f['type'] === 'scale' || $f['type'] === 'number') && is_numeric($v) ? $v + 0 : field_text($f, $v);
            }
            $sheet[] = $line;
        }
        $sheets[$tp['short_label'] ?? $tp['label']] = $sheet;
    }
    // Toate textele, un rând pe răspuns.
    $sheet = [['Participant', 'Data', 'Ora', 'Capitol', 'Întrebarea', 'Text']];
    foreach ($rows as $r) {
        $tp = $types[$r['type']] ?? null;
        if (!$tp || !empty($tp['setup'])) {
            continue;
        }
        foreach ($tp['fields'] as $f) {
            $txt = trim((string)(in_array($f['type'], ['text', 'longtext'], true) ? ($r['data'][$f['id']] ?? '') : ''));
            if ($txt !== '') {
                $sheet[] = [$r['pseudonym'], local_time($r['created_at'], 'Y-m-d'), local_time($r['created_at'], 'H:i'), $tp['short_label'] ?? $tp['label'], $f['label'], $txt];
            }
        }
    }
    $sheets['Texte'] = $sheet;
    $slug = (string)($def['app']['slug'] ?? 'app');
    admin_log('export', 'xlsx');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $slug . '_toate_datele_' . local_time(gmdate('Y-m-d H:i:s'), 'Y-m-d') . '.xlsx"');
    echo xlsx_build($sheets);
    exit;
}


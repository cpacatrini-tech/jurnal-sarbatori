<?php
// Ștergeri și servirea fișierelor; folosite de API și de panoul de administrare.
defined('APP') || exit;

function photo_ids_in(array $data): array
{
    $ids = [];
    foreach ($data as $v) {
        if (is_array($v)) {
            foreach ($v as $x) {
                if (is_int($x)) {
                    $ids[] = $x;
                }
            }
        }
    }
    return $ids;
}

function delete_entry_files(int $userId, array $data): void
{
    foreach (photo_ids_in($data) as $fid) {
        $row = q_one('SELECT * FROM ' . t('files') . ' WHERE id = ? AND user_id = ?', [$fid, $userId]);
        if ($row) {
            @unlink(storage_dir() . '/' . basename($row['stored_name']));
            q('DELETE FROM ' . t('files') . ' WHERE id = ?', [$fid]);
        }
    }
}

/** Ștergere completă la cererea participantului (dreptul la ștergere, GDPR art. 17). */
function delete_user_data(int $userId): void
{
    foreach (q_all('SELECT stored_name FROM ' . t('files') . ' WHERE user_id = ?', [$userId]) as $f) {
        @unlink(storage_dir() . '/' . basename($f['stored_name']));
    }
    foreach (['files', 'entries', 'consents', 'sessions', 'ai_usage'] as $table) {
        q('DELETE FROM ' . t($table) . ' WHERE user_id = ?', [$userId]);
    }
    try {
        q('DELETE FROM ' . t('push_subs') . ' WHERE user_id = ?', [$userId]);
    } catch (Throwable $e) {
        // tabelul există doar după migrația 002
    }
    // Rândul rămâne doar ca pseudonimul să nu fie refolosit; nu mai conține date personale.
    q('UPDATE ' . t('users') . ' SET email = NULL, code_hash = NULL, grp = NULL, deleted_at = ? WHERE id = ?', [now_utc(), $userId]);
    try {
        q('UPDATE ' . t('users') . ' SET code_enc = NULL WHERE id = ?', [$userId]);
    } catch (Throwable $e) {
        // Coloana apare odată cu migrarea 003; până atunci nu e nimic de șters.
    }
}

function send_file(array $row): void
{
    $path = storage_dir() . '/' . basename($row['stored_name']);
    if (!is_file($path)) {
        fail(404, 'Fișier lipsă.');
    }
    header_remove('Content-Type');
    header('Content-Type: ' . $row['mime']);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400');
    readfile($path);
    exit;
}

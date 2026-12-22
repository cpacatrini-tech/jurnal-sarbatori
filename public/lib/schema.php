<?php
// Validarea înregistrărilor după app.config.json și pregătirea exportului.
defined('APP') || exit;

const FIELD_TYPES = ['text', 'longtext', 'number', 'scale', 'choice', 'multi', 'boolean', 'date', 'datetime', 'photo'];

function entry_type(string $id): ?array
{
    foreach (app_def()['entry_types'] ?? [] as $type) {
        if (($type['id'] ?? '') === $id) {
            return $type;
        }
    }
    return null;
}

function option_values(array $field): array
{
    return array_map(fn($o) => $o['value'], $field['options'] ?? []);
}

/**
 * Întoarce [datele curățate, erori]. Câmpurile necunoscute se ignoră.
 * Fotografiile sunt ID-uri de fișiere; proprietarul lor se verifică în API.
 */
function validate_entry(array $type, array $data): array
{
    $clean = [];
    $errors = [];
    foreach ($type['fields'] ?? [] as $field) {
        $id = $field['id'];
        $label = $field['label'] ?? $id;
        // show_if: câmpul contează doar când condiția e îndeplinită; altfel răspunsul se ignoră.
        if (!empty($field['show_if']) && !condition_met($field['show_if'], $clean)) {
            continue;
        }
        $v = $data[$id] ?? null;
        $empty = $v === null || $v === '' || $v === [];
        if ($empty) {
            if (!empty($field['required'])) {
                $errors[$id] = "Completează: $label";
            }
            continue;
        }
        switch ($field['type']) {
            case 'text':
            case 'longtext':
                $max = (int)($field['max_length'] ?? ($field['type'] === 'text' ? 500 : 5000));
                if (!is_string($v) || mb_strlen($v) > $max) {
                    $errors[$id] = "Text prea lung la: $label";
                    break;
                }
                $clean[$id] = trim($v);
                break;
            case 'number':
            case 'scale':
                if (!is_numeric($v)) {
                    $errors[$id] = "Număr invalid la: $label";
                    break;
                }
                $n = $field['type'] === 'scale' ? (int)$v : (float)$v;
                $min = $field['min'] ?? ($field['type'] === 'scale' ? 1 : null);
                $max = $field['max'] ?? ($field['type'] === 'scale' ? 5 : null);
                if (($min !== null && $n < $min) || ($max !== null && $n > $max)) {
                    $errors[$id] = "Valoare în afara intervalului la: $label";
                    break;
                }
                $clean[$id] = $n;
                break;
            case 'choice':
                if (!in_array($v, option_values($field), true)) {
                    $errors[$id] = "Opțiune invalidă la: $label";
                    break;
                }
                $clean[$id] = $v;
                break;
            case 'multi':
                $allowed = option_values($field);
                if (!is_array($v) || array_diff($v, $allowed)) {
                    $errors[$id] = "Opțiuni invalide la: $label";
                    break;
                }
                $clean[$id] = array_values(array_intersect($allowed, $v));
                break;
            case 'boolean':
                $clean[$id] = (bool)$v;
                break;
            case 'date':
            case 'datetime':
                if (!is_string($v) || strtotime($v) === false) {
                    $errors[$id] = "Dată invalidă la: $label";
                    break;
                }
                $clean[$id] = $v;
                break;
            case 'photo':
                $ids = is_array($v) ? $v : [$v];
                $max = (int)($field['max_photos'] ?? 3);
                $ids = array_values(array_filter($ids, fn($x) => is_int($x) && $x > 0));
                if (count($ids) > $max) {
                    $errors[$id] = "Prea multe fotografii la: $label";
                    break;
                }
                $clean[$id] = $ids;
                break;
            default:
                $errors[$id] = "Tip de câmp necunoscut: " . $field['type'];
        }
    }
    return [$clean, $errors];
}

/** show_if: {"field": "id", "in": [valori]} sau {"field": "id", "filled": true}; câmpul sursă trebuie să fie înaintea celui condiționat. */
function condition_met(array $cond, array $clean): bool
{
    $v = $clean[$cond['field'] ?? ''] ?? null;
    if ($v === null) {
        return false;
    }
    if (!empty($cond['filled'])) {
        return $v !== '' && $v !== [];
    }
    foreach ((array)$v as $x) {
        if (in_array($x, $cond['in'] ?? [], true)) {
            return true;
        }
    }
    return false;
}

/** Verifică app.config.json; folosit în panoul de administrare și la teste. */
function check_app_def(): array
{
    $problems = [];
    $def = app_def();
    foreach (['app', 'consent', 'entry_types'] as $k) {
        if (empty($def[$k])) {
            $problems[] = "Lipsește secțiunea „{$k}”.";
        }
    }
    $period = $def['app']['period'] ?? null;
    if ($period !== null) {
        $ok = is_array($period) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $period['start'] ?? '') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $period['end'] ?? '');
        if (!$ok || $period['start'] > $period['end']) {
            $problems[] = 'app.period trebuie să aibă start și end în forma AAAA-LL-ZZ, cu start înainte de end.';
        }
    }
    $seenTypes = [];
    foreach ($def['entry_types'] ?? [] as $type) {
        $tid = $type['id'] ?? '';
        if (!preg_match('/^[a-z][a-z0-9_]{0,30}$/', $tid)) {
            $problems[] = "ID de tip invalid: „{$tid}” (litere mici, cifre, _).";
        }
        if (isset($seenTypes[$tid])) {
            $problems[] = "Tip duplicat: {$tid}";
        }
        $seenTypes[$tid] = true;
        $seen = [];
        foreach ($type['fields'] ?? [] as $f) {
            $fid = $f['id'] ?? '';
            if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $fid)) {
                $problems[] = "ID de câmp invalid în {$tid}: „{$fid}”.";
            }
            if (isset($seen[$fid])) {
                $problems[] = "Câmp duplicat în {$tid}: {$fid}";
            }
            $seen[$fid] = true;
            if (!in_array($f['type'] ?? '', FIELD_TYPES, true)) {
                $problems[] = "Tip necunoscut în {$tid}.{$fid}: " . ($f['type'] ?? '?');
            }
            if (in_array($f['type'] ?? '', ['choice', 'multi'], true) && empty($f['options'])) {
                $problems[] = "{$tid}.{$fid} nu are opțiuni.";
            }
            if (!empty($f['show_if'])) {
                $src = $f['show_if']['field'] ?? '';
                if (!isset($seen[$src]) || $src === $fid) {
                    $problems[] = "{$tid}.{$fid}: show_if trimite la „{$src}”, care trebuie să fie un câmp de mai sus.";
                }
                if (empty($f['show_if']['filled']) && (empty($f['show_if']['in']) || !is_array($f['show_if']['in']))) {
                    $problems[] = "{$tid}.{$fid}: show_if are nevoie de o listă „in” sau de „filled”: true.";
                }
            }
        }
    }
    return $problems;
}

/** Nume de variabilă valid în SPSS (max. 64 caractere, începe cu literă, fără diacritice). */
function spss_name(string $name): string
{
    $name = strtr($name, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't']);
    $name = preg_replace('/[^A-Za-z0-9_]/', '_', $name) ?? 'v';
    if (!preg_match('/^[A-Za-z]/', $name)) {
        $name = 'v' . $name;
    }
    return substr($name, 0, 64);
}

/**
 * Coloanele exportului pentru un tip: fiecare câmp devine una sau mai multe variabile.
 * Câmpurile „multi” devin variabile 0/1, una pentru fiecare opțiune.
 */
function export_columns(array $type): array
{
    $cols = [];
    foreach ($type['fields'] ?? [] as $f) {
        $label = $f['label'] ?? $f['id'];
        switch ($f['type']) {
            case 'multi':
                foreach ($f['options'] as $o) {
                    $cols[] = ['name' => spss_name($f['id'] . '_' . $o['value']), 'field' => $f['id'], 'option' => $o['value'],
                        'label' => "$label: {$o['label']}", 'kind' => 'num', 'values' => [0 => 'Nu', 1 => 'Da']];
                }
                break;
            case 'choice':
                $numeric = array_reduce($f['options'], fn($c, $o) => $c && is_int($o['value']), true);
                $values = [];
                foreach ($f['options'] as $o) {
                    $values[$o['value']] = $o['label'];
                }
                $cols[] = ['name' => spss_name($f['id']), 'field' => $f['id'], 'label' => $label,
                    'kind' => $numeric ? 'num' : 'str', 'values' => $values];
                break;
            case 'scale':
                $values = [];
                foreach ($f['scale_labels'] ?? [] as $k => $lab) {
                    $values[(int)$k] = $lab;
                }
                $cols[] = ['name' => spss_name($f['id']), 'field' => $f['id'], 'label' => $label, 'kind' => 'num', 'values' => $values];
                break;
            case 'number':
                $cols[] = ['name' => spss_name($f['id']), 'field' => $f['id'], 'label' => $label, 'kind' => 'num'];
                break;
            case 'boolean':
                $cols[] = ['name' => spss_name($f['id']), 'field' => $f['id'], 'label' => $label, 'kind' => 'num', 'values' => [0 => 'Nu', 1 => 'Da']];
                break;
            case 'datetime':
                $cols[] = ['name' => spss_name($f['id']), 'field' => $f['id'], 'label' => "$label (ora României)", 'kind' => 'datetime'];
                break;
            case 'photo':
                $cols[] = ['name' => spss_name($f['id'] . '_nr'), 'field' => $f['id'], 'label' => "$label (nr. fotografii)", 'kind' => 'count'];
                break;
            default:
                $cols[] = ['name' => spss_name($f['id']), 'field' => $f['id'], 'label' => $label, 'kind' => 'str'];
        }
    }
    return $cols;
}

function export_value(array $col, array $data)
{
    $v = $data[$col['field']] ?? null;
    switch ($col['kind']) {
        case 'datetime':
            return is_string($v) ? local_datetime($v) : '';
        case 'count':
            return is_array($v) ? count($v) : 0;
        case 'num':
            if (isset($col['option'])) {
                return $v === null ? '' : (in_array($col['option'], (array)$v, true) ? 1 : 0);
            }
            if (is_bool($v)) {
                return $v ? 1 : 0;
            }
            return $v ?? '';
        default:
            $text = is_array($v) ? implode('; ', $v) : (string)($v ?? '');
            // Un text care începe cu = + - @ ar fi executat ca formulă când CSV-ul e deschis în Excel.
            return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
    }
}

/** Data și ora în ora României, ca text „YYYY-MM-DD HH:MM” (ușor de citit în Excel și SPSS). */
function local_datetime(string $iso): string
{
    $ts = strtotime($iso);
    if ($ts === false) {
        return $iso;
    }
    $d = new DateTime('@' . $ts);
    $d->setTimezone(new DateTimeZone('Europe/Bucharest'));
    return $d->format('Y-m-d H:i');
}

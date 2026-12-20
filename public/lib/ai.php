<?php
// Apel către Claude API făcut de server. Cheia rămâne în config.php, niciodată în browser.
defined('APP') || exit;

function ai_enabled(): bool
{
    return !empty(app_def()['ai']['enabled']) && (string)cfg('anthropic_api_key', '') !== '';
}

/** Întoarce textul răspunsului sau aruncă excepție. */
function ai_ask(string $userText, string $context = ''): string
{
    $def = app_def()['ai'] ?? [];
    $system = (string)($def['system_prompt'] ?? 'Răspunde scurt, în limba română.');
    $content = $context !== '' ? "Context:\n$context\n\nÎntrebare:\n$userText" : $userText;

    $payload = [
        'model' => (string)cfg('ai_model', $def['model'] ?? 'claude-haiku-5-5'),
        'max_tokens' => (int)($def['max_tokens'] ?? 800),
        'system' => $system,
        'messages' => [['role' => 'user', 'content' => $content]],
    ];

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => [
            'content-type: application/json',
            'anthropic-version: 2023-06-01',
            'x-api-key: ' . cfg('anthropic_api_key'),
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('Conexiune eșuată: ' . $err);
    }
    $res = json_decode((string)$raw, true);
    if ($status !== 200 || !is_array($res)) {
        error_log('Claude API ' . $status . ': ' . substr((string)$raw, 0, 500));
        throw new RuntimeException('Serviciul AI nu a răspuns.');
    }
    $text = '';
    foreach ($res['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'text') {
            $text .= $block['text'];
        }
    }
    return $text;
}

/** Numără apelurile pe zi și utilizator; false dacă limita zilnică a fost atinsă. */
function ai_quota_ok(int $userId): bool
{
    $limit = (int)(app_def()['ai']['max_per_day'] ?? 20);
    $day = gmdate('Y-m-d');
    q('INSERT INTO ' . t('ai_usage') . ' (user_id, day, calls) VALUES (?, ?, 1)
       ON DUPLICATE KEY UPDATE calls = calls + 1', [$userId, $day]);
    $row = q_one('SELECT calls FROM ' . t('ai_usage') . ' WHERE user_id = ? AND day = ?', [$userId, $day]);
    return (int)$row['calls'] <= $limit;
}

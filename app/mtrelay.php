<?php
declare(strict_types=1);

/**
 * Minimal MTRelay (no custom modules)
 * - Accepts JSON POST:
 *   { k, job_id, chat_id, confirm_mid, name, size, mime, public_url, stored_name }
 * - Verifies relay_secret from Settings/config.php
 * - Uses Telegram Bot API to edit confirm message and show download link
 */

header('Content-Type: application/json; charset=utf-8');

function jexit(array $out, int $code = 200): void {
    http_response_code($code);
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function http_post_json(string $url, array $data): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    return ['http' => $http, 'body' => $body, 'err' => $err];
}

$APP_DIR  = __DIR__;
$ROOT_DIR = realpath($APP_DIR.'/..') ?: dirname($APP_DIR);

$configFile = $ROOT_DIR.'/Settings/config.php';
if (!is_file($configFile)) {
    jexit(['ok' => false, 'error' => 'config_missing'], 500);
}
$config = include $configFile;
if (!is_array($config)) {
    jexit(['ok' => false, 'error' => 'config_invalid'], 500);
}

$relaySecret = (string)($config['mtproto']['relay_secret'] ?? '');
$botToken    = (string)($config['telegram']['API_KEY'] ?? '');

if ($relaySecret === '' || $botToken === '') {
    jexit(['ok' => false, 'error' => 'missing_secret_or_token'], 500);
}

$raw = file_get_contents('php://input');
$data = json_decode((string)$raw, true);
if (!is_array($data)) {
    jexit(['ok' => false, 'error' => 'bad_json'], 400);
}

$k = (string)($data['k'] ?? '');
if ($k === '' || !hash_equals($relaySecret, $k)) {
    jexit(['ok' => false, 'error' => 'forbidden'], 403);
}

$chatId     = (int)($data['chat_id'] ?? 0);
$confirmMid = (int)($data['confirm_mid'] ?? 0);
$publicUrl  = (string)($data['public_url'] ?? '');
$name       = (string)($data['name'] ?? 'file');
$size       = (int)($data['size'] ?? 0);
$mime       = (string)($data['mime'] ?? 'application/octet-stream');

if ($chatId <= 0 || $confirmMid <= 0 || $publicUrl === '') {
    jexit(['ok' => false, 'error' => 'missing_fields'], 400);
}

$sizeMb = $size > 0 ? round($size / 1024 / 1024, 2) : 0;

$text =
    "✅ فایل آماده شد\n" .
    "📄 نام: {$name}\n" .
    ($sizeMb > 0 ? "📦 حجم: {$sizeMb} MB\n" : "") .
    "🧩 نوع: {$mime}\n\n" .
    "🔗 لینک دانلود:\n" .
    $publicUrl;

$apiBase = "https://api.telegram.org/bot{$botToken}/";

// Edit confirm message
$res = http_post_json($apiBase.'editMessageText', [
    'chat_id' => $chatId,
    'message_id' => $confirmMid,
    'text' => $text,
    'disable_web_page_preview' => true,
]);

if ($res['http'] < 200 || $res['http'] >= 300) {
    jexit([
        'ok' => false,
        'error' => 'telegram_api_failed',
        'http' => $res['http'],
        'err' => $res['err'],
        'resp' => $res['body'],
    ], 500);
}

jexit(['ok' => true]);
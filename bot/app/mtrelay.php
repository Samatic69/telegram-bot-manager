<?php
declare(strict_types=1);
require_once __DIR__.'/UpgradeGate.php';
enterBotRuntime();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function relay_exit(array $out, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function relay_queue_update(string $file, string $jobId, array $changes): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
    $fp = @fopen($file, 'c+');
    if (!$fp) return false;
    $ok = false;
    if (flock($fp, LOCK_EX)) {
        rewind($fp);
        $raw = stream_get_contents($fp);
        $queue = json_decode((string)$raw, true);
        if (!is_array($queue)) $queue = [];
        if (isset($queue[$jobId]) && is_array($queue[$jobId])) {
            $queue[$jobId] = array_merge($queue[$jobId], $changes);
            $json = json_encode($queue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false && ftruncate($fp, 0) && rewind($fp)) {
                $ok = fwrite($fp, $json) === strlen($json);
                fflush($fp);
            }
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return $ok;
}

function telegram_post(string $token, string $method, array $data): array
{
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    $json = json_decode((string)$body, true);
    return ['ok' => $body !== false && $status >= 200 && $status < 300 && is_array($json) && !empty($json['ok']), 'http' => $status, 'error' => $error, 'response' => $json];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') relay_exit(['ok' => false, 'error' => 'method_not_allowed'], 405);
$root = dirname(__DIR__);
$config = is_file($root . '/Settings/config.php') ? include $root . '/Settings/config.php' : null;
if (!is_array($config)) relay_exit(['ok' => false, 'error' => 'config_missing'], 500);
$secret = (string)($config['mtproto']['relay_secret'] ?? '');
$token = (string)($config['telegram']['API_KEY'] ?? '');
if ($secret === '' || $token === '') relay_exit(['ok' => false, 'error' => 'credentials_missing'], 500);
$data = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($data) || !hash_equals($secret, (string)($data['k'] ?? ''))) relay_exit(['ok' => false, 'error' => 'forbidden'], 403);

$jobId = (string)($data['job_id'] ?? '');
$chatId = (int)($data['chat_id'] ?? 0);
$confirmMid = (int)($data['confirm_mid'] ?? 0);
$status = (string)($data['status'] ?? 'done');
$url = (string)($data['public_url'] ?? '');
$storedName = basename((string)($data['stored_name'] ?? ''));
$name = trim((string)($data['name'] ?? 'file'));
$size = max(0, (int)($data['size'] ?? 0));
$mime = trim((string)($data['mime'] ?? 'application/octet-stream'));
if (!preg_match('/^[a-f0-9]{32}$/i', $jobId) || $chatId <= 0 || $confirmMid <= 0 || !in_array($status, ['done', 'failed'], true)) {
    relay_exit(['ok' => false, 'error' => 'invalid_fields'], 400);
}
$queueFile = $root . '/tmp/queue/pending_jobs.json';
$queueRaw = '';
if (is_file($queueFile)) {
    $queueHandle = @fopen($queueFile, 'rb');
    if ($queueHandle !== false) {
        if (flock($queueHandle, LOCK_SH)) {
            $queueRaw = (string)stream_get_contents($queueHandle);
            flock($queueHandle, LOCK_UN);
        }
        fclose($queueHandle);
    }
}
$queue = json_decode((string)$queueRaw, true);
$job = is_array($queue) ? ($queue[$jobId] ?? null) : null;
if (!is_array($job) || (int)($job['user'] ?? 0) !== $chatId || (int)($job['confirm_message_id'] ?? 0) !== $confirmMid) {
    relay_exit(['ok' => false, 'error' => 'job_mismatch'], 404);
}
$userFile = $root . '/Settings/UserManager.php';
$userData = is_file($userFile) ? include $userFile : null;
$allowed = false;
if (is_array($userData) && is_array($userData['users'] ?? null)) {
    foreach ($userData['users'] as $user) {
        if (is_array($user) && (int)($user['id'] ?? 0) === $chatId && strtolower((string)($user['status'] ?? '')) === 'active') {
            $allowed = true;
            break;
        }
    }
}
if (!$allowed) {
    relay_queue_update($queueFile, $jobId, ['status' => 'failed', 'failure_reason' => 'user_inactive']);
    relay_exit(['ok' => false, 'error' => 'user_inactive'], 403);
}

if ($status === 'failed') {
    $result = telegram_post($token, 'editMessageText', [
        'chat_id' => $chatId,
        'message_id' => $confirmMid,
        'text' => '❌ پردازش فایل بزرگ انجام نشد. لطفاً فایل را دوباره ارسال کنید یا با مدیر سامانه تماس بگیرید.',
    ]);
    relay_queue_update($queueFile, $jobId, ['status' => 'failed', 'failure_reason' => 'mtproto_worker']);
    if (!$result['ok']) relay_exit(['ok' => false, 'error' => 'telegram_api_failed', 'http' => $result['http']], 502);
    relay_exit(['ok' => true]);
}

if ($url === '' || $storedName === '' || $size <= 0) relay_exit(['ok' => false, 'error' => 'invalid_file_fields'], 400);
$urlParts = parse_url($url);
if (!is_array($urlParts) || !in_array(strtolower((string)($urlParts['scheme'] ?? '')), ['https', 'http'], true) || isset($urlParts['user']) || isset($urlParts['pass'])) {
    relay_exit(['ok' => false, 'error' => 'invalid_public_url'], 400);
}

$text = "✅ فایل آماده شد\n📄 نام: {$name}\n📦 حجم: " . round($size / 1048576, 2) . " MB\n🧩 نوع: {$mime}\n\n🔗 لینک دانلود:\n{$url}";
$replyMarkup = ['inline_keyboard' => [[['text' => '🗑 حذف فایل', 'callback_data' => 'delete:' . $jobId]]]];
$saved = relay_queue_update($queueFile, $jobId, [
    'status' => 'done',
    'stored_name' => $storedName,
    'public_url' => $url,
    'size' => $size,
    'mime' => $mime,
    'completed_at' => date('Y-m-d H:i:s'),
]);
if (!$saved) relay_exit(['ok' => false, 'error' => 'queue_update_failed'], 500);

$result = telegram_post($token, 'editMessageText', [
    'chat_id' => $chatId,
    'message_id' => $confirmMid,
    'text' => $text,
    'disable_web_page_preview' => true,
    'reply_markup' => $replyMarkup,
]);
if (!$result['ok']) {
    relay_queue_update($queueFile, $jobId, ['status' => 'failed', 'failure_reason' => 'telegram_api']);
    relay_exit(['ok' => false, 'error' => 'telegram_api_failed', 'http' => $result['http']], 502);
}
relay_exit(['ok' => true]);

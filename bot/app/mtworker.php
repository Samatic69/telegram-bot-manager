<?php
declare(strict_types=1);
require_once __DIR__.'/UpgradeGate.php';
enterBotRuntime();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

@ignore_user_abort(true);
@set_time_limit(0);
@ini_set('max_execution_time', '0');
@ini_set('memory_limit', '512M');

// paths
$APP_DIR  = __DIR__; // /bot/app
$ROOT_DIR = realpath($APP_DIR . '/..') ?: ($APP_DIR . '/..');

$CONFIG_FILE = $ROOT_DIR . '/Settings/config.php';
$QUEUE_FILE  = $ROOT_DIR . '/tmp/queue/pending_jobs.json';
$LOG_FILE    = $ROOT_DIR . '/tmp/logs/system.json';

$MADELINE_DIR     = $APP_DIR . '/madeline';
$MADELINE_PHP     = $MADELINE_DIR . '/madeline.php';
$MADELINE_SESSION = $MADELINE_DIR . '/session.madeline';

function json_out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(['ok'=>false,'error'=>'method_not_allowed'], 405);
function ensure_dir(string $dir): bool {
    return is_dir($dir) ? true : @mkdir($dir, 0775, true);
}
function now_ts(): string { return date('Y-m-d H:i:s'); }
function log_write(string $file, string $level, string $message, array $context = []): void {
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $row = [
        'timestamp' => now_ts(),
        'level'     => strtoupper($level),
        'message'   => $message,
        'context'   => (object)$context,
    ];
    @file_put_contents($file, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
}
function notify_mt_failure(array $config, string $secret, string $jobId, array $job): void {
    $url = trim((string)($config['mtproto']['relay_url'] ?? ''));
    if ($url === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == '443') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $scheme = $https ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/app/mtworker.php')));
        if ($host === '') return;
        $url = rtrim($scheme . '://' . $host . $dir, '/') . '/mtrelay.php';
    }
    if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') return;
    $payload = ['k' => $secret, 'job_id' => $jobId, 'chat_id' => (int)($job['user'] ?? 0), 'confirm_mid' => (int)($job['confirm_message_id'] ?? 0), 'status' => 'failed'];
    $ch = curl_init($url);
    if ($ch === false) return;
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
    curl_exec($ch);
    curl_close($ch);
}

// load config
if (!is_file($CONFIG_FILE)) json_out(['ok'=>false,'error'=>'missing_config'], 500);
$config = include $CONFIG_FILE;
if (!is_array($config)) json_out(['ok'=>false,'error'=>'bad_config'], 500);

$relaySecret = $config['mtproto']['relay_secret'] ?? null;
if (!is_string($relaySecret) || $relaySecret === '') {
    log_write($LOG_FILE, 'error', 'mtworker_no_relay_secret', []);
    json_out(['ok'=>false,'error'=>'no_relay_secret','msg'=>'relay_secret missing in config'], 500);
}

// auth
$k = $_POST['k'] ?? '';
if (!is_string($k) || !hash_equals($relaySecret, $k)) {
    log_write($LOG_FILE, 'warning', 'mtworker_bad_secret', []);
    json_out(['ok'=>false,'error'=>'forbidden','msg'=>'bad relay secret'], 403);
}

// job id
$jobId = $_POST['job'] ?? '';
if (!is_string($jobId) || !preg_match('/^[a-f0-9]{32}$/i', $jobId)) json_out(['ok'=>false,'error'=>'bad_request','msg'=>'invalid job id'], 400);

// queue
if (!is_file($QUEUE_FILE)) {
    log_write($LOG_FILE, 'warning', 'mtworker_queue_missing', ['queue'=>$QUEUE_FILE]);
    json_out(['ok'=>false,'error'=>'queue_missing','msg'=>'queue file missing'], 500);
}
$queueHandle = @fopen($QUEUE_FILE, 'rb');
if ($queueHandle === false) json_out(['ok'=>false,'error'=>'queue_read_failed'], 500);
if (!flock($queueHandle, LOCK_SH)) {
    fclose($queueHandle);
    json_out(['ok'=>false,'error'=>'queue_read_failed'], 500);
}
$queueRaw = stream_get_contents($queueHandle);
flock($queueHandle, LOCK_UN);
fclose($queueHandle);
$queue = json_decode((string)$queueRaw, true);
if (!is_array($queue)) json_out(['ok'=>false,'error'=>'bad_queue','msg'=>'queue json invalid'], 500);

if (!isset($queue[$jobId]) || !is_array($queue[$jobId])) {
    log_write($LOG_FILE, 'warning', 'mtworker_job_not_found', ['job_id'=>$jobId,'queue'=>$QUEUE_FILE]);
    json_out(['ok'=>false,'error'=>'job_not_found','msg'=>'job not found in queue'], 404);
}

$job = $queue[$jobId];
$botPeer = $job['bot_peer'] ?? ($config['mtproto']['bot_peer'] ?? '');
$fwMid   = $job['mt_forwarded_mid'] ?? ($job['fw_mid'] ?? null);

if ((!is_string($botPeer) || trim($botPeer) === '') && !empty($config['telegram']['API_KEY'])) {
    $me = curl_init('https://api.telegram.org/bot' . $config['telegram']['API_KEY'] . '/getMe');
    if ($me !== false) {
        curl_setopt_array($me, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $meBody = curl_exec($me);
        curl_close($me);
        $meData = json_decode((string)$meBody, true);
        $botUser = (string)($meData['result']['username'] ?? '');
        if ($botUser !== '') $botPeer = '@' . $botUser;
    }
}

if (!is_numeric($fwMid) || !is_string($botPeer) || trim($botPeer) === '') {
    log_write($LOG_FILE, 'error', 'mtworker_bad_job_fields', ['job_id'=>$jobId,'need'=>'mt_forwarded_mid_and_bot_peer']);
    notify_mt_failure($config, $relaySecret, $jobId, $job);
    json_out(['ok'=>false,'error'=>'bad_job','msg'=>'missing worker peer or forwarded message id'], 500);
}
$fwMid = (int)$fwMid;

// madeline load
if (!is_file($MADELINE_PHP)) {
    notify_mt_failure($config, $relaySecret, $jobId, $job);
    json_out(['ok'=>false,'error'=>'missing_madeline'], 500);
}
require_once $MADELINE_PHP;
if (!class_exists('\\danog\\MadelineProto\\API')) {
    notify_mt_failure($config, $relaySecret, $jobId, $job);
    json_out(['ok'=>false,'error'=>'madeline_not_loaded'], 500);
}

// downloads dir
$dlDir = $ROOT_DIR . '/tmp/downloads';
if (!ensure_dir($dlDir)) {
    notify_mt_failure($config, $relaySecret, $jobId, $job);
    json_out(['ok'=>false,'error'=>'tmp_not_writable'], 500);
}

log_write($LOG_FILE, 'info', 'mtworker_start', [
    'job_id'   => $jobId,
    'bot_peer' => $botPeer,
    'fw_mid_ba'=> $fwMid,
    'queue'    => $QUEUE_FILE
]);

try {
    log_write($LOG_FILE, 'info', 'mtworker_mp_start_begin', ['job_id'=>$jobId]);
    $MP = new \danog\MadelineProto\API($MADELINE_SESSION);
    $MP->start();
    log_write($LOG_FILE, 'info', 'mtworker_mp_start_ok', ['job_id'=>$jobId]);

    // ✅ FIX: به‌جای getHistory، مستقیم getMessages با id مشخص
    $ids = [$fwMid];
    log_write($LOG_FILE, 'info', 'mtworker_getMessages_begin', [
        'job_id'=>$jobId,
        'peer'=>$botPeer,
        'ids'=>$ids,
        't'=>microtime(true),
    ]);

    $res = $MP->messages->getMessages([
        'peer' => $botPeer,
        'id'   => $ids,
    ]);

    $messages = $res['messages'] ?? [];
    $cnt = is_array($messages) ? count($messages) : -1;

    log_write($LOG_FILE, 'info', 'mtworker_getMessages_ok', [
        'job_id'=>$jobId,
        'count'=>$cnt,
        't'=>microtime(true),
    ]);

    if (!is_array($messages) || $cnt <= 0) {
        log_write($LOG_FILE, 'warning', 'mtworker_media_not_found', ['job_id'=>$jobId,'fw_mid'=>$fwMid,'reason'=>'empty_messages']);
        notify_mt_failure($config, $relaySecret, $jobId, $job);
        json_out(['ok'=>false,'error'=>'media_not_found','msg'=>'getMessages returned empty'], 200);
    }

    // پیدا کردن پیام مناسب (اولویت با fwMid)
    $mediaMsg = null;

    foreach ($messages as $m) {
        if (isset($m['id']) && (int)$m['id'] === $fwMid) {
            $mediaMsg = $m;
            break;
        }
    }
    if (empty($mediaMsg['media'])) {
        log_write($LOG_FILE, 'warning', 'mtworker_media_not_found', ['job_id'=>$jobId,'fw_mid'=>$fwMid,'reason'=>'no_media_field']);
        notify_mt_failure($config, $relaySecret, $jobId, $job);
        json_out(['ok'=>false,'error'=>'media_not_found','msg'=>'messages exist but no media field'], 200);
    }

    $mediaMid = (int)($mediaMsg['id'] ?? 0);

    log_write($LOG_FILE, 'info', 'mtworker_media_found', [
        'job_id'=>$jobId,
        'peer_used'=>$botPeer,
        'media_mid'=>$mediaMid,
    ]);

    // download
    $origName = $job['name'] ?? 'file.bin';
    $safeName = preg_replace('~[^a-zA-Z0-9._-]+~', '_', $origName);
    require_once $ROOT_DIR . '/modules/Files/DownloadLink.php';
    $storedName = DownloadLink::storedName((string)$origName);

    $savePath = $dlDir . '/' . $storedName;
    $partPath = $savePath . '.part';

    log_write($LOG_FILE, 'info', 'mtworker_download_start', [
        'job_id'=>$jobId,
        'save_path'=>$savePath
    ]);

    $MP->downloadToFile($mediaMsg, $partPath);

    clearstatcache(true, $partPath);
    $bytes = @filesize($partPath) ?: 0;
    $maxBytes = max(1, (int)($config['log']['size_file_pr'] ?? 200)) * 1024 * 1024;
    if ($bytes <= 0 || $bytes > $maxBytes || !@rename($partPath, $savePath)) {
        @unlink($partPath);
        log_write($LOG_FILE, 'error', 'mtworker_download_invalid_size', ['job_id'=>$jobId, 'bytes'=>$bytes, 'limit'=>$maxBytes]);
        notify_mt_failure($config, $relaySecret, $jobId, $job);
        json_out(['ok'=>false,'error'=>'download_size_invalid','job_id'=>$jobId], 413);
    }

    // web base for tmp
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == '443')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $scheme = $isHttps ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $tmpWebBase = trim((string)($config['tmp']['web_base'] ?? ''));
    if ($tmpWebBase === '') {
        $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/app/mtworker.php')));
        $projectPath = dirname($scriptDir);
        if ($host === '') json_out(['ok'=>false,'error'=>'cannot_detect_public_url'], 500);
        $tmpWebBase = $scheme . '://' . $host . rtrim($projectPath, '/') . '/tmp';
    }
    $publicUrl = DownloadLink::url((string)$tmpWebBase, $storedName, (string)$origName);

    log_write($LOG_FILE, 'info', 'mtworker_download_done', [
        'job_id'=>$jobId,
        'bytes'=>$bytes,
        'public_url'=>$publicUrl,
        'stored_name'=>$storedName
    ]);

    $relayUrl = trim((string)($config['mtproto']['relay_url'] ?? ''));
    if ($relayUrl === '') {
        $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/app/mtworker.php')));
        $relayUrl = rtrim($scheme . '://' . $host . $scriptDir, '/') . '/mtrelay.php';
    }
    if (strtolower((string)parse_url($relayUrl, PHP_URL_SCHEME)) !== 'https') {
        log_write($LOG_FILE, 'error', 'mtworker_relay_rejected_non_https', ['job_id'=>$jobId]);
        json_out(['ok'=>false,'error'=>'relay_requires_https'], 500);
    }
    $relayPayload = [
        'k' => $relaySecret,
        'job_id' => $jobId,
        'chat_id' => (int)($job['user'] ?? 0),
        'confirm_mid' => (int)($job['confirm_message_id'] ?? 0),
        'name' => (string)$origName,
        'size' => $bytes,
        'mime' => (string)($job['mime'] ?? 'application/octet-stream'),
        'public_url' => $publicUrl,
        'stored_name' => $storedName,
    ];
    $relay = curl_init($relayUrl);
    curl_setopt_array($relay, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($relayPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $relayBody = curl_exec($relay);
    $relayCode = (int)curl_getinfo($relay, CURLINFO_HTTP_CODE);
    $relayError = curl_error($relay);
    curl_close($relay);
    $relayResult = json_decode((string)$relayBody, true);
    if ($relayBody === false || $relayCode < 200 || $relayCode >= 300 || empty($relayResult['ok'])) {
        log_write($LOG_FILE, 'error', 'mtworker_relay_failed', ['job_id'=>$jobId, 'http'=>$relayCode, 'error'=>$relayError]);
        json_out(['ok'=>false,'error'=>'relay_failed','job_id'=>$jobId], 502);
    }

    json_out([
        'ok' => true,
        'job_id' => $jobId,
        'stored_name' => $storedName,
        'bytes' => $bytes,
        'public_url' => $publicUrl,
        'media_mid' => $mediaMid,
        'relayed' => true,
    ], 200);

} catch (\Throwable $e) {
    log_write($LOG_FILE, 'error', 'mtworker_exception', [
        'job_id'=>$jobId,
        'error'=>$e->getMessage(),
        'file'=>$e->getFile(),
        'line'=>$e->getLine(),
    ]);
    notify_mt_failure($config, $relaySecret, $jobId, $job);
    json_out(['ok'=>false,'error'=>'worker_exception'], 500);
}

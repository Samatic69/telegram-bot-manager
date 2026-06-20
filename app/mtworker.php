<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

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

// load config
if (!is_file($CONFIG_FILE)) json_out(['ok'=>false,'error'=>'missing_config','msg'=>"Config not found: $CONFIG_FILE"], 500);
$config = include $CONFIG_FILE;
if (!is_array($config)) json_out(['ok'=>false,'error'=>'bad_config','msg'=>"Config did not return array: $CONFIG_FILE"], 500);

$relaySecret = $config['mtproto']['relay_secret'] ?? null;
if (!is_string($relaySecret) || $relaySecret === '') {
    log_write($LOG_FILE, 'error', 'mtworker_no_relay_secret', []);
    json_out(['ok'=>false,'error'=>'no_relay_secret','msg'=>'relay_secret missing in config'], 500);
}

// auth
$k = $_GET['k'] ?? ($_POST['k'] ?? '');
if (!is_string($k) || !hash_equals($relaySecret, $k)) {
    log_write($LOG_FILE, 'warning', 'mtworker_bad_secret', ['given'=> is_string($k) ? substr($k,0,8).'…' : '']);
    json_out(['ok'=>false,'error'=>'forbidden','msg'=>'bad relay secret'], 403);
}

// job id
$jobId = $_GET['job'] ?? ($_POST['job'] ?? '');
if (!is_string($jobId) || $jobId === '') json_out(['ok'=>false,'error'=>'bad_request','msg'=>'missing job'], 400);

// queue
if (!is_file($QUEUE_FILE)) {
    log_write($LOG_FILE, 'warning', 'mtworker_queue_missing', ['queue'=>$QUEUE_FILE]);
    json_out(['ok'=>false,'error'=>'queue_missing','msg'=>'queue file missing'], 500);
}
$queueRaw = @file_get_contents($QUEUE_FILE);
$queue = json_decode((string)$queueRaw, true);
if (!is_array($queue)) json_out(['ok'=>false,'error'=>'bad_queue','msg'=>'queue json invalid'], 500);

if (!isset($queue[$jobId]) || !is_array($queue[$jobId])) {
    log_write($LOG_FILE, 'warning', 'mtworker_job_not_found', ['job_id'=>$jobId,'queue'=>$QUEUE_FILE]);
    json_out(['ok'=>false,'error'=>'job_not_found','msg'=>'job not found in queue'], 404);
}

$job = $queue[$jobId];
$botPeer = $job['bot_peer'] ?? '@Link2_me_bot';
$fwMid   = $job['mt_forwarded_mid'] ?? ($job['fw_mid'] ?? null);

if (!is_numeric($fwMid)) {
    log_write($LOG_FILE, 'error', 'mtworker_bad_job_fields', ['job_id'=>$jobId,'need'=>'mt_forwarded_mid']);
    json_out(['ok'=>false,'error'=>'bad_job','msg'=>'missing mt_forwarded_mid in job'], 500);
}
$fwMid = (int)$fwMid;

// madeline load
if (!is_file($MADELINE_PHP)) json_out(['ok'=>false,'error'=>'missing_madeline','msg'=>"madeline.php not found: $MADELINE_PHP"], 500);
require_once $MADELINE_PHP;
if (!class_exists('\\danog\\MadelineProto\\API')) json_out(['ok'=>false,'error'=>'madeline_not_loaded','msg'=>'MadelineProto API class not found'], 500);

// downloads dir
$dlDir = $ROOT_DIR . '/tmp/downloads';
if (!ensure_dir($dlDir)) json_out(['ok'=>false,'error'=>'tmp_not_writable','msg'=>"Cannot create downloads dir: $dlDir"], 500);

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
    $ids = array_values(array_unique([
        $fwMid,
        $fwMid - 1,
        $fwMid + 1,
        $fwMid - 2,
        $fwMid + 2,
    ]));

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
    if ($mediaMsg === null) {
        // fallback: اولین پیام دارای media
        foreach ($messages as $m) {
            if (isset($m['media']) || isset($m['document']) || isset($m['photo'])) {
                $mediaMsg = $m;
                break;
            }
        }
    }

    if ($mediaMsg === null) {
        log_write($LOG_FILE, 'warning', 'mtworker_media_not_found', ['job_id'=>$jobId,'fw_mid'=>$fwMid,'reason'=>'no_media_field']);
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
    $storedName = $jobId . '_' . $safeName;

    $savePath = $dlDir . '/' . $storedName;

    log_write($LOG_FILE, 'info', 'mtworker_download_start', [
        'job_id'=>$jobId,
        'save_path'=>$savePath
    ]);

    $MP->downloadToFile($mediaMsg, $savePath);

    clearstatcache(true, $savePath);
    $bytes = @filesize($savePath) ?: 0;

    // web base for tmp
    $tmpWebBase = $config['tmp']['web_base'] ?? 'https://s3tl.n-cpanel.xyz/bot/tmp';
    $publicUrl = rtrim((string)$tmpWebBase, '/') . '/downloads/' . rawurlencode($storedName);

    log_write($LOG_FILE, 'info', 'mtworker_download_done', [
        'job_id'=>$jobId,
        'bytes'=>$bytes,
        'public_url'=>$publicUrl,
        'stored_name'=>$storedName
    ]);

    json_out([
        'ok' => true,
        'job_id' => $jobId,
        'stored_name' => $storedName,
        'bytes' => $bytes,
        'public_url' => $publicUrl,
        'media_mid' => $mediaMid
    ], 200);

} catch (\Throwable $e) {
    log_write($LOG_FILE, 'error', 'mtworker_exception', [
        'job_id'=>$jobId,
        'error'=>$e->getMessage(),
        'file'=>$e->getFile(),
        'line'=>$e->getLine(),
    ]);
    json_out(['ok'=>false,'error'=>'exception','msg'=>$e->getMessage()], 200);
}
<?php
declare(strict_types=1);
require_once __DIR__.'/../bot/modules/Core/Logger.php';
require_once __DIR__.'/../bot/modules/Core/JsonFileStorage.php';
require_once __DIR__.'/../bot/modules/Queue/PendingQueue.php';

$path = sys_get_temp_dir() . '/tbm-duplicate-' . bin2hex(random_bytes(6)) . '.json';
$queue = new PendingQueue($path, new Logger(['log'=>['log_file'=>'no']]));
try {
    $queue->put('pending-id', ['user'=>10,'file_unique_id'=>'stable-file-id','status'=>'pending_confirm','ts'=>date('Y-m-d H:i:s')]);
    $queue->put('done-id', ['user'=>10,'file_unique_id'=>'done-file-id','status'=>'done','ts'=>date('Y-m-d H:i:s')]);
    $queue->put('failed-id', ['user'=>10,'file_unique_id'=>'failed-file-id','status'=>'failed','ts'=>date('Y-m-d H:i:s')]);
    $queue->put('other-user', ['user'=>11,'file_unique_id'=>'stable-file-id','status'=>'done','ts'=>date('Y-m-d H:i:s')]);
    if (($queue->findTelegramDuplicate(10,'stable-file-id')['_id'] ?? '') !== 'pending-id') throw new RuntimeException('Pending duplicate not found');
    if (($queue->findTelegramDuplicate(10,'done-file-id')['_id'] ?? '') !== 'done-id') throw new RuntimeException('Completed duplicate not found');
    if ($queue->findTelegramDuplicate(10,'failed-file-id') !== null) throw new RuntimeException('Failed item must be retryable');
    if ($queue->findTelegramDuplicate(12,'stable-file-id') !== null) throw new RuntimeException('Duplicate crossed user boundary');
    $sourceKey = hash('sha256', 'direct-link');
    $queue->put('completed-link', ['user'=>10,'source_type'=>'http','source_key'=>$sourceKey,'status'=>'done','stored_name'=>'ab'.str_repeat('c',30).'.mp4','ts'=>date('Y-m-d H:i:s')]);
    $found = $queue->findOrRegisterLink(10, $sourceKey, 'https://example.test/video.mp4', 'new-link', ['user'=>10,'source_key'=>$sourceKey,'url'=>'https://example.test/video.mp4'], static fn(string $name): bool => true);
    if (($found['_id'] ?? '') !== 'completed-link') throw new RuntimeException('Completed direct URL duplicate not found');
    if ($queue->findOrRegisterLink(11, $sourceKey, 'https://example.test/video.mp4', '', null, static fn(string $name): bool => true) !== null) throw new RuntimeException('Direct URL duplicate crossed user boundary');
} finally {
    @unlink($path);
    @unlink($path.'.lock');
}
echo "duplicate file lookup verified\n";

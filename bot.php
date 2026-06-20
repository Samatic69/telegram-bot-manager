<?php
//bot.php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__ . '/modules/MTProto/MtWorkerClient.php';
require_once __DIR__ . '/modules/Core/SettingsManager.php';
require_once __DIR__ . '/modules/Core/Logger.php';
require_once __DIR__ . '/modules/Core/JsonFileStorage.php';
require_once __DIR__ . '/modules/Core/FolderManager.php';
require_once __DIR__ . '/modules/Core/TmpManager.php';
require_once __DIR__ . '/modules/Queue/PendingQueue.php';

require_once __DIR__ . '/modules/Messaging/MessageTheme.php';
require_once __DIR__ . '/modules/Messaging/Telegram/MessageHandler.php';
require_once __DIR__ . '/modules/Messaging/Telegram/SafeMessenger.php';
require_once __DIR__ . '/modules/Users/UserModule.php';
require_once __DIR__ . '/modules/Telegram/CallbackHandler.php';
require_once __DIR__ . '/modules/Telegram/FileHandler.php';

try {
    $settings = new SettingsManager(__DIR__ . '/Settings/config.php');
    date_default_timezone_set($settings->get('log.timezone', 'Asia/Tehran'));

    $logger   = new Logger($settings);
    $folders  = new FolderManager(__DIR__, $logger);
    $tmp      = new TmpManager($folders, $logger);
    $queue    = new PendingQueue($tmp->path('queue', 'pending_jobs.json'), $logger);
    $mess     = new SafeMessenger(new MessageHandler((string)$settings->get('telegram.API_KEY', ''), $logger), $logger);
    $users    = new UserModule($settings, $logger);

    $raw   = file_get_contents('php://input') ?: '{}';
    $input = json_decode($raw, true);

    if (isset($input['callback_query'])) {
        $cb = new CallbackHandler($settings, $logger, $tmp, $queue, $mess);
        $cb->handle($input['callback_query']);
        echo json_encode(['ok'=>true,'cb'=>true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (is_array($input) && ($input['status'] ?? '') === 'done') {
        $chatId = (int)($input['origin_user'] ?? 0);
        if ($chatId) {
            $text = MessageTheme::downloadDone(
                (string)($input['name'] ?? 'file'),
                MessageTheme::sizeMB((int)($input['size'] ?? 0)),
                (string)($input['mime'] ?? '-'),
                null,
                null,
                (string)($input['url'] ?? '#')
            );
            $mess->sendMessage($chatId, $text);
        }
        echo json_encode(['ok'=>true,'from'=>'app'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $handler = new TelegramFileHandler($settings, $mess, $logger, $folders, $tmp, $users, $queue);
    $handler->run($input);

    echo json_encode(['ok'=>true], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    $logger = $logger ?? new Logger(['log'=>['log_file'=>'yes', 'log_file_name'=>'emergency.log', 'log_type'=>'advanced', 'timezone'=>'Asia/Tehran']]);
    $logger->error('Top-level error', ['error'=>$e->getMessage(), 'trace'=>$e->getTraceAsString()]);
    http_response_code(500);
    echo json_encode(['ok'=>false, 'error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/MTProto/MtWorkerClient.php';
require_once dirname(__DIR__) . '/modules/Core/SettingsManager.php';
require_once dirname(__DIR__) . '/modules/Core/Logger.php';
require_once dirname(__DIR__) . '/modules/Core/JsonFileStorage.php';
require_once dirname(__DIR__) . '/modules/Core/FolderManager.php';
require_once dirname(__DIR__) . '/modules/Core/TmpManager.php';
require_once dirname(__DIR__) . '/modules/Queue/PendingQueue.php';
require_once __DIR__ . '/WorkQueue.php';

require_once dirname(__DIR__) . '/modules/Messaging/MessageTheme.php';
require_once dirname(__DIR__) . '/modules/Messaging/Telegram/MessageHandler.php';
require_once dirname(__DIR__) . '/modules/Messaging/Telegram/SafeMessenger.php';
require_once dirname(__DIR__) . '/modules/Users/UserModule.php';
require_once dirname(__DIR__) . '/modules/Telegram/CallbackHandler.php';
require_once dirname(__DIR__) . '/modules/Telegram/FileHandler.php';

function services(SettingsManager $settings): array {
    $telegramToken = (string)$settings->get('telegram.API_KEY');
    $logger   = new Logger($settings);
    $folders  = new FolderManager(dirname(__DIR__), $logger, (string)$settings->get('tmp.web_base', ''));
    $tmp      = new TmpManager($folders, $logger);
    $queue    = new PendingQueue($tmp->path('queue', 'pending_jobs.json'), $logger);
    $mess     = new SafeMessenger(new MessageHandler($telegramToken, $logger), $logger);
    $users    = new UserModule($settings, $logger);
    $workQueue = new WorkQueue();

    return [new TelegramFileHandler($settings,$mess,$logger,$folders,$tmp,$users,$queue,$workQueue),
        new CallbackHandler($settings,$logger,$tmp,$queue,$mess,$users), $users, $logger];
}

<?php
//bot.php
declare(strict_types=1);
require_once __DIR__.'/app/UpgradeGate.php';
enterBotRuntime();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__.'/app/services.php';
require_once __DIR__.'/app/WorkQueue.php';
require_once __DIR__.'/app/run.php';
try {
    $settings = new SettingsManager(__DIR__ . '/Settings/config.php');
    $telegramToken = (string)$settings->get('telegram.API_KEY', '');
    if ($telegramToken === '' || str_contains($telegramToken, 'REPLACE_WITH')) {
        throw new RuntimeException('ابتدا توکن جدید تلگرام را در Settings/config.php وارد کنید.');
    }
    $webhookSecret = (string)$settings->get('telegram.webhook_secret', '');
    if ($webhookSecret === '' || str_contains($webhookSecret, 'REPLACE_WITH') || !preg_match('/^[A-Za-z0-9_-]{1,256}$/', $webhookSecret)) {
        throw new RuntimeException('برای فعال‌سازی امن، telegram.webhook_secret را تنظیم کنید.');
    }
    $receivedSecret = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if (!hash_equals($webhookSecret, $receivedSecret)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    date_default_timezone_set($settings->get('log.timezone', 'Asia/Tehran'));

    require_once __DIR__.'/vendor/autoload.php';
    [$files, $callbacks, $users, $logger] = services($settings);
    $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    $pendingPath=__DIR__.'/tmp/setup-pending.php';
    if (is_file($pendingPath) && !is_file(__DIR__.'/tmp/installed.lock')) {
        // During setup, acknowledge updates without running bot actions.
        // The owner proves access by receiving and entering the OTP in the panel.
        echo json_encode(['ok'=>true]);exit;
    }
    $bot = new \SergiX44\Nutgram\Nutgram($telegramToken);
    $bot->setRunningMode(\SergiX44\Nutgram\RunningMode\Webhook::class);
    require_once __DIR__.'/app/ChatPanel.php';
    $msg=$input['message']??[];
    $callback=$input['callback_query']??[];
    $uid=(int)($msg['from']['id']??$callback['from']['id']??0);
    $panel=new ChatPanel($telegramToken,$uid);
    $handled=false;
    if ($uid>0 && ($msg['chat']['type']??'')==='private' && !isset($msg['text'])) {
        $handled=true;
        try {
            $logger->info('telegram_media_received',['message_id'=>(int)$msg['message_id']]);
            $files->run($input);
        } catch(Throwable $failure) {
            $logger->error('telegram_media_failed',['class'=>get_class($failure),'file'=>basename($failure->getFile()),'line'=>$failure->getLine()]);
            $panel->say('دریافت فایل انجام نشد. مدیر می‌تواند گزارش telegram_media_failed را بررسی کند.');
        }
    } elseif ($uid>0 && (isset($msg['text']) || ($callback['data']??'')==='my_destinations' || str_starts_with($callback['data']??'','dest:'))) {
        try { $handled=$panel->handle($input); }
        catch(Throwable $failure) {
            $handled=true;
            error_log('panel_error '.get_class($failure).' line '.$failure->getLine());
            $panel->say('پنل در دسترس نیست. دوباره /panel را بزن.');
        }
    }
    $bot->onMessage(static function () use ($files,$input) { $files->run($input); });
    $bot->onCallbackQuery(static function () use ($callbacks, $input, $users, $bot, $logger) {
        $cb = $input['callback_query'];
        $uid = (int)($cb['from']['id'] ?? 0);
        if ($users->isAllowed($uid) && preg_match('/^(accept|cancel)(?:_group)?:/', $cb['data'] ?? '')) {
            $queue=new WorkQueue();
            $lock=fopen(__DIR__.'/tmp/queue/approval.lock','c');
            if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('قفل تأیید قابل دسترسی نیست.');
            try {
                if (str_starts_with($cb['data'],'cancel')) {
                    $approval=$cb;
                    $approval['data']=preg_replace('/^cancel/','accept',$cb['data']);
                    if ($queue->hasAny(array_keys($callbacks->approvedItems($approval)))) throw new DomainException('این درخواست قبلاً وارد صف شده است.');
                    $callbacks->handle($cb);
                    return;
                }
                $items = $callbacks->approvedItems($cb);
                if ($queue->hasAny(array_keys($items))) throw new DomainException('این درخواست قبلاً ثبت شده است.');
                $queue->addItems($items);
                foreach ($items as $id => $item) {
                    $logger->info('job_confirmed', ['job_id'=>(string)$id]);
                    $callbacks->showQueued(array_merge($item, ['_job_id'=>(string)$id]));
                }
                $notice='در صف پردازش ثبت شد';
            } catch (DomainException $e) { $notice=$e->getMessage(); } finally { fclose($lock); }
            $bot->answerCallbackQuery(callback_query_id: $cb['id'], text: $notice);
            return;
        }
        $callbacks->handle($cb);
    });
    if (!$handled) $bot->run();
    echo json_encode(['ok'=>true]);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
    try { processBatch(8, 40, 'webhook'); } catch (Throwable $e) { error_log('post-webhook queue runner failed: ' . get_class($e)); }
} catch (Throwable $e) {
    $logger = $logger ?? new Logger(['log'=>['log_file'=>'yes', 'log_file_name'=>'emergency.log', 'log_type'=>'advanced', 'timezone'=>'Asia/Tehran']]);
    $logger->error('Top-level error', ['error'=>$e->getMessage(), 'trace'=>$e->getTraceAsString()]);
    http_response_code(500);
    echo json_encode(['ok'=>false, 'error'=>'internal_error'], JSON_UNESCAPED_UNICODE);
}

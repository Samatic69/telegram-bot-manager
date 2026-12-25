<?php
declare(strict_types=1);

function recordInbound(string $stage, ?Throwable $fault=null): void {
    $data=['time'=>time(),'stage'=>$stage];
    if ($fault) $data['location']=basename($fault->getFile()).':'.$fault->getLine().' '.get_class($fault);
    @file_put_contents(__DIR__.'/tmp/inbound-status.json',json_encode($data),LOCK_EX);
}
require_once __DIR__.'/app/UpgradeGate.php';
enterBotRuntime();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

try {
    $stage='config';
    $cfg=require __DIR__.'/Settings/config.php';
    $telegramToken=(string)($cfg['telegram']['API_KEY']??'');
    $webhookSecret=(string)($cfg['telegram']['webhook_secret']??'');
    if (!$telegramToken || !preg_match('/^[A-Za-z0-9_-]{1,256}$/D',$webhookSecret) || str_contains($webhookSecret,'REPLACE_WITH')) throw new RuntimeException();
    $receivedSecret = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if (!hash_equals($webhookSecret, $receivedSecret)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $stage='input';
    recordInbound($stage);
    $input=json_decode(file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
    if (is_file(__DIR__.'/tmp/setup-pending.php') && !is_file(__DIR__.'/tmp/installed.lock')) {
        recordInbound('setup_pending');
        exit('{"ok":true}');
    }
    $msg=$input['message']??[];
    $cb=$input['callback_query']??[];
    $uid=(int)($msg['from']['id']??$cb['from']['id']??0);
    $private=$uid>0 && ($msg['chat']['type']??'')==='private' && (int)$msg['chat']['id']===$uid;
    $cmd=trim((string)($msg['text']??''));
    $folderInput=false;
    if ($private && $cmd==='/start' && is_file(__DIR__.'/tmp/destinations/profiles.sqlite')) {
        try {
            $check=new PDO('sqlite:'.__DIR__.'/tmp/destinations/profiles.sqlite');
            $dialog=$check->query("SELECT data FROM dialogs WHERE uid=$uid AND expires>=".time())->fetchColumn();
            $folderInput=(json_decode((string)$dialog,true)['field']??'')==='folder';
            unset($check);
        } catch(Throwable) {}
    }
    if (!$folderInput && $private && preg_match('~^/start(?:@\w+)?(?:\s.*)?$~su',$cmd)) {
        recordInbound('start_reply');
        exit(json_encode(['method'=>'sendMessage','chat_id'=>$uid,'text'=>"👋 ربات آماده دریافت پیام است.\nیک فایل یا لینک بفرست یا /panel را بزن.",'reply_markup'=>['inline_keyboard'=>[[['text'=>'👤 پنل من','callback_data'=>'my_destinations']]]]]));
    }
    $media=array_intersect_key($msg,array_flip(['document','photo','video','audio','voice','animation','video_note','sticker']));
    if (!$media && (($private && isset($msg['text'])) || ($cb['data']??'')==='my_destinations' || str_starts_with($cb['data']??'','dest:'))) {
        $stage='panel';
        require_once __DIR__.'/app/ChatPanel.php';
        if ((new ChatPanel($telegramToken,$uid))->handle($input)) {
            recordInbound('panel_handled');
            echo '{"ok":true}';
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
            try {ChatPanel::pump($telegramToken);} catch(Throwable $e){recordInbound('outbox_error',$e);}
            exit;
        }
    }
    $stage='services';
    recordInbound($stage);
    require_once __DIR__.'/vendor/autoload.php';
    require_once __DIR__.'/app/services.php';
    require_once __DIR__.'/app/run.php';
    $settings=new SettingsManager(__DIR__.'/Settings/config.php');
    date_default_timezone_set($settings->get('log.timezone','Asia/Tehran'));
    [$files,$callbacks,$users,$logger]=services($settings);
    if ($private) {
        $stage=$media?'file':'link';
        recordInbound($stage);
        if (isset($msg['video_note']) && !isset($msg['video'])) $input['message']['video']=$msg['video_note'];
        if (!isset($msg['document']) && isset($msg['animation'])) $input['message']['document']=$msg['animation'];
        $files->run($input);
        recordInbound($stage.'_handled');
    } else {
        $stage='dispatch';
        require_once __DIR__.'/vendor/autoload.php';
    $bot = new \SergiX44\Nutgram\Nutgram($telegramToken);
    $bot->setRunningMode(\SergiX44\Nutgram\RunningMode\Webhook::class);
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
    $bot->run();
    recordInbound('dispatch_handled');
    }
    echo json_encode(['ok'=>true]);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
    try { processBatch(8, 40, 'webhook'); } catch (Throwable $e) { error_log('post-webhook queue runner failed: ' . get_class($e)); }
} catch (Throwable $e) {
    recordInbound($stage.'_error',$e);
    if (!empty($private)) {
        echo json_encode(['method'=>'sendMessage','chat_id'=>$uid,'text'=>'پردازش متوقف شد. کد پیگیری برای مدیر: '.$stage.'_error']);
    } else {
        http_response_code(500);
        echo '{"ok":false}';
    }
}

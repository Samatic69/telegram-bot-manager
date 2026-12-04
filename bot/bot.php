<?php
//bot.php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

require_once __DIR__.'/app/services.php';
require_once __DIR__.'/app/WorkQueue.php';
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
    [$files, $callbacks, $users] = services($settings);
    $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    $bot = new \SergiX44\Nutgram\Nutgram($telegramToken);
    $bot->setRunningMode(\SergiX44\Nutgram\RunningMode\Webhook::class);
    $bot->onMessage(static function () use ($files, $input) { $files->run($input); });
    $bot->onCallbackQuery(static function () use ($callbacks, $input, $users, $bot) {
        $cb = $input['callback_query'];
        $uid = (int)($cb['from']['id'] ?? 0);
        if ($users->isAllowed($uid) && preg_match('/^accept(?:_group)?:/', $cb['data'] ?? '')) {
            (new WorkQueue())->add((int)$input['update_id'], $cb);
            $bot->answerCallbackQuery(callback_query_id: $cb['id'], text: 'در صف پردازش ثبت شد');
            return;
        }
        $callbacks->handle($cb);
    });
    $bot->run();
    echo json_encode(['ok'=>true]);
} catch (Throwable $e) {
    $logger = $logger ?? new Logger(['log'=>['log_file'=>'yes', 'log_file_name'=>'emergency.log', 'log_type'=>'advanced', 'timezone'=>'Asia/Tehran']]);
    $logger->error('Top-level error', ['error'=>$e->getMessage(), 'trace'=>$e->getTraceAsString()]);
    http_response_code(500);
    echo json_encode(['ok'=>false, 'error'=>'internal_error'], JSON_UNESCAPED_UNICODE);
}

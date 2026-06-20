<?php
declare(strict_types=1);

require_once __DIR__ . '/madeline.php';

$MadelineProto = new \danog\MadelineProto\API('session.madeline');
$MadelineProto->start();

try {
    // ۱) تست گرفتن تاریخچه
    $history = $MadelineProto->messages->getHistory([
        'peer'  => '@sahmadmousavii', // یکی از یوزرنیم‌ها یا چت‌هات
        'limit' => 3,
    ]);

    echo "=== getHistory ===\n";
    print_r($history);

    // ۲) تست ارسال پیام
    $res = $MadelineProto->messages->sendMessage([
        'peer'    => '@sahmadmousavii',
        'message' => 'پیام تستی - debug ' . time(),
    ]);

    echo "=== sendMessage ===\n";
    print_r($res);

    // ۳) تست ویرایش پیام (اگر لازم بود)
    // $MadelineProto->messages->editMessage([...]);

} catch (\Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
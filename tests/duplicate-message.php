<?php
declare(strict_types=1);
require_once __DIR__ . '/../bot/modules/Messaging/MessageTheme.php';

$message = MessageTheme::downloadAlreadyReceived(
    'DrTel-090ef04c-5.mp4',
    '0.95 مگابایت',
    'video/mp4',
    null,
    'https://example.com/file'
);
$expected = "🎉 قبلاً دریافت شده است😎\n"
    . "🪪 نام فایل : DrTel-090ef04c-5.mp4\n"
    . "📦 حجم فایل : 0.95 مگابایت\n"
    . "🧩 فرمت فایل : video/mp4\n\n"
    . "🔗 https://example.com/file";
if ($message !== $expected || str_contains($message, '\\n')) {
    throw new RuntimeException('Duplicate download message formatting is invalid');
}
echo "duplicate message formatting verified\n";

<?php
declare(strict_types=1);

require_once __DIR__ . '/../bot/modules/Messaging/MessageTheme.php';

$known = MessageTheme::downloadProgress('movie.mp4', 40 * 1024 * 1024, 100 * 1024 * 1024);
if (!str_contains($known, '40%') || !str_contains($known, 'از 100.00 مگابایت')) {
    throw new RuntimeException('Known-size download progress must show percent and total size.');
}

$unknown = MessageTheme::downloadProgress('movie.mp4', 40 * 1024 * 1024, null);
if (!str_contains($unknown, '40.00 مگابایت') || str_contains($unknown, '%') || str_contains($unknown, '⬜')) {
    throw new RuntimeException('Unknown-size download progress must show received bytes without a percentage bar.');
}

$expired = MessageTheme::expiredKeyboard('job-123');
if (($expired['inline_keyboard'][0][0]['callback_data'] ?? '') !== 'expired:job-123') {
    throw new RuntimeException('Expired confirmation keyboard must not submit an accept callback.');
}

$status = MessageTheme::downloadStatusKeyboard('job-123');
if (($status['inline_keyboard'][0][0]['callback_data'] ?? '') !== 'status:job-123') {
    throw new RuntimeException('Accepted jobs must expose a status/recovery action.');
}
$retry = MessageTheme::downloadRetryKeyboard('job-123');
if (($retry['inline_keyboard'][0][0]['callback_data'] ?? '') !== 'retry:job-123') {
    throw new RuntimeException('Failed jobs must expose a retry action.');
}
$delete = MessageTheme::deleteKeyboard('job-123');
if (($delete['inline_keyboard'][0][0]['callback_data'] ?? '') !== 'delete:job-123') {
    throw new RuntimeException('Completed jobs must expose a delete action.');
}
$queued = MessageTheme::downloadQueued('movie.mp4', 100 * 1048576);
if (!str_contains($queued, 'در صف دریافت') || !str_contains($queued, '100.00 مگابایت')) {
    throw new RuntimeException('The original confirmation card must become a clear queued state.');
}

echo "link progress, queue controls, and expiry states verified\n";

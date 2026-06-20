<?php
// ImportFromLog.php
declare(strict_types=1);

mb_internal_encoding('UTF-8');

// مسیرها
$baseDir  = dirname(__DIR__);      // روت پروژه (محل لاگ طبق Logger)
$selfDir  = __DIR__;               // همین فولدر Settings
$usersPhp = $selfDir . '/UserManager.php';
$config   = $selfDir . '/config.php';

// کانفیگ
$cfg = [];
if (file_exists($config)) {
    $cfg = require $config;
}

// نام لاگ (از کانفیگ اگر موجود باشد)
$logName = $cfg['log']['log_file_name'] ?? 'app.log';
$logFile = $baseDir . '/' . $logName;

// تایم‌زون (از کانفیگ؛ پیش‌فرض Asia/Tehran)
$tzName = $cfg['log']['timezone'] ?? 'Asia/Tehran';
try {
    $tz = new \DateTimeZone($tzName);
} catch (\Throwable $e) {
    $tz = new \DateTimeZone('Asia/Tehran');
}

// اطمینان از دیتابیس
if (!file_exists($usersPhp)) {
    file_put_contents($usersPhp, "<?php\nreturn ['users'=>[]];", LOCK_EX);
}
$usersDb = require $usersPhp;
if (!isset($usersDb['users']) || !is_array($usersDb['users'])) {
    $usersDb = ['users' => []];
}

// خواندن لاگ
$lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$added = [];
$seen  = [];

// مهرزمان متن توضیح (با تایم‌زون کانفیگ)
$now   = new \DateTimeImmutable('now', $tz);
$stamp = $now->format('Y-m-d H:i:s');

foreach ($lines as $line) {
    if (mb_strpos($line, '⛔️ دسترسی رد شد') === false) continue;
    $bar = mb_strrpos($line, '|');
    if ($bar === false) continue;

    $json = trim(mb_substr($line, $bar + 1));
    $ctx  = json_decode($json, true);
    if (!is_array($ctx)) continue;

    $id   = isset($ctx['user_id']) ? (int)$ctx['user_id'] : 0;
    $user = isset($ctx['username']) ? trim((string)$ctx['username']) : '';

    if ($id <= 0 && $user === '') continue;

    // جلوگیری از ورود تکراری در همین اجرا
    $key = $id > 0 ? 'id:'.$id : 'u:'.mb_strtolower($user);
    if (isset($seen[$key])) continue;
    $seen[$key] = true;

    // چک وجود در دیتابیس
    $exists = false;
    foreach ($usersDb['users'] as $u) {
        $sameId   = $id > 0 && (int)$u['id'] === $id;
        $sameUser = $user !== '' && isset($u['username']) && mb_strtolower($u['username']) === mb_strtolower($user);
        if ($sameId || $sameUser) { $exists = true; break; }
    }
    if ($exists) continue;

    // افزودن (توضیحات با زمانِ تنظیم‌شده)
    $usersDb['users'][] = [
        'id'          => $id,
        'username'    => $user,
        'role'        => 'User',
        'system_type' => null,
        'status'      => 'active',
        'description' => 'فراخوانی از لاگ ' . $stamp,
    ];
    $added[] = $user !== '' ? ('@'.$user) : (string)$id;
}

// ذخیره
if (!empty($added)) {
    $export = var_export($usersDb, true);
    file_put_contents($usersPhp, "<?php\nreturn {$export};", LOCK_EX);
}

// خروجی خیلی ساده (برای fetch)
header('Content-Type: text/plain; charset=utf-8');
echo empty($added)
    ? "کاربر جدیدی از لاگ اضافه نشد."
    : "افزوده شد: " . implode(', ', $added);
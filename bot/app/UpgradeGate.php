<?php
declare(strict_types=1);

// Retain the shared lock until the request (including post-webhook work) ends.
function enterBotRuntime(): void {
    static $gate;
    if (is_resource($gate)) return;
    $tmp = dirname(__DIR__).'/tmp';
    $gate = fopen($tmp.'/upgrade-gate.lock', 'c');
    if (!$gate || !flock($gate, LOCK_SH | LOCK_NB) || is_file($tmp.'/upgrade-active')) {
        http_response_code(503);
        header('Retry-After: 10');
        exit('برنامه در حال به‌روزرسانی است. کمی بعد دوباره تلاش کنید.');
    }
}

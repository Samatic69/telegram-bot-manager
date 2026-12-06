<?php
declare(strict_types=1);
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
require_once dirname(__DIR__) . '/modules/Files/DownloadLink.php';
try {
    $name = DownloadLink::validateStoredName((string)($_GET['f'] ?? ''));
    $expires = filter_var($_GET['e'] ?? null, FILTER_VALIDATE_INT);
    $display = DownloadLink::safeDisplayName((string)($_GET['n'] ?? 'download.bin'));
    $signature = (string)($_GET['s'] ?? '');
    if (!$expires || $expires < time() || $expires > time() + 86400 + 60 || !preg_match('/^[a-f0-9]{64}$/D', $signature)) throw new RuntimeException('لینک دریافت منقضی یا نامعتبر است.');
    $expected = hash_hmac('sha256', $name . "\n" . $expires . "\n" . $display, DownloadLink::key(dirname(__DIR__) . '/tmp/download.key'));
    if (!hash_equals($expected, $signature)) throw new RuntimeException('امضای لینک دریافت معتبر نیست.');
    $root = realpath(dirname(__DIR__) . '/tmp/downloads');
    $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $name);
    if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file) || !is_readable($file)) throw new RuntimeException('فایل در دسترس نیست یا پاک شده است.');
    $mime = 'application/octet-stream';
    if (class_exists('finfo')) { $finfo = new finfo(FILEINFO_MIME_TYPE); $detected = $finfo->file($file); if (is_string($detected)) $mime = $detected; }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($file));
    header("Content-Disposition: attachment; filename=\"download\"; filename*=UTF-8''" . rawurlencode($display));
    $handle = fopen($file, 'rb');
    if ($handle === false) throw new RuntimeException('بازکردن فایل ناموفق بود.');
    while (!feof($handle)) { $chunk = fread($handle, 1024 * 1024); if ($chunk === false) break; echo $chunk; flush(); }
    fclose($handle);
} catch (Throwable $e) {
    if (!headers_sent()) { http_response_code($e->getMessage() === 'فایل در دسترس نیست یا پاک شده است.' ? 404 : 403); header('Content-Type: text/plain; charset=utf-8'); }
    echo $e->getMessage();
}

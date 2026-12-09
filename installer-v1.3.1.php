<?php
declare(strict_types=1);

/* Telegram Bot Manager shared-host installer. No GitHub token is used. */
const RELEASES_API = 'https://api.github.com/repos/Samatic69/telegram-bot-manager/releases';
const EXPECTED_ASSET = 'telegram-bot-manager-nutgram.zip';
const INSTALLER_VERSION = '1.3.1';
const INSTALLER_BUILD = '2026-12-09';
const MAX_ARCHIVE_BYTES = 104857600; // 100 MiB
const MAX_EXTRACTED_BYTES = 314572800; // 300 MiB
const MAX_ARCHIVE_ENTRIES = 6000;

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function releaseTimeTehran(string $timestamp): string
{
    $utc = new DateTimeZone('UTC');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $timestamp, $utc);
    if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $timestamp) return 'نامشخص';
    return $date->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i');
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) return;
    $items = scandir($path);
    if ($items === false) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        removeTree($path . DIRECTORY_SEPARATOR . $item);
    }
    @rmdir($path);
}

function curlGetJson(string $url): array
{
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('ارتباط با مخزن نسخه‌ها شروع نشد.');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: Telegram-Bot-Manager-Installer/1.0',
        ],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $status !== 200) {
        if ($status === 404) throw new RuntimeException('نسخهٔ منتشرشده در مخزن عمومی پیدا نشد.');
        if ($status === 403 || $status === 429) throw new RuntimeException('گیت‌هاب موقتاً درخواست دریافت نسخه را محدود کرده است؛ کمی بعد دوباره تلاش کنید.');
        throw new RuntimeException('اتصال هاست به گیت‌هاب ناموفق بود. اتصال خروجی HTTPS و خطای cURL را از پشتیبانی هاست بپرسید.' . ($curlError !== '' ? ' (' . $curlError . ')' : ''));
    }
    try {
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('پاسخ گیت‌هاب قابل خواندن نبود؛ کمی بعد دوباره تلاش کنید.');
    }
    if (!is_array($data)) throw new RuntimeException('اطلاعات نسخهٔ گیت‌هاب معتبر نیست.');
    return $data;
}

function downloadArchive(string $url, string $destination, bool $manifest = false): void
{
    $parts = parse_url($url);
    if (!is_array($parts)
        || ($parts['scheme'] ?? '') !== 'https'
        || ($parts['host'] ?? '') !== 'github.com'
        || !str_starts_with((string) ($parts['path'] ?? ''), '/Samatic69/telegram-bot-manager/releases/download/')) {
        throw new RuntimeException('نشانی بستهٔ انتشار معتبر نیست.');
    }

    $file = fopen($destination, 'wb');
    if ($file === false) throw new RuntimeException('ساخت فایل موقت ممکن نشد؛ فضای دیسک و دسترسی پوشهٔ موقت را بررسی کنید.');
    $limit = $manifest ? 65536 : MAX_ARCHIVE_BYTES;
    $downloadedTooLarge = false;
    $ch = curl_init($url);
    if ($ch === false) {
        fclose($file);
        throw new RuntimeException('ارتباط برای دریافت بسته شروع نشد.');
    }
    curl_setopt_array($ch, [
        CURLOPT_FILE => $file,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'Telegram-Bot-Manager-Installer/1.0',
        CURLOPT_NOPROGRESS => false,
        CURLOPT_XFERINFOFUNCTION => static function ($handle, float $downloadTotal, float $downloadNow) use (&$downloadedTooLarge, $limit): int {
            if ($downloadNow > $limit || $downloadTotal > $limit) {
                $downloadedTooLarge = true;
                return 1;
            }
            return 0;
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $curlError = curl_error($ch);
    curl_close($ch);
    fclose($file);

    $finalHost = parse_url($effectiveUrl, PHP_URL_HOST);
    $allowedHosts = ['github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'];
    if ($downloadedTooLarge) {
        @unlink($destination);
        throw new RuntimeException('حجم بسته از سقف مجاز ۱۰۰ مگابایت بیشتر است.');
    }
    if ($ok !== true || $status !== 200 || !in_array($finalHost, $allowedHosts, true)) {
        @unlink($destination);
        if ($status === 404) throw new RuntimeException('فایل بسته در آخرین نسخه پیدا نشد.');
        throw new RuntimeException('دریافت فایل از گیت‌هاب کامل نشد.' . ($curlError !== '' ? ' (' . $curlError . ')' : ''));
    }
    $size = filesize($destination);
    $signature = file_get_contents($destination, false, null, 0, 4);
    if (!is_int($size) || $size < 4 || $size > $limit || (!$manifest && $signature !== "PK\x03\x04")) {
        @unlink($destination);
        throw new RuntimeException('فایل دریافتی بستهٔ ZIP معتبر نیست؛ ممکن است هاست پاسخ گیت‌هاب را مسدود یا جایگزین کرده باشد.');
    }
}

function locateAppRoot(ZipArchive $zip): string
{
    if ($zip->numFiles < 1 || $zip->numFiles > MAX_ARCHIVE_ENTRIES) {
        throw new RuntimeException('تعداد فایل‌های بسته خارج از محدودهٔ مجاز است.');
    }
    $expandedBytes = 0;
    $candidate = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $stat = $zip->statIndex($i);
        if (!is_string($name) || !is_array($stat)) throw new RuntimeException('فهرست فایل‌های بسته خراب است.');
        $normalized = str_replace('\\', '/', $name);
        $segments = explode('/', $normalized);
        if ($normalized === '' || str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized)
            || in_array('..', $segments, true) || str_contains($normalized, "\0")) {
            throw new RuntimeException('مسیر یکی از فایل‌های بسته امن نیست؛ نصب متوقف شد.');
        }
        $opsys = 0;
        $attributes = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes)
            && $opsys === ZipArchive::OPSYS_UNIX
            && (($attributes >> 16) & 0170000) === 0120000) {
            throw new RuntimeException('بسته شامل پیوند نمادین است و برای امنیت نصب پذیرفته نمی‌شود.');
        }
        $expandedBytes += (int) ($stat['size'] ?? 0);
        if ($expandedBytes > MAX_EXTRACTED_BYTES) throw new RuntimeException('حجم بازشدهٔ بسته از سقف مجاز بیشتر است.');
        $base = basename(rtrim($normalized, '/'));
        if ($base === 'install.php') {
            $prefix = substr($normalized, 0, -strlen('install.php'));
            $prefix = rtrim($prefix, '/');
            $expected = array_filter([
                ($prefix !== '' ? $prefix . '/' : '') . 'bot.php',
                ($prefix !== '' ? $prefix . '/' : '') . 'vendor/autoload.php',
            ]);
            $hasBot = false;
            $hasAutoload = false;
            for ($j = 0; $j < $zip->numFiles; $j++) {
                $other = str_replace('\\', '/', (string) $zip->getNameIndex($j));
                if ($other === ($expected[0] ?? '')) $hasBot = true;
                if ($other === ($expected[1] ?? '')) $hasAutoload = true;
            }
            if ($hasBot && $hasAutoload) {
                if ($candidate !== null) throw new RuntimeException('بسته چند مسیر نصب مبهم دارد؛ نصب متوقف شد.');
                $candidate = $prefix;
            }
        }
    }
    if ($candidate === null) throw new RuntimeException('بسته دانلود شد اما فایل‌های اصلی برنامه در آن پیدا نشد. از صفحهٔ Releases آخرین بسته را دریافت کنید.');
    return $candidate;
}

function packageAsset(array $release): ?array
{
    if (($release['draft'] ?? true) || empty($release['published_at']) || empty($release['id'])) return null;
    foreach ($release['assets'] ?? [] as $asset) {
        if (($asset['name'] ?? '') === EXPECTED_ASSET && ($asset['state'] ?? '') === 'uploaded'
            && ($asset['size'] ?? 0) >= 4 && $asset['size'] <= MAX_ARCHIVE_BYTES
            && preg_match('/^sha256:[a-f0-9]{64}$/iD', $asset['digest'] ?? '')) return $asset;
    }
    return null;
}

function installationChoices(): array
{
    $choices = [];
    for ($page = 1; $page <= 10; ++$page) {
        $rows = curlGetJson(RELEASES_API . '?per_page=100&page=' . $page);
        if (!array_is_list($rows)) throw new RuntimeException('فهرست نسخه‌ها معتبر نیست.');
        foreach ($rows as $release) {
            $asset = packageAsset($release);
            if ($asset === null) continue;
            $tag = (string)$release['tag_name'];
            $title = (string)($release['name'] ?? '');
            $pattern = '/(?<![0-9A-Za-z])v?(\\d+\\.\\d+\\.\\d+(?:-[0-9A-Za-z.-]+)?)(?![0-9A-Za-z])/i';
            $version = preg_match($pattern, $tag, $m) || preg_match($pattern, $title, $m) ? 'v'.$m[1] : '';
            $date = substr($release['published_at'], 0, 10);
            $choices[(int)$release['id']] = [
                'label' => $version ?: 'انتشار '.$date, 'date' => (string)$release['published_at'], 'tag' => $tag,
                'notes' => trim((string)($release['body'] ?? '')),
                'preview' => (bool)$release['prerelease'], 'digest' => $asset['digest']
            ];
        }
        if (count($rows) < 100) {
            uasort($choices, static function(array $a, array $b): int {
                if (str_starts_with($a['label'],'v') && str_starts_with($b['label'],'v')) {
                    $order = version_compare(substr($b['label'],1),substr($a['label'],1));
                    if ($order !== 0) return $order;
                }
                return strcmp($b['date'],$a['date']);
            });
            return $choices;
        }
    }
    throw new RuntimeException('فهرست انتشارها بیش از ظرفیت این نسخهٔ نصب‌کننده است.');
}

function installSelected(int $id, string $digest): never
{
    if (PHP_VERSION_ID < 80200) throw new RuntimeException('این نصب‌کننده به PHP 8.2 یا بالاتر نیاز دارد. نسخهٔ فعلی هاست را از MultiPHP Manager تغییر دهید.');
    foreach (['curl' => 'cURL', 'zip' => 'ZipArchive'] as $extension => $label) {
        if (!extension_loaded($extension) && !class_exists($label)) {
            throw new RuntimeException('افزونهٔ ' . $label . ' روی هاست فعال نیست. از پشتیبانی هاست بخواهید آن را برای PHP دامنه فعال کند.');
        }
    }
    if (!extension_loaded('curl')) throw new RuntimeException('افزونهٔ cURL روی هاست فعال نیست.');
    if (!class_exists('ZipArchive')) throw new RuntimeException('افزونهٔ ZipArchive روی هاست فعال نیست.');
    if (!isHttpsRequest()) throw new RuntimeException('این صفحه را با HTTPS باز کنید؛ نصب روی HTTP مجاز نیست.');
    if (!is_writable(__DIR__)) throw new RuntimeException('پوشهٔ دامنه قابل نوشتن نیست. دسترسی نوشتن پوشهٔ اصلی را از پشتیبانی هاست بخواهید؛ از مجوز 777 استفاده نکنید.');

    $root = __DIR__ . DIRECTORY_SEPARATOR . 'bot';
    if (is_link($root)) throw new RuntimeException('مسیر bot یک پیوند نمادین است؛ آن را بررسی و حذف کنید.');
    if (is_dir($root)) {
        if (is_file($root . '/tmp/installed.lock')) throw new RuntimeException('برنامه قبلاً نصب شده است. نصب‌کننده را دوباره اجرا نکنید؛ برای ارتقا از بخش به‌روزرسانی پنل استفاده کنید.');
        throw new RuntimeException('پوشهٔ bot از قبل وجود دارد. قبل از نصب، از آن نسخهٔ پشتیبان بگیرید و نام پوشه را تغییر دهید.');
    }
    if (file_exists($root)) throw new RuntimeException('مسیر bot وجود دارد اما پوشه نیست؛ آن را در File Manager بررسی کنید.');

    $release = curlGetJson(RELEASES_API . '/' . $id);
    $asset = packageAsset($release);
    if ((int)($release['id'] ?? 0) !== $id || !$asset || !hash_equals($digest, $asset['digest'])) throw new RuntimeException('نسخه تغییر کرده است. صفحه را تازه کنید.');
    $version = (string) ($release['tag_name'] ?? 'latest');
    $archive = tempnam(sys_get_temp_dir(), 'tbm-release-');
    if ($archive === false) throw new RuntimeException('هاست نتوانست فایل موقت بسازد؛ فضای دیسک و پوشهٔ Temp را بررسی کنید.');
    $stage = __DIR__ . DIRECTORY_SEPARATOR . '.tbm-stage-' . bin2hex(random_bytes(8));
    try {
        foreach ($release['assets'] as $entry) {
            if (($entry['name'] ?? '') !== 'release-manifest.json') continue;
            downloadArchive($entry['browser_download_url'], $archive, true);
            $metadata = json_decode((string)file_get_contents($archive), true);
            if (($metadata['schema_version'] ?? 0) !== 1 || ($metadata['repository'] ?? '') !== 'Samatic69/telegram-bot-manager'
                || ($metadata['release_tag'] ?? '') !== $version || ($metadata['package']['name'] ?? '') !== EXPECTED_ASSET
                || ($metadata['package']['size_bytes'] ?? 0) !== $asset['size']
                || 'sha256:' . ($metadata['package']['sha256'] ?? '') !== $digest) throw new RuntimeException('مشخصات انتشار با بستهٔ انتخاب‌شده مطابقت ندارد.');
            if (version_compare(PHP_VERSION, $metadata['requires']['php'], '<')) throw new RuntimeException('این نسخه به PHP ' . $metadata['requires']['php'] . ' یا بالاتر نیاز دارد.');
            foreach ($metadata['requires']['extensions'] as $ext) {
                if (!extension_loaded($ext)) throw new RuntimeException('افزونهٔ موردنیاز این نسخه روی هاست فعال نیست: ' . $ext);
            }
            break;
        }
        downloadArchive($asset['browser_download_url'], $archive);
        clearstatcache(true, $archive);
        if (filesize($archive) !== $asset['size']) throw new RuntimeException('دریافت بسته ناقص بود. دوباره تلاش کنید.');
        $expectedDigest = (string) ($asset['digest'] ?? '');
        if (preg_match('/^sha256:([a-f0-9]{64})$/i', $expectedDigest, $matches)) {
            $actualDigest = hash_file('sha256', $archive);
            if (!is_string($actualDigest) || !hash_equals(strtolower($matches[1]), strtolower($actualDigest))) {
                throw new RuntimeException('هش بسته با نسخهٔ منتشرشده برابر نیست؛ برای امنیت نصب متوقف شد.');
            }
        }

        $zip = new ZipArchive();
        $opened = $zip->open($archive, ZipArchive::CHECKCONS);
        if ($opened !== true) throw new RuntimeException('فایل دریافتی ZIP سالم نیست (کد بررسی ' . (string) $opened . '). اتصال و فضای موقت هاست را بررسی کنید.');
        $appPrefix = locateAppRoot($zip);
        if (!@mkdir($stage, 0700) && !is_dir($stage)) {
            $zip->close();
            throw new RuntimeException('ساخت پوشهٔ موقت نصب ممکن نشد؛ دسترسی نوشتن پوشهٔ دامنه را بررسی کنید.');
        }
        @file_put_contents($stage . '/.htaccess', "Require all denied\n", LOCK_EX);
        if (!$zip->extractTo($stage)) {
            $zip->close();
            throw new RuntimeException('بازکردن بسته روی هاست ناموفق بود؛ فضای دیسک و دسترسی پوشه را بررسی کنید.');
        }
        $zip->close();

        $appRoot = $stage . ($appPrefix !== '' ? DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $appPrefix) : '');
        if (!is_file($appRoot . '/install.php') || !is_file($appRoot . '/bot.php') || !is_file($appRoot . '/vendor/autoload.php')) {
            throw new RuntimeException('بسته استخراج شد، اما فایل‌های اصلی در مسیر مورد انتظار ساخته نشدند. بررسی کنید هاست اجازهٔ استخراج ZIP می‌دهد.');
        }
        $tagVersion = ltrim($version, 'v');
        if (preg_match('/^\d+\.\d+\.\d+(?:-[a-zA-Z0-9.-]+)?$/D', $tagVersion)) {
            if (trim((string)@file_get_contents($appRoot . '/VERSION')) !== explode('-', $tagVersion, 2)[0]) throw new RuntimeException('شمارهٔ برنامه داخل بسته با انتشار انتخاب‌شده مطابقت ندارد.');
            if (file_put_contents($appRoot . '/RELEASE', $tagVersion . PHP_EOL) === false) throw new RuntimeException('ثبت نسخه روی هاست ممکن نشد.');
        }
        if (!@rename($appRoot, $root)) throw new RuntimeException('فایل‌ها آماده شدند اما انتقال پوشه به bot ناموفق بود؛ دسترسی نوشتن پوشهٔ دامنه را بررسی کنید.');
        removeTree($stage);
        $stage = '';
        @unlink($archive);
        $archive = '';
        session_regenerate_id(true);
        $_SESSION = [];
        session_destroy();
        header('Location: bot/install.php?release=' . rawurlencode($version), true, 303);
        exit;
    } finally {
        if ($archive !== '') @unlink($archive);
        if ($stage !== '') removeTree($stage);
    }
}

function isHttpsRequest(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

$checks = [
    'نسخهٔ PHP' => [PHP_VERSION_ID >= 80200, 'PHP 8.2 یا بالاتر'],
    'اتصال دریافت' => [extension_loaded('curl'), 'cURL'],
    'بازکردن بسته' => [class_exists('ZipArchive'), 'ZipArchive'],
    'نشانی امن' => [isHttpsRequest(), 'HTTPS فعال'],
    'فضای نصب' => [is_writable(__DIR__), 'پوشهٔ دامنه قابل نوشتن'],
];
$error = '';
$choices = [];
try {
    if (extension_loaded('curl') && isHttpsRequest()) {
        if (time() - ($_SESSION['installer_131_list_time'] ?? 0) >= 300) {
            $_SESSION['installer_131_choices'] = installationChoices();
            $_SESSION['installer_131_list_time'] = time();
        }
        $choices = $_SESSION['installer_131_choices'] ?? [];
        if (!$choices) $error = 'انتشاری با بستهٔ نصب معتبر پیدا نشد.';
    }
} catch (Throwable $e) { $error = $e->getMessage(); }
$csrf = $_SESSION['installer_csrf'] ??= bin2hex(random_bytes(32));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $postedCsrf = (string) ($_POST['csrf'] ?? '');
        if ($postedCsrf === '' || !hash_equals($csrf, $postedCsrf)) throw new RuntimeException('نشست منقضی شد. صفحه را تازه و دوباره ارسال کنید.');
        $id = filter_var($_POST['release_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || !isset($choices[$id])) throw new RuntimeException('نسخه را از فهرست انتخاب کنید.');
        installSelected($id, $choices[$id]['digest']);
    } catch (Throwable $exception) {
        $error = $exception instanceof RuntimeException
            ? $exception->getMessage()
            : 'نصب کامل نشد. خطای فنی ثبت‌نشده رخ داد؛ وضعیت افزونه‌ها، فضای دیسک و لاگ خطای PHP هاست را بررسی کنید.';
    }
}
$allReady = count(array_filter($checks, static fn(array $check): bool => $check[0])) === count($checks);
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101828">
  <title>نصب ربات تلگرام</title>
  <style>
    :root{color-scheme:light;--ink:#172033;--muted:#667085;--line:#e4e7ec;--brand:#5b5bd6;--brand2:#4545b5;--green:#067647;--red:#b42318;--bg:#f4f6fb;--card:#fff;--soft:#f8f9ff}
    *{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 85% 0,#e6e9ff 0,transparent 35%),var(--bg);color:var(--ink);font:15px/1.9 Tahoma,"Segoe UI",sans-serif;min-height:100vh;display:grid;place-items:center;padding:24px}
    .wrap{width:min(100%,760px)}.top{display:flex;align-items:center;gap:14px;margin:0 0 18px}.logo{width:48px;height:48px;border-radius:16px;background:#ededff;display:grid;place-items:center;color:var(--brand);flex:0 0 auto}.top small{color:var(--muted);display:block}.top strong{font-size:17px}
    .card{background:var(--card);border:1px solid rgba(16,24,40,.07);box-shadow:0 20px 60px rgba(27,39,94,.10);border-radius:24px;overflow:hidden}.hero{padding:30px 32px 22px;background:linear-gradient(135deg,#fff 30%,#f6f6ff)}.version{display:inline-flex;align-items:center;gap:8px;padding:4px 10px;margin-bottom:10px;border:1px solid #dedfff;border-radius:999px;background:#fff;color:var(--muted);font-size:12px}.version strong{direction:ltr;color:var(--brand2);font:700 12px/1.5 ui-monospace,monospace}h1{font-size:clamp(23px,5vw,32px);line-height:1.5;margin:0 0 8px;letter-spacing:-.4px}.lead{color:var(--muted);margin:0;max-width:620px}.body{padding:0 32px 30px}.info{display:flex;gap:12px;align-items:flex-start;background:#f2f4ff;border:1px solid #e1e4ff;border-radius:16px;padding:14px 16px;margin:4px 0 20px;color:#35358b}.info b{display:block;color:#27276e}.checks{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0 0 22px}.check{display:flex;align-items:center;gap:10px;padding:11px 13px;border:1px solid var(--line);border-radius:14px;background:#fff;min-width:0}.dot{width:10px;height:10px;flex:0 0 10px;border-radius:99px;background:#98a2b3}.check.ok .dot{background:#12b76a;box-shadow:0 0 0 4px #ecfdf3}.check.no .dot{background:#f04438;box-shadow:0 0 0 4px #fef3f2}.check span{overflow-wrap:anywhere}.check small{display:block;color:var(--muted);font-size:12px}
    .alert{padding:13px 15px;border-radius:14px;margin:0 0 18px;background:#fef3f2;border:1px solid #fecdca;color:#912018}.alert strong{display:block;margin-bottom:3px}.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:8px 0 20px}.step{background:var(--soft);border:1px solid #ececff;border-radius:14px;padding:12px;font-size:13px}.num{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:8px;background:#e8e8ff;color:var(--brand2);font-weight:bold;margin-left:6px} .channel-label{display:block;font-weight:bold;margin:0 0 6px}.channel-select{width:100%;border:1px solid var(--line);border-radius:12px;background:#fff;color:var(--ink);padding:13px;font:inherit;margin:0 0 12px}.submit{width:100%;border:0;border-radius:14px;background:var(--brand);color:white;padding:15px 20px;font:inherit;font-weight:bold;cursor:pointer;transition:background .15s,transform .15s}.submit:hover:not(:disabled){background:var(--brand2);transform:translateY(-1px)}.submit:focus-visible{outline:3px solid #b4b4ff;outline-offset:3px}.submit:disabled{opacity:.5;cursor:not-allowed}.note{font-size:12px;color:var(--muted);text-align:center;margin:12px 0 0}.foot{padding:16px 32px;border-top:1px solid var(--line);color:var(--muted);font-size:12px;display:flex;justify-content:space-between;gap:12px}.ltr{direction:ltr;unicode-bidi:plaintext;display:inline-block}
    @media(max-width:600px){body{padding:14px}.hero{padding:24px 20px 18px}.body{padding:0 20px 22px}.checks{grid-template-columns:1fr}.steps{grid-template-columns:1fr}.foot{padding:14px 20px;display:block}.top{margin-bottom:12px}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition:none!important}}
    .channel{border:1px solid var(--line);border-radius:16px;padding:16px;margin:14px 0}.channel h2{font-size:18px;margin:0}.channel p{margin:4px 0 10px;color:var(--muted)}details{margin:10px 0}summary{cursor:pointer;padding:6px 0;color:#383885}article{margin:12px 0}.release-notes{white-space:pre-wrap;overflow-wrap:anywhere;max-height:18rem;overflow:auto}
  </style>
</head>
<body>
<main class="wrap">
  <div class="top">
    <div class="logo" aria-hidden="true"><svg width="27" height="27" viewBox="0 0 24 24" fill="none"><path d="M21 5 3.8 11.7c-1.2.5-1.2 1.2-.2 1.5l4.4 1.4 1.7 5.2c.2.7.1 1 .8 1 .5 0 .7-.2 1-.5l2.2-2.2 4.5 3.3c.8.4 1.4.2 1.6-.8L23 6.4c.3-1.2-.4-1.8-2-1.4Z" fill="currentColor"/><path d="m8.2 14.4 9.4-6.1-7.3 7.3-.3 3.1" stroke="white" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
    <div><strong>Telegram Bot Manager</strong><small>نصب‌کنندهٔ امن برای هاست اشتراکی</small></div>
  </div>
  <section class="card" aria-labelledby="title">
    <header class="hero"><div class="version"><span>نسخهٔ نصب‌کننده</span><strong>v<?= h(INSTALLER_VERSION) ?></strong><span>ساخت <?= h(INSTALLER_BUILD) ?></span></div><h1 id="title">نصب ربات تلگرام</h1><p class="lead">این راه‌انداز بستهٔ پایدار یا آزمایشی را مستقیم از GitHub می‌گیرد؛ توکن GitHub لازم نیست. توکن ربات تلگرام در مرحلهٔ بعد وارد می‌شود.</p></header>
    <div class="body">
      <details <?= $allReady ? '' : 'open' ?>><summary><?= $allReady ? '✓ هاست آمادهٔ نصب است' : 'پیش‌نیازهای هاست را بررسی کنید' ?></summary>
      <div class="checks" aria-label="بررسی پیش‌نیازهای هاست">
        <?php foreach ($checks as $label => [$ok, $detail]): ?>
          <div class="check <?= $ok ? 'ok' : 'no' ?>"><i class="dot" aria-hidden="true"></i><span><?= h($label) ?><small><?= h($detail) ?></small></span></div>
        <?php endforeach; ?>
      </div>
</details>
      <?php if ($error !== ''): ?><div class="alert" role="alert" aria-live="assertive"><strong>نصب انجام نشد</strong><?= h($error) ?></div><?php endif; ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <?php foreach ([false => 'پایدار', true => 'آزمایشی'] as $preview => $channel):
            $group = array_filter($choices, static fn(array $r): bool => (int)$r['preview'] === $preview);
            if (!$group) continue; ?>
          <section class="channel"><h2>نسخهٔ <?= $channel ?></h2>
          <p><?= $preview ? 'برای تست تغییرات جدید روی هاست آزمایشی' : 'برای استفادهٔ روزمره' ?></p>
          <?php $first = array_key_first($group); $older = false;
          foreach ($group as $id => $row):
              if ($id !== $first && !$older): $older = true; ?>
                <details><summary>نسخه‌های قبلی <?= $channel ?></summary>
              <?php endif; ?>
              <article><button class="submit" type="submit" name="release_id" value="<?= (int)$id ?>" <?= $allReady ? '' : 'disabled' ?>>نصب نسخهٔ <?= $channel ?> <bdi dir="ltr"><?= h($row['label']) ?></bdi></button>
              <small>انتشار به وقت تهران · <bdi dir="ltr"><?= h(releaseTimeTehran($row['date'])) ?></bdi></small>
              <details><summary>تغییرات و جزئیات این نسخه</summary>
              <div class="release-notes" dir="auto"><?= h($row['notes'] ?: 'برای این انتشار توضیحی در گیت‌هاب ثبت نشده است.') ?></div>
              <a href="https://github.com/Samatic69/telegram-bot-manager/releases/tag/<?= rawurlencode($row['tag']) ?>" target="_blank" rel="noopener noreferrer">صفحهٔ کامل انتشار در گیت‌هاب</a></details></article>
          <?php endforeach; if ($older): ?></details><?php endif; ?></section>
        <?php endforeach; ?>
      </form>
      <p class="note" id="install-note">پیش‌نیازها: <span class="ltr">PHP 8.2+ · cURL · ZipArchive · HTTPS</span></p>
    </div>
    <footer class="foot"><span>فایل: <span class="ltr">installer-v<?= h(INSTALLER_VERSION) ?>.php</span> · پس از نصب حذف شود.</span><span>نسخه از کانال انتخاب‌شده در <span class="ltr">GitHub Releases</span> دریافت می‌شود.</span></footer>
  </section>
</main>
</body>
</html>

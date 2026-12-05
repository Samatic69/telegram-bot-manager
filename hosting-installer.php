<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');

const INSTALLER_VERSION = '1.0.1';
$root = __DIR__ . '/bot';
$error = '';
$archive = null;
$stage = null;
$backup = null;

function removeInstallerTree(string $path): bool
{
    if (is_link($path) || is_file($path)) return @unlink($path);
    if (!is_dir($path)) return true;
    $items = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
    foreach ($items as $item) {
        $child = $item->getPathname();
        $ok = $item->isDir() && !$item->isLink() ? removeInstallerTree($child) : @unlink($child);
        if (!$ok) return false;
    }
    return @rmdir($path);
}

$installed = is_file($root . '/tmp/installed.lock');
$incomplete = is_dir($root) && !$installed && is_file($root . '/install.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('نشست نصب منقضی شده است. صفحه را تازه کنید.');
        if (PHP_VERSION_ID < 80300) throw new RuntimeException('این نسخه به PHP 8.3 یا بالاتر نیاز دارد. نسخهٔ PHP را در پنل هاست تغییر دهید.');
        if (!extension_loaded('curl') || !class_exists('ZipArchive')) throw new RuntimeException('هاست باید افزونه‌های cURL و ZipArchive را فعال داشته باشد.');
        if ($installed) throw new RuntimeException('برنامه نصب کامل شده است. برای ارتقا از بخش به‌روزرسانی داخل پنل استفاده کنید.');
        if (is_link($root)) throw new RuntimeException('مسیر bot یک پیوند نمادین است و برای نصب امن پذیرفته نمی‌شود.');
        if (is_dir($root) && !$incomplete) throw new RuntimeException('پوشهٔ bot وجود دارد اما ساختار نصب ناقص قابل‌شناسایی نیست؛ پیش از ادامه محتویات آن را بررسی کنید.');
        if ($incomplete && ($_POST['replace_incomplete'] ?? '') !== 'yes') throw new RuntimeException('برای جایگزینی نصب ناقص، گزینهٔ تأیید پایین صفحه را فعال کنید.');

        $archive = tempnam(sys_get_temp_dir(), 'bot-release-');
        if ($archive === false) throw new RuntimeException('ساخت فایل موقت برای دریافت بسته ناموفق بود.');
        $api = static function(string $url, ?string $file = null): string {
            $ch = curl_init($url);
            $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: Telegram-Bot-Manager-Installer'];
            $location = '';
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => $file === null,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HEADERFUNCTION => static function($ch, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
            ]);
            $result = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            if ($file !== null && $status === 302 && filter_var($location, FILTER_VALIDATE_URL) && parse_url($location, PHP_URL_SCHEME) === 'https' && in_array(parse_url($location, PHP_URL_HOST), ['release-assets.githubusercontent.com', 'objects.githubusercontent.com'], true)) {
                $out = fopen($file, 'wb');
                if (!$out) throw new RuntimeException('ساخت فایل موقت ناموفق بود.');
                $download = curl_init($location);
                curl_setopt_array($download, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_FILE => $out, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 180]);
                $result = curl_exec($download);
                $status = (int)curl_getinfo($download, CURLINFO_RESPONSE_CODE);
                $curlError = curl_error($download);
                curl_close($download);
                fclose($out);
            } elseif ($file !== null && $status === 200 && is_string($result) && str_starts_with($result, "PK\x03\x04")) {
                if (file_put_contents($file, $result, LOCK_EX) === false) throw new RuntimeException('ذخیرهٔ بستهٔ نصب ناموفق بود.');
            }
            if ($result === false || $status < 200 || $status >= 300) {
                if ($file !== null) @unlink($file);
                throw new RuntimeException($status === 404 ? 'مخزن عمومی یا بستهٔ انتشار در گیت‌هاب پیدا نشد.' : 'دریافت نسخه از گیت‌هاب ناموفق بود.' . ($curlError !== '' ? ' جزئیات اتصال: ' . $curlError : ''));
            }
            return is_string($result) ? $result : '';
        };

        $release = json_decode($api('https://api.github.com/repos/Samatic69/telegram-bot-manager/releases/latest'), true, 512, JSON_THROW_ON_ERROR);
        $asset = null;
        foreach (($release['assets'] ?? []) as $item) if (($item['name'] ?? '') === 'telegram-bot-manager-nutgram.zip') { $asset = $item; break; }
        if (!$asset) throw new RuntimeException('بستهٔ نصب در آخرین نسخه پیدا نشد.');
        $api('https://api.github.com/repos/Samatic69/telegram-bot-manager/releases/assets/' . $asset['id'], $archive);
        $expectedDigest = (string)($asset['digest'] ?? '');
        if (preg_match('/^sha256:([a-f0-9]{64})$/i', $expectedDigest, $digestMatch)) {
            $actualDigest = hash_file('sha256', $archive);
            if (!is_string($actualDigest) || !hash_equals(strtolower($digestMatch[1]), strtolower($actualDigest))) throw new RuntimeException('صحت بستهٔ دریافتی تأیید نشد؛ دریافت را دوباره انجام دهید.');
        }
        $releaseTag = (string)($release['tag_name'] ?? 'latest');

        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) throw new RuntimeException('بستهٔ دریافتی از گیت‌هاب باز نشد.');
        $stage = $root . '.stage-' . bin2hex(random_bytes(5));
        if (!mkdir($stage, 0750, true)) { $zip->close(); throw new RuntimeException('ساخت پوشهٔ موقت نصب ناموفق بود.'); }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $normalized = str_replace('\\', '/', (string)$name);
            if ($name === false || preg_match('~(^|/)\.\.(?:/|$)~', $normalized) || str_starts_with($normalized, '/') || !str_starts_with($normalized, 'bot/')) { $zip->close(); throw new RuntimeException('مسیر فایل در بستهٔ نصب معتبر نیست.'); }
        }
        if (!$zip->extractTo($stage)) { $zip->close(); throw new RuntimeException('بازکردن بستهٔ نصب ناموفق بود.'); }
        $zip->close();

        $packageRoot = is_dir($stage . '/bot') ? $stage . '/bot' : '';
        if ($packageRoot === '' || !is_file($packageRoot . '/install.php') || !is_file($packageRoot . '/VERSION')) throw new RuntimeException('ساختار بستهٔ نسخه معتبر نیست یا شمارهٔ نسخه ندارد.');
        $appVersion = trim((string)file_get_contents($packageRoot . '/VERSION'));
        if ($appVersion === '') throw new RuntimeException('شمارهٔ نسخهٔ بسته خالی است.');

        if (is_dir($root)) {
            $backup = $root . '.incomplete-' . bin2hex(random_bytes(16));
            if (!rename($root, $backup)) throw new RuntimeException('انتقال نصب ناقص برای جایگزینی ممکن نشد. دسترسی نوشتن پوشهٔ هاست را بررسی کنید.');
            @file_put_contents($backup . '/.htaccess', "Require all denied\n");
        }
        if (!rename($packageRoot, $root)) {
            if ($backup !== null && is_dir($backup)) { @rename($backup, $root); $backup = null; }
            throw new RuntimeException('قرار دادن نسخهٔ جدید ناموفق بود؛ نصب قبلی حفظ شد.');
        }
        if ($backup !== null) { removeInstallerTree($backup); $backup = null; }
        removeInstallerTree($stage);
        $stage = null;
        @unlink($archive);
        $archive = null;

        $_SESSION = [];
        session_destroy();
        header('Location: bot/install.php?release=' . rawurlencode($releaseTag) . '&version=' . rawurlencode($appVersion), true, 303);
        exit;
    } catch (Throwable $e) {
        if ($backup !== null && is_dir($backup) && !file_exists($root)) { @rename($backup, $root); $backup = null; }
        if ($stage !== null && is_dir($stage)) removeInstallerTree($stage);
        if ($archive !== null && is_file($archive)) @unlink($archive);
        $error = $e->getMessage();
    }
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب ربات تلگرام</title>
<style>
*{box-sizing:border-box}body{font:15px/1.9 Tahoma,Arial,sans-serif;max-width:680px;margin:0 auto;padding:24px;color:#172033;background:#f3f6fb}.card{background:#fff;border:1px solid #e3e9f2;border-radius:20px;padding:26px;box-shadow:0 12px 32px rgba(20,35,60,.08)}h1{margin:0 0 8px;font-size:1.55rem}.muted{color:#65718a}.version{display:inline-block;background:#eaf0ff;color:#214cad;border-radius:99px;padding:2px 11px;font-size:.82rem}button{width:100%;border:0;border-radius:12px;padding:13px;font:inherit;font-weight:700;color:white;background:#2459d3;cursor:pointer;margin-top:12px}input[type=checkbox]{width:20px;height:20px;vertical-align:middle}.error{padding:12px;background:#fff0f0;color:#922626;border-radius:12px}.warn{padding:12px;background:#fff8e4;color:#795400;border-radius:12px}label{display:block;margin:14px 0}.check{padding:12px 0;border-bottom:1px solid #edf0f5}
</style></head>
<body><main class="card">
<h1>نصب ربات تلگرام <span class="version">نصب‌کننده <?=htmlspecialchars(INSTALLER_VERSION, ENT_QUOTES, 'UTF-8')?></span></h1>
<p class="muted">آخرین بستهٔ عمومی گیت‌هاب دریافت می‌شود؛ توکن گیت‌هاب لازم نیست.</p>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></p><?php endif; ?>
<?php if ($installed): ?><p class="warn">برنامه قبلاً نصب شده است. نصب‌کننده برای جلوگیری از حذف تنظیمات، آن را جایگزین نمی‌کند؛ ارتقا را از داخل پنل انجام دهید.</p>
<?php elseif (is_dir($root) && !$incomplete): ?><p class="warn">پوشهٔ bot وجود دارد ولی نصب ناقصِ قابل‌شناسایی نیست. برای جلوگیری از حذف فایل‌های ناشناخته، نصب متوقف شده است.</p>
<?php elseif ($incomplete): ?><p class="warn">یک نصب ناقص پیدا شد. با تأیید گزینهٔ زیر، پوشهٔ ناقص جایگزین می‌شود و تنظیمات موقت آن پاک خواهد شد. نصب کامل‌شده قابل جایگزینی نیست.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8')?>">
<p class="check">پیش‌نیازها: PHP 8.3، cURL، ZipArchive و HTTPS</p>
<?php if ($incomplete): ?><label><input type="checkbox" name="replace_incomplete" value="yes" required> جایگزینی نصب ناقص را تأیید می‌کنم</label><?php endif; ?>
<button <?=($installed || (is_dir($root) && !$incomplete))?'disabled':''?>>دریافت و نصب آخرین نسخه</button></form>
</main></body></html>

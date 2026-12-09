<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
if (empty($_SESSION['is_authenticated']) || !in_array(strtolower($_SESSION['role'] ?? ''), ['owner','admin'], true)) { http_response_code(403); exit('دسترسی ندارید.'); }

$root = dirname(__DIR__);
require_once $root . '/app/GitHubRelease.php';
require_once $root . '/app/ReleaseTime.php';
$_SESSION['update_csrf'] ??= bin2hex(random_bytes(24));
$error = '';
$version = '';
$currentVersion = trim((string) @file_get_contents((is_file($root.'/RELEASE') ? $root.'/RELEASE' : $root.'/VERSION')));
$currentVersion = $currentVersion !== '' ? $currentVersion : 'نامشخص';
$client = new GitHubRelease();
$releases = [];
$currentPublished = '';
try {
    $releases = $client->listInstallableReleases(true);
    foreach ($releases as $entry) {
        if ($entry['version'] === $currentVersion) { $currentPublished = $entry['published_at']; break; }
    }
    if ($currentVersion !== 'نامشخص') {
        $releases = array_values(array_filter($releases, static fn(array $release): bool => version_compare($release['version'], $currentVersion, '>')));
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

function installReleasePackage(string $root, GitHubRelease $client, int $releaseId): string
{
    $lockPath = $root . '/tmp/update.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        throw new RuntimeException('به‌روزرسانی دیگری در حال اجراست؛ پس از پایان آن دوباره تلاش کنید.');
    }
    $archive = tempnam(sys_get_temp_dir(), 'bot-update-');
    if ($archive === false) { flock($lock, LOCK_UN); fclose($lock); throw new RuntimeException('ساخت فایل موقت بسته ناموفق بود.'); }
    $stage = $root . '-stage-' . bin2hex(random_bytes(6));
    $backup = $root . '-backup-' . bin2hex(random_bytes(6));
    $rollbackOk = true;
    $copied = [];
    $saved = [];
    $zip = null;
    try {
        $release = $client->downloadPackage($releaseId, $archive);
        $version = $release['version'];
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) throw new RuntimeException('بستهٔ به‌روزرسانی سالم نیست یا باز نمی‌شود.');
        if ($zip->numFiles < 1 || $zip->numFiles > 6000) throw new RuntimeException('تعداد فایل‌های بسته از محدودهٔ مجاز خارج است.');
        $expanded = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $stat = $zip->statIndex($i);
            if (!is_string($name) || !is_array($stat)) throw new RuntimeException('فهرست فایل‌های بسته قابل‌خواندن نیست.');
            $normalized = str_replace('\\', '/', $name);
            if ($normalized === '' || str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized)
                || preg_match('~(^|/)\.\.(/|$)~', $normalized) || str_contains($normalized, "\0")) {
                throw new RuntimeException('مسیر یکی از فایل‌های بسته امن نیست.');
            }
            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX
                && (($attributes >> 16) & 0170000) === 0120000) throw new RuntimeException('بسته شامل پیوند نمادین غیرمجاز است.');
            $expanded += (int) ($stat['size'] ?? 0);
            if ($expanded > 314572800) throw new RuntimeException('حجم بازشدهٔ بسته از سقف ۳۰۰ مگابایت بیشتر است.');
        }
        if (!@mkdir($stage, 0750, true) || !$zip->extractTo($stage)) throw new RuntimeException('بازکردن بسته ناموفق بود؛ فضای دیسک و دسترسی پوشه را بررسی کنید.');
        $zip->close();
        $zip = null;
        $source = $stage . '/bot';
        if (!is_file($source . '/install.php') || !is_file($source . '/VERSION')) throw new RuntimeException('ساختار بستهٔ انتشار معتبر نیست.');
        $base = trim((string)file_get_contents($source.'/VERSION'));
        if ($base !== explode('-', $version, 2)[0]) throw new RuntimeException('نسخهٔ بسته با انتشار همخوان نیست.');
        if (is_file($source.'/RELEASE') && trim((string)file_get_contents($source.'/RELEASE')) !== $version) throw new RuntimeException('شناسهٔ انتشار متفاوت است.');
        if (file_put_contents($source.'/RELEASE', $version.PHP_EOL) === false) throw new RuntimeException('ثبت شمارهٔ انتشار ممکن نشد.');
        $preserve = ['Settings/config.php', 'Settings/Dashboard_config.php', 'Settings/UserManager.php', 'Settings/.htaccess'];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));
            if (in_array($relative, $preserve, true) || $relative === 'tmp' || str_starts_with($relative, 'tmp/')) continue;
            if ($item->isLink()) throw new RuntimeException('بسته شامل پیوند نمادین غیرمجاز است.');
            if ($item->isDir()) continue;
            $target = $root . '/' . $relative;
            if (is_file($target)) {
                $backupFile = $backup . '/' . $relative;
                if (!is_dir(dirname($backupFile)) && !mkdir(dirname($backupFile), 0750, true)) throw new RuntimeException('ساخت نسخهٔ پشتیبان ناموفق بود.');
                if (!copy($target, $backupFile)) throw new RuntimeException('تهیهٔ نسخهٔ پشتیبان ناموفق بود.');
                $saved[$relative] = $backupFile;
            }
            $copied[] = $relative;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0750, true)) throw new RuntimeException('ساخت مسیر نسخهٔ جدید ناموفق بود.');
            if (!copy($item->getPathname(), $target)) throw new RuntimeException('جایگزینی یکی از فایل‌ها ناموفق بود.');
        }
        $installedVersion = trim((string) @file_get_contents($root . '/RELEASE'));
        if ($installedVersion !== $version) throw new RuntimeException('پس از جایگزینی، شمارهٔ نسخه با نسخهٔ انتخاب‌شده برابر نیست؛ تغییرات بازگردانده شد.');
        return $version;
    } catch (Throwable $e) {
        foreach (array_reverse($copied) as $relative) {
            $target = $root . '/' . $relative;
            $ok = isset($saved[$relative]) ? @copy($saved[$relative], $target) : (!file_exists($target) || @unlink($target));
            if (!$ok) $rollbackOk = false;
        }
        if (!$rollbackOk) throw new RuntimeException("بازیابی ناقص است. پوشهٔ پشتیبان حفظ شد: ".basename($backup), 0, $e);
        throw $e;
    } finally {
        if ($zip instanceof ZipArchive) @$zip->close();
        if (is_file($archive)) @unlink($archive);
        foreach (($rollbackOk ? [$stage, $backup] : [$stage]) as $directory) {
            if (is_dir($directory)) {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                @rmdir($directory);
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!hash_equals($_SESSION['update_csrf'], (string) ($_POST['csrf'] ?? ''))) throw new RuntimeException('نشست منقضی شده است. صفحه را تازه کنید.');
        $releaseId = filter_var($_POST['release_id'] ?? null, FILTER_VALIDATE_INT);
        if ($releaseId === false || $releaseId < 1) throw new RuntimeException('از فهرست، نسخهٔ موردنظر را انتخاب کنید.');
        $allowedIds = array_map(static fn(array $release): int => $release['id'], $releases);
        if (!in_array((int) $releaseId, $allowedIds, true)) throw new RuntimeException('نسخهٔ انتخاب‌شده در فهرست نسخه‌های قابل ارتقا نیست؛ صفحه را تازه کنید.');
        $version = installReleasePackage($root, $client, (int) $releaseId);
        header('Location: Update.php?done=' . rawurlencode($version), true, 303);
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
$done = (string) ($_GET['done'] ?? '');
$recommendedId = 0;
foreach ($releases as $release) if (!$release['prerelease']) { $recommendedId = $release['id']; break; }
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>به‌روزرسانی برنامه</title>
<link rel="stylesheet" href="ui.css?v=1.0.5">
<style>
body{padding:24px!important}
main{max-width:820px;margin:6vh auto;background:#fff;border:1px solid #e4eaf2;border-radius:22px;padding:clamp(20px,5vw,36px);box-shadow:0 12px 32px #20355714}
p{color:#66758b}
button{background:#315eea;color:#fff;border:0;border-radius:12px;padding:13px 18px;font-weight:700;cursor:pointer}
form{margin:20px 0}
select{box-sizing:border-box;width:100%;padding:13px;border:1px solid #d5deeb;border-radius:12px;background:#fff;color:#172033;font:inherit}
.release-note{font-size:.92em;color:#53647c}
</style>
</head>
<body>
<main>
<h1>به‌روزرسانی برنامه</h1>
<?php if ($done !== ''): ?><p role="status">نسخهٔ <?= htmlspecialchars($done, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> نصب شد.</p><?php endif; ?>
<?php if ($error !== ''): ?><p role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
<p>نسخهٔ فعلی: <strong dir="ltr"><?= htmlspecialchars($currentVersion, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong><?php if ($currentPublished !== ''): ?> · انتشار به وقت تهران <bdi dir="ltr"><?= releaseTimeTehran($currentPublished) ?></bdi><?php endif; ?></p>
<p>نسخه‌های بالاتر و دارای بستهٔ معتبر از GitHub خوانده می‌شوند. نسخه‌های آزمایشی با برچسب مشخص نمایش داده می‌شوند. تنظیمات، کاربران و داده‌های فعلی حفظ می‌شوند.</p>
<?php if ($releases !== []): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['update_csrf'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<label for="release_id">نسخهٔ قابل ارتقا</label>
<select id="release_id" name="release_id" required>
<?php foreach ($releases as $release): ?>
<?php
$label = $release['version'];
$label .= $release['prerelease'] ? ' — آزمایشی' : ' — پایدار';
$label .= ' — ' . releaseTimeTehran($release['published_at']) . ' تهران';
?>
<option value="<?= (int) $release['id'] ?>" <?= $release['id'] === $recommendedId ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></option>
<?php endforeach; ?>
</select>
<p class="release-note">نسخهٔ پایدار پیشنهادی به‌صورت پیش‌فرض انتخاب شده است. ارتقا فقط به نسخه‌ای انجام می‌شود که از نسخهٔ فعلی جدیدتر باشد.</p>
<button type="submit">پشتیبان‌گیری و نصب نسخهٔ انتخاب‌شده</button>
</form>
<?php elseif ($error === ''): ?>
<p>نسخهٔ قابل ارتقای جدیدی پیدا نشد.</p>
<?php endif; ?>
<a href="Dashboard.php">بازگشت به داشبورد</a>
</main>
</body>
</html>

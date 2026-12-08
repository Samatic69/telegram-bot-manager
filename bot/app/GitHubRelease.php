<?php
declare(strict_types=1);

final class GitHubRelease
{
    private const API = 'https://api.github.com';
    private const DEFAULT_REPOSITORY = 'Samatic69/telegram-bot-manager';
    private const DEFAULT_ASSET = 'telegram-bot-manager-nutgram.zip';
    private const CACHE_TTL = 900;
    private const MAX_PAGES = 10;
    private const MAX_PACKAGE_BYTES = 104857600;

    private string $repository;
    private string $packageAsset;

    public function __construct(string $repository = self::DEFAULT_REPOSITORY, string $packageAsset = self::DEFAULT_ASSET)
    {
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository)) {
            throw new InvalidArgumentException('تنظیم مخزن انتشار معتبر نیست.');
        }
        if ($packageAsset === '' || basename($packageAsset) !== $packageAsset || str_contains($packageAsset, "\0")) {
            throw new InvalidArgumentException('نام بستهٔ انتشار معتبر نیست.');
        }
        $this->repository = $repository;
        $this->packageAsset = $packageAsset;
    }

    /**
     * Return published GitHub releases that contain a verified package asset.
     * Each row is a small, normalized record safe for rendering in the admin UI.
     */
    public function listInstallableReleases(bool $includePrereleases = true): array
    {
        return self::filterInstallable($this->cachedReleases(), $this->repository, $this->packageAsset, $includePrereleases);
    }

    public static function filterInstallable(array $releases, string $repository, string $packageAsset, bool $includePrereleases = true): array
    {
        $items = [];
        foreach ($releases as $release) {
            if (!is_array($release) || ($release['draft'] ?? true) !== false) continue;
            $prerelease = ($release['prerelease'] ?? false) === true;
            if ($prerelease && !$includePrereleases) continue;
            $tag = (string) ($release['tag_name'] ?? '');
            $name = trim((string) ($release['name'] ?? ''));
            $published = (string) ($release['published_at'] ?? '');
            $id = filter_var($release['id'] ?? null, FILTER_VALIDATE_INT);
            if ($tag === '' || $id === false || $id < 1 || $published === '') continue;

            $version = self::versionFromRelease($tag, $name);
            if ($version === null) continue;
            $asset = null;
            foreach (($release['assets'] ?? []) as $candidate) {
                if (is_array($candidate) && ($candidate['name'] ?? '') === $packageAsset) { $asset = $candidate; break; }
            }
            if (!is_array($asset)) continue;
            $assetId = filter_var($asset['id'] ?? null, FILTER_VALIDATE_INT);
            $size = filter_var($asset['size'] ?? null, FILTER_VALIDATE_INT);
            $digest = (string) ($asset['digest'] ?? '');
            $url = (string) ($asset['browser_download_url'] ?? '');
            $parts = parse_url($url);
            $prefix = '/' . $repository . '/releases/download/';
            if ($assetId === false || $assetId < 1 || $size === false || $size < 4 || $size > self::MAX_PACKAGE_BYTES
                || !preg_match('/^sha256:[a-f0-9]{64}$/i', $digest)
                || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'github.com'
                || !str_starts_with((string) ($parts['path'] ?? ''), $prefix)) {
                continue;
            }
            $items[] = [
                'id' => (int) $id,
                'tag_name' => $tag,
                'version' => $version,
                'name' => $name !== '' ? $name : $tag,
                'published_at' => $published,
                'body' => (string) ($release['body'] ?? ''),
                'prerelease' => $prerelease,
                'asset_id' => (int) $assetId,
                'asset_size' => (int) $size,
                'asset_digest' => strtolower($digest),
            ];
        }
        usort($items, static fn(array $a, array $b): int => strcmp($b['published_at'], $a['published_at']));
        return $items;
    }

    private static function versionFromRelease(string $tag, string $name): ?string
    {
        if (preg_match('/^v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z][0-9A-Za-z.-]*)?)$/D', $tag, $match)) return $match[1];
        if (preg_match('/\bv(\d+\.\d+\.\d+(?:-[0-9A-Za-z][0-9A-Za-z.-]*)?)(?:\b|\s|$)/', $name, $match)) return $match[1];
        return null;
    }

    /**
     * Download a release chosen by its GitHub release ID. The ID is reloaded
     * from GitHub and the downloaded bytes are checked against GitHub's SHA-256.
     */
    public function downloadPackage(int $releaseId, string $destination): array
    {
        if ($releaseId < 1) throw new RuntimeException('نسخهٔ انتخاب‌شده معتبر نیست.');
        $release = $this->requestJson('/releases/' . $releaseId);
        $rows = self::filterInstallable([$release], $this->repository, $this->packageAsset, true);
        if ($rows === []) throw new RuntimeException('این انتشار بستهٔ نصب معتبر ندارد یا دیگر در دسترس نیست.');
        $row = $rows[0];
        $this->downloadAsset($row['asset_id'], $destination);
        $size = filesize($destination);
        $digest = hash_file('sha256', $destination);
        if (!is_int($size) || $size !== $row['asset_size'] || !is_string($digest)
            || !hash_equals($row['asset_digest'], 'sha256:' . strtolower($digest))) {
            @unlink($destination);
            throw new RuntimeException('اندازه یا هش بسته با انتشار GitHub برابر نیست؛ دانلود برای امنیت متوقف شد.');
        }
        return $row;
    }

    private function cachedReleases(): array
    {
        $directory = dirname(__DIR__) . '/tmp/cache';
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            return $this->fetchReleases();
        }
        $cache = $directory . '/github-releases-' . hash('sha256', $this->repository) . '.json';
        $lock = @fopen($cache . '.lock', 'c');
        if ($lock !== false) @flock($lock, LOCK_EX);
        try {
            $cached = $this->readCache($cache);
            if ($cached !== null && (time() - (int) ($cached['saved_at'] ?? 0)) < self::CACHE_TTL) return $cached['releases'];
            $releases = $this->fetchReleases();
            $encoded = json_encode(['saved_at' => time(), 'releases' => $releases], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $temporary = $cache . '.' . bin2hex(random_bytes(5)) . '.tmp';
            if (@file_put_contents($temporary, $encoded, LOCK_EX) !== false) @rename($temporary, $cache);
            else @unlink($temporary);
            return $releases;
        } finally {
            if (is_resource($lock)) { @flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    private function readCache(string $path): ?array
    {
        if (!is_file($path) || filesize($path) === false || filesize($path) > 5 * 1024 * 1024) return null;
        $raw = @file_get_contents($path);
        if (!is_string($raw)) return null;
        try { $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR); }
        catch (JsonException) { return null; }
        return is_array($data) && is_array($data['releases'] ?? null) ? $data : null;
    }

    private function fetchReleases(): array
    {
        $releases = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $payload = $this->requestJson('/releases?per_page=100&page=' . $page);
            if (!array_is_list($payload)) throw new RuntimeException('فهرست نسخه‌های GitHub ساختار معتبری ندارد.');
            $releases = array_merge($releases, $payload);
            if (count($payload) < 100) return $releases;
        }
        throw new RuntimeException('تعداد انتشارهای مخزن از سقف بررسی این برنامه بیشتر است.');
    }

    private function requestJson(string $path): array
    {
        $url = self::API . '/repos/' . $this->repository . $path;
        $handle = curl_init($url);
        if ($handle === false) throw new RuntimeException('ارتباط با فهرست نسخه‌های GitHub شروع نشد.');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
                'User-Agent: Telegram-Bot-Manager-ReleaseClient/1.1',
            ],
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($body) || $status !== 200) {
            if ($status === 404) throw new RuntimeException('مخزن عمومی یا نسخهٔ انتخاب‌شده در GitHub پیدا نشد.');
            if ($status === 403 || $status === 429) throw new RuntimeException('GitHub موقتاً درخواست‌ها را محدود کرده است؛ فهرست نسخه‌ها را کمی بعد دوباره بررسی کنید.');
            throw new RuntimeException('ارتباط هاست با GitHub برقرار نشد. cURL و دسترسی HTTPS خروجی را بررسی کنید.' . ($error !== '' ? ' (' . $error . ')' : ''));
        }
        try { $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR); }
        catch (JsonException) { throw new RuntimeException('پاسخ فهرست نسخه‌های GitHub قابل‌خواندن نیست.'); }
        if (!is_array($data)) throw new RuntimeException('پاسخ فهرست نسخه‌های GitHub معتبر نیست.');
        return $data;
    }

    private function downloadAsset(int $assetId, string $destination): void
    {
        $stream = @fopen($destination, 'wb');
        if ($stream === false) throw new RuntimeException('ساخت فایل موقت بستهٔ به‌روزرسانی ناموفق بود.');
        $location = '';
        $tooLarge = false;
        $url = self::API . '/repos/' . $this->repository . '/releases/assets/' . $assetId;
        $handle = curl_init($url);
        if ($handle === false) { fclose($stream); throw new RuntimeException('ارتباط برای دریافت بسته شروع نشد.'); }
        curl_setopt_array($handle, [
            CURLOPT_FILE => $stream,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/octet-stream', 'User-Agent: Telegram-Bot-Manager-ReleaseClient/1.1'],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
                return strlen($line);
            },
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function ($handle, float $total, float $downloaded) use (&$tooLarge): int {
                if ($downloaded > self::MAX_PACKAGE_BYTES || $total > self::MAX_PACKAGE_BYTES) { $tooLarge = true; return 1; }
                return 0;
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $effective = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        $error = curl_error($handle);
        curl_close($handle);

        if ($status === 302 && $ok === true && $location !== '') {
            $parts = parse_url($location);
            $allowed = ['release-assets.githubusercontent.com', 'objects.githubusercontent.com'];
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !in_array($parts['host'] ?? '', $allowed, true)) {
                fclose($stream); @unlink($destination);
                throw new RuntimeException('نشانی فایل هدایت‌شده از GitHub معتبر نیست.');
            }
            ftruncate($stream, 0); rewind($stream);
            $tooLarge = false;
            $download = curl_init($location);
            curl_setopt_array($download, [
                CURLOPT_FILE => $stream,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => static function ($handle, float $total, float $downloaded) use (&$tooLarge): int {
                    if ($downloaded > self::MAX_PACKAGE_BYTES || $total > self::MAX_PACKAGE_BYTES) { $tooLarge = true; return 1; }
                    return 0;
                },
            ]);
            $ok = curl_exec($download);
            $status = (int) curl_getinfo($download, CURLINFO_RESPONSE_CODE);
            $effective = (string) curl_getinfo($download, CURLINFO_EFFECTIVE_URL);
            $error = curl_error($download);
            curl_close($download);
        }
        fclose($stream);
        $finalHost = parse_url($effective, PHP_URL_HOST);
        $allowedFinalHosts = ['api.github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'];
        if ($tooLarge) { @unlink($destination); throw new RuntimeException('حجم بسته از سقف ۱۰۰ مگابایت بیشتر است.'); }
        if ($ok !== true || $status !== 200 || !in_array($finalHost, $allowedFinalHosts, true)) {
            @unlink($destination);
            throw new RuntimeException('دریافت بستهٔ انتخاب‌شده از GitHub کامل نشد.' . ($error !== '' ? ' (' . $error . ')' : ''));
        }
        $size = filesize($destination);
        $signature = @file_get_contents($destination, false, null, 0, 4);
        if (!is_int($size) || $size < 4 || $size > self::MAX_PACKAGE_BYTES || $signature !== "PK\x03\x04") {
            @unlink($destination);
            throw new RuntimeException('بستهٔ دریافتی ZIP معتبر نیست.');
        }
    }
}

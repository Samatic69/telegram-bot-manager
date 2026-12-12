<?php
declare(strict_types=1);

final class DownloadLink
{
    public static function storedName(string $originalName): string
    {
        $base = basename(str_replace('\\', '/', $originalName));
        $ext = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
        if (!preg_match('/^[a-z0-9]{1,10}$/D', $ext)) $ext = 'bin';
        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    public static function sourceFingerprint(int $userId, string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) throw new RuntimeException('نشانی منبع معتبر نیست.');
        unset($parts['fragment']);
        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        $host = strtolower((string)($parts['host'] ?? ''));
        $port = isset($parts['port']) && !(($scheme === 'https' && (int)$parts['port'] === 443) || ($scheme === 'http' && (int)$parts['port'] === 80))
            ? ':' . (int)$parts['port'] : '';
        $canonical = $scheme . '://' . $host . $port . (string)($parts['path'] ?? '/');
        if (array_key_exists('query', $parts)) $canonical .= '?' . (string)$parts['query'];
        return hash_hmac('sha256', "http\n" . $userId . "\n" . $canonical, self::key(dirname(__DIR__, 2) . '/tmp/download.key'));
    }

    public static function url(string $tmpWebBase, string $storedName, string $displayName): string
    {
        $tmpWebBase = rtrim($tmpWebBase, '/');
        $parts = parse_url($tmpWebBase);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('نشانی عمومی دانلود فایل قابل تشخیص نیست.');
        }
        $path = rtrim((string)($parts['path'] ?? ''), '/');
        if (!str_ends_with($path, '/tmp')) throw new RuntimeException('مسیر امن پوشهٔ موقت معتبر نیست.');
        $base = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . substr($path, 0, -4);
        $expires = time() + 86400;
        $storedName = self::validateStoredName($storedName);
        $displayName = self::safeDisplayName($displayName);
        $signature = hash_hmac('sha256', $storedName . "\n" . $expires . "\n" . $displayName, self::key(dirname(__DIR__, 2) . '/tmp/download.key'));
        return rtrim($base, '/') . '/Settings/download.php?f=' . rawurlencode($storedName) . '&e=' . $expires . '&n=' . rawurlencode($displayName) . '&s=' . $signature;
    }

    public static function validateStoredName(string $name): string
    {
        if (!preg_match('/^[a-f0-9]{32}\.[a-z0-9]{1,10}$/D', $name)) throw new RuntimeException('نام فایل معتبر نیست.');
        return $name;
    }

    public static function safeDisplayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        return mb_substr($name !== '' ? $name : 'download.bin', 0, 180, 'UTF-8');
    }

    public static function key(string $path): string
    {
        if (!is_file($path)) {
            $handle = @fopen($path, 'x+b');
            if ($handle !== false) {
                try {
                    if (!flock($handle, LOCK_EX) || fwrite($handle, random_bytes(32)) !== 32) throw new RuntimeException('کلید امن دانلود ساخته نشد.');
                    fflush($handle);
                    @chmod($path, 0600);
                } finally { fclose($handle); }
            }
        }
        $key = @file_get_contents($path);
        if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('کلید امن دانلود در دسترس نیست.');
        return $key;
    }
}

<?php
// modules/Core/FolderManager.php
declare(strict_types=1);

final class FolderManager
{
    private string $projectRoot;

    public function __construct(private string $projectRootInput, private Logger $logger, private string $configuredTmpUrl = '')
    {
        $this->projectRoot = rtrim($projectRootInput, '/');
    }

    public function rootDisk(): string { return $this->projectRoot; }          // /.../bot
    public function tmpDisk(): string  { return $this->projectRoot . '/tmp'; } // /.../bot/tmp

    /**
     * ساخت base URL پروژه به‌صورت هوشمند:
     * - اگر DOCUMENT_ROOT موجود باشد، مسیر وب پروژه را از نسبت projectRoot به DOCUMENT_ROOT می‌سازد.
     * - وگرنه fallback به dirname(SCRIPT_NAME) (برای شرایط خاص).
     */
    public function webBase(): string
    {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (string)$_SERVER['SERVER_PORT'] === '443')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

        $scheme = $isHttps ? 'https' : 'http';
        $host   = (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');

        // تلاش هوشمند: projectRoot relative to DOCUMENT_ROOT => /bot
        $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        $docRootReal = $docRoot !== '' ? realpath($docRoot) : false;
        $projReal    = realpath($this->projectRoot);

        if ($docRootReal !== false && $projReal !== false) {
            $docRootReal = rtrim(str_replace('\\', '/', $docRootReal), '/');
            $projReal    = rtrim(str_replace('\\', '/', $projReal), '/');

            if ($docRootReal !== '' && str_starts_with($projReal, $docRootReal)) {
                $rel = substr($projReal, strlen($docRootReal)); // مثل: /bot
                $rel = str_replace('\\', '/', $rel);
                $rel = '/' . ltrim($rel, '/');
                $rel = rtrim($rel, '/');

                return $scheme . '://' . $host . $rel;
            }
        }

        // fallback (رفتار قبلی)
        $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $base = dirname($scriptName);
        $base = str_replace('\\', '/', $base);
        $base = rtrim($base, '/');

        return $scheme . '://' . $host . $base;
    }

    public function tmpUrl(): string
    {
        return $this->configuredTmpUrl !== '' ? rtrim($this->configuredTmpUrl, '/') : rtrim($this->webBase(), '/') . '/tmp';
    }
}
<?php
// modules/Files/FileDownloader.php
declare(strict_types=1);

require_once __DIR__ . '/RemoteUrlGuard.php';

final class FileDownloader
{
    public function __construct(
        private Logger $logger,
        private string $botToken
    ) {}

    public function downloadTo(string $fileId, string $savePath, ?int $maxBytes = null): bool
    {
        try {
            $fileInfo = $this->getFileInfo($fileId);
        } catch (\Throwable $e) {
            $this->logger->error('tg_getFile_exception', [
                'file_id' => $fileId,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }

        if (!$fileInfo || empty($fileInfo['file_path'])) {
            $this->logger->error('tg_getFile_invalid', [
                'file_id'  => $fileId,
                'response' => $fileInfo,
            ]);
            return false;
        }

        $filePath = (string)$fileInfo['file_path'];

        // URL واقعی برای دانلود (نباید ماسک شود)
        $url = "https://api.telegram.org/file/bot{$this->botToken}/{$filePath}";

        // URL امن برای لاگ
        $safeUrl = $this->maskTelegramFileUrl($url);

        $this->logger->debug('tg_download_start', [
            'file_id'   => $fileId,
            'file_path' => $filePath,
            'url'       => $safeUrl,
            'save_path' => $savePath,
        ]);

        return $this->streamDownload($url, $savePath, [
            'type'    => 'telegram',
            'file_id' => $fileId,
            'path'    => $filePath,
        ], $maxBytes);
    }

    public function downloadUrl(string $url, string $savePath, ?int $maxBytes = null, ?callable $progress = null, ?string $jobId = null): bool
    {
        $resolve = RemoteUrlGuard::curlResolve($url);
        if ($resolve === null) {
            $this->logger->warning('http_download_rejected_url', ['url' => $this->safeUrlForLog($url)]);
            return false;
        }
        $this->logger->debug('http_download_start', [
            'url'       => $this->safeUrlForLog($url),
            'save_path' => $savePath,
        ]);

        return $this->streamDownload($url, $savePath, [
            'type' => 'http',
            'resolve' => $resolve,
            'job_id' => $jobId,
        ], $maxBytes, $progress);
    }

    private function streamDownload(string $url, string $savePath, array $context, ?int $maxBytes = null, ?callable $progress = null): bool
    {
        $t0 = microtime(true);

        $dir = dirname($savePath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $this->logger->error('download_mkdir_failed', [
                    'dir'  => $dir,
                    'path' => $savePath,
                ] + $context);
                return false;
            }
        }

        if (is_file($savePath)) {
            @unlink($savePath);
        }

        $fh = @fopen($savePath, 'wb');
        if ($fh === false) {
            $this->logger->error('download_fopen_failed', [
                'path' => $savePath,
            ] + $context);
            return false;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $writtenTotal = 0;
        $lastProgress = $t0;
        $writeFailed = false;
        $tooLarge = false;

        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fh);
            @unlink($savePath);
            $this->logger->error('curl_init_failed', ['url' => $this->safeUrlForLog($url)] + $context);
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            // Redirects are deliberately disabled: a public URL must not redirect into a private network.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 900,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE        => $context['resolve'] ?? (RemoteUrlGuard::curlResolve($url) ?? []),
            CURLOPT_USERAGENT      => 'S3TLBot/1.0 (+FileDownloader)',
            CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use ($fh, &$writtenTotal, &$tooLarge, $maxBytes, $progress, $t0, &$lastProgress, &$writeFailed): int {
                $len = strlen($chunk);
                if ($len === 0) {
                    return 0;
                }

                if ($maxBytes !== null && ($writtenTotal + $len) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }

                $written = fwrite($fh, $chunk);
                if ($written === false) {
                    $writeFailed = true;
                    return 0;
                }

                $writtenTotal += $written;
                $writeFailed = $written !== $len;
                $now = microtime(true);
                if ($progress !== null && $now - $lastProgress >= 2.0) {
                    $progress($writtenTotal, (int) round(($now - $t0) * 1000));
                    $lastProgress = $now;
                }
                return (int)$written;
            },
        ]);

        $ok   = curl_exec($ch);
        $err  = curl_error($ch);
        $no   = curl_errno($ch);
        $code = (int)(curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0);

        $info = [
            'total_time'    => curl_getinfo($ch, CURLINFO_TOTAL_TIME),
            'namelookup'    => curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME),
            'connect_time'  => curl_getinfo($ch, CURLINFO_CONNECT_TIME),
            'starttransfer' => curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME),
            'size_download' => curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD),
        ];

        curl_close($ch);
        fclose($fh);

        $elapsedMs = (int)round((microtime(true) - $t0) * 1000);

        if ($progress !== null) {
            $progress($writtenTotal, $elapsedMs);
        }
        $safeUrl = $this->safeUrlForLog($url);

        if ($ok === false || $no !== 0) {
            @unlink($savePath);
            $this->logger->error('download_curl_failed', [
                'url'        => $safeUrl,
                'errno'      => $no,
                'error'      => $err,
                'http'       => $code,
                'written'    => $writtenTotal,
                'limit_exceeded' => $tooLarge,
                'write_failed' => $writeFailed,
                'elapsed_ms' => $elapsedMs,
                'curl_info'  => $info,
            ] + $context);
            return false;
        }

        if ($code < 200 || $code >= 300) {
            @unlink($savePath);
            $this->logger->error('download_http_error', [
                'url'        => $safeUrl,
                'http'       => $code,
                'written'    => $writtenTotal,
                'elapsed_ms' => $elapsedMs,
                'curl_info'  => $info,
            ] + $context);
            return false;
        }

        if ($writtenTotal <= 0) {
            @unlink($savePath);
            $this->logger->warning('download_zero', [
                'url'        => $safeUrl,
                'written'    => $writtenTotal,
                'elapsed_ms' => $elapsedMs,
                'curl_info'  => $info,
            ] + $context);
            return false;
        }

        $speed = $elapsedMs > 0 ? (int)round($writtenTotal / ($elapsedMs / 1000)) : 0;

        $this->logger->debug('download_success', [
            'url'               => $safeUrl,
            'bytes'             => $writtenTotal,
            'path'              => $savePath,
            'elapsed_ms'        => $elapsedMs,
            'speed_bytes_per_s' => $speed,
        ] + $context);

        return true;
    }

    private function getFileInfo(string $fileId): ?array
    {
        $url = "https://api.telegram.org/bot{$this->botToken}/getFile";

        $ch = curl_init($url);
        if ($ch === false) {
            $this->logger->error('tg_getFile_curl_init_failed', [
                'file_id' => $fileId,
            ]);
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS     => ['file_id' => $fileId],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => 'S3TLBot/1.0 (+getFile)',
        ]);

        $out  = curl_exec($ch);
        $err  = curl_error($ch);
        $no   = curl_errno($ch);
        $code = (int)(curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0);

        curl_close($ch);

        if ($out === false || $no !== 0) {
            $this->logger->error('tg_getFile_curl_failed', [
                'file_id' => $fileId,
                'errno'   => $no,
                'error'   => $err,
                'http'    => $code,
            ]);
            return null;
        }

        $data = json_decode($out, true);
        if (!is_array($data) || empty($data['ok'])) {
            $this->logger->error('tg_getFile_bad_json', [
                'file_id' => $fileId,
                'http'    => $code,
                'raw'     => mb_substr((string)$out, 0, 200),
            ]);
            return null;
        }

        return $data['result'] ?? null;
    }

    /**
     * اگر URL تلگرامِ file API بود، توکن را ماسک می‌کند.
     */
    private function maskTelegramFileUrl(string $url): string
    {
        // نمونه: https://api.telegram.org/file/bot<TOKEN>/photos/file_201.jpg
        return preg_replace('~(https://api\.telegram\.org/file/bot)([^/]+)(/)~', '$1***REDACTED***$3', $url) ?? $url;
    }

    /**
     * URL را برای لاگ امن می‌کند (فعلاً فقط تلگرام را ماسک می‌کنیم).
     */
    private function safeUrlForLog(string $url): string
    {
        if (str_starts_with($url, 'https://api.telegram.org/file/bot')) {
            return $this->maskTelegramFileUrl($url);
        }
        $p = parse_url($url);
        if (!is_array($p)) return '[invalid-url]';
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . ($p['path'] ?? '') . (isset($p['query']) ? '?[redacted]' : '');
    }
}

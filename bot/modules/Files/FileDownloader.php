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

    public function downloadTo(string $fileId, string $savePath, ?int $maxBytes = null, ?callable $progress = null, ?string $jobId = null): bool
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
            'job_id'  => $jobId,
        ], $maxBytes, $progress);
    }

    public function downloadUrl(string $url, string $savePath, ?int $maxBytes = null, ?callable $progress = null, ?string $jobId = null, ?array $resumeValidator = null, ?int $expectedBytes = null, ?int $committedBytes = null): bool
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
        ], $maxBytes, $progress, $resumeValidator, $expectedBytes, $committedBytes);
    }

    /**
     * Short, bounded metadata probe for the confirmation message. This never
     * downloads the resource body: HEAD is tried first, then a one-byte Range
     * request is used only when the server does not provide usable headers.
     * Redirects are intentionally not followed; the actual download applies
     * the same policy and re-validates its destination.
     */
    public function probeUrl(string $url): array
    {
        $resolve = RemoteUrlGuard::curlResolve($url);
        if ($resolve === null) {
            return ['ok' => false, 'safe' => false, 'size' => 0, 'mime' => 'application/octet-stream', 'name' => ''];
        }

        $probe = function (bool $range) use ($url, $resolve): array {
            $headers = [];
            $received = 0;
            $ch = curl_init($url);
            if ($ch === false) return ['headers' => [], 'status' => 0];
            $opts = [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => $resolve,
                CURLOPT_NOBODY => !$range,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                    $len = strlen($line);
                    if (str_contains($line, ':')) {
                        [$key, $value] = explode(':', $line, 2);
                        $headers[strtolower(trim($key))] = trim($value);
                    }
                    return $len;
                },
            ];
            if ($range) {
                $opts[CURLOPT_HTTPHEADER] = ['Range: bytes=0-0'];
                $opts[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$received): int {
                    $received += strlen($chunk);
                    // Bound fallback work even if the server ignores Range.
                    return $received <= 65536 ? strlen($chunk) : 0;
                };
                $opts[CURLOPT_MAXFILESIZE] = 1;
            }
            curl_setopt_array($ch, $opts);
            curl_exec($ch);
            $status = (int)(curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0);
            curl_close($ch);
            return ['headers' => $headers, 'status' => $status, 'received' => $received];
        };

        $result = $probe(false);
        $headers = $result['headers'];
        $status = (int)$result['status'];
        $size = $this->headerSize($headers);
        if (($result['status'] < 200 || $result['status'] >= 400) || $size <= 0 || empty($headers['content-type'])) {
            $rangeResult = $probe(true);
            // Prefer a valid range response's metadata, but retain useful HEAD
            // headers if the server refuses Range.
            if ($rangeResult['status'] >= 200 && $rangeResult['status'] < 400) {
                $headers = array_merge($headers, $rangeResult['headers']);
                $size = $this->headerSize($headers) ?: $size;
                $status = (int)$rangeResult['status'];
            }
        }

        return [
            'ok' => $status >= 200 && $status < 400,
            'safe' => true,
            'size' => max(0, $size),
            'mime' => trim(explode(';', (string)($headers['content-type'] ?? 'application/octet-stream'))[0]) ?: 'application/octet-stream',
            'name' => $this->filenameFromHeaders($headers),
            'resume_validator' => $this->resumeValidator($headers),
            'http' => $status,
        ];
    }

    private function resumeValidator(array $headers): ?array
    {
        $etag = trim((string)($headers['etag'] ?? ''));
        if ($etag !== '' && !str_starts_with($etag, 'W/') && !preg_match('/[\r\n]/', $etag)) {
            return ['header' => 'ETag', 'value' => $etag];
        }
        $modified = trim((string)($headers['last-modified'] ?? ''));
        if ($modified !== '' && !preg_match('/[\r\n]/', $modified)) {
            return ['header' => 'Last-Modified', 'value' => $modified];
        }
        return null;
    }

    private function headerSize(array $headers): int
    {
        if (!empty($headers['content-range']) && preg_match('~/([0-9]+)$~', (string)$headers['content-range'], $match)) {
            return (int)$match[1];
        }
        return isset($headers['content-length']) && ctype_digit((string)$headers['content-length'])
            ? (int)$headers['content-length'] : 0;
    }

    private function filenameFromHeaders(array $headers): string
    {
        $value = (string)($headers['content-disposition'] ?? '');
        $trimChars = " \t\n\r\"'";
        if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $value, $match)) {
            $name = rawurldecode(trim($match[1], $trimChars));
        } elseif (preg_match('/filename\\s*=\\s*(?:"([^"]+)"|([^;]+))/i', $value, $match)) {
            $name = trim((string)($match[1] !== '' ? $match[1] : $match[2]), $trimChars);
        } else {
            return '';
        }
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._ -]/u', '_', $name) ?: '';
        return substr($name, 0, 180);
    }

    private function streamDownload(string $url, string $savePath, array $context, ?int $maxBytes = null, ?callable $progress = null, ?array $resumeValidator = null, ?int $expectedBytes = null, ?int $committedBytes = null): bool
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

        $validatorHeader = (string)($resumeValidator['header'] ?? '');
        $validatorValue = trim((string)($resumeValidator['value'] ?? ''));
        $canResume = ($context['type'] ?? '') === 'http'
            && empty($context['resume_disabled'])
            && $validatorHeader === 'ETag' && !str_starts_with($validatorValue, 'W/')
            && $validatorValue !== ''
            && !preg_match('/[\r\n]/', $validatorValue);
        $markerPath = $savePath . '.validator';
        $fingerprint = hash('sha256', $url . "\n" . $validatorHeader . "\n" . $validatorValue);
        $offset = $canResume && is_file($savePath) && @file_get_contents($markerPath) === $fingerprint
            ? (int)(filesize($savePath) ?: 0) : 0;
        if ($committedBytes !== null) {
            $offset = $offset >= $committedBytes ? $committedBytes : 0;
        }
        if ($offset > 0 && $expectedBytes !== null && $offset >= $expectedBytes) $offset = 0;
        if ($offset === 0) {
            if (is_file($markerPath) && !@unlink($markerPath)) return false;
            if (is_file($savePath)) @unlink($savePath);
        }

        $fh = @fopen($savePath, $offset > 0 ? 'r+b' : 'wb');
        if ($fh === false) {
            $this->logger->error('download_fopen_failed', [
                'path' => $savePath,
            ] + $context);
            return false;
        }
        if ($offset > 0 && (!ftruncate($fh, $offset) || fseek($fh, $offset) !== 0)) {
            fclose($fh);
            throw new \DomainException('فایل موقت از نقطهٔ ثبت‌شده قابل بازیابی نیست.');
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $writtenTotal = 0;
        $lastProgress = $t0;
        $checkpointError = null;
        $lastCommitted = 0;
        $writeFailed = false;
        $tooLarge = false;
        $responseHeaders = [];
        $responseStatus = 0;
        $contentRangeStart = null;
        $contentRangeTotal = null;
        $resumeRejected = false;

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
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders, &$responseStatus, &$contentRangeStart, &$contentRangeTotal): int {
                $length = strlen($line);
                if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $line, $match)) {
                    $responseStatus = (int)$match[1];
                    $responseHeaders = [];
                    $contentRangeStart = null;
                    $contentRangeTotal = null;
                } elseif (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $key = strtolower(trim($key));
                    $responseHeaders[$key] = trim($value);
                    if ($key === 'content-range' && preg_match('~^bytes\s+(\d+)-(\d+)/(\d+|\*)$~i', trim($value), $range)) {
                        $contentRangeStart = (int)$range[1];
                        $contentRangeTotal = $range[3] === '*' ? null : (int)$range[3];
                    }
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use ($fh, &$writtenTotal, &$tooLarge, $maxBytes, $progress, $t0, &$lastProgress, &$writeFailed, &$checkpointError, &$lastCommitted, $context, $offset, &$responseStatus, &$contentRangeStart, &$responseHeaders, $canResume, $validatorHeader, $validatorValue, &$resumeRejected, $markerPath, $fingerprint, &$contentRangeTotal): int {
                $len = strlen($chunk);
                if ($len === 0) {
                    return 0;
                }

                if ($responseStatus < 200 || $responseStatus >= 300) return $len;
                if ($offset === 0 && $writtenTotal === 0 && $canResume && $responseStatus === 200
                    && ($responseHeaders[strtolower($validatorHeader)] ?? '') === $validatorValue) {
                    @file_put_contents($markerPath, $fingerprint, LOCK_EX);
                }
                if ($offset > 0) {
                    $responseValidator = (string)($responseHeaders[strtolower($validatorHeader)] ?? '');
                    if ($responseStatus !== 206 || $contentRangeStart !== $offset || ($responseValidator !== '' && !hash_equals($validatorValue, $responseValidator))) {
                        $resumeRejected = true;
                        return 0;
                    }
                } elseif ($canResume && $responseStatus === 206 && $contentRangeStart !== 0) {
                    $resumeRejected = true;
                    return 0;
                }

                if ($maxBytes !== null && ($offset + $writtenTotal + $len) > $maxBytes) {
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
                if ($writeFailed) return 0;
                $now = microtime(true);
                if ($progress !== null && ($now - $lastProgress >= 5.0 || $writtenTotal - $lastCommitted >= 8388608)) {
                    try {
                        if (!$this->flushCheckpoint($fh)) throw new \DomainException('ذخیرهٔ فایل موقت روی هاست ناموفق بود.');
                        $knownTotal = $contentRangeTotal ?? (int)($responseHeaders['content-length'] ?? 0);
                        if ($knownTotal > 0 && $offset + $writtenTotal >= $knownTotal) return (int)$written;
                        $progress($offset + $writtenTotal, (int) round(($now - $t0) * 1000), ($contentRangeTotal ?? (int)($responseHeaders['content-length'] ?? 0)) ?: null);
                    } catch (\Throwable $progressError) {
                        $checkpointError = $progressError;
                        return 0;
                    }
                    $lastCommitted = $writtenTotal;
                    $lastProgress = $now;
                }
                return (int)$written;
            },
        ]);
        if ($offset > 0) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Range: bytes=' . $offset . '-', 'If-Range: ' . $validatorValue]);
        }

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
        $flushed = $checkpointError === null && $this->flushCheckpoint($fh);
        fclose($fh);
        if ($checkpointError !== null) throw $checkpointError;
        if (!$flushed) throw new \DomainException('ذخیرهٔ فایل موقت روی هاست ناموفق بود.');

        $elapsedMs = (int)round((microtime(true) - $t0) * 1000);

        $safeUrl = $this->safeUrlForLog($url);

        $responseValidator = (string)($responseHeaders[strtolower($validatorHeader)] ?? '');
        if ($offset > 0 && ($code === 200 || $code === 416 || ($code === 206 && ($contentRangeStart !== $offset || ($responseValidator !== '' && !hash_equals($validatorValue, $responseValidator)))))) {
            $resumeRejected = true;
        }
        if ($resumeRejected && $offset > 0) {
            throw new \DomainException('منبع ادامهٔ امن را تأیید نکرد. برای شروع دوباره، لینک را مجدداً ارسال کنید.');
        }

        if ($ok === false || $no !== 0) {
            if (!$canResume || $tooLarge) {
                @unlink($savePath);
                @unlink($markerPath);
            }
            $this->logger->error('download_curl_failed', [
                'url'        => $safeUrl,
                'errno'      => $no,
                'error'      => $err,
                'http'       => $code,
                'written'    => $offset + $writtenTotal,
                'limit' => $maxBytes,
                'limit_exceeded' => $tooLarge,
                'write_failed' => $writeFailed,
                'elapsed_ms' => $elapsedMs,
                'curl_info'  => $info,
            ] + $context);
            if ($writeFailed) throw new \DomainException('نوشتن فایل روی هاست متوقف شد. فضای دیسک و مجوز نوشتن را بررسی کنید.');
            if ($canResume && $writtenTotal > 0 && $code >= 200 && $code < 300 && $progress !== null && ($expectedBytes === null || $offset + $writtenTotal < $expectedBytes)) {
                $progress($offset + $writtenTotal, $elapsedMs, $contentRangeTotal);
            }
            if ($tooLarge) throw new DomainException('حجم دریافتی از سقف مجاز این نصب بیشتر است.');
            return false;
        }

        if ($code < 200 || $code >= 300) {
            @unlink($savePath);
            $this->logger->error('download_http_error', [
                'url'        => $safeUrl,
                'http'       => $code,
                'written'    => $offset + $writtenTotal,
                'elapsed_ms' => $elapsedMs,
                'curl_info'  => $info,
            ] + $context);
            return false;
        }

        $finalBytes = $offset + $writtenTotal;
        $expectedFinal = ($offset > 0 || $code === 206)
            ? ($contentRangeTotal ?? $expectedBytes)
            : ((int)($responseHeaders['content-length'] ?? 0) ?: $expectedBytes);
        $invalidPartialResponse = $code === 206
            && ($contentRangeStart !== 0 && $offset === 0 || $expectedFinal <= 0 || $finalBytes !== $expectedFinal);
        if ($finalBytes <= 0 || ($expectedFinal > 0 && $finalBytes !== $expectedFinal) || $invalidPartialResponse) {
            @unlink($savePath);
            $this->logger->warning('download_zero', [
                'url'        => $safeUrl,
                'written'    => $finalBytes,
                'expected'   => $expectedFinal,
                'elapsed_ms' => $elapsedMs,
                'curl_info'  => $info,
            ] + $context);
            return false;
        }

        if ($progress !== null) $progress($finalBytes, $elapsedMs, $expectedFinal ?: null);

        $speed = $elapsedMs > 0 ? (int)round($writtenTotal / ($elapsedMs / 1000)) : 0;

        $this->logger->debug('download_success', [
            'url'               => $safeUrl,
            'bytes'             => $finalBytes,
            'path'              => $savePath,
            'elapsed_ms'        => $elapsedMs,
            'speed_bytes_per_s' => $speed,
        ] + $context);

        return true;
    }

    private function flushCheckpoint($stream): bool
    {
        return function_exists('fsync') ? fsync($stream) : fflush($stream);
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

<?php
// modules/MTProto/MtWorkerClient.php
declare(strict_types=1);

final class MtWorkerClient
{
    public function __construct(
        private SettingsManager $settings,
        private Logger $logger
    ) {}

    public function trigger(string $jobId): bool
    {
        $base = $this->detectBaseUrl();
        if ($base === '') {
            $this->logger->warning('mtworker_trigger_skipped_no_base_url', ['job_id' => $jobId]);
            return false;
        }

        $secret = (string)$this->settings->get('mtproto.relay_secret', '');
        if ($secret === '') {
            $this->logger->error('mtworker_no_relay_secret');
            return false;
        }

        // مسیر درست mtworker در پروژه شما
        $url = rtrim($base, '/') . '/app/mtworker.php';

        $ok = $this->fireAndForgetPost($url, ['job' => $jobId, 'k' => $secret]);

        $this->logger->info('mtworker_triggered_async', [
            'job_id' => $jobId,
            'ok'     => $ok,
        ]);
        return $ok;
    }

    /**
     * بدون کانفیگ:
     * - اول از tmp.web (که در لاگ موجوده) base رو می‌سازه
     * - اگر نبود از $_SERVER تشخیص میده
     */
    private function detectBaseUrl(): string
    {
        // 1) از tmp.web: نمونه لاگ شما: https://s3tl.n-cpanel.xyz/bot/tmp
        $tmpWeb = (string)$this->settings->get('tmp.web', '');
        if ($tmpWeb !== '') {
            $tmpWeb = rtrim($tmpWeb, '/');
            if (str_ends_with($tmpWeb, '/tmp')) {
                return substr($tmpWeb, 0, -4); // remove "/tmp"
            }
            // اگر tmp.web چیز دیگری بود، همون را base فرض می‌کنیم
            return $tmpWeb;
        }

        // 2) از اطلاعات همین درخواست وبهوک
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '') {
            return '';
        }

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') == '443')
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

        $scheme = $https ? 'https' : 'http';

        // تلاش برای تشخیص مسیر ریشه پروژه
        // اگر bot.php داخل /bot/bot.php است، ما base را /bot می‌گیریم
        $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        if ($scriptName !== '') {
            // /bot/bot.php  -> /bot
            $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
            if ($dir === '') $dir = '/';
            return $scheme . '://' . $host . $dir;
        }

        return $scheme . '://' . $host;
    }

    /**
     * Fire-and-forget: منتظر پاسخ نمی‌ماند (مناسب هاست اشتراکی)
     */
    private function fireAndForgetPost(string $url, array $payload): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        if ($scheme !== 'https') {
            $this->logger->warning('mtworker_trigger_rejected_non_https', ['host' => (string)$parts['host']]);
            return false;
        }
        $host   = (string)$parts['host'];
        $port   = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $path   = (string)($parts['path'] ?? '/');
        $query  = (string)($parts['query'] ?? '');
        $target = $path . ($query !== '' ? ('?' . $query) : '');

        $remote = ($scheme === 'https' ? 'ssl://' : '') . $host . ':' . $port;

        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'SNI_enabled'      => true,
            ],
        ]);

        $fp = @stream_socket_client($remote, $errno, $errstr, 1.0, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            $this->logger->warning('mtworker_trigger_socket_failed', [
                'url' => $url, 'errno' => $errno, 'err' => $errstr
            ]);
            return false;
        }

        stream_set_timeout($fp, 2);
        stream_set_blocking($fp, true);

        $body = http_build_query($payload, '', '&', PHP_QUERY_RFC3986);
        $hostHeader = $host;
        if (($scheme === 'https' && $port !== 443) || ($scheme !== 'https' && $port !== 80)) $hostHeader .= ':' . $port;
        $req =
            "POST {$target} HTTP/1.1\r\n" .
            "Host: {$hostHeader}\r\n" .
            "Content-Type: application/x-www-form-urlencoded\r\n" .
            "Content-Length: " . strlen($body) . "\r\n" .
            "Connection: Close\r\n" .
            "User-Agent: MtWorkerClient/auto\r\n" .
            "\r\n" . $body;

        $offset = 0;
        $length = strlen($req);
        while ($offset < $length) {
            $written = @fwrite($fp, substr($req, $offset));
            if ($written === false || $written === 0) {
                @fclose($fp);
                return false;
            }
            $offset += $written;
        }
        @fclose($fp);
        return true;
    }
}

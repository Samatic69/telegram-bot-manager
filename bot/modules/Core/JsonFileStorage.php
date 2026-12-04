<?php
declare(strict_types=1);

/**
 * JsonFileStorage
 *
 * یه هِلپر ساده برای خوندن/نوشتن فایل‌های JSON با flock
 * از این بعداً برای PendingQueue، groupها، OTP و ... استفاده می‌کنیم.
 */
class JsonFileStorage
{
    public function __construct(
        private ?Logger $logger = null, // اگر Logger ندادی، فقط لاگ نمی‌نویسه
    ) {}

    /**
     * خواندن امن JSON از فایل
     *
     * @return array<string,mixed>|list<mixed>
     */
    public function load(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $this->log('error', 'json_load_open_failed', ['path' => $path]);
            return [];
        }

        $contents = '';
        if (flock($handle, LOCK_SH)) {
            while (!feof($handle)) {
                $chunk = fread($handle, 8192);
                if ($chunk === false) {
                    $this->log('warning', 'json_load_read_failed', ['path' => $path]);
                    break;
                }
                $contents .= $chunk;
            }
            flock($handle, LOCK_UN);
        } else {
            $this->log('warning', 'json_load_lock_failed', ['path' => $path]);
        }

        fclose($handle);

        if ($contents === '') {
            return [];
        }

        $data = json_decode($contents, true);
        if (!is_array($data)) {
            $this->log('error', 'json_decode_failed', [
                'path'    => $path,
                'json_sn' => mb_substr($contents, 0, 200),
                'error'   => json_last_error_msg(),
            ]);
            return [];
        }

        return $data;
    }

    /**
     * ذخیره امن آرایه در فایل JSON
     *
     * @param array<string,mixed>|list<mixed> $data
     */
    public function save(string $path, array $data): bool
    {
        $dir = dirname($path);
        if ($dir !== '' && !is_dir($dir)) {
            // اینجا می‌تونیم بعداً FileHelper رو جایگزین کنیم
            if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
                $this->log('error', 'json_save_mkdir_failed', ['path' => $path, 'dir' => $dir]);
                return false;
            }
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $this->log('error', 'json_encode_failed', [
                'path'  => $path,
                'error' => json_last_error_msg(),
            ]);
            return false;
        }

        $handle = @fopen($path, 'c+b'); // create + read/write + binary
        if ($handle === false) {
            $this->log('error', 'json_save_open_failed', ['path' => $path]);
            return false;
        }

        $ok = true;

        if (flock($handle, LOCK_EX)) {
            if (ftruncate($handle, 0) === false || rewind($handle) === false) {
                $this->log('warning', 'json_save_truncate_failed', ['path' => $path]);
                $ok = false;
            } else {
                $written = fwrite($handle, $json);
                if ($written === false || $written < strlen($json)) {
                    $this->log('error', 'json_save_write_failed', [
                        'path'   => $path,
                        'want'   => strlen($json),
                        'wrote'  => $written,
                    ]);
                    $ok = false;
                }
            }
            flock($handle, LOCK_UN);
        } else {
            $this->log('warning', 'json_save_lock_failed', ['path' => $path]);
            $ok = false;
        }

        fflush($handle);
        fclose($handle);
        @chmod($path, 0640);

        return $ok;
    }

    /** Read-modify-write one JSON file while holding the same exclusive lock. */
    public function mutate(string $path, callable $callback): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
        $handle = @fopen($path, 'c+b');
        if ($handle === false) return false;
        $ok = false;
        if (flock($handle, LOCK_EX)) {
            rewind($handle);
            $raw = stream_get_contents($handle);
            $data = json_decode((string)$raw, true);
            if (!is_array($data) && trim((string)$raw) !== '') {
                $this->log('error', 'json_mutate_decode_failed', ['path' => $path, 'error' => json_last_error_msg()]);
                flock($handle, LOCK_UN);
                fclose($handle);
                return false;
            }
            if (!is_array($data)) $data = [];
            try {
                $next = $callback($data);
                if (is_array($next)) {
                    $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($json !== false && ftruncate($handle, 0) && rewind($handle)) {
                        $written = fwrite($handle, $json);
                        $ok = $written !== false && $written === strlen($json);
                        fflush($handle);
                    }
                }
            } catch (\Throwable $e) {
                $this->log('error', 'json_mutate_callback_failed', ['path' => $path, 'error' => $e->getMessage()]);
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        @chmod($path, 0640);
        return $ok;
    }

    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger === null) {
            return;
        }

        // فرض کردم Logger متدهای info/warning/error داره
        switch ($level) {
            case 'error':
                $this->logger->error($message, $context);
                break;
            case 'warning':
                $this->logger->warning($message, $context);
                break;
            default:
                $this->logger->info($message, $context);
                break;
        }
    }
}

<?php
// modules/Login/Security.php
declare(strict_types=1);

/*
 * سرویس امنیت برای لاگین پنل (OTP)
 * - ذخیره OTP در فایل‌های JSON داخل یک فولدر
 * - TTL برای منقضی شدن
 * - محدودیت تعداد تلاش
 */

require_once __DIR__ . '/Logger.php';

final class Security
{
    public function __construct(
        private string $folder,
        private int $otpTtl,
        private int $maxAttempts,
        private Logger $logger
    ) {
        if (!is_dir($this->folder)) {
            @mkdir($this->folder, 0750, true);
        }
    }

    /** گرفتن IP کلاینت برای لاگ‌ها و کنترل امنیت */
    public static function clientIp(): string
    {
        foreach ([
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ] as $key) {
            $val = $_SERVER[$key] ?? '';
            if (!empty($val)) {
                $parts = explode(',', $val);
                return trim($parts[0]);
            }
        }
        return '0.0.0.0';
    }

     private function otpPath(string $key): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key);
        return rtrim($this->folder, '/\\') . '/otp_' . $safe . '.json';
    }

    /** تولید کد OTP عددی */
    public function generateOtp(int $length): string
    {
        $length = max(4, min(10, $length));
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= (string)random_int(0, 9);
        }
        return $code;
    }

    /** ذخیره OTP روی دیسک */
    public function storeOtp(string $key, string $code): void
    {
        $path = $this->otpPath($key);
        $data = [
            'code'     => $code,
            'created'  => time(),
            'attempts' => 0,
        ];
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->logger->info('OTP stored', ['key' => $key, 'path' => $path]);
    }

    /**
     * بررسی OTP با در نظر گرفتن:
     * - TTL (انقضا)
     * - حداکثر تعداد تلاش
     */
    public function verifyOtp(string $key, string $input): bool
    {
        $path = $this->otpPath($key);
        if (!is_file($path)) {
            $this->logger->warning('OTP file missing', ['key' => $key]);
            return false;
        }

        $raw = file_get_contents($path);
        $data = json_decode($raw ?: 'null', true);
        if (!is_array($data)) {
            @unlink($path);
            $this->logger->error('OTP file corrupted', ['key' => $key]);
            return false;
        }

        $created  = (int)($data['created'] ?? 0);
        $attempts = (int)($data['attempts'] ?? 0);
        $code     = (string)($data['code'] ?? '');

        // منقضی شده؟
        if (time() - $created > $this->otpTtl) {
            @unlink($path);
            $this->logger->warning('OTP expired', ['key' => $key]);
            return false;
        }

        // بیش از حد تلاش شده؟
        if ($attempts >= $this->maxAttempts) {
            @unlink($path);
            $this->logger->warning('OTP max attempts reached', ['key' => $key]);
            return false;
        }

        if (hash_equals($code, trim($input))) {
            @unlink($path);
            $this->logger->info('OTP verified', ['key' => $key]);
            return true;
        }

        // اشتباه → افزایش attempts
        $data['attempts'] = $attempts + 1;
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->logger->warning('OTP invalid', [
            'key'      => $key,
            'attempts' => $data['attempts'],
        ]);

        return false;
    }
}

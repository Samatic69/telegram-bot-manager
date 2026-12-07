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

    /** Use the direct peer address. Forwarding headers are untrusted unless a proxy is explicitly configured. */
    public static function clientIp(): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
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

    /** Shared file-based rate limit across sessions and PHP requests. */
    public function allowOtpRequest(string $identity, int $limit = 3, int $window = 300): bool
    {
        $path = rtrim($this->folder, '/\\') . '/rate_' . hash('sha256', strtolower(trim($identity))) . '.json';
        if (random_int(1, 100) === 1) {
            foreach (glob(rtrim($this->folder, '/\\') . '/rate_*.json') ?: [] as $old) {
                if (is_file($old) && time() - (int)@filemtime($old) > 86400) @unlink($old);
            }
        }
        $fp = @fopen($path, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) { if ($fp) fclose($fp); return false; }
        try {
            rewind($fp); $row = json_decode(stream_get_contents($fp) ?: 'null', true);
            if (!is_array($row) || time() - (int)($row['start'] ?? 0) >= $window) $row = ['start'=>time(),'count'=>0];
            if ((int)$row['count'] >= $limit) return false;
            $row['count'] = (int)$row['count'] + 1;
            rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($row, JSON_THROW_ON_ERROR)); fflush($fp);
            return true;
        } finally { flock($fp, LOCK_UN); fclose($fp); }
    }

    /** Store only a one-way hash; exclusive lock prevents concurrent overwrite. */
    public function storeOtp(string $key, string $code): void
    {
        $path = $this->otpPath($key);
        $fp = fopen($path, 'c+');
        if (!$fp || !flock($fp, LOCK_EX)) throw new RuntimeException('ذخیره کد ورود ممکن نشد.');
        try {
            $data = ['hash'=>password_hash($code, PASSWORD_DEFAULT), 'created'=>time(), 'attempts'=>0];
            rewind($fp); ftruncate($fp, 0);
            if (fwrite($fp, json_encode($data, JSON_THROW_ON_ERROR)) === false) throw new RuntimeException('نوشتن کد ورود ناموفق بود.');
            fflush($fp);
        } finally { flock($fp, LOCK_UN); fclose($fp); }
    }

    /**
     * بررسی OTP با در نظر گرفتن:
     * - TTL (انقضا)
     * - حداکثر تعداد تلاش
     */
    public function verifyOtp(string $key, string $input): bool
    {
        $path=$this->otpPath($key); $fp=@fopen($path,'c+');
        if (!$fp || !flock($fp,LOCK_EX)) { if ($fp) fclose($fp); return false; }
        try {
            rewind($fp); $data=json_decode(stream_get_contents($fp) ?: 'null',true);
            if (!is_array($data)) return false;
            $created=(int)($data['created']??0); $attempts=(int)($data['attempts']??0);
            if ($created<=0 || time()-$created>$this->otpTtl || $attempts >= $this->maxAttempts) { ftruncate($fp,0); return false; }
            $hash=(string)($data['hash']??'');
            // Legacy plaintext OTP remains verifiable for the current TTL, then is removed.
            $valid=$hash!=='' ? password_verify(trim($input),$hash) : hash_equals((string)($data['code']??''),trim($input));
            if ($valid) { ftruncate($fp,0); return true; }
            $data['attempts']=$attempts+1; if ($data['attempts'] >= $this->maxAttempts) { ftruncate($fp,0); return false; }
            rewind($fp); ftruncate($fp,0); fwrite($fp,json_encode($data,JSON_THROW_ON_ERROR)); fflush($fp);
            return false;
        } finally { flock($fp,LOCK_UN); fclose($fp); }
    }
}

<?php
// modules/Core/TmpManager.php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/FileLifecycle.php';

final class TmpManager
{
    public function __construct(
        private FolderManager $fm,
        private Logger        $logger
    ) {
        $base = $this->disk();

        // اطمینان از وجود دایرکتوری‌های موردنیاز
        foreach (['cache', 'queue', 'logs', 'downloads'] as $d) {
            $dir = $base . '/' . $d;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        $this->logger->debug('Active folder', [
            'disk' => $this->disk(),
            'web'  => $this->web(),
        ]);
    }

    /**
     * مسیر پایه روی دیسک برای tmp
     */
    public function disk(): string
    {
        return $this->fm->tmpDisk();
    }

    /**
     * آدرس وب پایه برای tmp
     */
    public function web(): string
    {
        return $this->fm->tmpUrl();
    }

    /**
     * ساخت مسیر روی دیسک برای زیرپوشه/فایل
     */
    public function path(string $sub, string $file = ''): string
    {
        $p = rtrim($this->disk(), '/') . '/' . trim($sub, '/');
        if (!is_dir($p)) {
            @mkdir($p, 0775, true);
        }

        return $file ? ($p . '/' . ltrim($file, '/')) : $p;
    }

    /**
     * ساخت URL عمومی برای فایل‌های tmp
     *
     * نکات:
     * - فقط نام فایل را URL-encode می‌کند تا فاصله و کاراکترهای خاص مشکل‌ساز نشوند.
     * - ساختار فولدرها همان‌طور که هست حفظ می‌شود.
     * - انتظار می‌رود $file فقط نام فایل باشد (نه path چندسطحی).
     */
    public function url(string $sub, string $file): string
    {
        $base = rtrim($this->web(), '/');   // مثال: https://s3tl.n-cpanel.xyz/bot/tmp
        $sub  = trim($sub, '/');            // مثال: downloads

        // نام فایل (معمولاً بدون / در ابتدای آن)
        $fileName = ltrim($file, '/');

        // encode کردن نام فایل برای جلوگیری از مشکل فاصله، پرانتز و ...
        $encodedFile = rawurlencode($fileName);

        // اگر ساب‌فولدر نداشتیم، فقط base + فایل
        if ($sub === '') {
            return $base . '/' . $encodedFile;
        }

        return $base . '/' . $sub . '/' . $encodedFile;
    }

    /**
     * پاکسازی خودکار فایل‌های قدیمی پوشه downloads
     *
     * @param int $maxAgeSeconds تعداد ثانیه‌ای که بعد از آن فایل حذف شود (پیش‌فرض: 48 ساعت)
     */
    public function autoCleanup(int $maxAgeSeconds = 172800): void
    {
        $dir = $this->path('downloads');
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') as $file) {
            if (!is_file($file)) {
                continue;
            }

            $age = time() - @filemtime($file);
            if ($age > $maxAgeSeconds) {
                if (!FileLifecycle::remove($file)) continue;
                $this->logger->info('autoCleanup deleted', [
                    'file' => $file,
                    'age'  => $age,
                ]);
            }
        }
    }
}
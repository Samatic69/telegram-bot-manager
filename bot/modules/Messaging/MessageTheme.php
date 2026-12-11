<?php
// modules/Messaging/MessageTheme.php
declare(strict_types=1);

final class MessageTheme
{
    public static function esc(?string $s): string
    {
        return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }

    private static function shortName(string $name): string
    {
        $b = basename($name);
        if (preg_match('/(\d{8})(?:_\d{6})?\.(\w+)$/', $b, $m)) {
            return $m[1] . '.' . $m[2];
        }
        return $b;
    }

    public static function sizeMB(int|float $bytes): string
    {
        return number_format($bytes / 1048576, 2) . ' مگابایت';
    }

    public static function dims(?int $w, ?int $h): string
    {
        return ($w && $h) ? "{$w} * {$h}" : '—';
    }

    // ----------------------------
    // فایل
    // ----------------------------

    public static function confirm(string $name, string $size, string $format, ?string $dims = null): string
    {
        $m  = "📩 فایل دریافت شد\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        if ($dims && $dims !== '—') {
            $m .= "📐 ابعاد : " . self::esc($dims) . "\n";
        }
        $m .= "👤 وضعیت : در صف پردازش";
        return $m;
    }

    public static function confirmTooLarge(string $name, string $size, string $format, ?string $dims = null): string
    {
        $m  = "📩 فایل دریافت شد\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        if ($dims && $dims !== '—') {
            $m .= "📐 ابعاد : " . self::esc($dims) . "\n";
        }
        $m .= "🚧 حجم فایل بیش از حد مجاز است\n";
        $m .= "👤 وضعیت : رد شد؛ حجم از حد مجاز بیشتر است";
        return $m;
    }

    public static function downloading(string $name, string $size, string $format, ?string $dims = null): string
    {
        $m  = "⏳ در حال دانلود فایل...\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        if ($dims && $dims !== '—') {
            $m .= "📐 ابعاد : " . self::esc($dims) . "\n";
        }
        $m .= "👤 وضعیت : در حال دریافت از سرور تلگرام";
        return $m;
    }

    public static function forwardingQueued(string $name, string $size, string $format, ?string $dims = null): string
    {
        $m  = "📤 فایل به صف پردازش منتقل شد\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        if ($dims && $dims !== '—') {
            $m .= "📐 ابعاد : " . self::esc($dims) . "\n";
        }
        $m .= "👤 وضعیت : در صف پردازش";
        return $m;
    }

    public static function canceled(string $name): string
    {
        return "❌ عملیات لغو شد\n"
             . "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n"
             . "👤 وضعیت : لغو توسط کاربر";
    }

    public static function downloadDone(
        string $name,
        string $size,
        string $format,
        ?string $dims,
        ?string $dur,
        string $url
    ): string {
        $m  = "🎉 دانلود تکمیل شد!\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        if ($dims && $dims !== '—') {
            $m .= "📐 ابعاد : " . self::esc($dims) . "\n";
        }
        // خود URL را هم چاپ می‌کنیم (برای کپی دستی)
        $m .= "🔗 " . $url;
        return $m;
    }

    public static function downloadAlreadyReceived(
        string $name,
        string $size,
        string $format,
        ?string $dims,
        string $url
    ): string {
        $m  = "🎉 قبلاً دریافت شده است😎\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        if ($dims && $dims !== '—') {
            $m .= "📐 ابعاد : " . self::esc($dims) . "\n";
        }
        $m .= "\n🔗 " . $url;
        return $m;
    }

    public static function downloadProgress(string $name, int $receivedBytes, ?int $totalBytes): string
    {
        $receivedBytes = max(0, $receivedBytes);
        $m = "⏳ دریافت فایل در حال انجام است\n";
        $m .= "🪪 نام فایل: " . self::esc(self::shortName($name)) . "\n";
        if ($totalBytes !== null && $totalBytes > 0) {
            $percent = min(99, (int)floor(($receivedBytes / $totalBytes) * 100));
            $filled = min(10, (int)floor($percent / 10));
            $m .= '📦 پیشرفت: ' . $percent . "%\n";
            $m .= str_repeat('🟦', $filled) . str_repeat('⬜', 10 - $filled) . "\n";
            $m .= '📥 ' . self::sizeMB($receivedBytes) . ' از ' . self::sizeMB($totalBytes);
        } else {
            $m .= '📥 دریافت‌شده تا این لحظه: ' . self::sizeMB($receivedBytes);
        }
        return $m;
    }

    public static function downloadQueued(string $name, int $totalBytes): string
    {
        $m = "✅ درخواست تأیید شد و در صف دریافت قرار گرفت.\n";
        $m .= "🪪 نام فایل: " . self::esc(self::shortName($name)) . "\n";
        if ($totalBytes > 0) $m .= '📦 حجم تقریبی: ' . self::sizeMB($totalBytes) . "\n";
        $m .= "👤 وضعیت: به‌ترتیب و پس از کارهای قبلی شروع می‌شود.";
        return $m;
    }

    public static function downloadRetrying(string $name, int $receivedBytes, int $retrySeconds): string
    {
        return "⚠️ دریافت موقتاً متوقف شد\n"
            . "🪪 نام فایل: " . self::esc(self::shortName($name)) . "\n"
            . '📥 دریافت‌شده: ' . self::sizeMB(max(0, $receivedBytes)) . "\n"
            . '🔁 تلاش دوباره در نوبت بعدی صف انجام می‌شود (حداقل ' . max(1, $retrySeconds) . ' ثانیه).';
    }

    public static function downloadFailed(string $name, int $receivedBytes, string $reason): string
    {
        return "❌ دریافت فایل کامل نشد\n"
            . "🪪 نام فایل: " . self::esc(self::shortName($name)) . "\n"
            . '📥 دریافت‌شده: ' . self::sizeMB(max(0, $receivedBytes)) . "\n"
            . self::esc($reason);
    }

    public static function downloadStatusKeyboard(string $jobId): array
    {
        return ['inline_keyboard' => [[
            ['text' => '🔄 بررسی وضعیت', 'callback_data' => "status:{$jobId}"],
        ]]];
    }

    public static function downloadRetryKeyboard(string $jobId): array
    {
        return ['inline_keyboard' => [[
            ['text' => '↻ تلاش دوباره', 'callback_data' => "retry:{$jobId}"],
        ]]];
    }

    public static function confirmationExpired(string $name): string
    {
        return "⏱ مهلت تأیید این درخواست به پایان رسید.\n"
            . "🪪 نام فایل: " . self::esc(self::shortName($name)) . "\n"
            . "برای دریافت، فایل یا لینک را دوباره ارسال کنید.";
    }

    public static function fileDeleted(string $name, string $size, string $format, ?string $dims = null): string
    {
        $m  = "🧹 فایل حذف شد\n";
        $m .= "🪪 نام فایل : " . self::esc(self::shortName($name)) . "\n";
        $m .= "📦 حجم فایل : " . self::esc($size) . "\n";
        $m .= "🧩 فرمت فایل : " . self::esc($format) . "\n";
        $m .= "👤 وضعیت : حذف شده توسط کاربر";
        return $m;
    }

    // ----------------------------
    // لینک‌ها (جدید)
    // ----------------------------

    /**
     * پیام وضعیت لینک برای پردازش خودکار
     * - حس "دانلود فایل جعلی" را از بین می‌برد
     */
    public static function linkConfirm(string $url): string
    {
        $m  = "🔗 لینک دریافت شد\n";
        $m .= "👤 وضعیت : صف پردازش خودکار\n\n";
        $m .= $url;
        return $m;
    }

    /**
     * پیام نهایی لینک (وقتی قرار است فقط نمایش/باز شود)
     */
    public static function linkReady(string $url): string
    {
        $m  = "✅ لینک آماده است\n";
        $m .= "👤 وضعیت : قابل باز کردن\n\n";
        $m .= $url;
        return $m;
    }

    /**
     * دکمه‌ی واقعی "باز کردن لینک" (URL button)
     */
    public static function openUrlKeyboard(string $url): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '🔗 باز کردن لینک', 'url' => $url],
            ]]
        ];
    }

    // ----------------------------
    // دسترسی/کیبوردها
    // ----------------------------

    public static function unauthorized(string $username, int|string $id): string
    {
        return "🛑 خطا\n"
             . "🪪 توضیحات: 🚫 کاربر در سیستم ثبت نشده است.\n\n"
             . "👤 @" . self::esc($username) . "\n"
             . "🆔 " . self::esc((string)$id);
    }

    public static function confirmKeyboard(string $jobId): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '✅ تایید', 'callback_data' => "accept:{$jobId}"],
                ['text' => '❌ لغو',   'callback_data' => "cancel:{$jobId}"],
            ]]
        ];
    }

    public static function expiredKeyboard(string $jobId): array
    {
        return ['inline_keyboard' => [[
            ['text' => '⏱ تأیید منقضی شده', 'callback_data' => "expired:{$jobId}"],
        ]]];
    }

    public static function deleteKeyboard(string $jobId): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '🗑 حذف', 'callback_data' => "delete:{$jobId}"],
            ]]
        ];
    }

    public static function albumSummary(int $count, int $bytesTotal): string
    {
        $m  = "📸 آلبوم جدید\n";
        $m .= "شامل {$count} فایل\n";
        $m .= "📦 حجم کل: " . self::sizeMB($bytesTotal);
        return $m;
    }

    public static function groupConfirmKeyboard(string $groupId): array
    {
        return [
            'inline_keyboard' => [[
                ['text' => '✅ تایید', 'callback_data' => "accept_group:{$groupId}"],
                ['text' => '❌ لغو',   'callback_data' => "cancel_group:{$groupId}"],
            ]]
        ];
    }

    public static function groupKeyboard(string $groupId): array
    {
        return self::groupConfirmKeyboard($groupId);
    }
}

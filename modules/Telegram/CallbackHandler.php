<?php
// modules/Telegram/CallbackHandler.php
declare(strict_types=1);

require_once __DIR__ . '/../Files/FileDownloader.php';
require_once __DIR__ . '/../Core/JsonFileStorage.php';
require_once __DIR__ . '/../Messaging/MessageTheme.php';
require_once __DIR__ . "/../Queue/InternalJobRunner.php";

final class CallbackHandler
{
    // ✅ MTProto receiver (hardcoded for now, later can be config)
    private const MT_RECEIVER_ID = 8183142533; // MyAppReceiver1

    public function __construct(
        private SettingsManager $settings,
        private Logger          $logger,
        private TmpManager      $tmp,
        private PendingQueue    $queue,
        private SafeMessenger   $messenger
    ) {}

    private function groupPath(string $groupId): string
    {
        return $this->tmp->path('queue', "group_{$groupId}.json");
    }

    /**
     * لینک‌هایی که «دانلودپذیر» نیستند (باید فقط نمایش داده شوند)
     * مثل لینک‌های تلگرام (t.me)
     */
    private function isNonDownloadableLink(string $url): bool
    {
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if ($host === '') {
            return true;
        }

        return in_array($host, [
            't.me',
            'www.t.me',
            'telegram.me',
            'www.telegram.me',
        ], true);
    }

    /**
     * امنیت: فقط http/https + بدون user/pass + طول منطقی
     */
    private function isValidHttpUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048) {
            return false;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        // جلوگیری از https://user:pass@host/...
        if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            return false;
        }

        return true;
    }

    /**
     * امنیت SSRF: جلوگیری از دانلود از IPهای داخلی/رزرو شده
     */
    private function isSafeRemoteHost(string $host): bool
    {
        $host = trim($host);
        if ($host === '') {
            return false;
        }

        $lower = strtolower($host);
        if ($lower === 'localhost' || $lower === 'localhost.localdomain') {
            return false;
        }

        // اگر خود host آی‌پی باشد
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host);
        }

        $ips = @gethostbynamel($host);
        if (!is_array($ips) || !$ips) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA);
            if (!is_array($records) || !$records) {
                return false;
            }
            $ips = [];
            foreach ($records as $r) {
                if (!empty($r['ip']))   $ips[] = (string)$r['ip'];
                if (!empty($r['ipv6'])) $ips[] = (string)$r['ipv6'];
            }
            if (!$ips) {
                return false;
            }
        }

        foreach ($ips as $ip) {
            if (!$this->isPublicIp((string)$ip)) {
                return false;
            }
        }

        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        return (bool)filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
    }

    /**
     * امنیت: نام فایل را safe کن
     */
    private function safeFilename(string $name): string
    {
        $name = trim($name);
        $name = str_replace(["\0", "\r", "\n"], '', $name);
        $name = basename($name);

        $name = preg_replace('/[^A-Za-z0-9\.\_\-\+]+/u', '_', $name) ?? 'file';

        if (strlen($name) > 180) {
            $ext  = pathinfo($name, PATHINFO_EXTENSION);
            $base = pathinfo($name, PATHINFO_FILENAME);
            $base = substr($base, 0, 160);
            $name = $ext ? ($base . '.' . $ext) : $base;
        }

        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'file_' . date('Ymd_His') . '_' . uniqid('', true);
        }

        return $name;
    }

    /**
     * نام یکتای ذخیره روی دیسک
     */
    private function makeStoredName(string $jobId, string $originalName): string
    {
        $safe = $this->safeFilename($originalName);
        return $jobId . '_' . $safe;
    }

    /**
     * پیدا کردن نام ذخیره برای حذف
     */
    private function resolveStoredNameForDelete(array $job): string
    {
        $stored = (string)($job['stored_name'] ?? '');
        if ($stored !== '') {
            return $this->safeFilename($stored);
        }

        $publicUrl = (string)($job['public_url'] ?? '');
        if ($publicUrl !== '') {
            $path = (string)(parse_url($publicUrl, PHP_URL_PATH) ?? '');
            $base = $path !== '' ? basename($path) : '';
            if ($base !== '' && $base !== '/' && $base !== '.' && $base !== '..') {
                return $this->safeFilename($base);
            }
        }

        $name = (string)($job['name'] ?? 'file');
        return $this->safeFilename($name);
    }

    /**
     * ✅ ارسال فایل بزرگ به MTProto:
     * 1) forwardMessage به MyAppReceiver1
     * 2) ارسال marker "JOB:<jobId>|NAME:<name>" به صورت reply
     * 3) ذخیره وضعیت job
     */
    private function forwardToMtproto(string $jobId, array $job, int $originChatId, int $originMid): void
    {
        $name = (string)($job['name'] ?? 'file');

        // برای forward باید message_id اصلی فایل را داشته باشیم.
        // در این Handler ما روی "پیام تایید" هستیم، نه پیام اصلی فایل.
        // پس باید در job این فیلد ذخیره شده باشد:
        $srcMid = (int)($job['src_message_id'] ?? 0); // ✅ این را باید هنگام ساخت job ست کنی

        if ($srcMid <= 0) {
            $this->logger->error('mtproto_missing_src_message_id', ['job_id' => $jobId, 'job' => $job]);
            $this->messenger->editMessageText($originChatId, $originMid, "❌ خطا: پیام اصلی فایل یافت نشد (src_message_id).");
            $this->queue->put($jobId, array_merge($job, ['status' => 'error']));
            return;
        }

        $this->logger->info('mtproto_forward_start', [
            'job_id' => $jobId,
            'to'     => self::MT_RECEIVER_ID,
            'from'   => $originChatId,
            'src_mid'=> $srcMid,
        ]);

        $fw = $this->messenger->forwardMessage(self::MT_RECEIVER_ID, $originChatId, $srcMid);
        $fwMid = (int)($fw['result']['message_id'] ?? 0);

        if ($fwMid <= 0) {
            $this->logger->error('mtproto_forward_failed', ['job_id' => $jobId, 'resp' => $fw]);
            $this->messenger->editMessageText($originChatId, $originMid, "❌ خطا در ارسال فایل به پردازشگر MTProto.");
            $this->queue->put($jobId, array_merge($job, ['status' => 'error']));
            return;
        }

        $marker = "JOB:{$jobId}|NAME:{$name}";
        $this->messenger->sendMessage(self::MT_RECEIVER_ID, $marker, [
            'reply_to_message_id' => $fwMid
        ]);

        // به کاربر: همان پیام را آپدیت کن که فایل در حال آماده‌سازی است
        $this->messenger->editMessageText(
            $originChatId,
            $originMid,
            "⏳ فایل شما بزرگ است و در حال آماده‌سازی (MTProto) می‌باشد...\n" .
            "پس از اتمام، لینک دانلود همین‌جا نمایش داده می‌شود ✅"
        );

        $this->queue->put($jobId, array_merge($job, [
            'status'             => 'mt_forwarded',
            'confirm_message_id' => $originMid,
            'mt_receiver'        => self::MT_RECEIVER_ID,
            'mt_forwarded_mid'   => $fwMid,
        ]));

        $this->logger->info('mtproto_forward_done', [
            'job_id' => $jobId,
            'fw_mid' => $fwMid,
        ]);
    }

    /**
     * نقطه ورود اصلی
     */
    public function handle(array $cb): void
    {
        try {
            $this->tmp->autoCleanup(3600);
            $this->queue->cleanOldJobs(3600);

            $cbId = (string)($cb['id'] ?? '');
            $msg  = $cb['message'] ?? null;
            $data = (string)($cb['data'] ?? '');

            if (!$msg || $data === '') {
                return;
            }

            $chatId = (int)($msg['chat']['id'] ?? 0);
            $mid    = (int)($msg['message_id'] ?? 0);

            [$cmd, $arg] = array_pad(explode(':', $data, 2), 2, '');

            // آلبوم
            if ($cmd === 'accept_group') {
                $this->handleGroupAcceptAll($cbId, $chatId, $mid, $arg);
                return;
            }
            if ($cmd === 'cancel_group') {
                $this->handleGroupCancel($cbId, $chatId, $mid, $arg);
                return;
            }
            if ($cmd === 'single_group') {
                $this->messenger->answerCallbackQuery($cbId, 'انتخاب تکی برای آلبوم فعلاً فعال نیست');
                return;
            }

            if (!in_array($cmd, ['accept', 'cancel', 'delete'], true)) {
                // برای جلوگیری از timeout
                if ($cbId !== '') $this->messenger->answerCallbackQuery($cbId, '');
                return;
            }

            $jobId = $arg;
            if ($jobId === '') {
                $this->messenger->answerCallbackQuery($cbId, 'شناسه نامعتبر است');
                return;
            }

            $job = $this->queue->get($jobId);
            if (!$job) {
                $this->messenger->answerCallbackQuery($cbId, 'این عملیات منقضی شده است');
                $this->messenger->editMessageText($chatId, $mid, "⏱ مهلت این عملیات به پایان رسیده است.\nلطفاً دوباره تلاش کنید.");
                return;
            }

            // cancel
            if ($cmd === 'cancel') {
                $this->logger->info('job_canceled_before_download', [
                    'job_id'  => $jobId,
                    'chat_id' => $chatId,
                    'name'    => (string)($job['name'] ?? ''),
                ]);

                $this->messenger->answerCallbackQuery($cbId, 'لغو شد');
                $this->messenger->editMessageText($chatId, $mid, MessageTheme::canceled((string)($job['name'] ?? 'فایل')));
                $this->queue->del($jobId);
                return;
            }

            // delete
            if ($cmd === 'delete') {
                $this->logger->info('job_file_deleted_by_user', [
                    'job_id'  => $jobId,
                    'chat_id' => $chatId,
                    'name'    => (string)($job['name'] ?? ''),
                ]);

                $this->messenger->answerCallbackQuery($cbId, 'حذف شد');

                if (!empty($job['url']) && $this->isNonDownloadableLink((string)$job['url'])) {
                    $this->messenger->editMessageText($chatId, $mid, "🗑 لینک حذف شد.");
                    $this->queue->del($jobId);
                    return;
                }

                $stored   = $this->resolveStoredNameForDelete($job);
                $filePath = $this->tmp->path('downloads', $stored);

                $existsBefore = is_file($filePath);
                $unlinkOk     = false;

                if ($existsBefore) {
                    $unlinkOk = @unlink($filePath);
                }

                $this->logger->info('delete_result', [
                    'job_id'        => $jobId,
                    'stored'        => $stored,
                    'path'          => $filePath,
                    'exists_before' => $existsBefore,
                    'unlink_ok'     => $unlinkOk,
                    'exists_after'  => is_file($filePath),
                ]);

                $txt = MessageTheme::fileDeleted(
                    (string)($job['name'] ?? $stored),
                    MessageTheme::sizeMB((int)($job['size'] ?? 0)),
                    (string)($job['mime'] ?? 'application/octet-stream'),
                    $job['dims'] ?? null
                );

                $this->messenger->editMessageText($chatId, $mid, $txt);
                $this->queue->del($jobId);
                return;
            }

            // accept
            $this->logger->info('job_accepted', [
                'job_id'   => $jobId,
                'chat_id'  => $chatId,
                'name'     => (string)($job['name'] ?? ''),
                'has_url'  => !empty($job['url']),
                'has_file' => !empty($job['file_id']),
            ]);

            $this->messenger->answerCallbackQuery($cbId, 'تأیید شد');
            $this->queue->put($jobId, array_merge($job, [
                'status'             => 'accepted',
                'confirm_message_id' => $mid,
            ]));

            $limitTl = ((int)$this->settings->get('log.size_file_tl', 20)) * 1024 * 1024;
            $limitPr = ((int)$this->settings->get('log.size_file_pr', 200)) * 1024 * 1024;
            $size    = (int)($job['size'] ?? 0);

            if ($size > $limitPr) {
                $this->logger->warning('job_over_pr_limit_on_callback', [
                    'job_id' => $jobId,
                    'size'   => $size,
                    'limit'  => $limitPr,
                ]);

                $txt = "❌ حجم این فایل از حد مجاز بزرگ‌تر است.\n" .
                    "حداکثر حجم مجاز: " . (int)$this->settings->get('log.size_file_pr', 200) . " مگابایت";
                $this->messenger->editMessageText($chatId, $mid, $txt);
                $this->queue->del($jobId);
                return;
            }

            if (!empty($job['url'])) {
                $this->handleHttpLinkAccept($jobId, $job, $chatId, $mid, $limitPr);
                return;
            }

            if (!empty($job['file_id'])) {
                // ✅ اگر بزرگتر از TL بود => MTProto
                if ($size > $limitTl) {
                    $this->forwardToMtproto($jobId, $job, $chatId, $mid);
                    return;
                }

                $this->handleTelegramFileAccept($jobId, $job, $chatId, $mid, $limitTl, $limitPr);
                return;
            }

            $this->logger->error('job_without_url_or_file_id', [
                'job_id' => $jobId,
                'job'    => $job,
            ]);

            $this->messenger->editMessageText($chatId, $mid, "❌ خطا در اطلاعات فایل.\nلطفاً دوباره ارسال کنید.");
            $this->queue->put($jobId, array_merge($job, ['status' => 'error']));

        } catch (\Throwable $e) {
            $this->logger->error('callbackhandler_top_error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            // ✅ Internal runner: هر وبهوک = یک قدم جلو
            try {
                $runner = new InternalJobRunner(
                    $this->settings,
                    $this->logger,
                    $this->tmp,
                    $this->queue,
                    $this->messenger
                );
                $runner->tick(8);
            } catch (\Throwable $e2) {
                $this->logger->warning('internal_runner_failed', [
                    'error' => $e2->getMessage(),
                ]);
            }
        }
    }
}

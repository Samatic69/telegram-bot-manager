<?php
// modules/Telegram/FileHandler.php
declare(strict_types=1);

require_once __DIR__ . '/../Files/FileDownloader.php';
require_once __DIR__ . '/../Files/DownloadLink.php';
require_once __DIR__ . '/../Files/RemoteUrlGuard.php';
require_once __DIR__ . '/../Core/JsonFileStorage.php';
require_once __DIR__ . '/../Messaging/MessageTheme.php';

final class TelegramFileHandler
{
    private JsonFileStorage $groupStorage;

    public function __construct(
        private SettingsManager $settings,
        private SafeMessenger   $messenger,
        private Logger          $logger,
        private FolderManager   $folders,
        private TmpManager      $tmp,
        private UserModule      $users,
        private PendingQueue    $queue,
        private WorkQueue       $workQueue
    ) {
        $this->groupStorage = new JsonFileStorage($this->logger);
    }

    public function maintenance(): void
    {
        $this->tmp->autoCleanup(172800);
        $this->queue->cleanOldJobs(30 * 86400);
    }

    public function run(?array $update = null): void
    {
        $update = $update ?? json_decode(file_get_contents('php://input') ?: '{}', true);
        if (!is_array($update)) {
            return;
        }

        $this->maintenance();

        $msg = $update['message'] ?? null;
        if (!is_array($msg)) {
            return;
        }

        $from  = $msg['from'] ?? [];
        $uid   = (int)($from['id'] ?? 0);
        $uname = (string)($from['username'] ?? '');

        if ($uid <= 0) {
            $this->logger->warning('no_user_id_in_update', ['update' => $update]);
            return;
        }

        // کنترل دسترسی
        if (!$this->users->isAllowed($uid, $uname)) {
            $txt = MessageTheme::unauthorized($uname, (string)$uid);
            $this->messenger->sendMessage($uid, $txt);
            $this->logger->info('unauthorized_user_blocked', ['uid' => $uid, 'uname' => $uname]);
            return;
        }

        // لینک‌ها (متن یا کپشن)
        $text = (string)($msg['text'] ?? $msg['caption'] ?? '');
        $urls = $this->extractUrlsFromText($text);


        // مدیای تکی
        $info = $this->extractFileInfo($msg);
        if ($info) {
            $this->handleSingleMedia($msg, $uid, $info);

            // اگر کپشن/متن لینک داشت → جداگانه صف‌بندی کن
            if ($urls) {
                $this->queueLinksForUser($msg, $uid, $urls);
            }
            return;
        }

        // فقط متن با لینک
        if ($urls) {
            $this->queueLinksForUser($msg, $uid, $urls);
            return;
        }

        $this->messenger->sendMessage($uid, "❌ نوع این پیام قابل پردازش نیست.");
    }

    /**
     * استخراج همه URLها از متن (unique + تمیز کردن کاراکترهای انتهایی)
     */
    private function extractUrlsFromText(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        if (!preg_match_all('~https?://[^\s<>()]+~u', $text, $m)) {
            return [];
        }

        $urls = [];
        foreach ($m[0] as $u) {
            $u = trim((string)$u);
            $u = rtrim($u, " \t\n\r\0\x0B.,;:!?)\"]}");
            if ($u !== '') {
                $urls[] = $u;
            }
        }

        // unique + حفظ ترتیب
        $seen = [];
        $out  = [];
        foreach ($urls as $u) {
            if (!isset($seen[$u])) {
                $seen[$u] = true;
                $out[]    = $u;
            }
        }
        return $out;
    }

    /** Read useful remote metadata with a bounded, body-free HEAD/Range probe. */
    private function getLinkInfo(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $path = (string)($parts['path'] ?? '');
        $name = basename($path);
        if ($name === '' || $name === '/' || $name === '.') $name = 'link_' . date('Ymd_His') . '.bin';
        $name = DownloadLink::safeDisplayName($name);

        $probe = (new FileDownloader($this->logger, (string)$this->settings->get('telegram.API_KEY', '')))->probeUrl($url);
        if (empty($probe['safe'])) return null;
        $httpStatus = (int)($probe['http'] ?? 0);
        // A safe origin may reject HEAD/Range while still supporting a normal
        // GET. Do not reject it at preflight; let the user confirm and let the
        // actual streamed GET decide. Redirects remain forbidden because the
        // downloader intentionally does not follow them.
        if ($httpStatus >= 300 && $httpStatus < 400) return null;
        $metadataAvailable = $httpStatus >= 200 && $httpStatus < 300;
        if ($metadataAvailable && !empty($probe['name'])) $name = (string)$probe['name'];
        $size = $metadataAvailable ? max(0, (int)($probe['size'] ?? 0)) : 0;
        $mime = $metadataAvailable ? (string)($probe['mime'] ?? 'application/octet-stream') : 'application/octet-stream';
        $this->logger->info('link_metadata_probe', [
            'url' => $this->safeUrlForLog($url),
            'http' => (int)($probe['http'] ?? 0),
            'size' => $size,
            'size_known' => $size > 0,
            'mime' => $mime,
        ]);
        return ['name'=>$name, 'size'=>$size, 'mime'=>$mime, 'url'=>$url, 'dims'=>null, 'resume_validator'=>$probe['resume_validator'] ?? null];
    }

    private function safeUrlForLog(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p)) return '[invalid-url]';
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . ($p['path'] ?? '') . (isset($p['query']) ? '?[redacted]' : '');
    }

    /** Persist an authorized item in both the MTProto state store and the FIFO dispatcher. */
    private function enqueueAutomatically(string $jobId, array $job): bool
    {
        $job['status'] = 'queued';
        try {
            $this->queue->put($jobId, $job);
            $this->workQueue->addItems([$jobId => $job]);
            return true;
        } catch (Throwable $e) {
            $this->logger->error('automatic_queue_insert_failed', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            $this->messenger->sendMessage((int)($job['user'] ?? 0), '❌ فایل دریافت شد اما ثبت آن در صف ناموفق بود. لطفاً چند لحظه بعد دوباره ارسال کنید.');
            return false;
        }
    }

    /** Each direct URL gets a metadata preview and awaits the user's confirmation. */
    private function queueLinksForUser(array $msg, int $uid, array $urls): void
    {
        $myHost = $_SERVER['HTTP_HOST'] ?? '';
        foreach ($urls as $url) {
            $domain = parse_url($url, PHP_URL_HOST);
            if ($domain && $myHost && strcasecmp($domain, $myHost) === 0) {
                $this->messenger->sendMessage(
                    $uid,
                    "ℹ️ این لینک توسط ربات ساخته شده و نیازی به ارسال مجدد آن نیست."
                );
                continue;
            }
            $this->queueSingleLink($msg, $uid, $url);
        }
    }

    /**
     * صف‌بندی خودکار یک لینک برای کاربر فعال
     */
    private function queueSingleLink(array $msg, int $uid, string $url): void
    {
        $hasFile = fn(string $name): bool => $name !== '' && is_file($this->tmp->path('downloads', $name));
        $sourceKey = DownloadLink::sourceFingerprint($uid, $url);
        $duplicate = $this->queue->findOrRegisterLink($uid, $sourceKey, $url, '', null, $hasFile);
        if ($duplicate !== null) {
            $this->respondToDuplicate($uid, $duplicate);
            return;
        }
        foreach ($this->workQueue->recent() as $legacy) {
            $payload = $legacy['payload'] ?? [];
            if (!is_array($payload) || (int)($payload['user'] ?? 0) !== $uid || empty($payload['url'])) continue;
            try {
                if (!hash_equals($sourceKey, DownloadLink::sourceFingerprint($uid, (string)$payload['url']))) continue;
            } catch (Throwable) {
                continue;
            }
            $legacyId = (string)($legacy['id'] ?? '');
            $oldJob = $this->queue->get($legacyId);
            if ($legacyId === '' || !is_array($oldJob)) continue;
            $this->queue->update($legacyId, static function (array $job) use ($sourceKey): array {
                $job['source_type'] = 'http';
                $job['source_key'] = $sourceKey;
                $job['source_key_version'] = 1;
                return $job;
            });
            $oldJob['_id'] = $legacyId;
            $this->respondToDuplicate($uid, $oldJob);
            return;
        }
        $info = $this->getLinkInfo($url);
        if (!$info) {
            $this->messenger->sendMessage($uid, "❌ لینک قابل بررسی نیست.\nلطفاً نشانی مستقیم و عمومی فایل را دوباره ارسال کنید.");
            return;
        }

        $name = (string)$info['name'];
        $size = (int)($info['size'] ?? 0);
        $mime = (string)($info['mime'] ?? 'application/octet-stream');

        $limitPr = ((int)$this->settings->get('log.size_file_pr', 200)) * 1024 * 1024;
        if ($size > 0 && $size > $limitPr) {
            $this->messenger->sendMessage(
                $uid,
                "❌ حجم این لینک از حد مجاز بزرگ‌تر است.\n" .
                "حجم تقریبی: " . MessageTheme::sizeMB($size)
            );
            $this->logger->warning('link_over_pr_limit', [
                'url'   => $url,
                'size'  => $size,
                'limit' => $limitPr,
            ]);
            return;
        }

        $srcMid = (int)($msg['message_id'] ?? 0);
        $jobId  = md5("link|{$uid}|{$url}|" . ($srcMid ?: uniqid('', true)));

        $sizeLabel = $size > 0 ? MessageTheme::sizeMB($size) : 'نامشخص';
        $text = "📥 لینک دریافت شد. برای شروع پردازش تأیید کنید.\n" .
            "🪪 نام فایل: " . MessageTheme::esc($name) . "\n" .
            "📦 حجم: " . MessageTheme::esc($sizeLabel) . "\n" .
            "🧩 نوع: " . MessageTheme::esc($mime);

        $jobData = [
            'source_type'        => 'http',
            'source_key'         => $sourceKey,
            'source_key_version' => 1,
            'status'             => 'pending_confirm',
            'name'               => $name,
            'size'               => $size,
            'mime'               => $mime,
            'user'               => $uid,
            'dims'               => null,

            'src_chat_id'        => $uid,
            'src_message_id'     => $srcMid,
            'confirm_message_id' => 0,

            'url'                => $url,
            'resume_validator'   => $info['resume_validator'] ?? null,
            'ts'                 => date('Y-m-d H:i:s'),
            'confirm_expires_at' => time() + max(1, (int)$this->settings->get('log.ttl_forwarding', 1440)) * 60,
        ];
        $duplicate = $this->queue->findOrRegisterLink($uid, $sourceKey, $url, $jobId, $jobData, $hasFile);
        if ($duplicate !== null) {
            $this->respondToDuplicate($uid, $duplicate);
            return;
        }
        $sent = $this->messenger->sendMessage($uid, $text, [
            'reply_markup'=>MessageTheme::confirmKeyboard($jobId),
            'disable_web_page_preview'=>true,
        ]);
        $confirmMid = (int)($sent['result']['message_id'] ?? 0);
        if (empty($sent['ok']) || $confirmMid <= 0) {
            $this->queue->del($jobId);
            $this->logger->error('link_confirmation_message_failed', ['job_id'=>$jobId, 'user_id'=>$uid]);
            return;
        }
        $this->queue->update($jobId, static function (array $job) use ($confirmMid): array {
            $job['confirm_message_id'] = $confirmMid;
            return $job;
        });

        $this->logger->info('link_awaiting_confirmation', [
            'job'          => $jobId,
            'url'          => $this->safeUrlForLog($url),
            'size'         => $size,
            'src_mid'      => $srcMid,
            'confirm_mid'  => $confirmMid,
        ]);
    }

    /**
     * آلبوم
     */
    private function handleMediaGroup(array $msg, int $uid, array $urls): void
    {
        $groupId = (string)$msg['media_group_id'];

        $info = $this->extractFileInfo($msg);
        if (!$info) {
            $this->logger->warning('no file info for media_group', ['msg' => $msg]);
            return;
        }

        $sourceMid = (int)($msg['message_id'] ?? 0);
        $this->queueGroupFile($groupId, $info, $uid, $urls, $sourceMid);
    }

    /**
     * هندل مدیای تکی (فقط فایل)
     */
    private function handleSingleMedia(array $msg, int $uid, array $info): void
    {
        $name   = (string)$info['name'];
        $size   = (int)$info['size'];
        $mime   = (string)$info['mime'];
        $dims   = $info['dims'] ?? null;
        $fileId = (string)$info['file_id'];
        $uniqueId = (string)($info['file_unique_id'] ?? '');

        $limitPr = ((int)$this->settings->get('log.size_file_pr', 200)) * 1024 * 1024;
        if ($size > $limitPr) {
            $this->messenger->sendMessage(
                $uid,
                "❌ حجم این فایل از حد مجاز بزرگ‌تر است.\n" .
                "حجم: " . MessageTheme::sizeMB($size)
            );
            $this->logger->warning('telegram_file_over_pr_limit', [
                'name'  => $name,
                'size'  => $size,
                'limit' => $limitPr,
            ]);
            return;
        }

        $srcMid = (int)($msg['message_id'] ?? 0);
        if ($uniqueId !== '') {
            $duplicate = $this->queue->findTelegramDuplicate($uid, $uniqueId);
            if ($duplicate !== null) {
                $stored = (string)($duplicate['stored_name'] ?? '');
                $completedFileExists = ($duplicate['status'] ?? '') === 'done'
                    && $stored !== ''
                    && is_file($this->tmp->path('downloads', $stored));
                $status = (string)($duplicate['status'] ?? '');
                $dispatch = $status === 'pending_confirm' ? $this->workQueue->getJob((string)$duplicate['_id']) : null;
                if ($status === 'pending_confirm') {
                    if ($dispatch !== null && in_array($dispatch['state'], ['waiting', 'running', 'retry_wait'], true)) {
                        $this->messenger->sendMessage($uid,'⏳ این فایل در صف یا در حال دانلود است.');
                        return;
                    }
                    if ($dispatch === null && (int)($duplicate['confirm_message_id'] ?? 0) > 0
                        && (int)($duplicate['confirm_expires_at'] ?? 0) > time()) {
                        $this->messenger->sendMessage($uid,'این فایل منتظر تأیید است. روی پیام قبلی تأیید را بزنید.', ['reply_parameters'=>json_encode(['message_id'=>(int)$duplicate['confirm_message_id'],'allow_sending_without_reply'=>true])]);
                        return;
                    }
                } elseif ($status !== 'done' || $completedFileExists) {
                    $this->respondToDuplicate($uid, $duplicate);
                    return;
                }
                $this->logger->info('duplicate_file_can_be_resubmitted', ['job_id'=>(string)($duplicate['_id'] ?? '')]);
            }
        }
        $jobId  = md5("tg|{$uid}|{$fileId}|" . ($srcMid ?: uniqid('', true)));

        $textPreview = "📥 فایل دریافت شد. برای شروع دانلود، تأیید کنید.\n" .
            "🪪 نام فایل: " . MessageTheme::esc($name) . "\n" .
            "📦 حجم: " . MessageTheme::esc(MessageTheme::sizeMB($size)) . "\n" .
            "🧩 نوع: " . MessageTheme::esc($mime) .
            ($dims ? "\n📐 ابعاد: " . MessageTheme::esc((string)$dims) : '');


        $jobData = [
            'status'             => 'pending_confirm',
            'name'               => $name,
            'size'               => $size,
            'mime'               => $mime,
            'user'               => $uid,
            'dims'               => $dims,

            'src_chat_id'        => $uid,
            'src_message_id'     => $srcMid,
            'confirm_message_id' => 0,

            'file_id'            => $fileId,
            'file_unique_id'     => $uniqueId,
            'ts'                 => date('Y-m-d H:i:s'),
            'confirm_expires_at' => time() + max(1, (int)$this->settings->get('log.ttl_forwarding', 1440)) * 60,
        ];
        $this->queue->put($jobId, $jobData);
        $sent = $this->messenger->sendMessage($uid, $textPreview, ['reply_markup' => MessageTheme::confirmKeyboard($jobId)]);
        $confirmMid = (int)($sent['result']['message_id'] ?? 0);

        if (empty($sent['ok']) || $confirmMid <= 0) {
            $this->queue->del($jobId);
            $this->messenger->sendMessage($uid,'خطا در نمایش مشخصات فایل. دوباره ارسال کنید.');
            $this->logger->error('file_confirmation_message_failed', ['job_id' => $jobId]);
            return;
        }
        $this->queue->update($jobId, static function (array $job) use ($confirmMid): array {
            $job['confirm_message_id'] = $confirmMid;
            return $job;
        });

        $this->logger->info('file_awaiting_confirmation', [
            'saved_name'   => $name,
            'job'          => $jobId,
            'size'         => $size,
            'src_mid'      => $srcMid,
            'confirm_mid'  => $confirmMid,
        ]);
    }

    private function respondToDuplicate(int $userId, array $job): void
    {
        $status = (string)($job['status'] ?? '');
        if ($status === 'done') {
            $stored = (string)($job['stored_name'] ?? '');
            if ($stored !== '' && is_file($this->tmp->path('downloads', $stored))) {
                $url = DownloadLink::url($this->tmp->web(), $stored, (string)($job['name'] ?? $stored));
                $text = MessageTheme::downloadAlreadyReceived(
                    (string)($job['name'] ?? $stored),
                    MessageTheme::sizeMB((int)($job['size'] ?? 0)),
                    (string)($job['mime'] ?? 'application/octet-stream'),
                    isset($job['dims']) ? (string)$job['dims'] : null,
                    $url
                );
                $this->messenger->sendMessage($userId, $text);
                return;
            }
        }
        $dispatch = $this->workQueue->getJob((string)($job['_id'] ?? ''));
        $state = (string)($dispatch['state'] ?? '');
        if ($state === 'delivered' && isset($dispatch['payload']['url'])) {
            $job['status'] = 'done';
            $job['stored_name'] = $job['stored_name'] ?? '';
            if ($job['stored_name'] === '' && !empty($dispatch['payload']['stored_name'])) $job['stored_name'] = $dispatch['payload']['stored_name'];
        }
        $this->messenger->sendMessage($userId, "این درخواست قبلاً ثبت شده است. وضعیت درخواست قبلی: " . ($state !== '' ? $state : $status) . "");
    }

    /**
     * استخراج اطلاعات مدیا از پیام تلگرام (نام یکتا)
     */
    private function extractFileInfo(array $msg): ?array
    {
        $name   = null;
        $size   = 0;
        $mime   = null;
        $fileId = null;
        $fileUniqueId = null;
        $dims   = null;

        $makeUniqueName = function (string $prefix, string $ext): string {
            $timestamp = date('Ymd_His');
            $unique    = str_replace('.', '', uniqid('', true));
            return "{$prefix}_{$timestamp}_{$unique}.{$ext}";
        };

        if (isset($msg['document'])) {
            $f      = $msg['document'];
            $name   = $f['file_name'] ?? $makeUniqueName('file', 'bin');
            $size   = (int)($f['file_size'] ?? 0);
            $mime   = $f['mime_type'] ?? 'application/octet-stream';
            $fileId = $f['file_id'] ?? null;
            $fileUniqueId = $f['file_unique_id'] ?? null;

        } elseif (isset($msg['photo'])) {
            $arr = $msg['photo'];
            $f   = end($arr);

            $name   = $makeUniqueName('photo', 'jpg');
            $size   = (int)($f['file_size'] ?? 0);
            $mime   = 'image/jpeg';
            $fileId = $f['file_id'] ?? null;
            $fileUniqueId = $f['file_unique_id'] ?? null;

            if (($f['width'] ?? null) && ($f['height'] ?? null)) {
                $dims = $f['width'] . 'x' . $f['height'];
            }

        } elseif (isset($msg['video'])) {
            $f      = $msg['video'];
            $name   = $f['file_name'] ?? $makeUniqueName('video', 'mp4');
            $size   = (int)($f['file_size'] ?? 0);
            $mime   = $f['mime_type'] ?? 'video/mp4';
            $fileId = $f['file_id'] ?? null;
            $fileUniqueId = $f['file_unique_id'] ?? null;

        } elseif (isset($msg['audio'])) {
            $f      = $msg['audio'];
            $name   = $f['file_name'] ?? $makeUniqueName('audio', 'mp3');
            $size   = (int)($f['file_size'] ?? 0);
            $mime   = $f['mime_type'] ?? 'audio/mpeg';
            $fileId = $f['file_id'] ?? null;
            $fileUniqueId = $f['file_unique_id'] ?? null;

        } elseif (isset($msg['voice'])) {
            $f      = $msg['voice'];
            $name   = $makeUniqueName('voice', 'ogg');
            $size   = (int)($f['file_size'] ?? 0);
            $mime   = $f['mime_type'] ?? 'audio/ogg';
            $fileId = $f['file_id'] ?? null;
            $fileUniqueId = $f['file_unique_id'] ?? null;

        } else {
            return null;
        }

        if (!$fileId) {
            $this->logger->warning('no file_id in message', ['msg' => $msg]);
            return null;
        }

        return [
            'file_id' => (string)$fileId,
            'file_unique_id' => (string)$fileUniqueId,
            'name'    => (string)$name,
            'size'    => $size,
            'mime'    => (string)$mime,
            'dims'    => $dims,
        ];
    }

    private function groupPath(string $groupId): string
    {
        return $this->tmp->path('queue', "group_{$groupId}.json");
    }

    /**
     * آلبوم: صف‌بندی فایل + تضمین نام یکتا + ذخیره لینک‌ها (unique)
     * لینک‌های آلبوم فقط یک‌بار و روی summary_mid صف‌بندی می‌شوند.
     */
    private function queueGroupFile(string $groupId, array $file, int $uid, array $urls, int $sourceMid): void
    {
        $path = $this->groupPath($groupId);

        $data = $this->groupStorage->load($path);
        if (!is_array($data)) {
            $data = [
                'user'         => $uid,
                'files'        => [],
                'summary_mid'  => 0,
                'links'        => [],
                'links_queued' => false,
                'source_mid'   => $sourceMid,
            ];
        }

        $data['user'] = (int)($data['user'] ?? $uid);

        if (!isset($data['files']) || !is_array($data['files'])) {
            $data['files'] = [];
        }
        if (!isset($data['links']) || !is_array($data['links'])) {
            $data['links'] = [];
        }
        if (!isset($data['links_queued'])) {
            $data['links_queued'] = false;
        }
        if (empty($data['source_mid'])) {
            $data['source_mid'] = $sourceMid;
        }

        // یکتا کردن name داخل همین آلبوم
        $existingNames = [];
        foreach ($data['files'] as $c) {
            if (isset($c['name'])) {
                $existingNames[] = (string)$c['name'];
            }
        }

        $name = (string)($file['name'] ?? ('file_' . date('Ymd_His')));
        if (in_array($name, $existingNames, true)) {
            $base = pathinfo($name, PATHINFO_FILENAME);
            $ext  = pathinfo($name, PATHINFO_EXTENSION);
            $i    = 1;

            do {
                $newName = $base . '_' . $i . ($ext ? '.' . $ext : '');
                $i++;
            } while (in_array($newName, $existingNames, true));

            $file['name'] = $newName;
        }

        // ✅ برای هر آیتم آلبوم هم src_message_id را نگه دار
        $data['files'][] = $file + [
            'user'           => $uid,
            'src_chat_id'    => $uid,
            'src_message_id' => $sourceMid,
        ];

        // ذخیره لینک‌ها (unique) فقط داخل state آلبوم
        if ($urls) {
            $seen = [];
            foreach ($data['links'] as $u) {
                $seen[(string)$u] = true;
            }
            foreach ($urls as $u) {
                if (!isset($seen[$u])) {
                    $seen[$u]       = true;
                    $data['links'][] = $u;
                }
            }
        }

        // آپدیت summary
        $count     = count($data['files']);
        $totalSize = 0;
        foreach ($data['files'] as $c) {
            $totalSize += (int)($c['size'] ?? 0);
        }

        $text = MessageTheme::albumSummary($count, $totalSize);

        $text .= "\n\n✅ فایل‌های این آلبوم بدون نیاز به تأیید جداگانه، به‌ترتیب پردازش می‌شوند.";
        if (empty($data['summary_mid'])) {
            $sent = $this->messenger->sendMessage(
                $uid,
                $text,
                []
            );
            $data['summary_mid'] = (int)($sent['result']['message_id'] ?? 0);
        } else {
            $this->messenger->editMessageText(
                $uid,
                (int)$data['summary_mid'],
                $text,
                []
            );
        }

        // ✅ لینک‌های آلبوم فقط یک‌بار صف‌بندی شوند (روی پیام summary)
        if (!$data['links_queued'] && !empty($data['links']) && !empty($data['summary_mid'])) {
            $this->queueLinksForUser(['message_id' => (int)$data['summary_mid']], $uid, (array)$data['links']);
            $data['links_queued'] = true;
        }

        $this->groupStorage->save($path, $data);
        $jobId = md5('album|' . $uid . '|' . $groupId . '|' . $sourceMid);
        $jobData = array_merge($file, [
            'status' => 'queued',
            'user' => $uid,
            'src_chat_id' => $uid,
            'src_message_id' => $sourceMid,
            'confirm_message_id' => 0,
            'group' => $groupId,
            'ts' => date('Y-m-d H:i:s'),
        ]);
        $this->enqueueAutomatically($jobId, $jobData);

        $this->logger->info('group_file_auto_queued', [
            'group' => $groupId,
            'count' => $count,
        ]);
    }
}

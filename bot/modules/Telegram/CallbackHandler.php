<?php
// modules/Telegram/CallbackHandler.php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/FileLifecycle.php';

require_once __DIR__ . '/../Files/FileDownloader.php';
require_once __DIR__ . '/../Files/DownloadLink.php';
require_once __DIR__ . '/../Files/RemoteUrlGuard.php';
require_once __DIR__ . '/../Core/JsonFileStorage.php';
require_once __DIR__ . '/../Messaging/MessageTheme.php';
require_once __DIR__ . "/../Queue/InternalJobRunner.php";
require_once __DIR__ . '/../../app/WorkQueue.php';

final class CallbackHandler
{
    public function __construct(
        private SettingsManager $settings,
        private Logger          $logger,
        private TmpManager      $tmp,
        private PendingQueue    $queue,
        private SafeMessenger   $messenger,
        private UserModule     $users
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
        return DownloadLink::storedName($safe);
    }

    private function bestEffortProgress(int $chatId, int $mid, string $text, array $replyMarkup = []): void
    {
        if ($mid <= 0) return;
        try {
            $this->messenger->editProgressMessage($chatId, $mid, $text, $replyMarkup);
        } catch (\Throwable $e) {
            $this->logger->warning('progress_message_edit_exception', ['chat_id'=>$chatId, 'message_id'=>$mid, 'error'=>$e->getMessage()]);
        }
    }

    private function progressReporter(array &$job, int $chatId, int $mid, string $name, int $totalBytes, string $jobId, callable $checkpoint): callable
    {
        $lastUiUpdate = 0.0;
        $lastText = null;
        return function (int $bytes, int $elapsedMs, ?int $responseTotal = null) use (&$job, $chatId, $mid, $name, $totalBytes, $jobId, $checkpoint, &$lastUiUpdate, &$lastText): void {
            $total = $responseTotal ?? ($totalBytes > 0 ? $totalBytes : null);
            $job['download_progress'] = ['bytes' => $bytes, 'total_bytes' => $total, 'elapsed_ms' => $elapsedMs, 'recorded_at' => time()];
            if (!empty($job['url'])) $job['committed_bytes'] = $bytes;
            $checkpoint($job);
            $now = microtime(true);
            if ($now - $lastUiUpdate < 5.0) return;
            $text = MessageTheme::downloadProgress($name, $bytes, $total);
            if ($text === $lastText) return;
            $lastUiUpdate = $now;
            $lastText = $text;
            $this->bestEffortProgress($chatId, $mid, $text, MessageTheme::downloadStatusKeyboard($jobId));
        };
    }

    public function showRetryScheduled(array $job, int $retrySeconds): void
    {
        $this->bestEffortProgress(
            (int)($job['user'] ?? 0),
            (int)($job['confirm_message_id'] ?? 0),
            MessageTheme::downloadRetrying((string)($job['name'] ?? 'فایل'), (int)($job['download_progress']['bytes'] ?? 0), $retrySeconds),
            MessageTheme::downloadStatusKeyboard((string)($job['_job_id'] ?? ''))
        );
    }

    public function showQueued(array $job): void
    {
        $id = (string)($job['_job_id'] ?? '');
        if ($id === '') return;
        $this->bestEffortProgress(
            (int)($job['user'] ?? 0),
            (int)($job['confirm_message_id'] ?? 0),
            MessageTheme::downloadQueued((string)($job['name'] ?? 'فایل'), (int)($job['size'] ?? 0)),
            MessageTheme::downloadStatusKeyboard($id)
        );
    }

    public function showFailed(array $job, string $reason): void
    {
        $this->bestEffortProgress(
            (int)($job['user'] ?? 0),
            (int)($job['confirm_message_id'] ?? 0),
            MessageTheme::downloadFailed((string)($job['name'] ?? 'فایل'), (int)($job['download_progress']['bytes'] ?? 0), $reason),
            MessageTheme::downloadRetryKeyboard((string)($job['_job_id'] ?? ''))
        );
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

    private function handleHttpLinkAccept(string $jobId, array $job, int $chatId, int $mid, int $limitBytes): void
    {
        $url = (string)($job['url'] ?? '');
        if (!$this->isValidHttpUrl($url)) {
            $this->messenger->editMessageText($chatId, $mid, '❌ لینک معتبر نیست یا قابل دریافت امن نیست.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
            return;
        }

        if ($this->isNonDownloadableLink($url)) {
            $this->messenger->editMessageText($chatId, $mid, MessageTheme::linkReady($url), [
                'reply_markup' => MessageTheme::openUrlKeyboard($url),
            ]);
            $this->queue->del($jobId);
            return;
        }

        $resolve = RemoteUrlGuard::curlResolve($url);
        if ($resolve === null) {
            $this->messenger->editMessageText($chatId, $mid, '❌ مقصد این لینک عمومی یا قابل اعتماد نیست.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
            return;
        }

        $name = (string)($job['name'] ?? 'فایل');
        $totalBytes = (int)($job['size'] ?? 0);
        $storedName = $this->makeStoredName($jobId, (string)($job['name'] ?? 'file'));
        $path = $this->tmp->path('downloads', $storedName);
        $downloader = new FileDownloader($this->logger, (string)$this->settings->get('telegram.API_KEY', ''));

        $progress = $this->progressReporter($job, $chatId, $mid, $name, $totalBytes, $jobId, function (array $updated) use ($jobId): void { $this->queue->put($jobId, $updated); });
        $progress(is_file($path) && !empty($job['resume_validator']) ? (int)(filesize($path) ?: 0) : 0, 0);
        if (!$downloader->downloadUrl($url, $path, $limitBytes, $progress, $jobId, is_array($job['resume_validator'] ?? null) ? $job['resume_validator'] : null, (int)($job['size'] ?? 0) ?: null)) {
            $this->messenger->editMessageText($chatId, $mid, '❌ دریافت فایل انجام نشد. لینک مستقیم دانلود را دوباره ارسال کنید.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
            return;
        }

        clearstatcache(true, $path);
        $bytes = (int)(filesize($path) ?: 0);
        $this->completeDownload($jobId, $job, $chatId, $mid, $storedName, $bytes);
    }

    private function handleTelegramFileAccept(string $jobId, array $job, int $chatId, int $mid, int $limitTl, int $limitPr): void
    {
        $size = (int)($job['size'] ?? 0);
        if ($size > $limitTl || $size > $limitPr) {
            $this->messenger->editMessageText($chatId, $mid, '❌ حجم فایل از حد مجاز این مسیر بیشتر است.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
            return;
        }

        $name = (string)($job['name'] ?? 'فایل');
        $storedName = $this->makeStoredName($jobId, (string)($job['name'] ?? 'file'));
        $path = $this->tmp->path('downloads', $storedName);
        $downloader = new FileDownloader($this->logger, (string)$this->settings->get('telegram.API_KEY', ''));

        $progress = $this->progressReporter($job, $chatId, $mid, $name, $size, $jobId, function (array $updated) use ($jobId): void { $this->queue->put($jobId, $updated); });
        $progress(0, 0);
        if (!$downloader->downloadTo((string)($job['file_id'] ?? ''), $path, $limitPr, $progress, $jobId)) {
            $this->messenger->editMessageText($chatId, $mid, '❌ دریافت فایل از تلگرام انجام نشد.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
            return;
        }

        clearstatcache(true, $path);
        $bytes = (int)(filesize($path) ?: 0);
        $this->completeDownload($jobId, $job, $chatId, $mid, $storedName, $bytes);
    }

    private function completeDownload(string $jobId, array $job, int $chatId, int $mid, string $storedName, int $bytes): void
    {
        if (!$this->users->isAllowed($chatId)) {
            @unlink($this->tmp->path('downloads', $storedName));
            throw new DomainException('دسترسی این کاربر غیرفعال شده است؛ فایل تحویل داده نشد.');
        }
        $this->logger->info('file_ready', ['job_id'=>$jobId, 'bytes'=>$bytes]);
        $url = DownloadLink::url($this->tmp->web(), $storedName, (string)($job['name'] ?? $storedName));
        if (($job['mime'] ?? 'application/octet-stream') === 'application/octet-stream' && class_exists(finfo::class)) {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($this->tmp->path('downloads', $storedName));
            if (is_string($mime) && $mime !== '') $job['mime'] = $mime;
        }
        unset($job['url']); // Keep source_key so completed links remain deduplicable.
        $job = array_merge($job, [
            'status' => 'done',
            'ts' => date('Y-m-d H:i:s'),
            'stored_name' => $storedName,
            'public_url' => $url,
            'size' => $bytes,
        ]);
        $text = MessageTheme::downloadDone(
            (string)($job['name'] ?? 'file'),
            MessageTheme::sizeMB($bytes),
            (string)($job['mime'] ?? 'application/octet-stream'),
            isset($job['dims']) ? (string)$job['dims'] : null,
            null,
            $url
        );
        $keyboard=MessageTheme::deleteKeyboard($jobId);
        try {
            require_once dirname(__DIR__,2).'/app/Destinations.php';
            $profile=new Destinations($chatId);
            {
                $actions=$profile->offer($this->tmp->path('downloads',$storedName),(string)($job['name']??$storedName),$url);
                if ($actions) array_unshift($keyboard['inline_keyboard'],$actions);
                array_unshift($keyboard['inline_keyboard'],[['text'=>'👤 پنل من · افزودن مقصد','callback_data'=>'my_destinations']]);
            }
        } catch (Throwable $e) { /* Download delivery remains available without profiles. */ }
        $response=$this->messenger->editMessageText($chatId, $mid, $text, [
            'reply_markup' => $keyboard,
            'disable_web_page_preview' => true,
        ]);
        $this->requireDelivery($response);
        $this->logger->info('download_link_message_confirmed', ['job_id'=>$jobId]);
        $this->queue->put($jobId, $job);
    }

    /** Snapshot owner-checked input while the confirmation is still valid. */
    public function approvedItems(array $cb): array
    {
        $actor=(int)($cb['from']['id']??0);
        $chat=(int)($cb['message']['chat']['id']??0);
        $mid=(int)($cb['message']['message_id']??0);
        if ($actor<=0 || $chat!==$actor || !$mid || !$this->users->isAllowed($actor)) throw new DomainException('دسترسی این درخواست معتبر نیست.');
        [$command,$id]=array_pad(explode(':',(string)($cb['data']??''),2),2,'');
        if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$id)) throw new DomainException('شناسه درخواست معتبر نیست.');
        if ($command==='accept') {
            $job=$this->queue->get($id);
            if (!$job || (int)$job['user']!==$actor) throw new DomainException('درخواست موجود نیست یا منقضی شده است.');
            if (($job['status'] ?? '') !== 'pending_confirm') throw new DomainException('این درخواست دیگر منتظر تأیید نیست.');
            if ((int)($job['confirm_message_id'] ?? 0) > 0 && (int)$job['confirm_message_id'] !== $mid) {
                throw new DomainException('برای تأیید از کارت اصلی فایل استفاده کنید.');
            }
            if ($this->confirmationExpired($job)) {
                $job['status'] = 'expired';
                $this->queue->put($id, $job);
                $this->messenger->editMessageText($chat, $mid, MessageTheme::confirmationExpired((string)($job['name'] ?? 'فایل')), [
                    'reply_markup' => MessageTheme::expiredKeyboard($id),
                ]);
                throw new DomainException('مهلت تأیید این درخواست به پایان رسیده است. فایل یا لینک را دوباره ارسال کنید.');
            }
            return [$id=>array_merge($job,['user'=>$actor,'confirm_message_id'=>$mid])];
        }
        if ($command!=='accept_group') throw new DomainException('نوع درخواست معتبر نیست.');
        $data=(new JsonFileStorage($this->logger))->load($this->groupPath($id));
        if ((int)($data['user']??0)!==$actor || empty($data['files'])) throw new DomainException('فهرست آلبوم در دسترس نیست.');
        $items=[];
        foreach ($data['files'] as $i=>$file) {
            $key=substr(hash('sha256',$id.'|'.$i.'|'.$actor),0,32);
            $items[$key]=array_merge($file,['user'=>$actor,'confirm_message_id'=>0,'group'=>$id,'src_chat_id'=>$chat,'src_message_id'=>(int)($file['src_message_id']??$data['source_mid']??0)]);
        }
        return $items;
    }

    private function confirmationExpired(array $job): bool
    {
        $expires = (int)($job['confirm_expires_at'] ?? 0);
        if ($expires <= 0) {
            $created = strtotime((string)($job['ts'] ?? ''));
            if ($created === false) return true;
            $ttl = max(1, (int)$this->settings->get('log.ttl_forwarding', 1440)) * 60;
            $expires = $created + $ttl;
        }
        return time() >= $expires;
    }

    public function deliverItem(string $id,array $job,callable $checkpoint): string
    {
        $chat=(int)$job['user'];
        if (!$this->users->isAllowed($chat)) throw new DomainException('دسترسی صاحب فایل غیرفعال است.');
        $mid=(int)$job['confirm_message_id'];
        if (!$mid) {
            $res=$this->messenger->sendMessage($chat,'در حال آماده‌سازی: '.MessageTheme::esc((string)($job['name']??'فایل')));
            $mid=(int)($res['result']['message_id']??0);
            if (!$mid) throw new DomainException('ارسال پیام آلبوم به تلگرام ناموفق بود.');
            $job['confirm_message_id']=$mid;
            $checkpoint($job);
        }
        $tl=(int)$this->settings->get('log.size_file_tl',20)*1048576;
        $max=(int)$this->settings->get('log.size_file_pr',20)*1048576;
        if ((int)($job['size']??0)>$max) throw new DomainException('حجم فایل از سقف این نصب بیشتر است.');
        $url=$job['url']??'';
        if ($url!=='' && $this->isNonDownloadableLink($url)) {
            $response=$this->messenger->editMessageText($chat,$mid,MessageTheme::linkReady($url),['reply_markup'=>MessageTheme::openUrlKeyboard($url)]);
            $this->requireDelivery($response);
            return 'delivered';
        }
        if (!$url && (int)($job['size']??0)>$tl) {
            $prior=$this->queue->get($id);
            if (!in_array($prior['status']??'',['mt_forwarded','mt_locating_media','mtworker_triggered','done'],true)) $this->forwardToMtproto($id,$job,$chat,$mid);
            $state=$this->queue->get($id)['status']??'';
            if (!in_array($state,['mt_forwarded','mt_locating_media','mtworker_triggered','done'],true)) throw new DomainException('ارسال فایل به پردازشگر حجیم ناموفق بود.');
            (new InternalJobRunner($this->settings,$this->logger,$this->tmp,$this->queue,$this->messenger))->tick();
            return 'forwarded';
        }
        if (empty($job['stored_name'])) {
            $job['committed_bytes'] = 0;
            $job['stored_name']=DownloadLink::storedName((string)($job['name']??'file.bin'));
            $checkpoint($job);
        }
        $name=$job['stored_name'];
        $path=$this->tmp->path('downloads',$name);
        if (!is_file($path)) {
            $part=$path.'.part';
            $downloader=new FileDownloader($this->logger,(string)$this->settings->get('telegram.API_KEY',''));
            $totalBytes=(int)($job['size']??0);
            $recordProgress = $this->progressReporter($job,$chat,$mid,(string)($job['name']??$name),$totalBytes,$id,$checkpoint);
            if ($url) {
                if (!$this->isValidHttpUrl($url) || RemoteUrlGuard::curlResolve($url)===null) throw new DomainException('نشانی دانلود قابل دریافت امن نیست.');
                $ok=$downloader->downloadUrl($url,$part,$max,$recordProgress,$id,is_array($job['resume_validator']??null)?$job['resume_validator']:null,(int)($job['size']??0) ?: null, (int)($job['committed_bytes'] ?? 0));
            } else {
                $ok=$downloader->downloadTo((string)$job['file_id'],$part,$max,$recordProgress,$id);
            }
            if (!$ok || !rename($part,$path)) throw new UnexpectedValueException('دریافت یا ذخیره فایل ناموفق بود. اتصال و فضای هاست را بررسی کنید.');
            if (is_file($part . '.validator')) @unlink($part . '.validator');
        }
        $this->completeDownload($id,$job,$chat,$mid,$name,(int)filesize($path));
        return 'delivered';
    }

    private function requireDelivery(array $response): void
    {
        if (empty($response['ok']) && !str_contains((string)($response['description']??''),'message is not modified')) {
            throw new UnexpectedValueException('تلگرام تحویل لینک را تأیید نکرد. دوباره تلاش کنید.');
        }
    }

    private function handleGroupAccept(string $callbackId, int $chatId, int $mid, string $groupId, int $actorId): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/', $groupId)) {
            $this->messenger->answerCallbackQuery($callbackId, 'شناسه آلبوم نامعتبر است');
            return;
        }
        $group = $this->tmp->path('queue', "group_{$groupId}.json");
        $claimedPath = $group . '.processing';
        if (!@rename($group, $claimedPath)) {
            $this->messenger->answerCallbackQuery($callbackId, 'این آلبوم قبلاً پردازش شده است');
            return;
        }
        $data = (new JsonFileStorage($this->logger))->load($claimedPath);
        if (!$data || (int)($data['user'] ?? 0) !== $actorId || $actorId !== $chatId) {
            @rename($claimedPath, $group);
            $this->messenger->answerCallbackQuery($callbackId, 'آلبوم پیدا نشد یا دسترسی ندارید');
            return;
        }
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        if (!$files) {
            @unlink($claimedPath);
            $this->messenger->answerCallbackQuery($callbackId, 'فایلی در آلبوم نیست');
            return;
        }
        @unlink($claimedPath);
        $this->messenger->answerCallbackQuery($callbackId, 'آلبوم تأیید شد');
        $this->messenger->editMessageText($chatId, $mid, '✅ فایل‌های آلبوم به‌ترتیب وارد صف پردازش شدند.');

        foreach ($files as $index => $file) {
            if (!is_array($file) || empty($file['file_id'])) continue;
            $jobId = substr(hash('sha256', $groupId . '|' . $index . '|' . $actorId), 0, 32);
            $progress = $this->messenger->sendMessage($chatId, '⏳ در حال پردازش: ' . MessageTheme::esc((string)($file['name'] ?? 'فایل')));
            $progressMid = (int)($progress['result']['message_id'] ?? 0);
            $job = array_merge($file, [
                'status' => 'queued',
                'name' => (string)($file['name'] ?? 'file'),
                'size' => (int)($file['size'] ?? 0),
                'mime' => (string)($file['mime'] ?? 'application/octet-stream'),
                'user' => $actorId,
                'src_chat_id' => $chatId,
                'src_message_id' => (int)($file['src_message_id'] ?? $data['source_mid'] ?? 0),
                'confirm_message_id' => $progressMid,
                'dims' => $file['dims'] ?? null,
            ]);
            $this->queue->put($jobId, $job);
            $this->processAcceptedFile($jobId, $job, $chatId, $progressMid);
        }
    }

    private function processAcceptedFile(string $jobId, array $job, int $chatId, int $mid): void
    {
        $size = (int)($job['size'] ?? 0);
        $limitTl = ((int)$this->settings->get('log.size_file_tl', 20)) * 1024 * 1024;
        $limitPr = ((int)$this->settings->get('log.size_file_pr', 200)) * 1024 * 1024;
        if ($size > $limitPr) {
            $this->messenger->editMessageText($chatId, $mid, '❌ حجم فایل از حد مجاز بیشتر است.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
        } elseif ($size > $limitTl) {
            $this->forwardToMtproto($jobId, $job, $chatId, $mid);
        } else {
            $this->handleTelegramFileAccept($jobId, $job, $chatId, $mid, $limitTl, $limitPr);
        }
    }

    /**
     * ✅ ارسال فایل بزرگ به MTProto:
     * 1) forwardMessage به MyAppReceiver1
     * 2) ارسال marker "JOB:<jobId>|NAME:<name>" به صورت reply
     * 3) ذخیره وضعیت job
     */
    private function forwardToMtproto(string $jobId, array $job, int $originChatId, int $originMid): void
    {
        $receiverId = (int)($this->users->getSystemUser('receiver')['id'] ?? 0);
        if ($receiverId <= 0 || (string)$this->settings->get('mtproto.relay_secret', '') === '') {
            $this->messenger->editMessageText($originChatId, $originMid, 'برای پردازش فایل حجیم، مدیر باید گیرندهٔ فعال و کلید ارتباط با پردازشگر را تنظیم کند.');
            $this->queue->put($jobId, array_merge($job, ['status' => 'failed']));
            $this->logger->warning('mtproto_not_configured', ['job_id' => $jobId]);
            return;
        }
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
            'to'     => $receiverId,
            'from'   => $originChatId,
            'src_mid'=> $srcMid,
        ]);

        $fw = $this->messenger->forwardMessage($receiverId, $originChatId, $srcMid);
        $fwMid = (int)($fw['result']['message_id'] ?? 0);

        if ($fwMid <= 0) {
            $this->logger->error('mtproto_forward_failed', ['job_id' => $jobId, 'resp' => $fw]);
            $this->messenger->editMessageText($originChatId, $originMid, "❌ خطا در ارسال فایل به پردازشگر MTProto.");
            $this->queue->put($jobId, array_merge($job, ['status' => 'error']));
            return;
        }

        $marker = "JOB:{$jobId}|NAME:{$name}";
        $this->messenger->sendMessage($receiverId, $marker, [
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
            'mt_receiver'        => $receiverId,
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
            $this->tmp->autoCleanup(172800);
            $this->queue->cleanOldJobs(30 * 86400);

            $cbId = (string)($cb['id'] ?? '');
            $msg  = $cb['message'] ?? null;
            $data = (string)($cb['data'] ?? '');
            $actorId = (int)($cb['from']['id'] ?? 0);

            if (!$msg || $data === '') {
                return;
            }

            if ($actorId <= 0 || !$this->users->isAllowed($actorId)) {
                if ($cbId !== '') $this->messenger->answerCallbackQuery($cbId, 'دسترسی ندارید');
                return;
            }

            $chatId = (int)($msg['chat']['id'] ?? 0);
            $mid    = (int)($msg['message_id'] ?? 0);

            [$cmd, $arg] = array_pad(explode(':', $data, 2), 2, '');

            if ($cmd === 'expired') {
                if ($cbId !== '') $this->messenger->answerCallbackQuery($cbId, 'مهلت تأیید به پایان رسیده است؛ درخواست را دوباره ارسال کنید.');
                return;
            }

            // آلبوم
            if ($cmd === 'accept_group') {
                $this->handleGroupAccept($cbId, $chatId, $mid, $arg, $actorId);
                return;
            }
            if ($cmd === 'cancel_group') {
                $path = preg_match('/^[A-Za-z0-9_-]{1,80}$/', $arg)
                    ? $this->tmp->path('queue', "group_{$arg}.json")
                    : '';
                $groupData = $path !== '' ? (new JsonFileStorage($this->logger))->load($path) : [];
                if (!$groupData || (int)($groupData['user'] ?? 0) !== $actorId || $actorId !== $chatId) {
                    $this->messenger->answerCallbackQuery($cbId, 'آلبوم پیدا نشد یا دسترسی ندارید');
                    return;
                }
                @unlink($path);
                $this->messenger->answerCallbackQuery($cbId, 'آلبوم لغو شد');
                $this->messenger->editMessageText($chatId, $mid, '❌ پردازش آلبوم لغو شد.');
                return;
            }
            if ($cmd === 'single_group') {
                $this->messenger->answerCallbackQuery($cbId, 'انتخاب تکی برای آلبوم فعلاً فعال نیست');
                return;
            }

            if (!in_array($cmd, ['accept', 'cancel', 'delete', 'status', 'retry'], true)) {
                // برای جلوگیری از timeout
                if ($cbId !== '') $this->messenger->answerCallbackQuery($cbId, '');
                return;
            }

            $jobId = $arg;
            if ($jobId === '') {
                $this->messenger->answerCallbackQuery($cbId, 'شناسه نامعتبر است');
                return;
            }

            if ($cmd === 'status' || $cmd === 'retry') {
                if ($actorId !== $chatId) {
                    $this->messenger->answerCallbackQuery($cbId, 'این عملیات متعلق به شما نیست');
                    return;
                }
                $this->refreshQueuedJob($jobId, $chatId, $mid, $cbId, $cmd === 'retry');
                return;
            }

            $job = $this->queue->get($jobId);
            if (!$job) {
                $this->messenger->answerCallbackQuery($cbId, 'این عملیات منقضی شده است');
                $this->messenger->editMessageText($chatId, $mid, "⏱ مهلت این عملیات به پایان رسیده است.\nلطفاً دوباره تلاش کنید.");
                return;
            }
            if ((int)($job['user'] ?? 0) !== $actorId || $actorId !== $chatId) {
                $this->messenger->answerCallbackQuery($cbId, 'این عملیات متعلق به شما نیست');
                return;
            }

            if ($cmd === 'accept' && $this->confirmationExpired($job)) {
                $job['status'] = 'expired';
                $this->queue->put($jobId, $job);
                $this->messenger->answerCallbackQuery($cbId, 'مهلت تأیید تمام شده است.');
                $this->messenger->editMessageText($chatId, $mid, MessageTheme::confirmationExpired((string)($job['name'] ?? 'فایل')), [
                    'reply_markup' => MessageTheme::expiredKeyboard($jobId),
                ]);
                return;
            }

            if ($cmd === 'accept') {
                $claim = bin2hex(random_bytes(12));
                $claimedJob = $this->queue->update($jobId, static function (array $current) use ($claim, $mid): array {
                    if (($current['status'] ?? '') !== 'pending_confirm') return $current;
                    $current['status'] = 'accepted';
                    $current['confirm_message_id'] = $mid;
                    $current['claim_token'] = $claim;
                    return $current;
                });
                if (!is_array($claimedJob) || ($claimedJob['claim_token'] ?? '') !== $claim) {
                    $this->messenger->answerCallbackQuery($cbId, 'این فایل قبلاً پردازش شده است');
                    return;
                }
                unset($claimedJob['claim_token']);
                $job = $claimedJob;
            }

            // cancel
            if ($cmd === 'cancel') {
                if (($job['status'] ?? '') !== 'pending_confirm') {
                    $this->messenger->answerCallbackQuery($cbId, 'پردازش این فایل شروع شده است');
                    return;
                }
                $this->logger->info('job_canceled_before_download', [
                    'job_id'  => $jobId,
                    'chat_id' => $chatId,
                    'name'    => (string)($job['name'] ?? ''),
                ]);

                $this->messenger->answerCallbackQuery($cbId, 'لغو شد');
                $this->messenger->editMessageText($chatId, $mid, MessageTheme::canceled((string)($job['name'] ?? 'فایل')), [
                    'reply_markup' => ['inline_keyboard' => []],
                ]);
                $this->queue->del($jobId);
                return;
            }

            // delete
            if ($cmd === 'delete') {
                if (($job['status'] ?? '') !== 'done' || empty($job['stored_name'])) {
                    $this->messenger->answerCallbackQuery($cbId, 'فقط فایل تکمیل‌شده قابل حذف است');
                    return;
                }
                $this->logger->info('job_file_deleted_by_user', [
                    'job_id'  => $jobId,
                    'chat_id' => $chatId,
                    'name'    => (string)($job['name'] ?? ''),
                ]);

                $this->messenger->answerCallbackQuery($cbId, 'در حال بررسی حذف');

                if (!empty($job['url']) && $this->isNonDownloadableLink((string)$job['url'])) {
                    $this->messenger->editMessageText($chatId, $mid, "🗑 لینک حذف شد.", ['reply_markup' => ['inline_keyboard' => []]]);
                    $this->queue->del($jobId);
                    return;
                }

                $stored   = $this->resolveStoredNameForDelete($job);
                $filePath = $this->tmp->path('downloads', $stored);

                $existsBefore = is_file($filePath);
                $unlinkOk     = false;

                if ($existsBefore) {
                    $unlinkOk = FileLifecycle::remove($filePath);
                }

                $this->logger->info('delete_result', [
                    'job_id'        => $jobId,
                    'stored'        => $stored,
                    'path'          => $filePath,
                    'exists_before' => $existsBefore,
                    'unlink_ok'     => $unlinkOk,
                    'exists_after'  => is_file($filePath),
                ]);

                if ($existsBefore && !$unlinkOk) {
                    $this->messenger->sendMessage($chatId, 'حذف فایل انجام نشد. دوباره تلاش کنید.');
                    return;
                }
                $txt = MessageTheme::fileDeleted(
                    (string)($job['name'] ?? $stored),
                    MessageTheme::sizeMB((int)($job['size'] ?? 0)),
                    (string)($job['mime'] ?? 'application/octet-stream'),
                    $job['dims'] ?? null
                );

                $this->messenger->editMessageText($chatId, $mid, $txt, ['reply_markup' => ['inline_keyboard' => []]]);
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
            $this->queue->put($jobId, $job);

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
                $runner->tick(1200);
            } catch (\Throwable $e2) {
                $this->logger->warning('internal_runner_failed', [
                    'error' => $e2->getMessage(),
                ]);
            }
        }
    }

    /** The normal post-webhook runner handles recovery after the callback is answered. */
    private function refreshQueuedJob(string $jobId, int $chatId, int $mid, string $callbackId, bool $retry): void
    {
        $queue = new WorkQueue();
        $record = $queue->getJob($jobId);
        if ($record === null || (int)($record['payload']['user'] ?? 0) !== $chatId
            || (int)($record['payload']['confirm_message_id'] ?? 0) !== $mid) {
            $this->messenger->answerCallbackQuery($callbackId, 'وضعیت این درخواست در دسترس نیست');
            return;
        }

        $bytes = MessageTheme::sizeMB((int)($record['payload']['download_progress']['bytes'] ?? 0));
        $state = $record['state'];
        if ($retry && $state === 'failed') {
            $queue->retry($jobId);
            $notice = 'تلاش دوباره در صف ثبت شد';
        } else {
            $notice = match ($state) {
                'running' => 'آخرین پیشرفت ثبت‌شده: ' . $bytes,
                'waiting' => 'در انتظار نوبت دریافت',
                'retry_wait' => 'تلاش بعدی پس از پایان زمان انتظار انجام می‌شود',
                'failed' => 'دریافت ناموفق بود. دکمهٔ تلاش دوباره را بزنید',
                'delivered' => 'دریافت تکمیل شده است',
                'forwarded' => 'به پردازشگر فایل حجیم منتقل شده است',
                default => 'وضعیت این درخواست در دسترس نیست',
            };
        }
        $this->messenger->answerCallbackQuery($callbackId, $notice);
    }
}

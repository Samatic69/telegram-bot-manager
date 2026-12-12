<?php
// modules/Queue/PendingQueue.php
declare(strict_types=1);

/**
 * PendingQueue: JSON queue with file locking (via JsonFileStorage)
 *
 * هدف:
 * - put/get/del مثل قبل
 * - cleanOldJobs مثل قبل
 * - قابلیت‌های کمکی برای MTProto worker:
 *   - all()
 *   - findLatest(callable $filter)
 *   - update($id, callable $fn)
 */
final class PendingQueue
{
    private string $file;
    private Logger $logger;
    private JsonFileStorage $storage;

    public function __construct(string $file, Logger $logger)
    {
        $this->file    = $file;
        $this->logger  = $logger;
        $this->storage = new JsonFileStorage($this->logger);

        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        if (!is_file($this->file)) {
            // فایل صف را خالی بساز
            @file_put_contents($this->file, json_encode(new stdClass(), JSON_UNESCAPED_UNICODE));
        }
    }

    private function load(): array
    {
        $data = $this->storage->load($this->file);
        return is_array($data) ? $data : [];
    }

    private function save(array $data): void
    {
        $this->storage->save($this->file, $data);
    }

    /**
     * افزودن/به‌روزرسانی یک job
     * نکته: اگر ts نداشت، همینجا ست می‌شود.
     */
    public function put(string $id, array $data): void
    {
        if (empty($data['ts'])) {
            $data['ts'] = date('Y-m-d H:i:s');
        }
        $this->storage->mutate($this->file, static function (array $all) use ($id, $data): array {
            $all[$id] = $data;
            return $all;
        });
    }

    public function findOrRegisterLink(int $userId, string $sourceKey, string $url, string $id, ?array $job, callable $hasFile): ?array
    {
        $legacyUrl = explode('#', $url, 2)[0];
        $find = static function (array $all) use ($userId, $sourceKey, $legacyUrl, $hasFile): ?array {
            foreach (array_reverse($all, true) as $existingId => $item) {
                if (!is_array($item) || (int)($item['user'] ?? 0) !== $userId) continue;
                $itemKey = (string)($item['source_key'] ?? '');
                if ($itemKey !== '' ? !hash_equals($sourceKey, $itemKey) : explode('#', (string)($item['url'] ?? ''), 2)[0] !== $legacyUrl) continue;
                $status = $item['status'] ?? '';
                if ($status === 'done' && !$hasFile((string)($item['stored_name'] ?? ''))) continue;
                if ($status === 'pending_confirm' && (int)($item['confirm_expires_at'] ?? 0) <= time()) continue;
                if (in_array($status, ['pending_confirm', 'accepted', 'queued', 'done'], true)) {
                    return $item + ['_id' => (string)$existingId];
                }
            }
            return null;
        };
        if ($job === null) return $find($this->load());
        $duplicate = null;
        $this->storage->mutate($this->file, static function (array $all) use ($find, $id, $job, &$duplicate): array {
            $duplicate = $find($all);
            if ($duplicate === null) $all[$id] = $job;
            return $all;
        });
        return $duplicate;
    }

    /** Find a prior Telegram file from this user by Telegram's stable file_unique_id. */
    public function findTelegramDuplicate(int $userId, string $uniqueId): ?array
    {
        if ($userId <= 0 || $uniqueId === '') return null;
        $matches = [];
        foreach ($this->load() as $id => $job) {
            if (!is_array($job) || (int)($job['user'] ?? 0) !== $userId) continue;
            if (!hash_equals((string)($job['file_unique_id'] ?? ''), $uniqueId)) continue;
            if (!in_array((string)($job['status'] ?? ''), ['pending_confirm','accepted','queued','mt_forwarded','mt_locating_media','mtworker_triggered','done'], true)) continue;
            $matches[] = $job + ['_id'=>(string)$id];
        }
        usort($matches, static fn(array $a, array $b): int => (strtotime((string)($b['ts'] ?? '')) ?: 0) <=> (strtotime((string)($a['ts'] ?? '')) ?: 0));
        return $matches[0] ?? null;
    }

    public function get(string $id): ?array
    {
        $all = $this->load();
        return isset($all[$id]) && is_array($all[$id]) ? $all[$id] : null;
    }

    public function del(string $id): void
    {
        $this->storage->mutate($this->file, static function (array $all) use ($id): array {
            unset($all[$id]);
            return $all;
        });
    }

    /**
     * گرفتن کل صف (برای workerها)
     */
    public function all(): array
    {
        return $this->load();
    }

    /**
     * آپدیت اتمیک (load -> mutate -> save)
     */
    public function update(string $id, callable $fn): ?array
    {
        $result = null;
        $this->storage->mutate($this->file, static function (array $all) use ($id, $fn, &$result): array {
            $job = $all[$id] ?? null;
            if (!is_array($job)) return $all;
            $new = $fn($job);
            if (!is_array($new)) $new = $job;
            if (empty($new['ts'])) $new['ts'] = (string)($job['ts'] ?? date('Y-m-d H:i:s'));
            $all[$id] = $new;
            $result = $new;
            return $all;
        });
        return $result;
    }

    /**
     * پیدا کردن آخرین job مطابق فیلتر
     * - ترتیب بر اساس ts (اگر قابل تبدیل باشد)، و در غیر اینصورت ترتیب ذخیره
     */
    public function findLatest(callable $filter): ?array
    {
        $all = $this->load();
        if (!$all) return null;

        $best = null;
        $bestTs = 0;

        foreach ($all as $id => $job) {
            if (!is_array($job)) continue;
            if (!$filter($job, (string)$id)) continue;

            $ts = 0;
            $tsStr = (string)($job['ts'] ?? '');
            if ($tsStr !== '') {
                $t = strtotime($tsStr);
                if ($t !== false) $ts = $t;
            }

            if ($best === null || $ts >= $bestTs) {
                $best = $job + ['_id' => (string)$id];
                $bestTs = $ts;
            }
        }

        return $best;
    }

    /**
     * پاک کردن jobهای قدیمی
     */
    public function cleanOldJobs(int $maxAgeSeconds): void
    {
        $now = time();
        $changed = false;
        $this->storage->mutate($this->file, static function (array $all) use ($now, $maxAgeSeconds, &$changed): array {
            foreach ($all as $id => $job) {
                if (!is_array($job)) continue;
                $tsStr = (string)($job['ts'] ?? '');
                if ($tsStr === '') continue;
                $ts = strtotime($tsStr);
                if ($ts !== false && ($now - $ts) > $maxAgeSeconds) {
                    unset($all[$id]);
                    $changed = true;
                }
            }
            return $all;
        });

        if ($changed) {
            $this->logger->info('pending_queue_cleaned', [
                'file' => $this->file,
                'max_age' => $maxAgeSeconds,
            ]);
        }
    }
}

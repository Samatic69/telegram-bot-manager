<?php
declare(strict_types=1);

final class WorkQueue
{
    private PDO $db;
    private string $dir;
    // dispatch.lock is the authority for live execution. Once this process owns
    // the lock, a persisted `running` record can only be an interrupted request.
    private const MAX_CRASH_RECOVERIES = 3;
    private const MAX_ACTIVE_ITEMS = 500;

    public function __construct()
    {
        $this->dir = dirname(__DIR__) . '/tmp/queue';
        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new RuntimeException('پوشه صف قابل ایجاد نیست');
        }
        $this->db = new PDO('sqlite:' . $this->dir . '/dispatch.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec("CREATE TABLE IF NOT EXISTS items (id TEXT PRIMARY KEY, label TEXT NOT NULL, payload TEXT NOT NULL, state TEXT NOT NULL, error TEXT NOT NULL DEFAULT '', changed INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0)");
        $columns = $this->db->query('PRAGMA table_info(items)')->fetchAll(PDO::FETCH_ASSOC);
        if (!in_array('attempts', array_column($columns, 'name'), true)) {
            $this->db->exec('ALTER TABLE items ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0');
        }
        $this->cleanupOccasionally();
    }

    public function addItems(array $items): void
    {
        $this->db->beginTransaction();
        try {
            $active = (int)$this->db->query("SELECT COUNT(*) FROM items WHERE state IN ('waiting','running','retry_wait')")->fetchColumn();
            $insert = $this->db->prepare("INSERT OR IGNORE INTO items(id,label,payload,state,changed,attempts) VALUES(?,?,?,'waiting',?,0)");
            $added = 0;
            foreach ($items as $id => $item) {
                $insert->execute([(string)$id, (string)($item['name'] ?? 'فایل'), json_encode($item, JSON_THROW_ON_ERROR), time()]);
                $added += $insert->rowCount();
                if ($active + $added > self::MAX_ACTIVE_ITEMS) throw new DomainException('صف پردازش پر است؛ کمی بعد دوباره ارسال کنید.');
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function hasAny(array $ids): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM items WHERE id=?');
        foreach ($ids as $id) { $query->execute([$id]); if ($query->fetchColumn()) return true; }
        return false;
    }

    public function recent(): array
    {
        return $this->db->query('SELECT id,label,state,error,payload,changed FROM items ORDER BY changed DESC,rowid DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getJob(string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id,payload,state,error,changed,attempts FROM items WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $payload = json_decode((string)$row['payload'], true);
        return [
            'id' => (string)$row['id'],
            'payload' => is_array($payload) ? $payload : [],
            'state' => (string)$row['state'],
            'error' => (string)$row['error'],
            'changed' => (int)$row['changed'],
            'attempts' => (int)$row['attempts'],
        ];
    }

    public function counts(): array
    {
        return $this->db->query('SELECT state, COUNT(*) FROM items GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function retry(string $id): void
    {
        $this->db->prepare("UPDATE items SET state='waiting',error='',attempts=0,changed=? WHERE id=? AND state='failed'")->execute([time(), $id]);
    }

    private function migrate(CallbackHandler $handler): void
    {
        if (!$this->db->query("SELECT count(*) FROM sqlite_master WHERE name='work'")->fetchColumn()) return;
        $rows = $this->db->query("SELECT id,payload FROM work WHERE state IN ('waiting','interrupted','running')")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            try {
                $cb = json_decode((string)$row['payload'], true, 512, JSON_THROW_ON_ERROR);
                $this->addItems($handler->approvedItems($cb));
            } catch (Throwable $e) {
                $this->db->prepare("INSERT OR IGNORE INTO items(id,label,payload,state,error,changed) VALUES(?,?,?,'unavailable',?,?)")
                    ->execute(['old-'.$row['id'], 'درخواست نسخه قبلی', '{}', 'درخواست قدیمی قابل بازیابی نیست.', time()]);
            }
            $this->db->prepare("UPDATE work SET state='migrated' WHERE id=?")->execute([$row['id']]);
        }
    }

    private function cleanupOccasionally(): void
    {
        $stamp = $this->dir . '/cleanup-last';
        if (is_file($stamp) && time() - (int)@file_get_contents($stamp) < 86400) return;
        $lock = @fopen($stamp . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return; }
        try {
            $this->db->prepare("DELETE FROM items WHERE state IN ('delivered','forwarded','failed','unavailable') AND changed < ?")
                ->execute([time() - 30 * 86400]);
            file_put_contents($stamp, (string)time(), LOCK_EX);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    public function runOne(CallbackHandler $handler, ?Logger $logger = null, string $source = 'cli'): bool
    {
        $lock = fopen($this->dir . '/dispatch.lock', 'c');
        if (!$lock) throw new RuntimeException('قفل صف قابل ایجاد نیست');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return false;
            $this->migrate($handler);
            $row = $this->db->query("SELECT id,payload,state,changed,attempts FROM items WHERE (state IN ('waiting','running') OR (state='retry_wait' AND changed<=CAST(strftime('%s','now') AS INTEGER))) ORDER BY rowid LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$row) return false;
            $now = time();
            if ($row['state'] === 'retry_wait' && $now < (int)$row['changed']) return false;
            // We already own dispatch.lock here. A live queue worker must own the
            // same OS lock, so a persisted `running` row is an orphan left by a
            // killed PHP request and can be recovered immediately.
            if ($row['state'] === 'running') {
                $logger?->warning('job_orphan_recovered', ['job_id'=>(string)$row['id'], 'age_seconds'=>max(0, $now - (int)$row['changed']), 'source'=>$source]);
            }
            $id = (string)$row['id'];
            $attempts = (int)$row['attempts'];
            $payload = json_decode((string)$row['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) $payload = [];
            $context = ['job_id'=>$id, 'attempt'=>$attempts + 1, 'source'=>$source];
            if ($attempts >= self::MAX_CRASH_RECOVERIES) {
                $this->db->prepare("UPDATE items SET state='failed',error=?,changed=? WHERE id=?")
                    ->execute(['پردازش چند بار متوقف شد؛ از پنل دوباره به صف اضافه کنید.', $now, $id]);
                $logger?->error('job_failed', ['reason'=>'interrupted'] + $context);
                $handler->showFailed(array_merge($payload, ['_job_id'=>$id]), 'پردازش چند بار متوقف شد؛ برای تلاش دوباره دکمه را بزنید.');
                return true;
            }
            $this->db->prepare("UPDATE items SET state='running',error='',changed=?,attempts=attempts+1 WHERE id=?")
                ->execute([$now, $id]);
            try {
                $start = hrtime(true);
                $logger?->info('job_processing', $context);
                $save = function (array $item) use ($id, &$payload): void {
                    $this->db->prepare('UPDATE items SET payload=?,changed=? WHERE id=?')->execute([json_encode($item, JSON_THROW_ON_ERROR), time(), $id]);
                    $payload = $item;
                };
                $result = $handler->deliverItem($id, $payload, $save);
                $this->db->prepare('UPDATE items SET state=?,error=?,changed=? WHERE id=?')->execute([$result, '', time(), $id]);
            } catch (Throwable $e) {
                if ($e instanceof UnexpectedValueException && $attempts + 1 < self::MAX_CRASH_RECOVERIES) {
                    $this->db->prepare("UPDATE items SET state='retry_wait',error=?,changed=? WHERE id=?")
                        ->execute([$e->getMessage(), time() + 15 * ($attempts + 1), $id]);
                    $retrySeconds = 15 * ($attempts + 1);
                    $logger?->warning('job_retry_scheduled', ['reason'=>'delivery_retry','retry_seconds'=>$retrySeconds] + $context);
                    $handler->showRetryScheduled(array_merge($payload, ['_job_id'=>$id]), $retrySeconds);
                    return true;
                }
                $message = $e instanceof DomainException || $e instanceof UnexpectedValueException ? $e->getMessage() : 'خطای داخلی پردازش؛ گزارش خطا را بررسی کنید.';
                if ($logger === null) error_log('queue '.$id.' '.get_class($e));
                $this->db->prepare("UPDATE items SET state='failed',error=?,changed=? WHERE id=?")->execute([$message, time(), $id]);
                $logger?->error('job_failed', ['reason'=>$e instanceof DomainException ? 'access_or_input' : 'processing_error', 'exception'=>get_class($e)] + $context);
                $handler->showFailed(array_merge($payload, ['_job_id'=>$id]), $message);
            } finally {
                $logger?->debug('queue_step_finished', ['elapsed_ms'=>(int)((hrtime(true)-$start)/1000000)] + $context);
            }
            return true;
        } finally { fclose($lock); }
    }
}

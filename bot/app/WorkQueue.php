<?php
declare(strict_types=1);

final class WorkQueue {
    private PDO $db;
    private string $dir;

    public function __construct() {
        $this->dir = dirname(__DIR__).'/tmp/queue';
        if (!is_dir($this->dir) && !mkdir($this->dir,0750,true) && !is_dir($this->dir)) {
            throw new RuntimeException('پوشه صف قابل ایجاد نیست');
        }
        $this->db = new PDO('sqlite:'.$this->dir.'/dispatch.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec("CREATE TABLE IF NOT EXISTS items (id TEXT PRIMARY KEY, label TEXT NOT NULL, payload TEXT NOT NULL, state TEXT NOT NULL, error TEXT NOT NULL DEFAULT '', changed INTEGER NOT NULL)");
    }

    /** Persist the entire approved album or none of it. Repeated clicks keep existing results. */
    public function addItems(array $items): void {
        $this->db->beginTransaction();
        try {
            $insert=$this->db->prepare("INSERT OR IGNORE INTO items(id,label,payload,state,changed) VALUES(?,?,?,'waiting',?)");
            foreach ($items as $id=>$item) {
                $insert->execute([$id,$item['name']??'فایل',json_encode($item,JSON_THROW_ON_ERROR),time()]);
            }
            $this->db->commit();
        } catch(Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function hasAny(array $ids): bool {
        $query=$this->db->prepare('SELECT 1 FROM items WHERE id=?');
        foreach ($ids as $id) {
            $query->execute([$id]);
            if ($query->fetchColumn()) return true;
        }
        return false;
    }

    public function recent(): array {
        return $this->db->query('SELECT id,label,state,error FROM items ORDER BY changed DESC,rowid DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    }
    public function counts(): array {
        return $this->db->query('SELECT state, COUNT(*) FROM items GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    public function retry(string $id): void {
        $this->db->prepare("UPDATE items SET state='waiting',error='' WHERE id=? AND state='failed'")->execute([$id]);
    }
    private function migrate(CallbackHandler $handler): void {
        if (!$this->db->query("SELECT count(*) FROM sqlite_master WHERE name='work'")->fetchColumn()) return;
        $rows=$this->db->query("SELECT id,payload FROM work WHERE state IN ('waiting','interrupted','running')")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $cb=json_decode($row['payload'],true);
            try {
                $this->addItems($handler->approvedItems($cb));
            } catch (DomainException $e) {
                $this->db->prepare("INSERT OR IGNORE INTO items VALUES(?,?,?,'unavailable',?,?)")->execute(['old-'.$row['id'],'درخواست نسخه قبلی','{}',$e->getMessage(),time()]);
            }
            $this->db->prepare("UPDATE work SET state='migrated' WHERE id=?")->execute([$row['id']]);
        }
    }
    public function runOne(CallbackHandler $handler): bool {
        $lock=fopen($this->dir.'/dispatch.lock','c');
        if (!$lock) throw new RuntimeException('قفل صف قابل ایجاد نیست');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) return false;
            $this->migrate($handler);
            // Holding this lock proves no previous runner can still be writing.
            $row=$this->db->query("SELECT id,payload FROM items WHERE state IN ('waiting','running') ORDER BY rowid LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$row) return false;
            $id=$row['id'];
            $set=$this->db->prepare('UPDATE items SET state=?,error=?,changed=? WHERE id=?');
            $set->execute(['running','',time(),$id]);
            try {
                $save=function(array $item) use ($id):void {
                    $this->db->prepare('UPDATE items SET payload=?,changed=? WHERE id=?')->execute([json_encode($item,JSON_THROW_ON_ERROR),time(),$id]);
                };
                $result=$handler->deliverItem($id,json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR),$save);
                $set->execute([$result,'',time(),$id]);
            } catch(Throwable $e) {
                $message=$e instanceof DomainException ? $e->getMessage() : 'خطای داخلی پردازش؛ گزارش فنی هاست را بررسی کنید.';
                error_log('queue '.$id.' '.get_class($e));
                $set->execute(['failed',$message,time(),$id]);
            }
            return true;
        } finally { fclose($lock); }
    }
}

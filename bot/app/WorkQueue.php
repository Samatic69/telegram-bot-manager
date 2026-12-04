<?php
declare(strict_types=1);

final class WorkQueue {
    private PDO $db;
    private string $dir;
    public function __construct() {
        $this->dir = dirname(__DIR__).'/tmp/queue';
        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new RuntimeException('پوشه صف قابل ایجاد نیست');
        }
        $this->db = new PDO('sqlite:'.$this->dir.'/dispatch.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec("PRAGMA busy_timeout=5000");
        $this->db->exec("CREATE TABLE IF NOT EXISTS work (id INTEGER PRIMARY KEY, payload TEXT NOT NULL, state TEXT DEFAULT 'waiting', changed INTEGER NOT NULL)");
    }
    public function add(int $id, array $cb): void {
        $this->db->prepare('INSERT OR IGNORE INTO work(id,payload,changed) VALUES(?,?,?)')->execute([$id,json_encode($cb, JSON_THROW_ON_ERROR),time()]);
    }
    public function counts(): array {
        return $this->db->query('SELECT state, COUNT(*) FROM work GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    public function runOne(CallbackHandler $handler): bool {
        $lock = fopen($this->dir.'/dispatch.lock','c');
        if (!$lock) throw new RuntimeException('قفل صف قابل ایجاد نیست');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) return false;
            // A previous process lost its lock before it could record the result.
            $this->db->exec("UPDATE work SET state='interrupted' WHERE state='running'");
            $this->db->prepare("DELETE FROM work WHERE state='handled' AND changed < ?")->execute([time()-86400*7]);
            $row = $this->db->query("SELECT id,payload FROM work WHERE state='waiting' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$row) return false;
            $set = $this->db->prepare('UPDATE work SET state=?,changed=? WHERE id=?');
            $set->execute(['running',time(),$row['id']]);
            try {
                $handler->handle(json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR));
                $set->execute(['handled',time(),$row['id']]);
            } catch (Throwable $e) {
                $set->execute(['interrupted',time(),$row['id']]);
                throw $e;
            }
            return true;
        } finally { fclose($lock); }
    }
}

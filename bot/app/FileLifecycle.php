<?php
declare(strict_types=1);
final class FileLifecycle {
    public static function remove(string $path):bool {
        if (is_link($path) || !is_file($path)) return false;
        $file=dirname(__DIR__).'/tmp/destinations/profiles.sqlite';
        if (!is_file($file)) return @unlink($path);
        try {
            $db=new PDO('sqlite:'.$file);
            $db->exec('PRAGMA busy_timeout=1200; BEGIN IMMEDIATE');
            if ($db->query("SELECT 1 FROM sqlite_master WHERE name='outbox'")->fetchColumn()) {
                $q=$db->prepare("SELECT 1 FROM receipts r JOIN outbox o ON o.receipt=r.code AND o.uid=r.uid WHERE r.path=? AND o.state IN ('queued','running','paused') LIMIT 1");
                $q->execute([$path]);
                if ($q->fetchColumn()) return false;
            }
            $ok=@unlink($path);
            $db->exec('COMMIT');
            return $ok;
        } catch(Throwable) {return false;}
    }

    public static function enqueue(PDO $db,array $values,string $path):bool {
        $db->exec('BEGIN IMMEDIATE');
        try {
            clearstatcache(true,$path);
            if (!is_file($path) || is_link($path)) throw new DomainException('فایل در دسترس نیست.');
            $q=$db->prepare("INSERT OR IGNORE INTO outbox(code,uid,receipt,target,checked,kind,name,label,bytes,mid,created,state) VALUES(?,?,?,?,?,?,?,?,?,?,?,'queued')");
            $q->execute($values);
            $db->exec('COMMIT');
            return (bool)$q->rowCount();
        } catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
}

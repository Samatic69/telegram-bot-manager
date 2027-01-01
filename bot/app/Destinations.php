<?php
declare(strict_types=1);

final class Destinations
{
    public PDO $db;
    public bool $manager = false;
    public array $allowed = [];
    public int $uid;

    public function __construct(int $uid)
    {
        $users = require dirname(__DIR__).'/Settings/UserManager.php';
        $found = false;
        foreach ($users['users'] ?? [] as $u) {
            if ($uid <= 0 || (int)$u['id'] !== $uid) continue;
            if ($found || strtolower($u['status']) !== 'active' || strtolower($u['role']) === 'system') throw new DomainException();
            $found = true;
            $this->manager = in_array(strtolower($u['role']), ['admin','owner'], true);
        }
        if (!$found) throw new DomainException();
        $this->uid = $uid;
        $dir = dirname(__DIR__).'/tmp/destinations';
        if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) throw new RuntimeException();
        $this->db = new PDO('sqlite:'.$dir.'/profiles.sqlite');
        $this->db->exec("PRAGMA busy_timeout=3000;
            CREATE TABLE IF NOT EXISTS diagnostics(uid INTEGER,ts INTEGER,ref TEXT,detail TEXT);
            CREATE TABLE IF NOT EXISTS verified(id INTEGER PRIMARY KEY,checked INTEGER,sent INTEGER DEFAULT 0,failures INTEGER DEFAULT 0);
            CREATE TABLE IF NOT EXISTS outbox(code TEXT PRIMARY KEY,uid INTEGER,receipt TEXT,target INTEGER,checked INTEGER,kind TEXT,name TEXT,label TEXT,bytes INTEGER,mid INTEGER,created INTEGER,state TEXT,tries INTEGER DEFAULT 0,started INTEGER DEFAULT 0,wake INTEGER DEFAULT 0,note TEXT DEFAULT '');
            CREATE INDEX IF NOT EXISTS send_ready ON outbox(state,wake);
            CREATE INDEX IF NOT EXISTS transfer_receipt ON outbox(receipt,state);
            CREATE UNIQUE INDEX IF NOT EXISTS one_send ON outbox(uid,receipt,target) WHERE state IN ('queued','running','paused');
            CREATE TABLE IF NOT EXISTS links(code TEXT PRIMARY KEY,url TEXT);
            CREATE TABLE IF NOT EXISTS receipts(code TEXT PRIMARY KEY,uid INTEGER,path TEXT,name TEXT,expires INTEGER);
            CREATE TABLE IF NOT EXISTS attempts(uid INTEGER,kind TEXT,ts INTEGER);
            CREATE TABLE IF NOT EXISTS drafts(uid INTEGER,kind TEXT,data TEXT,expires INTEGER,PRIMARY KEY(uid,kind));
            CREATE TABLE IF NOT EXISTS dispatch(code TEXT PRIMARY KEY,uid INTEGER,receipt TEXT,target INTEGER,checked INTEGER,expires INTEGER,status TEXT);
            CREATE TABLE IF NOT EXISTS grants(uid INTEGER PRIMARY KEY,ftp INTEGER,email INTEGER);
            CREATE TABLE IF NOT EXISTS tickets(hash TEXT PRIMARY KEY,uid INTEGER,expires INTEGER);
            CREATE TABLE IF NOT EXISTS targets(id INTEGER PRIMARY KEY,uid INTEGER,kind TEXT,label TEXT,address TEXT,port INTEGER,login TEXT,folder TEXT,secret TEXT,preferred INTEGER, UNIQUE(uid,kind,label));");
        $row = $this->db->query("SELECT * FROM grants WHERE uid=$uid")->fetch();
        foreach (['ftp','email'] as $k) $this->allowed[$k] = $this->manager || !empty($row[$k]);
    }

    public function encrypt(string $password,bool $open=false): string
    {
        if (!function_exists('sodium_crypto_secretbox')) throw new RuntimeException();
        $file = dirname(__DIR__).'/tmp/destinations/key.php';
        $h = fopen($file,'c+');
        if (!$h || !flock($h,LOCK_EX)) throw new RuntimeException();
        try {
            chmod($file,0600);
            $key = stream_get_contents($h);
            if ($key === '') {
                if ($this->db->query("SELECT count(*) FROM targets WHERE kind='ftp'")->fetchColumn()) throw new RuntimeException();
                $key = '<?php exit; //'.bin2hex(random_bytes(32));
                if (fwrite($h,$key)!==strlen($key)) throw new RuntimeException();
            }
            if ($open) {
                $raw=base64_decode($password,true);
                $plain=sodium_crypto_secretbox_open(substr($raw,24),substr($raw,0,24),hex2bin(substr($key,-64)));
                if ($plain===false) throw new RuntimeException();
                return $plain;
            }
            $nonce = random_bytes(24);
            return base64_encode($nonce.sodium_crypto_secretbox($password,$nonce,hex2bin(substr($key,-64))));
        } finally { fclose($h); }
    }

    public function change(array $p,bool $verified=false): void
    {
        $k = $p['kind'] ?? '';
        if (empty($this->allowed[$k])) throw new DomainException();
        $id = (int)($p['id'] ?? 0);
        $uid = $this->uid;
        $where = "uid=$uid AND kind='$k'";
        $this->db->beginTransaction();
        try {
            $old = $this->db->query("SELECT * FROM targets WHERE $where AND id=$id")->fetch();
            if ($id && !$old) throw new DomainException();
            if ($p['action']==='delete' && $old) {
                $this->db->exec("DELETE FROM targets WHERE $where AND id=$id");
            } elseif ($p['action']==='prefer' && $old) {
                $this->db->exec("UPDATE targets SET preferred=(id=$id) WHERE $where");
            } elseif ($p['action']==='save') {
                $label=trim($p['label']);
                $addr=trim($p['address']);
                if (!$label || mb_strlen($label)>60 || strlen($addr)>254) throw new DomainException();
                $port=0; $login=$folder=$secret='';
                if ($k==='email') {
                    if (!filter_var($addr,FILTER_VALIDATE_EMAIL)) throw new DomainException();
                } else {
                    $port=(int)$p['port'];
                    $login=trim($p['login']);
                    $folder=trim($p['folder']);
                    if ((!filter_var($addr,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) && !filter_var($addr,FILTER_VALIDATE_IP))
                        || $port<1 || $port>65535 || !$login || !$folder || preg_match('/[\x00\r\n]/',$login.$folder.$p['password'])) throw new DomainException();
                    $secret=$p['password']!=='' ? $this->encrypt($p['password']) : ($old['secret'] ?? '');
                    if (!$secret || ($p['password']==='' && ($addr!==$old['address'] || $port!=(int)$old['port'] || $login!==$old['login']))) throw new DomainException();
                }
                $values=[$label,$addr,$port,$login,$folder,$secret];
                $sql=$old ? "UPDATE targets SET label=?,address=?,port=?,login=?,folder=?,secret=? WHERE $where AND id=$id"
                    : "INSERT INTO targets(label,address,port,login,folder,secret,uid,kind,preferred) VALUES(?,?,?,?,?,?,$uid,'$k',0)";
                $this->db->prepare($sql)->execute($values);
            } else throw new DomainException();
            if ($p['action']!=='prefer') {
                $target=$id ?: (int)$this->db->lastInsertId();
                $this->db->exec("DELETE FROM verified WHERE id=$target");
                $this->db->exec("DELETE FROM dispatch WHERE target=$target");
                if ($verified && $p['action']==='save') {
                    $check=$this->db->prepare("SELECT 1 FROM targets WHERE $where AND id<>? AND lower(address)=lower(?) AND port=? AND login=? AND folder=?");
                    $check->execute([$target,$addr,$port,$login,$folder]);
                    if ($check->fetchColumn()) throw new DomainException('این مقصد قبلاً ثبت شده است.');
                    $this->db->exec("INSERT INTO verified(id,checked) VALUES($target,".time().")");
                }
            }
            $this->db->exec("UPDATE targets SET preferred=1 WHERE $where AND id=(SELECT min(id) FROM targets WHERE $where) AND NOT EXISTS(SELECT 1 FROM targets WHERE $where AND preferred=1)");
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function active(string $kind):array {
        if (empty($this->allowed[$kind])) return [];
        $q=$this->db->prepare("SELECT t.*,v.checked,v.failures FROM targets t JOIN verified v ON t.id=v.id WHERE uid=? AND kind=? ORDER BY preferred DESC,t.id");
        $q->execute([$this->uid,$kind]);
        return $q->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    }

    public function offer(string $path,string $name,string $url=""):array {
        $buttons=[];
        $code=bin2hex(random_bytes(10));
        foreach(['ftp'=>'🗄 ارسال به FTP','email'=>'📧 ارسال به ایمیل'] as $k=>$label) {
            if (!$this->allowed[$k]) continue;
            if (!$this->active($k)) $buttons[]=['text'=>$k==='ftp'?'＋ اتصال FTP':'＋ اتصال ایمیل','callback_data'=>"dest:$k:add:$code"];
            else $buttons[]=['text'=>$label,'callback_data'=>"dest:$k:pick:$code"];
        }
        {
            $now=time();
            $this->db->exec("DELETE FROM receipts WHERE expires<$now AND NOT EXISTS(SELECT 1 FROM outbox WHERE receipt=receipts.code AND state IN ('running','queued','paused'))");
            foreach(['dispatch','drafts'] as $table) $this->db->exec("DELETE FROM $table WHERE expires<$now");
            $this->db->exec("DELETE FROM links WHERE code NOT IN (SELECT code FROM receipts)");
            $this->db->prepare('INSERT INTO links VALUES(?,?)')->execute([$code,$url]);
            $this->db->prepare('INSERT INTO receipts VALUES(?,?,?,?,?)')->execute([$code,$this->uid,$path,$name,$now+86400]);
        }
        return $buttons;
    }

    public function limit(string $kind,int $delay,int $max):void {
        $now=time();
        $this->db->beginTransaction();
        try {
            $this->db->exec('DELETE FROM attempts WHERE ts<'.($now-86400));
            $q=$this->db->prepare('SELECT count(*),max(ts) FROM attempts WHERE uid=? AND kind=?');
            $q->execute([$this->uid,$kind]);
            [$count,$last]=$q->fetch(PDO::FETCH_NUM);
            if ($count>=$max || $now-$last<$delay) throw new DomainException('محدودیت درخواست. کمی بعد دوباره تلاش کن.');
            $this->db->prepare('INSERT INTO attempts VALUES(?,?,?)')->execute([$this->uid,$kind,$now]);
            $this->db->commit();
        } catch(Throwable $e){$this->db->rollBack();throw $e;}
    }
}

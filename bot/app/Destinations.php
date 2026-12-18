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
            CREATE TABLE IF NOT EXISTS grants(uid INTEGER PRIMARY KEY,ftp INTEGER,email INTEGER);
            CREATE TABLE IF NOT EXISTS tickets(hash TEXT PRIMARY KEY,uid INTEGER,expires INTEGER);
            CREATE TABLE IF NOT EXISTS targets(id INTEGER PRIMARY KEY,uid INTEGER,kind TEXT,label TEXT,address TEXT,port INTEGER,login TEXT,folder TEXT,secret TEXT,preferred INTEGER, UNIQUE(uid,kind,label));");
        $row = $this->db->query("SELECT * FROM grants WHERE uid=$uid")->fetch();
        foreach (['ftp','email'] as $k) $this->allowed[$k] = $this->manager || !empty($row[$k]);
    }

    private function encrypt(string $password): string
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
            $nonce = random_bytes(24);
            return base64_encode($nonce.sodium_crypto_secretbox($password,$nonce,hex2bin(substr($key,-64))));
        } finally { fclose($h); }
    }

    public function change(array $p): void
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
            $this->db->exec("UPDATE targets SET preferred=1 WHERE $where AND id=(SELECT min(id) FROM targets WHERE $where) AND NOT EXISTS(SELECT 1 FROM targets WHERE $where AND preferred=1)");
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public static function menu(int $uid, object $bot): void
    {
        try {
            $d=new self($uid);
            $buttons=[];
            foreach (['ftp'=>'🚀 افزودن و مدیریت FTP','email'=>'📧 افزودن و مدیریت ایمیل'] as $k=>$label) {
                if (!$d->allowed[$k]) continue;
                $token=bin2hex(random_bytes(32));
                $d->db->exec('DELETE FROM tickets WHERE expires<'.time());
                $d->db->prepare('INSERT INTO tickets VALUES(?,?,?)')->execute([hash('sha256',$token),$uid,time()+300]);
                $url='https://'.$_SERVER['HTTP_HOST'].rtrim(dirname($_SERVER['SCRIPT_NAME']),'/').'/Settings/Destinations.php?kind='.$k.'#'.$uid.'.'.$token;
                $buttons[]=[['text'=>$label,'url'=>$url]];
            }
        } catch (Throwable $e) { $buttons=[]; }
        if (!$buttons) { $bot->sendMessage(text:'پنل مقصدها در دسترس نیست. از مدیر بخواهید دسترسی FTP یا ایمیل شما را بررسی کند.',chat_id:$uid); return; }
        $cfg=require dirname(__DIR__).'/Settings/config.php';
        $ch=curl_init('https://api.telegram.org/bot'.$cfg['telegram']['API_KEY'].'/sendMessage');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_POSTFIELDS=>[
            'chat_id'=>$uid,'text'=>'👤 پنل من • برای ثبت یا ویرایش مقصد، سرویس را انتخاب کنید. برای دریافت لینک تازه /panel را بزنید. لینک شخصی و یک‌بارمصرف است و ۵ دقیقه اعتبار دارد. آن را به اشتراک نگذارید.',
            'reply_markup'=>json_encode(['inline_keyboard'=>$buttons])]]);
        curl_exec($ch);
    }
}

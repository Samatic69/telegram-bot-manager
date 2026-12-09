<?php
declare(strict_types=1);

final class Upgrade {
    private string $dir;
    private string $marker;
    public function __construct(private string $root) {
        $doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: $root;
        $this->dir = dirname($doc).'/.tbm-upgrade-'.substr(hash('sha256',$root),0,32);
        if (!is_dir($this->dir) && !@mkdir($this->dir,0700) && !is_dir($this->dir)) throw new RuntimeException('فضای خصوصی ارتقا در دسترس نیست.');
        $probe = tempnam($root.'/tmp','owner');
        if (!$probe || is_link($this->dir) || fileowner($probe)!==fileowner($this->dir) || (fileperms($this->dir)&0077)) throw new RuntimeException('پوشه بازیابی خصوصی نیست.');
        unlink($probe);
        $doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: $root;
        if (str_starts_with(realpath($this->dir).'/',rtrim($doc,'/').'/')) throw new RuntimeException('پوشه بازیابی باید خارج از وب باشد.');
        $this->marker = $root.'/tmp/upgrade-active';
    }
    public function state(): array {
        $file=$this->dir.'/state.json';
        if (!is_file($file)) {
            if (is_file($this->marker)) throw new RuntimeException('دفتر بازیابی در دسترس نیست. پشتیبان هاست را بررسی کنید.');
            return ['phase'=>'idle'];
        }
        return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    }
    private function save(array $state): void {
        $p=$this->dir.'/state.json';
        $data=json_encode($state,JSON_THROW_ON_ERROR);
        if (file_put_contents($p.'.new',$data)!==strlen($data) || !rename($p.'.new',$p)) throw new RuntimeException('ثبت مرحله ارتقا ناموفق بود.');
    }
    public function action(string $action, ?array $release, GitHubRelease $client): void {
        $lock=fopen($this->dir.'/lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('ارتقای دیگری در حال اجراست.');
        try {
            $s=$this->state();
            if ($action==='start' && in_array($s['phase'],['idle','done','restored'],true) && $release) {
                $this->prepare($release,$client);
                return;
            }
            if (!in_array($s['phase'],['ready','apply','rollback','finalizing'],true)) return;
            $gate=fopen($this->root.'/tmp/upgrade-gate.lock','c');
            if (!$gate || !flock($gate,LOCK_EX|LOCK_NB)) throw new RuntimeException('یک درخواست فعال است. پس از پایان آن «ادامه» را بزنید.');
            try {
                if ($s['phase']==='finalizing') {
                    $this->finish($s);
                    return;
                }
                if (in_array($s['phase'],['apply','rollback'],true) && !is_file($this->marker) && file_put_contents($this->marker,'1')!==1) throw new RuntimeException('توقف صف ممکن نشد.');
                if ($action==='restore') $s['phase']='rollback';
                if ($s['phase']==='ready') {
                    if (file_put_contents($this->marker,'1')!==1) throw new RuntimeException('توقف موقت صف ممکن نشد.');
                    $s['phase']='apply';
                }
                $this->save($s);
                $this->step($s);
            } finally { fclose($gate); }
        } finally { fclose($lock); }
    }
    private function managed(string $p): bool {
        if (in_array($p,['Settings/config.php','Settings/Dashboard_config.php','Settings/UserManager.php'],true)) return false;
        if (str_starts_with($p,'tmp/')) return in_array($p,['tmp/.htaccess','tmp/downloads/.htaccess'],true);
        return !preg_match('~(^|/)(session\.madeline[^/]*|[^/]*\.phar)(/|$)~i',$p);
    }
    private function prepare(array $expected, GitHubRelease $client): void {
        $archive=$this->dir.'/package.zip';
        $r=$client->downloadPackage($expected['id'],$archive);
        $current=trim((string)@file_get_contents($this->root.'/RELEASE'));
        if ($current==='') $current=trim(file_get_contents($this->root.'/VERSION'));
        if ($r['asset_digest']!==$expected['asset_digest'] || !version_compare($r['version'],$current,'>')) throw new RuntimeException('نسخه تغییر کرده است؛ دوباره بررسی کنید.');
        $zip=new ZipArchive();
        if ($zip->open($archive,ZipArchive::CHECKCONS)!==true || $zip->numFiles>6000) throw new RuntimeException('بسته معتبر نیست.');
        $files=[]; $obsolete=[]; $bytes=0; $space=0;
        try {
            for ($i=0;$i<$zip->numFiles;$i++) {
                $st=$zip->statIndex($i); $name=$st['name'];
                if ($name==='bot/' || str_ends_with($name,'/')) continue;
                if (!str_starts_with($name,'bot/')) throw new RuntimeException('ریشه بسته معتبر نیست.');
                $p=substr($name,4);
                if (preg_match('~(?:^|/)(?:\.{1,2}|)(?:/|$)|[\\\\:\x00-\x1f]~',$p)) throw new RuntimeException('مسیر فایل معتبر نیست.');
                $zip->getExternalAttributesIndex($i,$os,$attr);
                if ((($attr>>16)&0170000)===0120000) throw new RuntimeException('پیوند نمادین در بسته پذیرفته نیست.');
                $bytes+=$st['size'];
                if ($st['size']>16777216 || $bytes>314572800 || isset($files[$p])) throw new RuntimeException('ساختار یا حجم بسته معتبر نیست.');
                if (!$this->managed($p)) continue;
                // This protocol's recovery kernel must remain runnable during rollback.
                if (in_array($p,['Settings/Update.php','app/Upgrade.php','app/UpgradeGate.php','app/GitHubRelease.php','app/ReleaseTime.php'],true)
                    && hash('sha256',$zip->getFromIndex($i))!==hash_file('sha256',$this->target($p))) {
                    throw new RuntimeException('این بسته به نسخهٔ جدیدتر ابزار بازیابی نیاز دارد.');
                }
                $target=$this->target($p);
                $files[$p]=hash('sha256',$zip->getFromIndex($i));
                $space+=is_file($target)?filesize($target):0;
            }
            foreach (['RELEASE','VERSION','vendor/autoload.php','bot.php','Settings/Update.php','app/Upgrade.php','app/UpgradeGate.php'] as $p)
                if (!isset($files[$p])) throw new RuntimeException('بسته از ارتقای قابل بازیابی پشتیبانی نمی‌کند.');
            if (trim($zip->getFromName('bot/RELEASE'))!==$r['version'] || trim($zip->getFromName('bot/VERSION'))!==explode('-',$r['version'])[0]) throw new RuntimeException('نسخه داخل بسته مطابقت ندارد.');
            foreach (['curl','zip','pdo_sqlite','mbstring','fileinfo'] as $ext) if (!extension_loaded($ext)) throw new RuntimeException('افزونه لازم فعال نیست: '.$ext);
            if (disk_free_space($this->dir)<$space+$bytes || disk_free_space($this->root)<$bytes) throw new RuntimeException('فضای کافی برای ارتقا نیست.');
        } finally { $zip->close(); }
        $manifest=$this->dir.'/managed.json';
        $previous=is_file($manifest)?json_decode(file_get_contents($manifest),true,512,JSON_THROW_ON_ERROR):[];
        foreach ($previous as $p=>$digest) {
            if (isset($files[$p]) || !$this->managed($p)) continue;
            $target=$this->target($p);
            if (is_file($target) && hash_file('sha256',$target)===$digest) $obsolete[]=$p;
        }
        $folder=bin2hex(random_bytes(10));
        if (!mkdir($this->dir.'/'.$folder,0700)) throw new RuntimeException('ساخت پشتیبان ممکن نشد.');
        $this->save(['phase'=>'ready','version'=>$r['version'],'published'=>$r['published_at'],'files'=>array_merge(array_keys($files),$obsolete),'obsolete'=>$obsolete,'manifest'=>$files,'index'=>0,'folder'=>$folder]);
    }
    private function target(string $p): string {
        $path=$this->root;
        foreach (explode('/',$p) as $part) {
            $path.='/'.$part;
            if (is_link($path)) throw new RuntimeException('مسیر مقصد شامل پیوند است.');
        }
        return $path;
    }
    private function replace(string $path,string $data): void {
        $dir=dirname($path);
        if (!is_dir($dir) && !mkdir($dir,0750,true)) throw new RuntimeException('ساخت پوشه ناموفق بود.');
        $tmp=tempnam($dir,'.upgrade-');
        if (!$tmp || dirname($tmp)!==$dir || file_put_contents($tmp,$data)!==strlen($data) || !chmod($tmp,is_file($path)?fileperms($path)&0777:0644) || !rename($tmp,$path)) {
            if ($tmp && is_file($tmp)) unlink($tmp);
            throw new RuntimeException('جایگزینی فایل ناموفق بود.');
        }
        if (function_exists('opcache_invalidate')) opcache_invalidate($path,true);
    }
    private function checkQueue(): void {
        $file=$this->root.'/tmp/queue/dispatch.sqlite';
        if (is_file($file)) {
            $db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            if ($db->query('PRAGMA quick_check')->fetchColumn()!=='ok') throw new RuntimeException('بررسی سلامت صف ناموفق بود.');
            // v1 is additive. Older runners can continue reading the original columns.
            $db->beginTransaction();
            try {
                $columns=$db->query('PRAGMA table_info(items)')->fetchAll(PDO::FETCH_COLUMN,1);
                if ($columns && !in_array('available_at',$columns,true)) {
                    $db->exec('ALTER TABLE items ADD COLUMN available_at INTEGER NOT NULL DEFAULT 0');
                    $db->exec("UPDATE items SET available_at=changed WHERE state='retry_wait'");
                }
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
        new WorkQueue();
    }
    private function finish(array $s): void {
        if ($s['result']==='done') $this->replace($this->dir.'/managed.json',json_encode($s['manifest'],JSON_THROW_ON_ERROR));
        if (is_file($this->marker) && !unlink($this->marker)) throw new RuntimeException('آزاد کردن صف ناموفق بود.');
        $this->save(['phase'=>$s['result'],'version'=>$s['version'],'time'=>time(),'published'=>$s['published']]);
        $backup=$this->dir.'/'.$s['folder'];
        foreach (glob($backup.'/*') ?: [] as $file) unlink($file);
        rmdir($backup);
        unlink($this->dir.'/package.zip');
    }
    private function step(array $s): void {
        $backup=$this->dir.'/'.$s['folder'];
        $zip=new ZipArchive();
        if ($s['phase']==='apply' && $zip->open($this->dir.'/package.zip')!==true) throw new RuntimeException('بسته در دسترس نیست؛ بازیابی را انتخاب کنید.');
        $started=microtime(true);
        for ($n=0;$n<60 && microtime(true)-$started<3;$n++) {
            $undo=$s['phase']==='rollback';
            $i=$s['index'];
            if ($undo && !isset($s['pending'])) $i--;
            if ($i<0 || $i===count($s['files'])) {
                if (!$undo) {
                    require_once $this->root.'/vendor/autoload.php';
                    require_once $this->root.'/app/WorkQueue.php';
                    $this->checkQueue();
                    if (trim(file_get_contents($this->root.'/RELEASE'))!==$s['version']) throw new RuntimeException('بررسی نسخه ناموفق بود.');
                }
                $s['result']=$undo?'restored':'done';
                $s['phase']='finalizing';
                $this->save($s);
                $this->finish($s);
                return;
            }
            $p=$s['files'][$i]; $target=$this->target($p); $old=$backup.'/'.$i;
            if ($undo) {
                if (is_file($old)) $this->replace($target,file_get_contents($old));
                elseif (is_file($target) && !unlink($target)) throw new RuntimeException('بازگردانی فایل ناموفق بود.');
                $s['index']=$i;
            } else {
                if (!isset($s['pending'])) {
                    if (is_file($target) && !copy($target,$old)) throw new RuntimeException('تهیه پشتیبان ناموفق بود.');
                    $s['pending']=$i; $this->save($s);
                }
                if (in_array($p,$s['obsolete'],true)) {
                    if (is_file($target) && !unlink($target)) throw new RuntimeException('حذف فایل قدیمی ناموفق بود.');
                } else {
                $data=$zip->getFromName('bot/'.$p);
                if (!is_string($data)) throw new RuntimeException('خواندن فایل بسته ناموفق بود.');
                $this->replace($target,$data);
                }
                $s['index']=$i+1;
            }
            unset($s['pending']); $this->save($s);
        }
    }
}

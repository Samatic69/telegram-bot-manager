<?php
declare(strict_types=1);
trait DeliveryPanel {
    private const STATES=['queued'=>'در صف','running'=>'در حال ارسال','paused'=>'متوقف','failed'=>'ناموفق','done'=>'موفق','cancelled'=>'لغو شده','unknown'=>'نتیجه نامشخص'];
    private function library(Destinations $d,string $action):bool {
        [$op,$key]=array_pad(explode(':',$action),2,'0');
        $db=$d->db;$uid=$this->uid;$now=time();
        $buttons=[];$page=max(0,min(100000,(int)$key));$offset=$page*6;
        if ($op==='files' || $op==='history') {
            $files=$op==='files';
            $rows=$db->query($files?"SELECT * FROM receipts WHERE uid=$uid AND expires>$now ORDER BY rowid DESC LIMIT 7 OFFSET $offset":"SELECT * FROM outbox WHERE uid=$uid ORDER BY rowid DESC LIMIT 7 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
            foreach(array_slice($rows,0,6) as $r) {
                $caption=mb_strimwidth($r['name'],0,28,'…');
                if ($files) {
                    if (is_file($r['path'])) $buttons['file:'.$r['code']]=$caption.' · '.round(filesize($r['path'])/1048576,1).' MB';
                } else $buttons['job:'.$r['code']]=self::STATES[$r['state']].' · '.$caption;
            }
            $msg=$files?'📁 فایل‌های من':'📊 انتقال‌های من';
            if (!$buttons) $msg.="\nموردی در این صفحه نیست.";
            if ($page) $buttons[$op.':'.($page-1)]='قبلی';
            if (count($rows)>6) $buttons[$op.':'.($page+1)]='بعدی';
        } elseif (in_array($op,['file','remove','erase'],true)) {
            $q=$db->prepare('SELECT * FROM receipts LEFT JOIN links USING(code) WHERE uid=? AND code=? AND expires>?');
            $q->execute([$uid,$key,$now]);$r=$q->fetch();
            $msg='فایل دیگر در دسترس نیست.';
            if ($r && is_file($r['path']) && !is_link($r['path'])) {
                $msg=$r['name']."\nمهلت ارسال تا ".date('Y/m/d H:i',$r['expires']).' به وقت سرور';
                if ($op==='erase') {
                    $busy=$db->prepare("SELECT 1 FROM outbox WHERE uid=? AND receipt=? AND state IN ('running','queued','paused')");
                    $busy->execute([$uid,$key]);
                    if ($busy->fetchColumn()) $msg='ابتدا انتقال را لغو کن.';
                    elseif (FileLifecycle::remove($r['path'])) {
                        $db->prepare('DELETE FROM receipts WHERE code=? AND uid=?')->execute([$key,$uid]);
                        $msg='فایل حذف شد.';
                    } else $msg='فایل در حال استفاده است یا امکان حذف وجود ندارد.';
                } elseif ($op==='remove') $buttons["erase:$key"]='تأیید حذف فایل';
                else {
                    if (!empty($r['url']) && preg_match('~^https?://~i',$r['url'])) $buttons['url:'.$r['url']]='⬇️ دانلود فایل';
                    foreach(['ftp'=>'FTP','email'=>'ایمیل'] as $k=>$label) if ($d->allowed[$k]) {
                        $pick=$d->active($k)?'pick':'add';
                        $buttons["$k:$pick:$key"]=($pick==='add'?'افزودن ':'ارسال به ').$label;
                    }
                    $buttons["remove:$key"]='حذف فایل';
                }
            }
            $buttons['files:0']='فایل‌های من';
        } else {
            if (!preg_match('/^[a-f0-9]{24}$/D',$key)) return true;
            $where="uid=$uid AND code='$key'";
            if ($op==='pause') $db->exec("UPDATE outbox SET state='paused' WHERE $where AND kind='ftp' AND state IN ('running','queued')");
            if ($op==='stop') $db->exec("UPDATE outbox SET state='cancelled' WHERE $where AND (state IN ('queued','paused') OR (kind='ftp' AND state='running'))");
            if ($op==='go') $db->exec("UPDATE OR IGNORE outbox SET state='queued',tries=0,note='',wake=0 WHERE $where AND state IN ('failed','paused')");
            $r=$db->query("SELECT * FROM outbox WHERE $where")->fetch(PDO::FETCH_ASSOC);
            $msg='انتقال پیدا نشد.';
            if ($r) {
                $s=$r['state'];
                $msg=$r['name']."\n".$r['label'].' · '.self::STATES[$s]."\n".date('Y/m/d H:i',$r['created'])."\n".$r['note'];
                if (in_array($s,['queued','running'],true) && $r['kind']==='ftp') $buttons["pause:$key"]='⏸ توقف';
                if (in_array($s,['paused','failed'],true)) $buttons["go:$key"]=$s==='paused'?'▶ ادامه':'تلاش مجدد';
                if (in_array($s,['queued','paused'],true) || ($s==='running' && $r['kind']==='ftp')) $buttons["stop:$key"]='لغو';
                if ($s==='queued'||$s==='running') $buttons["job:$key"]='به‌روزرسانی';
            }
            $buttons['history:0']='تاریخچه';
        }
        $buttons['home']='پنل من';
        $this->say($msg,$buttons);
        return true;
    }

    public static function pump(string $token):bool {
        $dir=dirname(__DIR__).'/tmp/destinations';
        if (!is_file($dir.'/profiles.sqlite')) return false;
        $lock=fopen($dir.'/outbox.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return false;
        $db=new PDO('sqlite:'.$dir.'/profiles.sqlite');
        $db->exec('PRAGMA busy_timeout=2000');
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE name='outbox'")->fetchColumn()) return false;
        $now=time();
        $db->exec("UPDATE outbox SET state=CASE WHEN kind='email' THEN 'unknown' WHEN tries>=3 THEN 'failed' ELSE 'queued' END,note='پردازش قبلی قطع شد. وضعیت مقصد را بررسی کن.' WHERE state='running'");
        $r=$db->query("SELECT * FROM outbox WHERE state='queued' AND wake<=$now ORDER BY wake,rowid LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$r) return false;
        $id=$r['code'];$uid=(int)$r['uid'];$k=$r['kind'];$n=(int)$r['target'];
        $where="code='$id' AND uid=$uid";
        if (!$db->exec("UPDATE outbox SET state='running',started=1,tries=tries+1 WHERE $where AND state='queued'")) return false;
        $panel=new self($token,$uid);$panel->background=true;$panel->mid=(int)$r['mid'];
        $note='';$next='done';$start=microtime(true);$last=0;$base=null;
        try {
            $d=new Destinations($uid);
            $t=$d->active($k)[$n]??null;
            if (!$t || $t['checked']!=$r['checked']) throw new DomainException('مقصد یا مجوز تغییر کرده است.');
            $q=$db->prepare('SELECT path FROM receipts WHERE uid=? AND code=?');
            $q->execute([$uid,$r['receipt']]);$path=$q->fetchColumn();
            if (!$path || !is_file($path) || is_link($path) || filesize($path)!=$r['bytes']) throw new DomainException('فایل حذف، تغییر یا منقضی شده است.');
            $poll=0;
            $progress=function($done,$total,$force=false)use(&$base,&$last,&$poll,$db,$where,$start,$uid,$k,$r,$n,&$note){
                $base??=$done;
                $time=microtime(true);
                if (!$force && $time-$poll<0.6) return true;
                $poll=$time;
                if ($db->query("SELECT state FROM outbox WHERE $where")->fetchColumn()!=='running') return false;
                if (!$force && $time-$last<3) return true;
                if ($done>$base) $db->exec("UPDATE outbox SET tries=0 WHERE $where");
                $last=$time;
                $active=(new Destinations($uid))->active($k);
                if (($active[$n]['checked']??null)!=$r['checked']) return false;
                $rate=max(0,$done-$base)/max(.1,$time-$start);
                $pc=min(99,(int)(100*$done/max(1,$total)));
                $bar=str_repeat('▰',intdiv($pc,10)).str_repeat('▱',10-intdiv($pc,10));
                $note="$bar $pc%\n".round($rate/1024).' KB/s'.($rate>0?' · '.ceil(($total-$done)/$rate).' ثانیه مانده':'');
                $db->prepare("UPDATE outbox SET note=? WHERE $where")->execute([$note]);
                return true;
            };
            if ($k==='ftp') {
                $t['password']=$d->encrypt($t['secret'],true);
                $complete=Outbound::upload($t,$path,substr($id,0,10).'-'.$r['name'],$progress,$id,$r['tries']>0 || $r['started']);
                if ($complete) $note='✅ فایل منتقل شد.';
                else $next='queued';
            } else {
                Outbound::attach($t['address'],$path,$r['name'],$progress);
                $note='✅ پیوست به سرویس ایمیل هاست تحویل داده شد.';
            }

        } catch(Throwable $e) {
            if ($db->query("SELECT state FROM outbox WHERE $where")->fetchColumn()!=='running') return true;
            $next='failed';
            if ($k==='ftp' && str_contains($e->getMessage(),'cURL 28 ') && (int)$db->query("SELECT tries FROM outbox WHERE $where")->fetchColumn()<3) {
                $next='queued';$note.="\nدر انتظار ادامه خودکار";
            } else $note=isset($d)?$panel->problem($d,$e,$k.' send'):'دسترسی فعال نیست.';
        }
        $update=$db->prepare("UPDATE outbox SET state=?,note=?,started=1,wake=? WHERE $where AND ".($next==='done'?'1':"state='running'"));
        $update->execute([$next,$note,time()]);
        if ($update->rowCount()) {
            if ($next==='done') $db->exec("UPDATE verified SET failures=0,sent=".time()." WHERE id=$n");
            if ($next==='failed') $db->exec("UPDATE verified SET failures=failures+1 WHERE id=$n");
            try {$panel->library($d??new Destinations($uid),"job:$id");}catch(Throwable){}
        }
        return true;
    }
}

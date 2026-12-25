<?php
declare(strict_types=1);
require_once __DIR__.'/Destinations.php';

require_once __DIR__.'/Outbound.php';
final class ChatPanel {
    private function problem(Destinations $d,Throwable $e,string $stage):string {
        $ref=strtoupper(bin2hex(random_bytes(4)));
        $safe=$e instanceof DomainException && $e->getMessage()!==''?$e->getMessage():'عملیات کامل نشد. گزارش خطا در پنل مدیر قابل بررسی است.';
        try {
            $d->db->exec('DELETE FROM diagnostics WHERE ts<'.(time()-604800));
            $d->db->prepare('INSERT INTO diagnostics VALUES(?,?,?,?)')->execute([$d->uid,time(),$ref,$stage.' · '.get_class($e).' · '.basename($e->getFile()).' #'.$e->getLine().' · '.$safe]);
        } catch(Throwable) {}
        return "⚠️ $safe\nپیگیری · $ref";
    }

    private function transfer(Destinations $d,string $k,string $op,string $id):bool {
        $db=$d->db; $uid=$this->uid; $now=time();
        $targets=$d->active($k);
        $buttons=[];
        if ($op==='send') {
            $q=$db->prepare("UPDATE dispatch SET status='running' WHERE code=? AND uid=? AND expires>=? AND status='new'");
            $q->execute([$id,$uid,$now]);
            if (!$q->rowCount()) {$this->mid=0;$this->say('این درخواست قبلاً استفاده شده یا منقضی شده. وضعیت ارسال را بررسی کن.');return true;}
            $q=$db->prepare('SELECT * FROM dispatch WHERE code=?');
            $q->execute([$id]); $task=$q->fetch();
            $code=$task['receipt'];
        } else {
            $code=$id;
            $this->mid=0;
        }
        $q=$db->prepare('SELECT * FROM receipts WHERE code=? AND uid=? AND expires>=?');
        $q->execute([$code,$uid,$now]);
        $file=$q->fetch();
        if (!$file || !is_file($file['path']) || is_link($file['path'])) {
            $this->say('فایل حذف شده یا مهلت ارسال تمام شده است. دوباره دانلود کن.');return true;
        }
        $name=basename(str_replace('\\','/',$file['name']));
        $name=preg_replace('/[\x00-\x1f\x7f]/u','_',$name);
        if (!$name || $name==='.' || $name==='..') $name='file.bin';
        if ($op==='pick') {
            foreach($targets as $n=>$t){
                $ticket=bin2hex(random_bytes(12));
                $db->prepare("INSERT INTO dispatch VALUES(?,?,?,?,?,?,'new')")->execute([$ticket,$uid,$code,$n,$t['checked'],$now+600]);
                $buttons["$k:send:$ticket"]=($t['preferred']?'⭐ ':'').'ارسال به '.$t['label'];
            }
            $buttons['home']='بازگشت به پنل';
            $this->say("📄 $name\nبرای ارسال، مقصد تأییدشده را انتخاب کن.",$buttons);
            return true;
        }
        $n=(int)$task['target'];
        $t=$targets[$n]??null;
        if (!$t || $t['checked']!=$task['checked']) {
            $this->say('مقصد تغییر کرده است. دوباره انتخاب کن.');return true;
        }
        $label=$t['label'];
        $mail=$k==='email';
        $title=$mail?'آماده‌سازی پیوست':'ارسال به FTP';
        $start=microtime(true); $last=$start;
        $progress=function(int $done,int $total)use(&$last,$start,$title,$label,$k,$uid){
            $time=microtime(true);
            if ($time-$last<3 || !$total || !$done) return;
            $last=$time;
            if (!(new Destinations($uid))->allowed[$k]) throw new DomainException('دسترسی لغو شد.');
            $rate=$done/($time-$start);
            $pct=min(99,(int)(100*$done/$total));
            $bar=str_repeat('▰',intdiv($pct,10)).str_repeat('▱',10-intdiv($pct,10));
            try {$this->say("$title · $label\n$bar $pct%\n".round($rate/1024)." KB/s · حدود ".ceil(($total-$done)/$rate)." ثانیه مانده");}catch(Throwable){}
        };
        try {
            $d->limit('send',3,50);
            $this->say("$title · $label\n▱▱▱▱▱▱▱▱▱▱ ۰٪");
            if ($mail) {
                Outbound::attach($t['address'],$file['path'],$name,$progress);
                $result='پیوست به سرویس ایمیل هاست تحویل داده شد.';
            } else {
                $t['password']=$d->encrypt($t['secret'],true);
                $remote=bin2hex(random_bytes(4)).'-'.$name;
                Outbound::upload($t,$file['path'],$remote,$progress);
                $result="فایل روی سرور ذخیره شد.\n$remote";
            }
        } catch(Throwable $e){
            $db->exec("UPDATE verified SET failures=failures+1 WHERE id=$n");
            $this->say($this->problem($d,$e,$k.' send'),["$k:pick:$code"=>'🔄 انتخاب و تلاش دوباره',$k=>'مدیریت مقصدها']);
            return true;
        }
        $db->exec("UPDATE verified SET failures=0,sent=".time()." WHERE id=$n");
        $this->say("✅ $label\n▰▰▰▰▰▰▰▰▰▰ ۱۰۰٪\n$result\n".round(microtime(true)-$start,1).' ثانیه');
        return true;
    }

    public function __construct(private string $token, private int $uid) {}
    private int $mid=0;
    private function call(string $method,array $args):array {
        $ch=curl_init('https://api.telegram.org/bot'.$this->token.'/'.$method);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_POSTFIELDS=>http_build_query($args)]);
        return json_decode((string)curl_exec($ch),true)?:[];
    }
    private function say(string $text,array $buttons=[]):void {
        $rows=[];
        $pair=[];
        foreach($buttons as $data=>$label) {
            $button=['text'=>$label,'callback_data'=>'dest:'.$data];
            $wide=mb_strlen($label)>17 || preg_match('/:(test|confirm|send|resume):?/',$data);
            if ($wide || str_contains($data,':back:')) {
                if ($pair) $rows[]=$pair;
                $pair=[];
            }
            $pair[]=$button;
            if ($wide || count($pair)===2) {$rows[]=$pair;$pair=[];}
        }
        if ($pair) $rows[]=$pair;
        $a=['chat_id'=>$this->uid,'text'=>$text,'disable_web_page_preview'=>'true','reply_markup'=>json_encode(['inline_keyboard'=>$rows])];
        if ($this->mid) {
            $r=$this->call('editMessageText',$a+['message_id'=>$this->mid]);
            if (!empty($r['ok']) || str_contains($r['description']??'','not modified')) return;
            if (($r['error_code']??0)===403) throw new RuntimeException();
        }
        $r=$this->call('sendMessage',$a);
        $this->mid=(int)($r['result']['message_id']??0);
        if (!$this->mid) throw new RuntimeException();
    }

    private function server(string $v):array {
        $v=trim($v);
        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i',$v)) $v='ftp://'.ltrim($v,'/');
        $p=parse_url($v);
        $host=rtrim(strtolower($p['host']??''),'.');
        if (!$p || !in_array(strtolower($p['scheme']),['ftp','ftps','http','https'],true)
            || isset($p['user']) || isset($p['pass']) || preg_match('/[\s\\\\]/u',$v)
            || (!filter_var($host,FILTER_VALIDATE_IP) && (!str_contains($host,'.') || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)))) {
            throw new DomainException('فقط دامنه یا IP سرور را بفرست، بدون نام کاربری و رمز.');
        }
        $port=$p['port']??21;
        if ($port<1 || $port>65535) throw new DomainException('پورت باید بین ۱ و ۶۵۵۳۵ باشد.');
        return [$host,$port,trim(rawurldecode($p['path']??''),'/')];
    }
    private function key():string {
        return hash_hmac('sha256','draft:'.$this->uid,$this->token,true);
    }
    public function handle(array $event):bool {
        $cb=$event['callback_query']??[];
        $m=$event['message']??$cb['message']??[];
        $uid=$this->uid;
        if (($m['chat']['type']??'')!=='private'||(int)$m['chat']['id']!==$uid) return false;
        $text=$event['message']['text']??'';
        $cmd=trim($text);
        $action=$cb?substr($cb['data'],5):match($cmd){
            '/panel','/destinations','👤 پنل من','مقصدها','/cancel'=>'home',
            '/ftp'=>'ftp','/email'=>'email','/newftp'=>'ftp:add','/newemail'=>'email:add',default=>''};
        $fromDownload=($cb['data']??'')==='my_destinations';
        if ($fromDownload) $action='home';
        $dir=dirname(__DIR__).'/tmp/destinations';
        if (!is_file($dir.'/profiles.sqlite') && !$action) return false;
        if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) throw new RuntimeException();
        $lock=fopen($dir.'/dialog-'.$uid.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException();
        $db=new PDO('sqlite:'.$dir.'/profiles.sqlite');
        $db->exec('PRAGMA busy_timeout=3000');
        $db->exec('CREATE TABLE IF NOT EXISTS dialogs(uid INTEGER PRIMARY KEY,expires INTEGER,data TEXT,last INTEGER)');
        $row=$db->query("SELECT * FROM dialogs WHERE uid=$uid")->fetch();
        $db->exec('DELETE FROM dialogs WHERE expires<'.time());
        if (!$row && !$action) return false;
        if ($row && !$action && !isset(json_decode($row['data'],true)['mid'])) {
            $db->exec("DELETE FROM dialogs WHERE uid=$uid");return false;
        }
        $state=$row?json_decode($row['data'],true):[];
        $this->mid=(int)($state['mid']??0);
        $mid=(int)$m['message_id'];
        if ($cb) {
            if (!$fromDownload && !$this->mid) $this->mid=$mid;
            $this->call('answerCallbackQuery',['callback_query_id'=>$cb['id']]);
        } elseif ($row || $action) {
            if ($row && $mid<=(int)$row['last']) return true;
            $ok=$this->call('deleteMessage',['chat_id'=>$uid,'message_id'=>$mid]);
            if (empty($ok['ok']) && $row) {
                $db->exec("DELETE FROM dialogs WHERE uid=$uid");
                $this->say('حذف پیام انجام نشد. پیام را دستی پاک کن. ثبت لغو شد.',['home'=>'پنل من']);
                return true;
            }
        }
        if ($row && ((int)$row['expires']<time() || empty($state['mid'])) && !$action) {
            $db->exec("DELETE FROM dialogs WHERE uid=$uid");
            $this->say('زمان فرم تمام شد. از پنل، پیش‌نویس را ادامه بده.',['home'=>'پنل من']);return true;
        }
        if (!$cb && $row && ($state['field']??'')==='password' && $cmd!=='/cancel') $action='';
        if (!$cb && $row && ($state['field']??'')==='folder' && $cmd==='/start') $action='';
        try { $d=new Destinations($uid); }
        catch(DomainException $e){$db->exec("DELETE FROM dialogs WHERE uid=$uid");$this->say('حساب فعال پیدا نشد. با مدیر تماس بگیر.');return true;}
        if ($cb && preg_match('/^(ftp|email):(pick|send):([a-f0-9]+)$/D',$action,$parts)) {
            $this->mid=$mid;
            if (empty($d->allowed[$parts[1]])) {$this->mid=0;$this->say('مجوز این سرویس غیرفعال است.');return true;}
            if ($parts[2]==='send' && function_exists('fastcgi_finish_request')) {
                echo '{"ok":true}';fastcgi_finish_request();
            }
            return $this->transfer($d,$parts[1],$parts[2],$parts[3]);
        }
        $db->exec('DELETE FROM drafts WHERE expires<'.time());
        if ($action && preg_match('/^(ftp|email):discard:([a-f0-9]+)$/D',$action,$match)) {
            if (!$row || $mid!==$this->mid || $match[2]!==($state['nonce']??'')) {$this->mid=0;$this->say('این دکمه قدیمی است.',['home'=>'پنل من']);return true;}
            $action=$match[1];
            $db->exec("DELETE FROM drafts WHERE uid=$uid AND kind='$action'");
        }
        if ($cmd==='/cancel' && $action==='home') $db->prepare('DELETE FROM drafts WHERE uid=? AND kind=?')->execute([$uid,$state['kind']??'']);
        if ($cb && preg_match('/^(ftp|email):(add|resume|fresh):[a-f0-9]{20}$/D',$action) && str_contains($action,':add:')) $this->mid=0;
        if ($action && !preg_match('/:(default|back|confirm|fix|test|field|suggest):/',$action)) $db->exec("DELETE FROM dialogs WHERE uid=$uid");
        if ($action==='home') {
            $buttons=[];
            if ($d->allowed['ftp']) $buttons['ftp']='🚀 سرورهای FTP';
            if ($d->allowed['email']) $buttons['email']='📧 ایمیل‌های من';
            $this->say($buttons?'👤 پنل من • یک سرویس را انتخاب کن.':'برای فعال‌سازی خدمات با مدیر تماس بگیر.',$buttons);
            return true;
        }
        [$k,$op,$id]=array_pad(explode(':',$action?:$state['kind']),3,'');
        if (empty($d->allowed[$k])) { $db->exec("DELETE FROM dialogs WHERE uid=$uid"); $this->say('دسترسی این سرویس فعال نیست.');return true; }
        $email=$k==='email';
        if ($action && !in_array($op,['add','fresh','edit','default','back','confirm','fix','field','suggest','resume','test'],true)) {
            if (in_array($op,['prefer','delete'],true)) $d->change(['kind'=>$k,'id'=>(int)$id,'action'=>$op]);
            if ($op==='pause') $db->exec("DELETE FROM verified WHERE id IN (SELECT id FROM targets WHERE uid=$uid AND kind='$k' AND id=".(int)$id.")");
            $buttons=[$k.':add'=>$email?'＋ افزودن ایمیل':'＋ افزودن FTP'];
            $out=$email?'📧 ایمیل‌های من':'🚀 سرورهای من';
            if ($db->query("SELECT 1 FROM drafts WHERE uid=$uid AND kind='$k' AND expires>=".time())->fetchColumn()) $buttons[$k.':resume']='📝 ادامه پیش‌نویس';
            foreach($db->query("SELECT t.id,label,address,preferred,checked,sent,failures FROM targets t LEFT JOIN verified v ON v.id=t.id WHERE uid=$uid AND kind='$k' ORDER BY preferred DESC,t.id") as $item) {
                $n=$item['id'];
                if ($op==='show' && $n==(int)$id) {
                    $out.="\n".$item['label']."\n".$item['address'];
                    $out.=$item['checked']?"\n🟢 فعال · ".date('Y/m/d H:i',(int)$item['checked']):"\n⚪ نیازمند آزمایش";
                    if ($item['sent']) $out.="\nآخرین ارسال ".date('Y/m/d H:i',(int)$item['sent']);
                    if ($item['failures']>=2 || ($item['checked'] && time()-$item['checked']>2592000)) $out.="\nآزمایش دوباره پیشنهاد می‌شود.";
                    $buttons=[$k.':edit:'.$n=>'آزمایش و ویرایش',$k.':prefer:'.$n=>'⭐ پیش‌فرض',$k.':ask:'.$n=>'حذف',$k=>'بازگشت'];if ($item['checked']) $buttons["$k:pause:$n"]='غیرفعال‌سازی';break;
                }
                if ($op==='ask' && $n==(int)$id) {
                    $out.="\n".$item['label'].' حذف شود؟';
                    $buttons=[$k.':delete:'.$n=>'بله، حذف شود',$k=>'لغو'];break;
                }
                $buttons[$k.':show:'.$n]=($item['checked']?($item['preferred']?'⭐ ':'🟢 '):'⚪ ').$item['label'];
            }
            $buttons['home']='پنل من';
            $this->say($out,$buttons);return true;
        }

        $fields=$email?['address'=>'آدرس ایمیل را بفرست. مثال user@example.com','label'=>'برای این ایمیل یک نام انتخاب کن.']:
            ['address'=>'آدرس سرور را بفرست. مثال ftp.example.com یا ftp.example.com:2121'.PHP_EOL.'اتصال امن FTPS صریح لازم است.',
             'label'=>'برای این سرور یک نام انتخاب کن.','folder'=>'فقط نام پوشه را بفرست. مثال download',
             'login'=>'نام کاربری FTP را بفرست.','password'=>'🔐 رمز FTP را بفرست. پیام پس از دریافت حذف می‌شود.'];
        $labels=['address'=>$email?'ایمیل':'آدرس سرور','label'=>'نام مقصد','folder'=>'پوشه','login'=>'نام کاربری','password'=>'رمز','otp'=>'کد'];
        $keys=array_keys($fields);
        $notice='';
        $draft="uid=$uid AND kind='$k'";
        $clear=function()use($db,$uid,$draft){
            $db->exec("DELETE FROM drafts WHERE $draft; DELETE FROM dialogs WHERE uid=$uid");
        };
        $receipt=preg_match('/^[a-f0-9]{20}$/D',$id)?$id:'';
        if (in_array($op,['add','edit'],true) && $db->query("SELECT 1 FROM drafts WHERE $draft")->fetchColumn()) {
            $options=["$k:resume:$receipt"=>'📝 ادامه پیش‌نویس'];
            if ($op==='add') $options["$k:fresh:$receipt"]='جایگزینی پیش‌نویس';
            $options[$k]='بازگشت';
            $this->say('یک پیش‌نویس داری. برای ویرایش مقصد دیگر ابتدا آن را تکمیل یا لغو کن.',$options);
            return true;
        }
        if ($op==='add' || $op==='fresh') {
            $state=['receipt'=>$receipt,'kind'=>$k,'id'=>0,'action'=>'save','field'=>'address'];
        } elseif ($op==='resume') {
            $saved=$db->query("SELECT data FROM drafts WHERE $draft AND expires>=".time())->fetchColumn();
            if (!$saved) {$this->say('پیش‌نویس منقضی شد.',[$k=>'بازگشت']);return true;}
            $state=json_decode($saved,true);
            if ($receipt) $state['receipt']=$receipt;
        } elseif ($op==='edit') {
            $item=$db->query("SELECT * FROM targets WHERE $draft AND id=".(int)$id)->fetch(PDO::FETCH_ASSOC);
            if (!$item) {$this->say('مقصد دیگر موجود نیست.',[$k=>'بازگشت']);return true;}
            $state=['field'=>'review','action'=>'save','sealed'=>$item['secret']]+$item;
            unset($state['secret']);
            if (isset($d->active($k)[(int)$id])) $state['renameOnly']=true;
        } elseif ($op && (!$row || $mid!==$this->mid || $k!==$state['kind'] || $id!==($state['nonce']??null) || $row['expires']<time())) {
            $this->mid=0;
            $this->say('این دکمه قدیمی است. از بخش مقصدها ادامه بده.',[$k=>'مقصدهای من']);
            return true;
        }
        $f=$state['field'];
        $pos=array_search($f,$keys,true);
        try {
            if ($op==='confirm' && $f==='review' && ($state['valid']??0)>time()) {
                if (!empty($state['renameOnly'])) {
                    $target=(int)$state['id'];
                    if (!isset($d->active($k)[$target])) throw new DomainException('مقصد تغییر کرده است. دوباره آزمایش کن.');
                    $db->prepare("UPDATE targets SET label=? WHERE $draft AND id=?")->execute([$state['label'],$target]);
                    $clear();
                    $this->say('✅ نام مقصد تغییر کرد.',[$k=>'مقصدهای من']);
                    return true;
                }
                $payload=$state;
                if (!$email) $payload['password']=$d->encrypt($state['sealed'],true);
                $d->change($payload,true);
                $clear();
                $options=[$k=>'مقصدهای من','home'=>'پنل من'];
                $msg='✅ '.$state['label'].' فعال شد.';
                if (!empty($state['receipt'])) {
                    $check=$db->prepare('SELECT name,path FROM receipts WHERE code=? AND uid=? AND expires>=?');
                    $check->execute([$state['receipt'],$uid,time()]);
                    $file=$check->fetch();
                    if ($file && is_file($file['path'])) {
                        $msg.="\n📄 ".$file['name'];
                        $options=[$k.':pick:'.$state['receipt']=>'ارسال فایل قبلی']+$options;
                    } else $msg.="\nفایل قبلی حذف یا منقضی شده.";
                }
                $this->say($msg,$options);
                return true;
            } elseif ($op==='test' && in_array($f,['review','otp'],true)) {
                $d->limit($k,$email?60:10,$email?10:30);
                unset($state['valid'],$state['hash'],$state['renameOnly']);
                $this->say($email?'📨 در حال ارسال کد…':"🔍 بررسی اتصال امن و ورود…\nسپس نوشتن، تغییر نام و حذف فایل آزمایشی");
                if ($email) {
                    $otp=(string)random_int(100000,999999);
                    Outbound::email($state['address'],'Email verification',"Your confirmation code is $otp. Expires in 5 minutes. Do not share it.");
                    $state['hash']=hash_hmac('sha256',$otp,$this->key());
                    $state['until']=time()+300;
                    $state['tries']=0;
                    $state['field']='otp';
                } else {
                    Outbound::upload(['password'=>$d->encrypt($state['sealed'],true)]+$state);
                    $state['valid']=time()+600;
                }
            } elseif ($op==='fix') {
                $state['field']='choose';
            } elseif ($op==='field' && $f==='choose') {
                $choice=explode(':',$action)[3]??'';
                if (!isset($fields[$choice])) return true;
                $state['field']=$choice;
                $state['single']=true;
            } elseif ($op==='back') {
                if ($f==='otp') unset($state['hash']);
                if (!empty($state['single']) || $pos===false) {
                    $state['field']='review';unset($state['single']);
                } else $state['field']=$keys[max(0,$pos-1)];
            } elseif (!$action && $f==='otp') {
                if (empty($state['hash']) || time()>$state['until'] || ++$state['tries']>5) {
                    unset($state['hash']);$state['field']='review';
                    throw new DomainException('کد منقضی شده. کد تازه بگیر.');
                }
                $code=strtr($cmd,array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'),range(0,9)));
                if (!hash_equals($state['hash'],hash_hmac('sha256',$code,$this->key()))) {
                    if ($state['tries']>=5) {unset($state['hash']);$state['field']='review';}
                    throw new DomainException('کد صحیح نیست. '.(5-$state['tries']).' تلاش باقی مانده.');
                }
                unset($state['hash']);
                $state['valid']=time()+600;$state['field']='review';
            } elseif ((!$action || in_array($op,['default','suggest'],true)) && $pos!==false) {
                $v=$f==='password'?$text:$cmd;
                if ($op==='default' && $f==='folder') $v='/';
                if ($op==='suggest') $v=$f==='folder'?($state['suggest']??''):mb_substr($state['address'],0,60);
                if ($v==='' || strlen($v)>512 || preg_match('/[\x00-\x1f]/',$v)) throw new DomainException('یک مقدار معتبر و تک‌خطی بفرست.');
                if ($f==='address') {
                    if ($email) {
                        if (strlen($v)>254 || !filter_var($v,FILTER_VALIDATE_EMAIL)) throw new DomainException('آدرس ایمیل را بررسی کن.');
                    } else {
                        [$v,$port,$path]=$this->server($v);
                        $state['port']=$port;$state['suggest']=$path;
                        if (!empty($state['single'])) {
                            unset($state['sealed']);
                            $state['needPassword']=true;
                        }
                    }
                }
                if ($f==='folder') {
                    $v='/'.trim(preg_replace('~/+~','/',$v),'/');
                    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f\\\\]~',$v)) throw new DomainException('نام پوشه را بدون نقطه‌های مسیر بفرست.');
                }
                if ($f==='label') {
                    if (mb_strlen($v)>60 || !$v) throw new DomainException('نامی کوتاه‌تر از ۶۱ حرف انتخاب کن.');
                    $q=$db->prepare("SELECT 1 FROM targets WHERE $draft AND label=? AND id<>?");
                    $q->execute([$v,$state['id']]);
                    if ($q->fetchColumn()) throw new DomainException('این نام استفاده شده. نام دیگری بفرست.');
                }
                if ($f!=='label') unset($state['valid'],$state['hash'],$state['renameOnly']);
                elseif (!empty($state['renameOnly'])) $state['valid']=time()+600;
                if ($f==='password') $state['sealed']=$d->encrypt($v);
                else $state[$f]=$v;
                $notice='✅ '.$labels[$f].' در پیش‌نویس ذخیره شد.';
                $state['field']=!empty($state['single'])?'review':($keys[$pos+1]??'review');
                if (!empty($state['needPassword'])) {
                    $state['field']='password';unset($state['needPassword'],$state['single']);
                } else unset($state['single']);
            }
        } catch(Throwable $e) {
            $notice=$this->problem($d,$e,$k.' '.($op?:$f));
        }
        $f=$state['field'];
        $nonce=$state['nonce']=bin2hex(random_bytes(6));
        $buttons=[];
        $title=$email?'📧 ایمیل':'🗄 FTP';
        if ($f==='review') {
            $valid=($state['valid']??0)>time();
            $out=$title.($valid?' · ✅ آزمایش موفق':' · 📝 پیش‌نویس')."\n".$state['label']."\n".$state['address'];
            if (!$email) $out.=':'.$state['port']."\n📁 ".$state['folder']."\n👤 ".$state['login']."\n🔐 ••••••••";
            if ($valid) $buttons["$k:confirm:$nonce"]='✅ تأیید نهایی و فعال‌سازی';
            $buttons["$k:test:$nonce"]=$email?'📨 ارسال کد تأیید':'🔍 آزمایش اتصال و نوشتن';
            $buttons["$k:fix:$nonce"]='✏️ ویرایش';
        } elseif ($f==='choose') {
            $out='کدام مورد را اصلاح کنیم؟';
            foreach ($keys as $field) $buttons["$k:field:$nonce:$field"]=$labels[$field];
            $buttons["$k:back:$nonce"]='بازگشت';
        } elseif ($f==='otp') {
            $out="📧 ".$state['address']."\nکد شش‌رقمی را بفرست. اعتبار کد ۵ دقیقه است.";
            $buttons["$k:test:$nonce"]='ارسال مجدد پس از یک دقیقه';
            $buttons["$k:back:$nonce"]='بازگشت';
        } else {
            $step=array_search($f,$keys,true)+1;
            $out=$title.' · '.str_repeat('▰',$step).str_repeat('▱',count($keys)-$step)." $step از ".count($keys)."\n".$fields[$f];
            if ($f==='label') $buttons["$k:suggest:$nonce"]='استفاده از آدرس';
            if ($f==='folder') {
                if (!empty($state['suggest'])) $buttons["$k:suggest:$nonce"]='📁 '.mb_substr($state['suggest'],0,45);
                $buttons["$k:default:$nonce"]='📁 پوشه اصلی';
            }
            if ($step>1 || !empty($state['single'])) $buttons["$k:back:$nonce"]='🔙 بازگشت';
        }
        if (isset($buttons["$k:back:$nonce"])) {
            unset($buttons["$k:back:$nonce"]);
            if (count($buttons)%2===1 && $f!=='otp') $buttons[$k]='ذخیره برای بعد';
            $buttons["$k:back:$nonce"]='🔙 بازگشت';
        } else $buttons[$k]='ذخیره برای بعد';

        $buttons["$k:discard:$nonce"]='❌ انصراف';
        $this->say(($notice?$notice."\n\n":'').$out,$buttons);
        $state['mid']=$this->mid;
        $json=json_encode($state,JSON_THROW_ON_ERROR);
        $db->prepare('INSERT OR REPLACE INTO drafts VALUES(?,?,?,?)')->execute([$uid,$k,$json,time()+86400]);
        $db->prepare('INSERT OR REPLACE INTO dialogs(uid,expires,data,last) VALUES(?,?,?,?)')->execute([$uid,time()+600,$json,max($mid,(int)($row['last']??0))]);
        return true;
    }
}

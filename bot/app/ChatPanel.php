<?php
declare(strict_types=1);
require_once __DIR__.'/Destinations.php';

final class ChatPanel {
    public function __construct(private string $token, private int $uid) {}
    private function api(string $method,array $args): bool {
        $ch=curl_init('https://api.telegram.org/bot'.$this->token.'/'.$method);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_POSTFIELDS=>$args]);
        return !empty(json_decode((string)curl_exec($ch),true)['ok']);
    }
    public function say(string $text,array $buttons=[]): void {
        $args=['chat_id'=>$this->uid,'text'=>$text];
        foreach($buttons as $data=>$label) $rows[]=[['text'=>$label,'callback_data'=>'dest:'.$data]];
        if ($buttons) $args['reply_markup']=json_encode(['inline_keyboard'=>$rows]);
        if (!$this->api('sendMessage',$args)) error_log('chat_panel_reply_failed');
    }
    public function handle(array $event): bool {
        $cb=$event['callback_query']??[];
        $m=$event['message']??$cb['message']??[];
        if (($m['chat']['type']??'')!=='private'||(int)$m['chat']['id']!==$this->uid) return false;
        $text=$event['message']['text']??'';
        $cmd=trim($text);
        $action=$cb?substr($cb['data'],5):match($cmd){
            '/start','/panel','/destinations','👤 پنل من','مقصدها','/cancel'=>'home',
            '/ftp'=>'ftp','/email'=>'email','/newftp'=>'ftp:add','/newemail'=>'email:add',default=>''};
        if (($cb['data']??'')==='my_destinations') $action='home';
        if ($cb) $this->api('answerCallbackQuery',['callback_query_id'=>$cb['id']]);
        $uid=$this->uid;
        $dir=dirname(__DIR__).'/tmp/destinations';
        if (!is_dir($dir) && !$action) return false;
        if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) throw new RuntimeException();
        $lock=fopen($dir.'/dialog-'.($uid%64).'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException();
        $db=new PDO('sqlite:'.dirname(__DIR__).'/tmp/destinations/profiles.sqlite');
        $db->exec('PRAGMA busy_timeout=3000');
        $db->exec('CREATE TABLE IF NOT EXISTS dialogs(uid INTEGER PRIMARY KEY, expires INTEGER, data TEXT, last INTEGER)');
        $db->exec('DELETE FROM dialogs WHERE expires<'.time());
        $row=$db->query("SELECT * FROM dialogs WHERE uid=$uid")->fetch();
        if (!$action && !$row) return false;
        if (!$action && ($row['expires']??0)<time()) return true;
        $state=$row?json_decode($row['data'],true):[];
        if (!$action && (int)$m['message_id']<=(int)$row['last']) return true;
        if (!$action && ($state['field']??'')==='password') {
            if (!$this->api('deleteMessage',['chat_id'=>$uid,'message_id'=>$m['message_id']])) {
                $this->say('حذف پیام رمز ممکن نشد. پیام را دستی حذف کنید و دوباره تلاش کنید.',['home'=>'لغو']);
                return true;
            }
        }
        try { $d=new Destinations($uid); }
        catch(DomainException $e){$this->say('حساب فعال پیدا نشد. با مدیر تماس بگیرید.');return true;}
        if ($action && !preg_match('/:(default|back|confirm):/',$action)) $db->exec("DELETE FROM dialogs WHERE uid=$uid");
        if ($action==='home') {
            $buttons=[];
            if ($d->allowed['ftp']) $buttons['ftp']='🚀 سرورهای FTP';
            if ($d->allowed['email']) $buttons['email']='📧 ایمیل‌های من';
            $this->say($buttons?'👤 پنل من • یک سرویس را انتخاب کن.':'برای فعال‌سازی خدمات با مدیر تماس بگیر.',$buttons);
            return true;
        }
        [$k,$op,$id]=array_pad(explode(':',$action?:$state['kind']),3,'');
        if (empty($d->allowed[$k])) { $this->say('دسترسی این سرویس فعال نیست.');return true; }
        $email=$k==='email';
        $fields=$email?[
            'label'=>"بیا یک ایمیل اضافه کنیم. چه اسمی برایش بگذاریم؟\nمثلاً «شخصی» یا «محل کار».",
            'address'=>"حالا نشانی ایمیل گیرنده را بفرست.\nمثلاً name@example.com",
            'review'=>''
        ]:[
            'label'=>"بیا یک سرور FTP اضافه کنیم. چه اسمی برایش بگذاریم؟\nمثلاً «هاست دانلود». این نام را فقط برای انتخاب سرور می‌بینی.",
            'address'=>"آدرس سرور را بفرست. دامنه یا IP کافی است.\nمثلاً ftp.example.com",
            'port'=>"سرورت از چه پورتی استفاده می‌کند؟\nاگر پورت معمولی FTP است، دکمهٔ ۲۱ را بزن.",
            'folder'=>"فایل‌ها در کدام پوشه ذخیره شوند؟\nمثلاً /uploads یا پوشهٔ اصلی را انتخاب کن.",
            'login'=>"حالا نام کاربری حساب FTP را بفرست.\nمثلاً uploader@example.com",
            'review'=>'',
            'password'=>"مرحلهٔ آخر، رمز حساب FTP را در یک پیام بفرست.\nربات بعد از دریافت، پیام رمز را حذف می‌کند. برای لغو /cancel را بزن."
        ];
        if ($action && !in_array($op,['add','edit','default','back','confirm'],true)) {
            if (in_array($op,['prefer','delete'],true)) $d->change(['kind'=>$k,'id'=>(int)$id,'action'=>$op]);
            $buttons=[$k.':add'=>$email?'＋ افزودن ایمیل':'＋ افزودن FTP'];
            $out=$email?'📧 ایمیل‌های من':'🚀 سرورهای من';
            foreach($db->query("SELECT id,label,address,preferred FROM targets WHERE uid=$uid AND kind='$k' ORDER BY preferred DESC,id") as $item) {
                $n=$item['id'];
                if ($op==='show' && $n==(int)$id) {
                    $out.="\n".$item['label']."\n".$item['address'];
                    $buttons=[$k.':edit:'.$n=>'ویرایش',$k.':prefer:'.$n=>'⭐ پیش‌فرض',$k.':ask:'.$n=>'حذف',$k=>'بازگشت'];break;
                }
                if ($op==='ask' && $n==(int)$id) {
                    $out.="\n".$item['label'].' حذف شود؟';
                    $buttons=[$k.':delete:'.$n=>'بله، حذف شود',$k=>'لغو'];break;
                }
                $buttons[$k.':show:'.$n]=($item['preferred']?'⭐ ':'').$item['label'];
            }
            $buttons['home']='پنل من';
            $this->say($out,$buttons);return true;
        }
        if ($action && in_array($op,['add','edit'],true)) {
            $state=['kind'=>$k,'field'=>'label','id'=>$op==='edit'?(int)$id:0,'action'=>'save'];
        } elseif ($op==='back' || $op==='confirm') {
            if (!$id || ($state['kind']??'')!==$k || ($state['nonce']??'')!==$id) {
                $this->say('این دکمه قدیمی است. از آخرین پیام استفاده کن.');return true;
            }
            if ($op==='back') {
                $state['field']=array_keys($fields)[max(0,array_search($state['field'],array_keys($fields),true)-1)];
            } elseif ($state['field']==='review') {
                $state['field']=$email?null:'password';
            }
        } else {
            $f=$state['field']??'';
            if ($f==='review') { $this->say('برای ادامه از دکمهٔ تأیید در پیام قبلی استفاده کن.');return true; }
            if ($op==='default') {
                if (($state['kind']??'')!==$k || $id!==$f || !in_array($f,['port','folder'],true)) return true;
                $text=$f==='port'?'21':'/';
            }
            $value=$f==='password'?$text:trim($text);
            if ($f==='port') $value=strtr($value,array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'),str_split('0123456789')));
            $valid=$value!=='' && !preg_match('/[\x00\r\n]/',$value) && match($f){
                'label'=>mb_strlen($value)<=60,
                'address'=>$email?filter_var($value,FILTER_VALIDATE_EMAIL):(filter_var($value,FILTER_VALIDATE_IP)||filter_var($value,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)),
                'port'=>ctype_digit($value)&&(int)$value>0&&(int)$value<=65535,
                default=>true};
            if (!$valid) { $this->say("این مقدار درست نیست.\n".$fields[$f],[$k.':back:'.($state['nonce']??'')=>'بازگشت','home'=>'لغو']);return true; }
            if ($f==='label') {
                $check=$db->prepare('SELECT 1 FROM targets WHERE uid=? AND kind=? AND label=? AND id<>?');
                $check->execute([$uid,$k,$value,$state['id']]);
                if ($check->fetchColumn()) { $this->say('این اسم را قبلاً انتخاب کرده‌ای. یک اسم دیگر بفرست.',['home'=>'لغو']);return true; }
            }
            $state[$f]=$value;
            $state['field']=array_keys($fields)[array_search($f,array_keys($fields),true)+1]??null;
        }
        if (!$state['field']) {
                $db->exec("DELETE FROM dialogs WHERE uid=$uid");
                try { $d->change($state); $this->say('✅ مقصد ذخیره شد.',[''.$k=>'مشاهده مقصدها','home'=>'پنل من']); }
                catch(Throwable $e){$this->say('ذخیره نشد. نام تکراری یا مشکل ذخیره‌سازی را بررسی کن.',[$k=>'بازگشت']);}
                return true;
            }
        $state['nonce']=bin2hex(random_bytes(5));
        $db->prepare('INSERT OR REPLACE INTO dialogs VALUES(?,?,?,?)')->execute([$uid,time()+600,json_encode($state),(int)$m['message_id']]);
        $f=$state['field'];
        $buttons=['home'=>'لغو'];
        if ($f!=='label') $buttons=[$k.':back:'.$state['nonce']=>'بازگشت']+$buttons;
        if ($f==='review') {
            $fields[$f]="مشخصات درست است؟\n\nنام · ".$state['label']."\n".($email?'ایمیل':'سرور').' · '.$state['address'];
            if (!$email) $fields[$f].="\nپورت · ".$state['port']."\nپوشه · ".$state['folder']."\nنام کاربری · ".$state['login'];
            $buttons=[$k.':confirm:'.$state['nonce']=>$email?'✅ تأیید و ذخیره':'✅ تأیید و ورود رمز']+$buttons;
        }
        if (in_array($f,['port','folder'],true)) $buttons=[$k.':default:'.$f=>$f==='port'?'پورت ۲۱':'پوشهٔ اصلی /']+$buttons;
        $step=array_search($f,array_keys($fields),true)+1;
        $this->say(($email?'📧 ایمیل':'🚀 FTP').' · '.$step.' از '.count($fields)."\n\n".$fields[$f],$buttons);
        return true;
    }
}

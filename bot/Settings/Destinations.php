<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/Destinations.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'self' 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
$admin=isset($_GET['user']);
if (!$admin) {
    session_name('DestinationSession');
    session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
}
session_start();
if ($admin && ($_SESSION['is_authenticated'] ?? false)!==true) { http_response_code(403); exit; }
$kind=($_GET['kind']??'')==='email'?'email':'ftp';
if (!$admin && $_SERVER['REQUEST_METHOD']==='GET' && !isset($_GET['open'])) {
    echo '<meta charset="utf-8"><form method="post"><input type="hidden" name="ticket"></form><script>document.forms[0].ticket.value=location.hash.slice(1);history.replaceState(null,"",location.pathname+location.search);document.forms[0].submit()</script>';
    exit;
}
try {
    if (!$admin && isset($_POST['ticket'])) {
        [$uid,$key]=array_pad(explode('.',$_POST['ticket'],2),2,'');
        $d=new Destinations((int)$uid);
        $q=$d->db->prepare('DELETE FROM tickets WHERE uid=? AND hash=? AND expires>=?');
        $q->execute([(int)$uid,hash('sha256',$key),time()]);
        if ($q->rowCount()!==1) throw new DomainException();
        session_regenerate_id(true);
        $_SESSION=['uid'=>(int)$uid,'until'=>time()+600];
        header('Location: Destinations.php?open=1&kind='.$kind, true,303); exit;
    }
    if (!$admin && ($_SESSION['until']??0)<time()) throw new DomainException();
    $uid=(int)($admin?$_GET['user']:$_SESSION['uid']);
    $d=new Destinations($uid);
} catch(Throwable $e) { http_response_code(403); exit('دسترسی معتبر نیست. وضعیت کاربر را بررسی کنید یا از ربات لینک جدید بگیرید.'); }
$base='Destinations.php?'.($admin?'user='.$uid:'open=1');
$csrf=$_SESSION['dest_csrf']??=bin2hex(random_bytes(24));
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hash_equals($csrf,$_POST['csrf']??'')) { http_response_code(403); exit; }
    try {
        if ($admin && !$d->manager && in_array($_POST['action'],['grant','upgrade'],true)) {
            $d->db->prepare('INSERT OR REPLACE INTO grants VALUES(?,?,?)')->execute($_POST['action']==='upgrade'?[$uid,1,1]:[$uid,(int)isset($_POST['ftp']),(int)isset($_POST['email'])]);
        } else $d->change($_POST);
        $_SESSION['notice']='تغییرات ذخیره شد.';
        if ($admin && $_POST['action']==='grant' && !isset($_POST['ftp']) && isset($_POST['email'])) $kind='email';
        header('Location: '.$base.'&kind='.$kind,true,303);exit;
    } catch(Throwable $e) { $_SESSION['notice']='ذخیره نشد. مجوز، تکراری نبودن نام، نشانی و رمز را بررسی کنید.'; }
}
function esc($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function fields($action,$id=0){
    global $csrf,$kind;
    echo "<input type=hidden name=csrf value='$csrf'><input type=hidden name=kind value='$kind'><input type=hidden name=id value='$id'><input type=hidden name=action value='$action'>";
}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت مقصدها</title><link rel="stylesheet" href="ui.css?v=rc4"><style>
body{background:#f2f6fb;color:#173451;font:16px/1.9 Tahoma,sans-serif;max-width:680px;margin:0 auto!important;padding:16px}
section,details{background:white;border:1px solid #dae4ed;border-radius:16px;padding:18px;margin:14px 0}
input:not([type=checkbox]){width:100%;padding:10px;box-sizing:border-box;font:inherit;border:1px solid #b8cddd;border-radius:9px}
button,a{display:inline-block;background:var(--tm-blue);color:white;border:0;border-radius:9px;padding:7px 13px;text-decoration:none;margin:5px 0;font:inherit}
.inline{display:inline}small{color:#49647c}button.danger{background:var(--tm-red)}bdi{overflow-wrap:anywhere}summary{cursor:pointer}
section{box-shadow:var(--tm-shadow);border-color:var(--tm-line)}button,a{max-width:100%;white-space:normal}a:hover{color:white;background:var(--tm-blue-dark)}button:not(.danger){background:var(--tm-green)}details{padding:12px}summary{font-weight:bold}label{display:block;margin:8px 0}input{min-width:0}h2{font-size:1.15rem}body{overflow-wrap:anywhere}</style>
<?php if($admin): ?><a href="UserManager_edit.php">بازگشت به کاربران</a><?php endif ?>
<?php if (!$d->allowed[$kind] && in_array(true,$d->allowed,true)) $kind=$d->allowed['ftp']?'ftp':'email'; ?>
<h2><?= $admin?'خدمات کاربر':'پنل شخصی من' ?> · <?= $uid ?></h2>
<small>نسخه آزمایشی · ثبت مقصد فعال است. ارسال فایل در این نسخه انجام نمی‌شود.</small>
<p role=status><?=esc($_SESSION['notice']??'')?></p><?php unset($_SESSION['notice']); ?>
<?php if ($admin): ?>
<section><strong>دسترسی خدمات</strong>
<?php if($d->manager): ?> · دسترسی کامل مدیر
<?php else: ?>
<?php if (!$d->allowed['ftp'] || !$d->allowed['email']): ?>
<form method=post><?php fields('upgrade'); ?><button>ارتقای کاربر · فعال‌سازی FTP و ایمیل</button></form>
<?php else: ?><p>✅ کاربر ارتقایافته · هر دو سرویس فعال‌اند</p><?php endif ?>
<small>برای تغییر جداگانهٔ دسترسی‌ها تیک هر سرویس را تنظیم کنید. کاربر با /start وارد پنل خودش می‌شود.</small>
<form method=post><?php fields('grant'); ?>
<?php foreach(['ftp'=>'FTP','email'=>'ایمیل'] as $k=>$label): ?>
<label><input type=checkbox name="<?=$k?>" <?=$d->allowed[$k]?'checked':''?>> <?=$label?></label>
<?php endforeach ?><button>ذخیره دسترسی</button></form><?php endif ?></section>
<details><summary>امکانات هاست</summary>
<?php foreach(['FTP'=>'ftp_connect','FTPS'=>'ftp_ssl_connect','رمزنگاری'=>'sodium_crypto_secretbox','سوکت ایمیل'=>'stream_socket_client','اتصال TLS'=>'stream_socket_enable_crypto'] as $name=>$fn): ?>
<div><?=$name?> · <?=function_exists($fn)?'موجود':'ناموجود'?></div><?php endforeach ?>
SQLite · فعال<br>محدودیت حافظه · <?=esc(ini_get('memory_limit'))?><br>زمان اجرای PHP · <?=esc(ini_get('max_execution_time'))?> ثانیه<br>
<small>این گزارش امکانات PHP را نشان می‌دهد. اتصال خروجی به مقصد بررسی نشده است.</small></details>
<?php endif ?>
<?php foreach(['ftp'=>'FTP','email'=>'ایمیل'] as $k=>$label) if($d->allowed[$k]): ?>
<a href="<?=esc($base.'&kind='.$k)?>"><?=$label?></a>
<?php endif ?>
<?php if(!$d->allowed[$kind]) exit('<p>هنوز دسترسی فعالی وجود ندارد.</p>'); ?>
<h3><?=$kind==='ftp'?'سرورهای FTP':'نشانی‌های ایمیل'?></h3>
<?php $rows=$d->db->query("SELECT id,label,address,port,login,folder,preferred FROM targets WHERE uid=$uid AND kind='$kind' ORDER BY preferred DESC,id")->fetchAll(PDO::FETCH_ASSOC);
$rows[]=[];
foreach($rows as $r): $id=(int)($r['id']??0); ?>
<section>
<?php if($id): ?><strong><?=esc($r['label'])?> <?=$r['preferred']?'★ پیش‌فرض':''?></strong><br><bdi><?=esc($r['address'])?></bdi><br>
<?php if(!$r['preferred']): ?><form class=inline method=post><?php fields('prefer',$id); ?><button>انتخاب پیش‌فرض</button></form><?php endif ?>
<form class=inline method=post onsubmit="return confirm('مقصد حذف شود؟')"><?php fields('delete',$id); ?><button class=danger>حذف</button></form>
<?php endif ?>
<details <?=$id?'':'open'?>><summary><?=$id?'ویرایش':($kind==='ftp'?'＋ افزودن سرور FTP':'＋ افزودن نشانی ایمیل')?></summary>
<form method=post><?php fields('save',$id); ?>
<label>نام دلخواه<input name=label maxlength=60 required value="<?=esc($r['label']??'')?>"></label>
<label><?=$kind==='ftp'?'دامنه یا IP':'ایمیل گیرنده'?><input dir=ltr name=address type="<?=$kind==='ftp'?'text':'email'?>" required value="<?=esc($r['address']??'')?>"></label>
<?php if($kind==='ftp'): ?>
<label>پورت<input dir=ltr type=number min=1 max=65535 required name=port value="<?=$r['port']??21?>"></label>
<label>نام کاربری<input dir=ltr required name=login value="<?=esc($r['login']??'')?>"></label>
<label>پوشه<input dir=ltr required name=folder value="<?=esc($r['folder']??'/')?>"></label>
<label>رمز عبور<input dir=ltr type=password autocomplete=new-password name=password <?=$id?'':'required'?>></label>
<?php if($id): ?><small>برای حفظ رمز، خالی بگذارید. تغییر سرور، پورت یا نام کاربری به ورود مجدد رمز نیاز دارد.</small><?php endif ?>
<?php endif ?><button>ذخیره مقصد</button></form></details></section>
<?php endforeach ?></html>
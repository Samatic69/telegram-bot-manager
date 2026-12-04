<?php
declare(strict_types=1);
header('Cache-Control: no-store');
ini_set('display_errors','0');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {http_response_code(400);exit('نصب را با HTTPS باز کنید.');}
$root=__DIR__;
$configPath=$root.'/Settings/config.php';
$config=require $configPath;
$setup=$root.'/tmp/setup-key.php';
$lock=fopen($root.'/tmp/setup.lock','c');
if (!$lock || !flock($lock,LOCK_EX)) exit('پوشه tmp قابل نوشتن نیست.');
if (is_file($root.'/tmp/installed.lock') || (!str_contains((string)$config['telegram']['API_KEY'],'REPLACE_WITH') && !is_file($setup))) exit('نصب قبلاً انجام شده است.');
if (!is_file($setup)) {
    $key=bin2hex(random_bytes(16));
    if(file_put_contents($setup,"<?php return ".var_export($key,true).";")===false) exit('ساخت کلید نصب ناموفق بود.');
    chmod($setup,0600);
}
$checks=['PHP 8.3 یا بالاتر'=>PHP_VERSION_ID>=80300,'کتابخانه Nutgram'=>is_file($root.'/vendor/autoload.php'),'پوشه تنظیمات'=>is_writable($root.'/Settings')];
foreach(['pdo_sqlite','mbstring','curl','fileinfo'] as $ext) $checks[$ext]=extension_loaded($ext);
$error='';
function writeSetting(string $path,array $value): void {
    $temp=tempnam(dirname($path),'.setup');
    if(!$temp || file_put_contents($temp,"<?php return ".var_export($value,true).";\n")===false || !rename($temp,$path)) throw new RuntimeException('ذخیره تنظیمات انجام نشد.');
}
function tg(string $token,string $method,array $params): array {
    $ch=curl_init("https://api.telegram.org/bot".$token."/".$method);
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12]);
    $r=json_decode((string)curl_exec($ch),true);curl_close($ch);
    if(empty($r['ok'])) throw new RuntimeException($method==='getMe'?'توکن یا اتصال هاست به تلگرام را بررسی کنید.':'ثبت وب‌هوک انجام نشد. نشانی HTTPS را بررسی و دوباره تلاش کنید.');
    return $r['result'] instanceof stdClass ? (array)$r['result'] : (array)$r['result'];
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
    if(!hash_equals(require $setup,(string)($_POST['key']??''))) throw new RuntimeException('کلید نصب صحیح نیست.');
    if(in_array(false,$checks,true)) throw new RuntimeException('موارد ناقص بالا را برطرف کنید.');
    $token=trim($_POST['token']??'');$user=ltrim(trim($_POST['user']??''),'@');$id=filter_var($_POST['id']??'',FILTER_VALIDATE_INT);
    $url=rtrim(trim($_POST['url']??''),'/');
    if(!preg_match('/^\d+:[A-Za-z0-9_-]+$/D',$token)||!preg_match('/^\w{3,32}$/D',$user)||!$id||$id<1||!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https') throw new RuntimeException('مشخصات مدیر، توکن و نشانی پوشه را بررسی کنید.');
    require_once $root.'/vendor/autoload.php';
    require_once $root.'/app/WorkQueue.php';new WorkQueue();
    $me=tg($token,'getMe',[]);
    $config['telegram']=['API_KEY'=>$token,'webhook_secret'=>bin2hex(random_bytes(24))];
    $config['tmp']['web_base']=$url.'/tmp';
    $config['log']['size_file_pr']=$config['log']['size_file_tl'];
    writeSetting($root.'/Settings/UserManager.php',['users'=>[['id'=>$id,'username'=>$user,'role'=>'owner','status'=>'active']]]);
    writeSetting($configPath,$config);
    tg($token,'setWebhook',['url'=>$url.'/bot.php','secret_token'=>$config['telegram']['webhook_secret'],'allowed_updates'=>'["message","callback_query"]']);
    if(file_put_contents($root.'/tmp/installed.lock','installed')===false)throw new RuntimeException('قفل نصب ذخیره نشد.');
    unlink($setup);header('Location: Settings/login.php');exit;
 }catch(Throwable $e){$error=$e instanceof RuntimeException && get_class($e)===RuntimeException?$e->getMessage():'راه‌اندازی انجام نشد. تنظیمات و دسترسی پوشه‌ها را بررسی کنید.';}
}
?>
<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب ربات</title>
<style>body{max-width:38rem;margin:2rem auto;padding:1rem;font:1rem/1.8 Tahoma,sans-serif}input,button{display:block;padding:.65rem;box-sizing:border-box;width:100%}label{display:block;margin:1rem 0}</style>
<h1>راه‌اندازی ربات</h1><?php foreach($checks as $k=>$ok) echo '<div>'.($ok?'✓ ':'✗ ').htmlspecialchars($k).'</div>';?>
<p role="alert"><?=htmlspecialchars($error)?></p><p>در فایل‌منیجر، فایل tmp/setup-key.php را باز کنید و مقدار بین دو علامت نقل‌قول را کپی کنید. ابتدا در تلگرام به ربات خودتان /start بفرستید تا رمز ورود برایتان قابل ارسال باشد.</p>
<form method="post"><label>کلید نصب<input required name="key" type="password"></label><label>توکن BotFather<input required name="token" type="password"></label>
<label>نام کاربری تلگرام مدیر<input required name="user"></label><label>شناسه عددی تلگرام مدیر<input required name="id" inputmode="numeric"></label><label>نشانی کامل پوشه ربات، مانند https://example.com/bot<input dir="ltr" type="url" required name="url"></label><button>اتصال به تلگرام و تکمیل نصب</button></form></html>

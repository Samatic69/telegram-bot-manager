<?php
declare(strict_types=1);
header('Cache-Control: no-store');
ini_set('display_errors','0');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {http_response_code(400);exit('نصب را با HTTPS باز کنید.');}
$root=__DIR__;
$appVersion=trim((string)@file_get_contents($root.'/VERSION'));
$appVersion=$appVersion!==''?$appVersion:'نامشخص';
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
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>18]);
    $raw=curl_exec($ch);$curlError=curl_error($ch);$http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if($raw===false) throw new RuntimeException('ارتباط خروجی هاست با تلگرام برقرار نشد. cURL و دسترسی HTTPS خروجی را بررسی کنید. '.($curlError!==''?'جزئیات: '.$curlError:''));
    $r=json_decode((string)$raw,true);
    if(!is_array($r)) throw new RuntimeException('پاسخ تلگرام قابل خواندن نبود (HTTP '.$http.').');
    if(empty($r['ok'])) {
        $description=(string)($r['description']??'');
        if($method==='getMe') throw new RuntimeException('توکن ربات یا اتصال هاست به تلگرام معتبر نیست. '.($description!==''?'پاسخ تلگرام: '.$description:''));
        throw new RuntimeException('تلگرام درخواست '.$method.' را نپذیرفت. '.($description!==''?'پاسخ تلگرام: '.$description:'HTTP '.$http));
    }
    return (array)$r['result'];
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
    if(!hash_equals(require $setup,(string)($_POST['key']??''))) throw new RuntimeException('کلید نصب صحیح نیست.');
    if(in_array(false,$checks,true)) throw new RuntimeException('موارد ناقص بالا را برطرف کنید.');
    $token=trim($_POST['token']??'');$user=ltrim(trim($_POST['user']??''),'@');$id=filter_var($_POST['id']??'',FILTER_VALIDATE_INT);
    $url=rtrim(trim($_POST['url']??''),'/');
    $urlParts=parse_url($url);
    if(!preg_match('/^\d+:[A-Za-z0-9_-]+$/D',$token)||!preg_match('/^\w{3,32}$/D',$user)||!$id||$id<1||!filter_var($url,FILTER_VALIDATE_URL)||!is_array($urlParts)||($urlParts['scheme']??'')!=='https'||empty($urlParts['host'])||isset($urlParts['user'])||isset($urlParts['pass'])||isset($urlParts['query'])||isset($urlParts['fragment'])||str_ends_with(strtolower($urlParts['path']??''),'.php')) throw new RuntimeException('توکن، مشخصات مدیر یا نشانی پوشه معتبر نیست. نشانی باید HTTPS و آدرس پوشهٔ برنامه باشد، نه فایل bot.php.');
    require_once $root.'/vendor/autoload.php';
    require_once $root.'/app/WorkQueue.php';new WorkQueue();
    $me=tg($token,'getMe',[]);
    $webhookUrl=$url.'/bot.php';
    $secret=(string)($config['telegram']['webhook_secret']??'');
    if(!preg_match('/^[A-Za-z0-9_-]{1,256}$/',$secret)) $secret=bin2hex(random_bytes(24));
    $config['telegram']=['API_KEY'=>$token,'webhook_secret'=>$secret,'webhook_url'=>$webhookUrl];
    $config['tmp']['web_base']=$url.'/tmp';
    $config['log']['size_file_pr']=$config['log']['size_file_tl'];
    writeSetting($root.'/Settings/UserManager.php',['users'=>[['id'=>$id,'username'=>$user,'role'=>'owner','status'=>'active']]]);
    writeSetting($configPath,$config);
    writeSetting($root.'/tmp/setup-pending.php',['owner'=>$id,'nonce'=>bin2hex(random_bytes(24))]);
    tg($token,'setWebhook',['url'=>$webhookUrl,'secret_token'=>$secret,'allowed_updates'=>'["message","callback_query"]']);
    $hook=tg($token,'getWebhookInfo',[]);
    if(!hash_equals($webhookUrl,(string)($hook['url']??''))) throw new RuntimeException('وب‌هوک در تلگرام روی نشانی این نصب تأیید نشد. نشانی واردشده را بررسی و دوباره تلاش کنید.');
    header('Location: Settings/login.php');exit;
 }catch(Throwable $e){$error=$e instanceof RuntimeException && get_class($e)===RuntimeException?$e->getMessage():'راه‌اندازی انجام نشد. تنظیمات و دسترسی پوشه‌ها را بررسی کنید.';}
}
?>
<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب ربات</title>
<style>body{max-width:38rem;margin:2rem auto;padding:1rem;font:1rem/1.8 Tahoma,sans-serif}input,button{display:block;padding:.65rem;box-sizing:border-box;width:100%}label{display:block;margin:1rem 0}</style>
<h1>راه‌اندازی ربات <small>نسخه <?=htmlspecialchars($appVersion,ENT_QUOTES,'UTF-8')?></small></h1><?php foreach($checks as $k=>$ok) echo '<div>'.($ok?'✓ ':'✗ ').htmlspecialchars($k).'</div>';?>
<p role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><p>در فایل‌منیجر، فایل tmp/setup-key.php را باز کنید و مقدار بین دو علامت نقل‌قول را کپی کنید. نشانی پوشهٔ برنامه را وارد کنید؛ نصب‌کننده نشانی دقیق bot.php را می‌سازد و پس از ثبت، وضعیت وب‌هوک را با تلگرام تطبیق می‌دهد. برای دریافت کد ورود، ربات باید یک‌بار در گفت‌وگوی خصوصی با مدیر شروع شده باشد؛ ثبت وب‌هوک شرط ارسال OTP نیست.</p>
<form method="post"><label>کلید نصب<input required name="key" type="password" autocomplete="off"></label><label>توکن BotFather<input required name="token" type="password" autocomplete="off"></label>
<label>نام کاربری تلگرام مدیر<input required name="user"></label><label>شناسه عددی تلگرام مدیر<input required name="id" inputmode="numeric"></label><label>نشانی کامل پوشه ربات، مانند https://example.com/bot<input dir="ltr" type="url" required name="url"></label><button>اتصال به تلگرام و تکمیل نصب</button></form></html>

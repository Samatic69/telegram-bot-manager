<?php
declare(strict_types=1);
header('Cache-Control: no-store');
ini_set('display_errors','0');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {http_response_code(400);exit('نصب را با HTTPS باز کنید.');}
$root=__DIR__;
$appVersion=trim((string)@file_get_contents((is_file($root.'/RELEASE')?$root.'/RELEASE':$root.'/VERSION')));
$appVersion=$appVersion!==''?$appVersion:'نامشخص';
$scriptPath=str_replace('\\','/',(string)($_SERVER['SCRIPT_NAME']??''));
$appPath=dirname($scriptPath);
$appPath=$appPath==='/'?'':rtrim($appPath,'/');
$host=trim((string)($_SERVER['HTTP_HOST']??''));
$detectedUrl='';
if(preg_match('/^[A-Za-z0-9.-]+(?::[0-9]{1,5})?$/D',$host)&&$appPath!=='.'&&!str_contains($appPath,'..')) {
    $detectedUrl='https://'.$host.$appPath;
}
$formUser='';
$formId='';
$formUrl=$detectedUrl;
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
$checks=['PHP 8.2 یا بالاتر'=>PHP_VERSION_ID>=80200,'کتابخانه Nutgram'=>is_file($root.'/vendor/autoload.php'),'پوشه تنظیمات'=>is_writable($root.'/Settings')];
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
    $token=trim(is_string($_POST['token']??null)?$_POST['token']:'');
    $rawUser=trim(is_string($_POST['user']??null)?$_POST['user']:'');
    $user=str_starts_with($rawUser,'@')?substr($rawUser,1):$rawUser;
    $id=filter_var($_POST['id']??'',FILTER_VALIDATE_INT);
    $url=rtrim(trim($_POST['url']??''),'/');
    $formUser=$rawUser;
    $formId=is_scalar($_POST['id']??null)?(string)$_POST['id']:'';
    $formUrl=$url;
    $urlParts=parse_url($url);
    if(!preg_match('/^\d+:[A-Za-z0-9_-]+$/D',$token)||!preg_match('/^[A-Za-z0-9_]{5,32}$/D',$user)||!$id||$id<1||!filter_var($url,FILTER_VALIDATE_URL)||!is_array($urlParts)||($urlParts['scheme']??'')!=='https'||empty($urlParts['host'])||isset($urlParts['user'])||isset($urlParts['pass'])||isset($urlParts['query'])||isset($urlParts['fragment'])||str_ends_with(strtolower($urlParts['path']??''),'.php')) throw new RuntimeException('توکن، نام کاربری، شناسهٔ عددی مدیر یا نشانی پوشه را بررسی کنید. نام کاربری را با یا بدون @ وارد کنید؛ نشانی باید HTTPS و آدرس پوشه باشد، نه فایل bot.php.');
    require_once $root.'/vendor/autoload.php';
    require_once $root.'/app/WorkQueue.php';new WorkQueue();
    $me=tg($token,'getMe',[]);
    $webhookUrl=$url.'/bot.php';
    $secret=(string)($config['telegram']['webhook_secret']??'');
    if(!preg_match('/^[A-Za-z0-9_-]{1,256}$/',$secret)) $secret=bin2hex(random_bytes(24));
    $config['telegram']=['API_KEY'=>$token,'webhook_secret'=>$secret,'webhook_url'=>$webhookUrl];
    $config['tmp']['web_base']=$url.'/tmp';
    $config['log']['size_file_pr']=$config['log']['size_file_tl'];
    /* Save local configuration only after Telegram confirms this address. */
    tg($token,'setWebhook',['url'=>$webhookUrl,'secret_token'=>$secret,'allowed_updates'=>'["message","callback_query"]']);
    $hook=tg($token,'getWebhookInfo',[]);
    if(!hash_equals($webhookUrl,(string)($hook['url']??''))) throw new RuntimeException('وب‌هوک در تلگرام روی نشانی این نصب تأیید نشد. نشانی واردشده را بررسی و دوباره تلاش کنید.');
    writeSetting($root.'/Settings/UserManager.php',['users'=>[['id'=>$id,'username'=>$user,'role'=>'owner','status'=>'active']]]);
    writeSetting($configPath,$config);
    writeSetting($root.'/tmp/setup-pending.php',['owner'=>$id,'nonce'=>bin2hex(random_bytes(24))]);
    header('Location: Settings/login.php');exit;
 }catch(Throwable $e){$error=$e instanceof RuntimeException && get_class($e)===RuntimeException::class?$e->getMessage():'راه‌اندازی انجام نشد. تنظیمات و دسترسی پوشه‌ها را بررسی کنید.';}
}
?>
<?php $allChecksPassed=!in_array(false,$checks,true); ?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <meta name="theme-color" content="#101a35">
  <title>راه‌اندازی ربات تلگرام</title>
  <style>
    :root{color-scheme:light;--ink:#172033;--muted:#667085;--line:#e4e9f2;--navy:#101a35;--blue:#315eea;--blue2:#2449c5;--green:#087443;--green-bg:#e9f8f0;--red:#a52a2a;--red-bg:#fff0ef;--amber:#885a00;--amber-bg:#fff8e6;--surface:#fff;--bg:#f3f6fb;--shadow:0 20px 60px rgba(20,35,70,.12)}
    *{box-sizing:border-box}body{margin:0;min-height:100vh;padding:28px 16px 40px;background:radial-gradient(ellipse at 85% 0,#e6ebff 0,transparent 36%),var(--bg);color:var(--ink);font:15px/1.85 Tahoma,"Segoe UI",sans-serif}
    .wrap{width:min(100%,760px);margin:0 auto}.top{display:flex;align-items:center;gap:14px;margin:0 0 16px}.logo{width:48px;height:48px;display:grid;place-items:center;border-radius:16px;background:#e8ecff;color:var(--blue);font-size:25px}.brand{font-weight:800;font-size:17px}.brand small{display:block;color:var(--muted);font-size:12px;font-weight:400}.card{background:var(--surface);border:1px solid rgba(16,24,40,.07);border-radius:24px;overflow:hidden;box-shadow:var(--shadow)}
    .hero{padding:28px 30px 22px;background:linear-gradient(135deg,#fff 30%,#f3f5ff)}.badge{display:inline-flex;align-items:center;gap:8px;padding:4px 11px;border:1px solid #dfe5ff;border-radius:999px;background:#fff;color:#59647c;font-size:12px}.badge b{direction:ltr;color:var(--blue2);font-family:ui-monospace,monospace}.hero h1{font-size:clamp(23px,5vw,32px);line-height:1.45;margin:12px 0 6px;letter-spacing:-.3px}.lead{margin:0;color:var(--muted);max-width:650px}.body{padding:22px 30px 30px}
    .section-title{font-size:16px;font-weight:800;margin:0 0 10px}.checks{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;margin:0 0 22px}.check{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--line);border-radius:13px;background:#fff;min-width:0}.check .icon{width:25px;height:25px;flex:0 0 25px;border-radius:50%;display:grid;place-items:center;font-size:14px;font-weight:800}.check.ok .icon{color:var(--green);background:var(--green-bg)}.check.no .icon{color:var(--red);background:var(--red-bg)}.check span{overflow-wrap:anywhere}.check small{display:block;color:var(--muted);font-size:11px;direction:ltr;text-align:right}
    .alert{padding:14px 16px;border:1px solid #fecaca;border-radius:14px;margin:0 0 18px;background:var(--red-bg);color:#8f2424}.alert strong{display:block;margin-bottom:3px}.notice{display:flex;align-items:flex-start;gap:11px;margin:0 0 20px;padding:14px 15px;border:1px solid #dfe5ff;border-radius:15px;background:#f4f6ff;color:#384579}.notice b{display:block;color:#27376c;margin-bottom:2px}.notice .i{font-size:19px;line-height:1.5}
    .step{display:flex;align-items:center;gap:10px;margin:22px 0 14px;font-weight:800}.step .num{width:29px;height:29px;display:grid;place-items:center;border-radius:9px;background:#e9edff;color:var(--blue2);font-size:13px}
    .field{margin:15px 0}.field label{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:0 0 7px;font-weight:700}.optional{font-size:11px;color:var(--muted);font-weight:400}.control{position:relative}.control input{width:100%;height:50px;border:1px solid #d8deea;border-radius:12px;background:#fff;color:var(--ink);padding:11px 13px;font:inherit;outline:none;transition:border-color .15s,box-shadow .15s}.control input:focus{border-color:var(--blue);box-shadow:0 0 0 4px rgba(49,94,234,.12)}.control input.ltr{direction:ltr;text-align:left;font-family:ui-monospace,Menlo,monospace;font-size:14px}.control input.secret{padding-left:70px}.hint{margin:6px 1px 0;color:var(--muted);font-size:12px;line-height:1.7}.inline-action{display:inline-flex;align-items:center;justify-content:center;min-height:34px;border:0;border-radius:9px;background:#edf1ff;color:#2948a8;padding:5px 10px;font:inherit;font-size:12px;cursor:pointer}.toggle{position:absolute;left:8px;top:8px;min-height:34px;border:0;border-radius:8px;background:#f0f3f8;color:#475467;padding:4px 9px;font:inherit;font-size:11px;cursor:pointer}
    .url-preview{margin-top:9px;padding:10px 12px;border-radius:11px;background:#f6f8fc;border:1px dashed #cbd4e4}.url-preview small{display:block;color:var(--muted);font-size:11px}.url-preview code{display:block;margin-top:3px;color:#2948a8;direction:ltr;text-align:left;overflow-wrap:anywhere;font-size:12px}
    .submit{width:100%;min-height:54px;margin-top:18px;border:0;border-radius:14px;background:linear-gradient(135deg,var(--blue),#4a70f2);color:#fff;font:inherit;font-weight:800;cursor:pointer;box-shadow:0 9px 18px rgba(49,94,234,.2);transition:transform .15s,filter .15s}.submit:hover:not(:disabled){filter:brightness(.96);transform:translateY(-1px)}.submit:focus-visible,.inline-action:focus-visible,.toggle:focus-visible{outline:3px solid #aebeff;outline-offset:2px}.submit:disabled{opacity:.48;cursor:not-allowed;box-shadow:none}.foot{padding:16px 30px;border-top:1px solid var(--line);color:var(--muted);font-size:12px;text-align:center}.ltr{direction:ltr;unicode-bidi:plaintext;display:inline-block}
    @media(max-width:600px){body{padding:14px 11px 24px}.hero{padding:22px 19px 18px}.body{padding:18px 19px 23px}.checks{grid-template-columns:1fr}.foot{padding:14px 19px}.top{margin-bottom:12px}.control input{height:48px}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition:none!important}}
  </style>
</head>
<body>
<main class="wrap">
  <div class="top"><div class="logo" aria-hidden="true">✈</div><div class="brand">Telegram Bot Manager<small>راه‌اندازی امن روی هاست اشتراکی</small></div></div>
  <section class="card" aria-labelledby="page-title">
    <header class="hero">
      <span class="badge">نسخهٔ برنامه <b><?=htmlspecialchars($appVersion,ENT_QUOTES,'UTF-8')?></b></span>
      <h1 id="page-title">راه‌اندازی ربات</h1>
      <p class="lead">پیش‌نیازهای هاست را بررسی کنید، اطلاعات مدیر را وارد کنید و اتصال ربات را کامل کنید.</p>
    </header>
    <div class="body">
      <h2 class="section-title">بررسی خودکار هاست</h2>
      <div class="checks" aria-label="وضعیت پیش‌نیازها">
        <?php foreach ($checks as $label => $ok): ?>
          <div class="check <?=$ok?'ok':'no'?>"><span class="icon" aria-hidden="true"><?=$ok?'✓':'!'?></span><span><?=htmlspecialchars($label,ENT_QUOTES,'UTF-8')?><small><?=$ok?'آماده':'نیازمند بررسی'?></small></span></div>
        <?php endforeach; ?>
      </div>
      <?php if ($error !== ''): ?><div class="alert" role="alert" aria-live="assertive"><strong>راه‌اندازی کامل نشد</strong><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></div><?php endif; ?>
      <div class="notice"><span class="i" aria-hidden="true">ⓘ</span><div><b>کلید نصب را از File Manager بردارید</b>فایل <code dir="ltr">tmp/setup-key.php</code> را باز کنید و فقط مقدار بین دو علامت نقل‌قول را کپی کنید. این کلید با توکن ربات فرق دارد.</div></div>

      <form method="post" autocomplete="off">
        <div class="step"><span class="num">۱</span>اطلاعات اتصال تلگرام</div>
        <div class="field"><label for="setup-key">کلید نصب</label><div class="control"><input class="secret" id="setup-key" name="key" type="password" required autocomplete="new-password" placeholder="کلید داخل tmp/setup-key.php"><button class="toggle" type="button" data-toggle="setup-key">نمایش</button></div><p class="hint">این کلید فقط برای تأیید نصب همین هاست است.</p></div>
        <div class="field"><label for="bot-token">توکن ربات از BotFather</label><div class="control"><input class="secret ltr" id="bot-token" name="token" type="password" required autocomplete="new-password" placeholder="123456789:AA…"><button class="toggle" type="button" data-toggle="bot-token">نمایش</button></div><p class="hint">توکن ذخیره نمی‌شود مگر پس از تأیید ارتباط با Telegram.</p></div>

        <div class="step"><span class="num">۲</span>مشخصات مدیر</div>
        <div class="field"><label for="admin-user">نام کاربری تلگرام مدیر <span class="optional">با یا بدون @</span></label><div class="control"><input class="ltr" id="admin-user" name="user" value="<?=htmlspecialchars($formUser,ENT_QUOTES,'UTF-8')?>" maxlength="33" required autocapitalize="none" spellcheck="false" placeholder="@username یا username"></div><p class="hint">مثال: <code dir="ltr">@sahmadmousavi69</code> یا <code dir="ltr">sahmadmousavi69</code>. هر دو شکل پذیرفته می‌شود.</p></div>
        <div class="field"><label for="admin-id">شناسهٔ عددی تلگرام مدیر</label><div class="control"><input class="ltr" id="admin-id" name="id" value="<?=htmlspecialchars($formId,ENT_QUOTES,'UTF-8')?>" inputmode="numeric" pattern="[0-9]+" required placeholder="مثال: 123456789"></div><p class="hint">شناسهٔ عددی حساب مدیر است؛ با نام کاربری فرق دارد.</p></div>

        <div class="step"><span class="num">۳</span>نشانی پوشهٔ برنامه</div>
        <div class="field"><label for="app-url">نشانی کامل پوشه <button class="inline-action" id="reset-url" type="button">استفاده از نشانی تشخیص‌داده‌شده</button></label><div class="control"><input class="ltr" id="app-url" name="url" type="url" inputmode="url" value="<?=htmlspecialchars($formUrl,ENT_QUOTES,'UTF-8')?>" required placeholder="https://example.com/bot" autocapitalize="none" spellcheck="false"></div><p class="hint">این مقدار از آدرس همین صفحه به‌طور خودکار پر شده است. اگر دامنه یا مسیر اشتباه است، آن را اصلاح کنید. آدرس باید به پوشه ختم شود، نه به <code dir="ltr">install.php</code> یا <code dir="ltr">bot.php</code>.</p><div class="url-preview"><small>نشانی نهایی وب‌هوک که به Telegram ثبت می‌شود</small><code id="webhook-preview"></code></div></div>

        <button class="submit" type="submit" <?=$allChecksPassed?'':'disabled'?>>بررسی اتصال و تکمیل نصب</button>
      </form>
    </div>
    <footer class="foot">پس از نصب، برای دریافت کد ورود، ربات را در گفت‌وگوی خصوصی با مدیر باز کنید و یک‌بار <code dir="ltr">/start</code> بفرستید. در صورت مشکل وب‌هوک، ورود مدیر به آن وابسته نیست و اتصال از پنل قابل بررسی است.</footer>
  </section>
</main>
<script>
document.querySelectorAll('[data-toggle]').forEach(button=>button.addEventListener('click',()=>{const input=document.getElementById(button.dataset.toggle);const show=input.type==='password';input.type=show?'text':'password';button.textContent=show?'پنهان‌کردن':'نمایش';}));
const urlInput=document.getElementById('app-url');
const preview=document.getElementById('webhook-preview');
const detectedUrl=<?=json_encode($detectedUrl,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
function updateWebhookPreview(){const base=urlInput.value.trim().replace(/\/+$/,'');preview.textContent=base?base+'/bot.php':'نشانی پوشه را وارد کنید';}
urlInput.addEventListener('input',updateWebhookPreview);
document.getElementById('reset-url').addEventListener('click',()=>{if(detectedUrl){urlInput.value=detectedUrl;updateWebhookPreview();urlInput.focus();}});
updateWebhookPreview();
</script>
</body>
</html>

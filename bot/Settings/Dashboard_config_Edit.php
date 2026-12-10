<?php
declare(strict_types=1);
session_start();
if (($_SESSION['is_authenticated'] ?? false) !== true) { header('Location: login.php'); exit; }
if (!in_array(strtolower((string)($_SESSION['role'] ?? '')), ['owner','admin'], true)) { http_response_code(403); exit('دسترسی ندارید.'); }
$file=__DIR__.'/Dashboard_config.php';
$buttons=[];
if (is_file($file)) { require $file; }
$buttons=is_array($buttons??null)?$buttons:[];
if (!in_array('Update.php',array_column($buttons,'link'),true)) {
    $buttons[]=['label'=>'به‌روزرسانی برنامه','link'=>'Update.php','order'=>90,'emoji'=>'🔄'];
}
if (!array_filter($buttons,static fn($b)=>is_array($b)&&($b['link']??'')==='queue.php')) $buttons[]=['label'=>'فایل‌های در حال پردازش','link'=>'queue.php','order'=>4,'emoji'=>'⏳','locked'=>true];
usort($buttons,static fn($a,$b)=>(int)($a['order']??0)<=>(int)($b['order']??0));
$_SESSION['dashboard_csrf']??=bin2hex(random_bytes(24)); $csrf=(string)$_SESSION['dashboard_csrf'];
$message=''; $error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!hash_equals($csrf,(string)($_POST['csrf']??''))) { http_response_code(400); $error='نشست فرم معتبر نیست؛ صفحه را تازه‌سازی کنید.'; }
  elseif (isset($_POST['save'])) {
    $labels=$_POST['label']??[]; $links=$_POST['link']??[]; $orders=$_POST['order']??[]; $emojis=$_POST['emoji']??[];
    if (!is_array($labels)||count($labels)>40) $error='تعداد دکمه‌ها معتبر نیست.';
    else {
      $next=[]; $hasQueue=false;
      foreach ($labels as $i=>$label) {
        $link=trim((string)($links[$i]??''));
        if ($link==='queue.php') { $hasQueue=true; $label=trim((string)$label) ?: 'فایل‌های در حال پردازش'; $emoji=trim((string)($emojis[$i]??'⏳')); $order=max(1,min(999,(int)($orders[$i]??4))); $next[]=['label'=>$label,'link'=>'queue.php','order'=>$order,'emoji'=>$emoji]; continue; }
        if (!preg_match('/^[A-Za-z0-9_.-]+\.php$/D',$link) || !is_file(__DIR__.'/'.$link)) continue;
        $label=trim((string)$label); if ($label==='') $label='بخش مدیریت';
        $next[]=['label'=>mb_substr($label,0,80),'link'=>$link,'order'=>max(1,min(999,(int)($orders[$i]??10))),'emoji'=>mb_substr(trim((string)($emojis[$i]??'')),0,8)];
      }
      if (!$hasQueue) $next[]=['label'=>'فایل‌های در حال پردازش','link'=>'queue.php','order'=>4,'emoji'=>'⏳'];
      usort($next,static fn($a,$b)=>$a['order']<=>$b['order']);
      $content="<?php\n\n// دکمه‌های قابل‌نمایش داشبورد\n\$buttons = ".var_export($next,true).";\n";
      $tmp=$file.'.'.bin2hex(random_bytes(5)).'.tmp';
      if (file_put_contents($tmp,$content,LOCK_EX)===false || !rename($tmp,$file)) { @unlink($tmp); $error='ذخیره تنظیمات داشبورد ناموفق بود. دسترسی نوشتن پوشه را بررسی کنید.'; }
      else { $buttons=$next; $message='تغییرات داشبورد ذخیره شد.'; }
    }
  } elseif (isset($_POST['add'])) { $buttons[]=['label'=>'بخش جدید','link'=>'','order'=>count($buttons)+1,'emoji'=>'✨']; }
}
$allowed=[]; foreach (glob(__DIR__.'/*.php')?:[] as $candidate) { $name=basename($candidate); if (preg_match('/^[A-Za-z0-9_.-]+\.php$/D',$name) && !in_array($name,['login.php','logout.php','install.php','Dashboard_config_Edit.php','queue.php','Download.php'],true)) $allowed[]=$name; }
sort($allowed);
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>تنظیمات داشبورد</title><link rel="stylesheet" href="ui.css?v=rc5"><style>
body{padding:clamp(14px,4vw,36px)!important}.page{max-width:980px;margin:0 auto}.hero,.card{background:#fff;border:1px solid var(--tm-line);border-radius:20px;padding:clamp(18px,4vw,28px);box-shadow:var(--tm-shadow);margin-bottom:16px}.hero{background:linear-gradient(130deg,#2449c7,#3978f5);color:white}.hero h1{margin:0}.hero p{margin:8px 0 0;color:#e8efff}.item{border:1px solid var(--tm-line);border-radius:16px;padding:16px;margin:12px 0;background:#fff}.fields{display:grid;grid-template-columns:2fr 2fr .7fr .8fr;gap:12px}.fields label{display:block;font-weight:700;margin-bottom:6px}.fields input,.fields select{width:100%;min-height:44px;border:1px solid var(--tm-line);border-radius:10px;padding:9px 11px;background:#fff}.locked{display:inline-block;margin-top:8px;color:#2948a8;background:#eef3ff;padding:5px 10px;border-radius:20px}.actions{display:flex;gap:10px;flex-wrap:wrap}.actions button,.actions a{border:0;border-radius:12px;padding:11px 18px;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}.save{background:var(--tm-blue);color:#fff}.secondary{background:#eef2f8;color:#25324a}.msg{padding:12px;border-radius:12px;background:#e8f7ef;color:#087443}.err{padding:12px;border-radius:12px;background:#fff0f0;color:#a52d35}@media(max-width:680px){.fields{grid-template-columns:1fr 1fr}.fields label:first-child,.fields label:nth-child(2){grid-column:span 2}}
</style></head><body><main class="page tm-settings"><header class="hero"><h1>🛠 تنظیمات داشبورد</h1><p>عنوان، ترتیب و آیکون کارت‌های داشبورد را از همین‌جا مدیریت کنید.</p></header>
<?php if($message):?><p class="msg"><?=htmlspecialchars($message,ENT_QUOTES,'UTF-8')?></p><?php endif;?><?php if($error):?><p class="err" role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf,ENT_QUOTES,'UTF-8')?>"><section class="card">
<?php foreach($buttons as $i=>$b): if(!is_array($b))continue; $link=(string)($b['link']??''); $isQueue=$link==='queue.php'; ?>
<article class="item"><div class="fields"><label>عنوان کارت<input name="label[<?=$i?>]" maxlength="80" value="<?=htmlspecialchars((string)($b['label']??''),ENT_QUOTES,'UTF-8')?>"></label><label>صفحه مقصد<select name="link[<?=$i?>]" <?= $isQueue?'disabled':'' ?>><option value="">انتخاب صفحه</option><?php foreach($allowed as $option):?><option value="<?=htmlspecialchars($option,ENT_QUOTES,'UTF-8')?>" <?=$link===$option?'selected':''?>><?=htmlspecialchars($option,ENT_QUOTES,'UTF-8')?></option><?php endforeach;?></select><?php if($isQueue):?><input type="hidden" name="link[<?=$i?>]" value="queue.php"><span class="locked">کارت صف برای دسترسی سریع ثابت است و حذف نمی‌شود.</span><?php endif;?></label><label>ترتیب<input type="number" min="1" max="999" name="order[<?=$i?>]" value="<?=(int)($b['order']??10)?>"></label><label>ایموجی<input name="emoji[<?=$i?>]" maxlength="8" value="<?=htmlspecialchars((string)($b['emoji']??''),ENT_QUOTES,'UTF-8')?>"></label></div></article>
<?php endforeach;?><button class="secondary" name="add" value="1" formnovalidate>افزودن کارت</button></section><div class="tm-actions"><button class="action-button save" name="save" value="1">ذخیره تغییرات</button><a class="secondary action-button exit" href="Dashboard.php">بازگشت به داشبورد</a></div></form></main><script src="edit-actions.js?v=rc7"></script>
</body></html>

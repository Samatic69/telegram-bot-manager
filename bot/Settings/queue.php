<?php
declare(strict_types=1);
session_start();
if (($_SESSION['is_authenticated']??false)!==true) { header('Location: login.php'); exit; }
if (!in_array(strtolower((string)($_SESSION['role']??'')),['owner','admin'],true)) { http_response_code(403); exit('دسترسی ندارید.'); }
require_once __DIR__.'/panel-actions.php';
require_once dirname(__DIR__).'/app/run.php';
$_SESSION['queue_token']??=bin2hex(random_bytes(24)); $token=(string)$_SESSION['queue_token']; session_write_close();
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD']==='POST') {
 if (!hash_equals($token,(string)($_POST['token']??''))) {http_response_code(403);exit;}
 if (isset($_POST['retry'])) { (new WorkQueue())->retry((string)$_POST['retry']); header('Location: queue.php',true,303); exit; }
 header('Content-Type: application/json; charset=utf-8');
 try {
 $sendFirst=($_POST['turn']??'')==='send';
 $worked=$sendFirst?(processOutgoing() || processNext()):(processNext() || processOutgoing());
 echo json_encode(['processed'=>$worked],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); } catch(Throwable $e) { http_response_code(500); echo json_encode(['processed'=>false,'error'=>'اجرای این گام ناموفق بود. گزارش خطا را بررسی کنید.'],JSON_UNESCAPED_UNICODE); } exit;
}
$queue=new WorkQueue(); $counts=$queue->counts(); $rows=$queue->recent();
$states=['waiting'=>'در انتظار','retry_wait'=>'منتظر تلاش مجدد','running'=>'در حال پردازش یا بازیابی','failed'=>'ناموفق','unavailable'=>'درخواست قدیمی و غیرقابل‌بازیابی','forwarded'=>'ارجاع به پردازشگر حجیم','delivered'=>'تحویل شد'];
$last=(int)@file_get_contents(dirname(__DIR__).'/tmp/cron-last');
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>صف پردازش فایل‌ها</title><link rel="stylesheet" href="ui.css?v=rc5"><style>
body{padding:clamp(14px,4vw,36px)!important}body{display:block!important;min-height:100vh}.primary,.back{border-radius:12px;font:inherit;font-weight:700;min-height:44px}.page{width:100%;max-width:1040px;margin:0 auto}.top{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:20px}.top h1{margin:0;font-size:clamp(1.5rem,4vw,2rem)}.back{display:inline-flex;align-items:center;justify-content:center;padding:9px 16px;border:1px solid var(--tm-line);border-radius:12px;background:white;text-decoration:none;font-weight:700}.summary{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:18px 0}.metric,.panel{background:white;border:1px solid var(--tm-line);border-radius:18px;padding:18px;box-shadow:var(--tm-shadow)}.metric small{display:block;color:var(--tm-muted)}.metric strong{font-size:1.5rem}.panel{margin:14px 0}.notice{background:#eef3ff;color:#2948a8;border-radius:12px;padding:13px 15px}.actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.primary{border:0;background:var(--tm-blue);color:white;padding:11px 20px;font-weight:700;cursor:pointer}.primary:disabled{opacity:.55;cursor:wait;transform:none}.jobs{display:grid;gap:10px}.job{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(130px,.7fr) minmax(180px,1fr);gap:12px;align-items:center;padding:14px;border:1px solid var(--tm-line);border-radius:14px;background:white}.job-name{font-weight:700;overflow-wrap:anywhere}.state{display:inline-block;width:max-content;max-width:100%;padding:3px 11px;border-radius:99px;background:#eef2f8;color:#475467;font-size:.88rem}.state.waiting{background:#fff5da;color:#855900}.state.failed{background:#fff0f0;color:#a52d35}.state.delivered{background:#e8f7ef;color:#087443}.error{color:#a52d35;font-size:.9rem;overflow-wrap:anywhere}.muted{color:var(--tm-muted)}.empty{text-align:center;padding:28px;color:var(--tm-muted)}#status{min-height:1.8em;color:var(--tm-muted)}@media(max-width:700px){.summary{grid-template-columns:1fr 1fr}.job{grid-template-columns:1fr;gap:7px}.top{align-items:flex-start;flex-direction:column}.back{width:100%}.actions>*{width:100%}}@media(max-width:420px){.summary{grid-template-columns:1fr}}
</style>
</head><body><main class="page tm-settings"><header class="top"><div><h1>⏳ صف پردازش فایل‌ها</h1><div class="muted">وضعیت صف خودکار فایل‌های کاربران مجاز و فعال</div></div></header>
<section style="background:#fff;color:#17354c;border-radius:16px;padding:18px;margin:14px 0;overflow-wrap:anywhere">
<h2>سلامت سیستم و صف ارسال</h2>
<?php
$root=dirname(__DIR__).'/tmp';
$inbound=json_decode((string)@file_get_contents($root.'/inbound-status.json'),true);
$free=@disk_free_space($root);
$info=['آخرین اجرای زمان‌بندی'=>$last?date('Y/m/d H:i',$last):'ثبت نشده','آخرین رویداد ربات'=>($inbound['stage']??'ثبت نشده').' '.(!empty($inbound['time'])?date('Y/m/d H:i',$inbound['time']):''),'فضای آزاد دیسک سرور'=>$free===false?'نامشخص':round($free/1048576).' MB','تابع ایمیل'=>function_exists('mail')?'موجود':'غیرفعال','پشتیبانی cURL از FTPS'=>function_exists('curl_version') && in_array('ftps',curl_version()['protocols'])?'موجود':'نامشخص'];
try {
    if (is_file($root.'/destinations/profiles.sqlite')) {
        $out=new PDO('sqlite:'.$root.'/destinations/profiles.sqlite');
        $labels=['queued'=>'در صف','running'=>'در حال ارسال یا بازیابی','paused'=>'متوقف','failed'=>'ناموفق','unknown'=>'نتیجه نامشخص','done'=>'موفق','cancelled'=>'لغو شده'];
        $totals=$out->query('SELECT state,count(*) FROM outbox GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach($labels as $key=>$value) $info['ارسال · '.$value]=$totals[$key]??0;
        $info['آخرین خطای انتقال']=$out->query("SELECT note FROM outbox WHERE state='failed' ORDER BY rowid DESC LIMIT 1")->fetchColumn()?:'ثبت نشده';
    }
} catch(Throwable){$info['صف ارسال']='هنوز ساخته نشده یا در دسترس نیست';}
foreach($info as $name=>$value) echo '<div>'.htmlspecialchars($name).' · <b>'.htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8').'</b></div>';
?>
<p>اجرای دستی، هر دو صف دریافت و ارسال را بررسی می‌کند. برای ادامه در زمان بی‌کاری ربات، اجرای دوره‌ای app/run.php را در Cron تنظیم کنید.</p>
</section>
<section class="summary"><div class="metric"><small>در انتظار</small><strong><?= (int)($counts['waiting']??0) ?></strong></div><div class="metric"><small>ناموفق</small><strong><?= (int)($counts['failed']??0) ?></strong></div><div class="metric"><small>آخرین اجرای زمان‌بند</small><strong style="font-size:1rem"><?= $last?htmlspecialchars(date('Y-m-d H:i',$last),ENT_QUOTES,'UTF-8'):'ثبت نشده' ?></strong></div></section>
<section class="panel"><p class="notice">پس از تأیید کاربر در تلگرام، ربات فایل‌ها را به‌ترتیب پردازش می‌کند. اگر کاری باقی ماند، زمان‌بند یا دکمهٔ ادامه می‌تواند صف را پیش ببرد.</p><div class="actions"><button class="primary" id="go" type="button">▶ ادامهٔ پردازش</button><span id="status" role="status" aria-live="polite"></span></div></section>
<section class="panel"><h2 style="margin-top:0">درخواست‌های اخیر</h2><?php if(!$rows):?><div class="empty">هنوز درخواستی در صف ثبت نشده است.</div><?php else:?><div class="jobs">
<?php foreach($rows as $row):$state=(string)($row['state']??''); $progress=json_decode((string)($row['payload']??''),true)['download_progress']??null; $stalled=$state==='running' && time()-(int)$row['changed']>=WorkQueue::LEASE_SECONDS;?><article class="job"><div class="job-name"><?=htmlspecialchars((string)($row['label']??'فایل'),ENT_QUOTES,'UTF-8')?></div><span class="state <?=htmlspecialchars($state,ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars($stalled?'پیشرفت اخیر ثبت نشده':($states[$state]??$state),ENT_QUOTES,'UTF-8')?></span><div><?php if(is_array($progress)):?><div class="muted">آخرین ثبت: <?=number_format((int)$progress['bytes'])?> بایت، <?=number_format((int)$progress['elapsed_ms']/1000,1)?> ثانیه</div><?php endif;?><?php if(!empty($row['error'])):?><div class="error"><?=htmlspecialchars((string)$row['error'],ENT_QUOTES,'UTF-8')?></div><?php elseif($state==='running'):?><span class="muted">گام بعدی با اجرای دوبارهٔ صف ادامه می‌یابد.</span><?php endif;?><?php if($state==='failed'):?><form method="post" style="margin-top:8px"><input type="hidden" name="token" value="<?=htmlspecialchars($token,ENT_QUOTES,'UTF-8')?>"><button class="primary" name="retry" value="<?=htmlspecialchars((string)$row['id'],ENT_QUOTES,'UTF-8')?>">افزودن دوباره به صف</button></form><?php endif;?></div></article><?php endforeach;?></div><?php endif;?></section><?php panelActions('queue'); ?></main>
<script>
const button=document.querySelector('#go'),status=document.querySelector('#status'),token=<?=json_encode($token)?>;
button.addEventListener('click',async()=>{button.disabled=true;let done=0;try{for(;;){status.textContent=done?`در حال پردازش؛ ${done} گام انجام شد…`:'در حال شروع پردازش…';const response=await fetch('queue.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({token,turn:done%2?'receive':'send'})});if(!response.ok)throw new Error('اجرای صف پاسخ معتبر نداد.');const data=await response.json();if(data.error)throw new Error(data.error);if(!data.processed)break;done++;}status.textContent=done?`پردازش این نوبت تمام شد؛ ${done} گام اجرا شد.`:'در این لحظه کار دیگری اجرا نشد. وضعیت درخواست‌ها را در فهرست ببینید.';setTimeout(()=>location.reload(),900);}catch(e){status.textContent=(e&&e.message)||'ارتباط قطع شد. وضعیت را بررسی کنید و دوباره ادامه دهید.';button.disabled=false;}});
const seconds = <?= (int)(in_array($_COOKIE["tbm_queue_refresh"] ?? "", ["0","30","60"], true) ? $_COOKIE["tbm_queue_refresh"] : 30) ?>;
if(seconds) setInterval(()=>{if(prefChoice.value===baseline && !document.hidden && !button.disabled && !document.activeElement?.closest('form,.tm-preferences')) location.reload();},seconds*1000);
</script></body></html>

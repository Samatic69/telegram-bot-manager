<?php
declare(strict_types=1);
session_start();
if (empty($_SESSION['is_authenticated']) || !in_array(strtolower($_SESSION['role'] ?? ''),['owner','admin'],true)) { http_response_code(403); exit; }
require_once dirname(__DIR__).'/app/run.php';
$_SESSION['queue_token'] ??= bin2hex(random_bytes(24));
$token = $_SESSION['queue_token'];
session_write_close();
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hash_equals($token,(string)($_POST['token']??''))) {http_response_code(403);exit;}
    header('Content-Type: application/json');
    try { echo json_encode(['processed'=>processNext()]); }
    catch (Throwable $e) {http_response_code(500);echo '{}';}
    exit;
}
$counts=(new WorkQueue())->counts();
$last=(int)@file_get_contents(dirname(__DIR__).'/tmp/cron-last');
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>صف پردازش</title>
<h1>صف پردازش</h1><p>در انتظار: <?= (int)($counts['waiting']??0) ?> | قطع‌شده: <?= (int)($counts['interrupted']??0) ?></p>
<p>آخرین اجرای زمان‌بند: <?= $last ? date('Y-m-d H:i',$last) : 'هنوز ثبت نشده' ?></p>
<p>در صورت قطع پردازش، وضعیت فایل را در تلگرام بررسی کنید و در صورت نیاز فایل را دوباره بفرستید.</p>
<button id="go">ادامهٔ پردازش</button> <a href="Dashboard.php">داشبورد</a><p role="status" id="status"></p>
<script>
document.querySelector('#go').onclick=async function(){
 this.disabled=true;const label=document.querySelector('#status');let n=0;
 try{while(true){label.textContent='در حال پردازش؛ این صفحه را باز نگه دارید. تعداد رسیدگی‌شده: '+n;
 const r=await fetch('queue.php',{method:'POST',body:new URLSearchParams({token:<?= json_encode($token) ?>})});
 if(!r.ok)throw Error();if(!(await r.json()).processed)break;n++;}
 location.reload();}catch{label.textContent='ارتباط قطع شد. صفحه را تازه کنید و وضعیت صف را ببینید.';this.disabled=false;}
};
</script></html>

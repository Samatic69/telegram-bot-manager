<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
if (($_SESSION['is_authenticated'] ?? false)!==true || !in_array(strtolower($_SESSION['role']??''),['owner','admin'],true)) {
    http_response_code(403); exit('دسترسی ندارید.');
}
$_SESSION['update_csrf'] ??= bin2hex(random_bytes(24));
$csrf=$_SESSION['update_csrf'];
session_write_close();
$root=dirname(__DIR__);
require_once $root.'/app/Upgrade.php';
require_once $root.'/app/GitHubRelease.php';
require_once $root.'/app/ReleaseTime.php';
function h(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$current=trim((string)@file_get_contents(is_file($root.'/RELEASE')?$root.'/RELEASE':$root.'/VERSION'));
$preview=($_GET['channel']??'')==='preview';
$releases=[]; $s=['phase'=>'idle']; $error=''; $published='';
try {
    $up=new Upgrade($root);
    $s=$up->state();
    $client=new GitHubRelease();
    $active=in_array($s['phase'],['ready','apply','rollback','finalizing'],true);
    if (!$active) {
        foreach ($client->listInstallableReleases(true) as $r) {
            if ($r['version']===$current) $published=$r['published_at'];
            if (version_compare($r['version'],$current,'>') && ($preview===$r['prerelease'])) $releases[$r['id']]=$r;
        }
        uasort($releases,static fn($a,$b)=>version_compare($b['version'],$a['version']));
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!hash_equals($csrf,(string)($_POST['csrf']??''))) throw new RuntimeException('صفحه را تازه کنید.');
        $action=$_POST['action']??'';
        if (!in_array($action,['start','next','restore'],true)) throw new RuntimeException('درخواست معتبر نیست.');
        $selected=$releases[(int)($_POST['release']??0)]??null;
        if ($action==='start' && !$selected) throw new RuntimeException('نسخه در دسترس نیست.');
        $up->action($action,$selected,$client);
        header('Location: Update.php'.($preview?'?channel=preview':''),true,303);exit;
    }
} catch(Throwable $e) {
    $error=$e instanceof RuntimeException ? $e->getMessage() : 'عملیات کامل نشد. گزارش خصوصی هاست را بررسی کنید.';
    if (isset($up)) try { $s=$up->state(); } catch(Throwable) {}
}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>به‌روزرسانی برنامه</title><link rel="stylesheet" href="ui.css">
<style>main{max-width:42rem;margin:4vh auto;padding:1.3rem;background:white;border-radius:1rem}article{padding:1rem 0;border-top:1px solid #ddd}button{padding:.6rem 1rem;cursor:pointer}summary{cursor:pointer}pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}</style>
<main><a href="Dashboard.php">داشبورد</a><h1>به‌روزرسانی برنامه</h1>
<p>نسخه فعلی <bdi><?=h($current)?></bdi> <?php if ($published):?> · انتشار به وقت تهران <bdi><?=h(releaseTimeTehran($published))?></bdi><?php endif;?></p>
<?php if ($error):?><p role="alert"><?=h($error)?></p><?php endif;?>
<?php if (in_array($s['phase'],['ready','apply','rollback','finalizing'],true)):?>
<p role="status"><?=h(['finalizing'=>'در حال ثبت نتیجه و باز کردن صف.','ready'=>'بسته بررسی شد و آمادهٔ اعمال است.','apply'=>'ارتقا در حال انجام است.','rollback'=>'بازیابی در حال انجام است.'][$s['phase']])?> <?= (int)$s['index']?> از <?=count($s['files'])?> فایل</p>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><button id="next" name="action" value="next">ادامه</button> <button name="action" value="restore">بازگردانی نسخه قبلی</button></form>
<?php if (!$error):?><script>setTimeout(()=>document.querySelector('#next').click(),900)</script><?php endif;?>
<?php else:?>
<?php if ($s['phase']==='done' && $s['version']===$current):?><p>ارتقا در <?=h(releaseTimeTehran(gmdate('Y-m-d\TH:i:s\Z',$s['time'])))?> به وقت تهران انجام شد.</p><?php elseif ($s['phase']==='restored'):?><p>نسخهٔ قبلی بازیابی شد.</p><?php endif;?>
<nav><a href="?channel=stable">پایدار</a> · <a href="?channel=preview">آزمایشی</a></nav>
<h2>نسخه‌های <?=$preview?'آزمایشی':'پایدار'?></h2>
<?php if (!$releases && !$error):?><p>نسخهٔ جدیدتری در این کانال موجود نیست.</p><?php endif;?>
<?php foreach ($releases as $r):?><article><strong dir="ltr"><?=h($r['version'])?></strong> · <bdi><?=h(releaseTimeTehran($r['published_at']))?></bdi> تهران
<details><summary>چه چیزی تغییر کرده؟</summary><pre><?=h($r['body']?:'توضیحی ثبت نشده است.')?></pre></details>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="release" value="<?=(int)$r['id']?>"><button name="action" value="start">ارتقا به <?=h($r['version'])?></button></form></article><?php endforeach;endif;?></main></html>

<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
if (($_SESSION['is_authenticated'] ?? false) !== true || !in_array(strtolower($_SESSION['role'] ?? ''), ['owner','admin'], true)) {
    http_response_code(403);
    exit('دسترسی ندارید.');
}
$csrf = $_SESSION['update_csrf'] ??= bin2hex(random_bytes(24));
$origin = $_SESSION['upgrade_origin'] ?? [];
session_write_close();
$root = dirname(__DIR__);
require_once $root.'/app/Upgrade.php';
require_once $root.'/app/GitHubRelease.php';
require_once $root.'/app/ReleaseTime.php';
function esc(string $value): string { return htmlspecialchars($value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function csrfField(string $token): void { echo '<input type="hidden" name="csrf" value="'.esc($token).'">'; }
$default = ($_COOKIE['tbm_update_channel'] ?? '') === 'preview' ? 'preview' : 'stable';
$channel = ($_GET['channel'] ?? $default) === 'preview' ? 'preview' : 'stable';
$channelName = $channel === 'preview' ? 'آزمایشی' : 'پایدار';
$self = 'UpdatePanel.php?channel='.$channel;
$current = trim((string)file_get_contents(is_file($root.'/RELEASE') ? $root.'/RELEASE' : $root.'/VERSION'));
$state = ['phase'=>'idle'];
$active = false;
$rows = [];
$error = '';
$listError = false;
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = $post ? ($_POST['action'] ?? '') : '';
try {
    if ($post && (!hash_equals($csrf, (string)($_POST['csrf'] ?? '')) || !in_array($action,['save','refresh','start','next','restore'],true))) {
        http_response_code(403); exit('درخواست معتبر نیست.');
    }
    $up = new Upgrade($root);
    $state = $up->state();
    $active = in_array($state['phase'], ['ready','apply','rollback','finalizing'], true);
    $client = new GitHubRelease();
    if ($action === 'save' && !$active) {
        setcookie('tbm_update_channel',$channel,['expires'=>time()+31536000,'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        header('Location: '.$self,true,303); exit;
    }
    if ($action === 'refresh' && !$active) {
        $cache = $root.'/tmp/cache/github-releases-'.hash('sha256','Samatic69/telegram-bot-manager').'.json';
        if (is_file($cache) && !unlink($cache)) throw new RuntimeException('تازه‌سازی فهرست ممکن نشد.');
        header('Location: '.$self,true,303); exit;
    }
    if (!$active) {
        $listError = true;
        foreach ($client->listInstallableReleases(true) as $r) {
            if ($r['prerelease'] === ($channel === 'preview') && version_compare($r['version'],$current,'>')) $rows[$r['id']]=$r;
        }
        uasort($rows,static fn($a,$b)=>version_compare($b['version'],$a['version']));
        $listError = false;
    }
    if ($post) {
        $release = null;
        if ($action === 'start') {
            $release = $rows[(int)($_POST['release'] ?? 0)] ?? null;
            if (!$release || $active) throw new RuntimeException('این نسخه برای شروع ارتقا در دسترس نیست.');
        }
        if ($action === 'restore' && (($_POST['confirm_restore'] ?? '') !== 'yes' || $state['phase']==='finalizing')) {
            throw new RuntimeException('بازگردانی به تأیید مدیر نیاز دارد.');
        }
        if (in_array($action,['next','restore','start'],true)) $up->action($action,$release,$client);
        if ($action === 'start') {
            session_start(); $_SESSION['upgrade_origin']=['from'=>$current,'to'=>$release['version']]; session_write_close();
        }
        header('Location: '.$self,true,303); exit;
    }
} catch (Throwable $e) {
    $error = $listError ? 'فهرست نسخه‌ها از گیت‌هاب دریافت نشد.' : ($e instanceof RuntimeException ? $e->getMessage() : 'عملیات کامل نشد. گزارش هاست را بررسی کنید.');
    if (isset($up)) try {
        $state = $up->state();
        $active = in_array($state['phase'], ['ready','apply','rollback','finalizing'], true);
    } catch (Throwable) {}
}
$phase=$state['phase'];
$target=(string)($state['version'] ?? '');
$from = ($origin['to'] ?? null) === $target ? ($origin['from'] ?? '') : '';
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>به‌روزرسانی برنامه</title><link rel="stylesheet" href="ui.css?v=rc6">
<style>
.up-card,.release{margin:1rem 0;padding:1rem;border:1px solid var(--tm-line);border-radius:15px;background:white}.up-card h2,.release h3{margin:.25rem 0}.channels{display:flex;gap:.5rem}.channels a{flex:1;padding:.6rem;text-align:center;text-decoration:none;border:1px solid #b8c4d4;border-radius:10px}.channels [aria-current=true]{background:#195cc7;color:white}.release button,#work button{padding:.6rem 1rem;cursor:pointer}.tm-settings bdi,time{display:inline-block;direction:ltr;white-space:nowrap}.up-card progress{width:100%;accent-color:#195cc7}.release pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}.tm-actions button:disabled{opacity:.75}.recovery{margin:1rem 0}.up-error{color:#962838}.up-card form{margin:.6rem 0}
</style></head><body><main class="tm-settings"><h1>به‌روزرسانی برنامه</h1>
<?php if ($error): ?><p class="up-error" role="alert"><?=esc($error)?></p><?php endif; ?>
<?php if ($active):
    $total=count($state['files']); $index=(int)$state['index'];
    $steps=['ready'=>'مرحلهٔ ۱ از ۳ · بسته بررسی شد','apply'=>'مرحلهٔ ۲ از ۳ · جایگزینی فایل‌ها','finalizing'=>'مرحلهٔ ۳ از ۳ · ثبت نتیجه و آزادسازی صف','rollback'=>'در حال بازگردانی نسخهٔ قبلی'];
?>
<section id="work" class="up-card"><h2><?=$phase==='rollback'?'بازیابی':'ارتقا'?><?php if($from): ?> از <bdi><?=esc($from)?></bdi><?php endif;?> · نسخهٔ هدف <bdi><?=esc($target)?></bdi></h2>
<p><?=esc($steps[$phase])?></p>
<?php if ($phase==='apply' && $total): ?><progress aria-label="فایل‌های انجام‌شده" max="<?=$total?>" value="<?=$index?>"></progress><p><?=floor(100*$index/$total)?>٪ از فایل‌ها · <?=$index?> از <?=$total?> فایل</p>
<?php elseif ($phase==='rollback'): ?><p><?=$index?> فایل برای بررسی و بازگردانی باقی مانده است.</p><?php endif;?>
<p id="work-hint"><?=$error?'پس از رفع مشکل، عملیات را ادامه دهید.':'صفحه را باز نگه دارید؛ مرحلهٔ بعد خودکار شروع می‌شود.'?></p>
<form method="post" id="advance"><?php csrfField($csrf); ?><input type="hidden" name="action" value="next"><button>ادامهٔ عملیات</button></form>
<?php if (!$error): ?><script>
const advance=document.querySelector('#advance');advance.hidden=true;
let timer=setTimeout(()=>advance.requestSubmit(),900);
addEventListener('offline',()=>{clearTimeout(timer);advance.hidden=false;document.querySelector('#work-hint').textContent='ارتباط قطع شد. پس از اتصال، ادامه را بزنید.'});
</script><?php endif; ?>
<?php if (in_array($phase,['ready','apply'],true)): ?><details class="recovery"><summary>گزینه‌های بازیابی</summary><form method="post"><?php csrfField($csrf); ?><label><input type="checkbox" required name="confirm_restore" value="yes"> ارتقا متوقف و فایل‌های قبلی بازگردانده شوند.</label><button name="action" value="restore">تأیید بازگردانی</button></form></details>
<script>document.querySelector('.recovery').addEventListener('toggle',e=>{if(e.target.open){if(typeof timer!=='undefined')clearTimeout(timer);document.querySelector('#advance').hidden=false;document.querySelector('#work-hint').textContent='ادامهٔ خودکار متوقف شد. ادامهٔ عملیات یا بازگردانی را انتخاب کنید.'}})</script><?php endif;?></section>
<?php else: ?><section class="up-card"><h2>نسخهٔ نصب‌شده <bdi><?=esc($current)?></bdi></h2>
<?php if ($phase==='done' && $target===$current): ?><p role="status">ارتقا <?php if($from): ?>از <bdi><?=esc($from)?></bdi> <?php endif;?>به <bdi><?=esc($target)?></bdi> با موفقیت انجام شد.</p><p>آخرین ارتقای موفق · <time><?=esc(releaseTimeTehran(gmdate('Y-m-d\TH:i:s\Z',$state['time'])))?></time> به وقت تهران</p>
<?php elseif ($phase==='done'): ?><p role="alert">نسخهٔ ثبت‌شده در گزارش ارتقا با نسخهٔ نصب‌شده تفاوت دارد.</p>
<?php elseif ($phase==='restored'): ?><p>نسخهٔ قبلی بازیابی شد.</p><?php endif;?></section>
<section class="up-card"><h2>کدام نسخه‌ها را می‌خواهی ببینی؟</h2><nav class="channels" aria-label="کانال نسخه"><?php foreach (['stable'=>'پایدار','preview'=>'آزمایشی'] as $key=>$name): ?><a href="?channel=<?=$key?>" aria-current="<?=$key===$channel?'true':'false'?>"><?=$key===$channel?'✓ ':''?><?=$name?></a><?php endforeach;?></nav>
<div id="catalog"><h3>نسخه‌های قابل ارتقای <?=$channelName?></h3>
<?php if ($listError): ?><form method="post"><?php csrfField($csrf); ?><button name="action" value="refresh">تلاش دوباره</button></form>
<?php elseif (!$error && !$rows): ?><p>در کانال <?=$channelName?>، نسخه‌ای جدیدتر از نسخهٔ نصب‌شدهٔ شما موجود نیست.</p><?php endif;?>
<?php foreach ($rows as $r): ?><article class="release"><h3><bdi><?=esc($r['version'])?></bdi></h3><p>انتشار · <time><?=esc(releaseTimeTehran($r['published_at']))?></time> به وقت تهران</p><details><summary>مشاهدهٔ تغییرات</summary><pre><?=esc($r['body'] ?: 'توضیحی ثبت نشده است.')?></pre></details>
<form method="post" class="install"><?php csrfField($csrf); ?><input type="hidden" name="release" value="<?=(int)$r['id']?>"><button class="action-button refresh" name="action" value="start">ارتقا به <bdi><?=esc($r['version'])?></bdi></button></form></article><?php endforeach;?></div></section>
<form method="post" class="tm-actions"><?php csrfField($csrf); ?><button class="action-button save" name="action" value="save" <?=$default===$channel?'disabled':''?>><?=$default===$channel?'✓ کانال پیش‌فرض ذخیره شده':'ذخیرهٔ کانال پیش‌فرض'?></button><button class="action-button refresh" name="action" value="refresh">بروزرسانی فهرست</button><a class="action-button exit" href="Dashboard.php">بازگشت به داشبورد</a></form>
<script>
const catalog=document.querySelector('#catalog');
document.querySelectorAll('.channels a').forEach(link=>link.addEventListener('click',event=>{
 if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
 document.querySelectorAll('.channels a').forEach(item=>{item.setAttribute('aria-current',String(item===link));item.textContent=item.textContent.replace(/^✓ /,'')});
 link.prepend('✓ ');catalog.textContent='در حال دریافت نسخه‌های '+link.textContent.replace('✓ ','')+'…';
}));
document.querySelectorAll('.install').forEach(form=>form.addEventListener('submit',()=>{catalog.setAttribute('aria-busy','true');form.querySelector('button').textContent='در حال دریافت و بررسی بسته…'}));
addEventListener('pageshow',event=>{if(event.persisted)location.reload()});
</script><?php $is_included = true; echo include __DIR__.'/Footer.php'; endif;?></main></body></html>

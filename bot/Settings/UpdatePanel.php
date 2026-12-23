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

// Keep the rc.6 recovery kernel byte-compatible. Only continue an authenticated operation.
function advanceUpgrade(Upgrade $up, GitHubRelease $client, string $action): void {
    ignore_user_abort(true);
    $limit=(int)ini_get('max_execution_time');
    $until=microtime(true)+($limit>0 ? max(1,min(9,$limit-5)) : 9);
    $before=$up->state();
    for ($i=0;$i<32;$i++) {
        if (!in_array($before['phase'],['ready','apply','rollback','finalizing'],true)) return;
        try {
            $up->action($action,null,$client);
        } catch (Throwable $e) {
            $failed=$up->state();
            // A busy gate, lost lock or interrupted request is resumable. Never undo another worker.
            if ($failed['phase']!=='apply' || $action!=='next'
                || !in_array($e->getMessage(),['بررسی نسخه ناموفق بود.','بررسی سلامت صف ناموفق بود.','خواندن فایل بسته ناموفق بود.','بسته در دسترس نیست؛ بازیابی را انتخاب کنید.'],true)) throw $e;
            $up->action('restore',null,$client);
        }
        $after=$up->state();
        if (microtime(true)>=$until || $after['version']!==$before['version'] ||
            ($after['folder']??null)!==($before['folder']??null)) return;
        $before=$after;
        $action='next';
    }
}
function runtimeReport(string $root): string {
    try {
        if (is_file($root.'/tmp/upgrade-active')) return 'توقف موقت ربات هنوز فعال است.';
        if (is_file($root.'/tmp/setup-pending.php') && !is_file($root.'/tmp/installed.lock')) return 'راه‌اندازی اولیه هنوز کامل نشده است.';
        foreach (['bot.php','app/services.php','app/run.php','app/ChatPanel.php','app/Destinations.php','modules/Telegram/FileHandler.php','vendor/autoload.php'] as $file) {
            if (!is_readable($root.'/'.$file)) return 'فایل قابل خواندن نیست · '.$file;
            if (str_ends_with($file,'.php') && function_exists('token_get_all')) token_get_all(file_get_contents($root.'/'.$file),TOKEN_PARSE);
        }
        if (!is_writable($root.'/tmp') || !is_writable($root.'/tmp/queue')) return 'امکان نوشتن در پوشهٔ صف وجود ندارد.';
        $cfg=require $root.'/Settings/config.php';
        if (empty($cfg['telegram']['API_KEY']) || !preg_match('/^[A-Za-z0-9_-]{1,256}$/D',$cfg['telegram']['webhook_secret']??'')) return 'تنظیمات اتصال تلگرام ناقص است.';
        $db=new PDO('sqlite:'.$root.'/tmp/queue/dispatch.sqlite');
        $db->exec('PRAGMA query_only=ON');
        $db->query('SELECT id,state FROM items LIMIT 1');
        return 'فایل‌های اصلی، تنظیمات محلی و دسترسی به صف بررسی شدند. برای بررسی اتصال تلگرام، مدیریت وب‌هوک را باز کنید.';
    } catch (Throwable $e) { return 'بررسی محلی کامل نشد · '.get_class($e); }
}
$default = ($_COOKIE['tbm_update_channel'] ?? '') === 'preview' ? 'preview' : 'stable';
$channel = ($_GET['channel'] ?? $default) === 'preview' ? 'preview' : 'stable';
$chosenChannel = in_array($_GET['channel'] ?? '', ['stable','preview'], true);
$finished = isset($_GET['finished']);
$browse = $chosenChannel && !$finished;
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
    if ($chosenChannel && !$post && $default !== $channel) {
        setcookie('tbm_update_channel',$channel,['expires'=>time()+31536000,'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    }
    if ($action === 'save' && !$active) {
        setcookie('tbm_update_channel',$channel,['expires'=>time()+31536000,'secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        header('Location: '.$self,true,303); exit;
    }
    if ($action === 'refresh' && !$active) {
        $cache = $root.'/tmp/cache/github-releases-'.hash('sha256','Samatic69/telegram-bot-manager').'.json';
        if (is_file($cache) && !unlink($cache)) throw new RuntimeException('تازه‌سازی فهرست ممکن نشد.');
        header('Location: '.$self,true,303); exit;
    }
    if (!$active && $browse) {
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
            if (!$release || $active || !hash_equals($release['asset_digest'], (string)($_POST['digest'] ?? '')) || $release['version'] !== ($_POST['version'] ?? null)) throw new RuntimeException('این نسخه برای شروع ارتقا در دسترس نیست.');
        }
        if ($action === 'restore' && (($_POST['confirm_restore'] ?? '') !== 'yes' || $state['phase']==='finalizing')) {
            throw new RuntimeException('بازگردانی به تأیید مدیر نیاز دارد.');
        }
        if ($action==='start') $up->action('start',$release,$client);
        elseif (in_array($action,['next','restore'],true)) advanceUpgrade($up,$client,$action);
        if ($action === 'start') {
            session_start(); $_SESSION['upgrade_origin']=['from'=>$current,'to'=>$release['version']]; session_write_close();
        }
        $after = $up->state();
        $destination = in_array($after['phase'], ['done','restored'],true) ? 'UpdatePanel.php?finished=1' : $self;
        header('Location: '.$destination,true,303); exit;
    }
} catch (Throwable $e) {
    $error = $listError ? 'فهرست نسخه‌ها از گیت‌هاب دریافت نشد.' : ($e instanceof RuntimeException ? $e->getMessage() : 'عملیات کامل نشد. گزارش هاست را بررسی کنید.');
    if (isset($up)) try {
        $state = $up->state();
        $active = in_array($state['phase'], ['ready','apply','rollback','finalizing'], true);
    } catch (Throwable) {}
}
$selection = $rows[(int)($_GET['pick'] ?? 0)] ?? null;
if ($error || $post) $selection = null;
$phase=$state['phase'];
$target=(string)($state['version'] ?? '');
$from = ($origin['to'] ?? null) === $target ? ($origin['from'] ?? '') : '';
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>به‌روزرسانی برنامه</title><link rel="stylesheet" href="ui.css?v=rc6">
<style>
.up-card,.release{margin:1rem 0;padding:1rem;border:1px solid var(--tm-line);border-radius:15px;background:white}.up-card h2,.release h3{margin:.25rem 0}.channels{display:flex;gap:.5rem}.channels a{flex:1;padding:.6rem;text-align:center;text-decoration:none;border:1px solid #b8c4d4;border-radius:10px}.channels [aria-current=true]{background:#195cc7;color:white}.release button,#work button{padding:.6rem 1rem;cursor:pointer}.tm-settings bdi,time{display:inline-block;direction:ltr;white-space:nowrap}.up-card progress{width:100%;accent-color:#195cc7}.release pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}.tm-actions button:disabled{opacity:.75}.recovery{margin:1rem 0}.up-error{color:#962838}.up-card form{margin:.6rem 0}
[hidden]{display:none!important}.release-choice{display:block;text-decoration:none;color:inherit;padding:.55rem;border:1px solid #aebbd0;border-radius:.65rem}.release-choice[aria-current=true]{outline:2px solid #195cc7}.tm-settings .tm-actions{flex-direction:column}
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
<p id="work-hint"><?=$error?'پس از رفع مشکل، عملیات را ادامه دهید.':'تا نمایش نتیجه، صفحه را باز نگه دارید. اگر ارتباط قطع شد، از همین صفحه ادامه دهید.'?></p>
<form method="post" id="advance"><?php csrfField($csrf); ?><input type="hidden" name="action" value="next"><div class="tm-actions"><button class="action-button save">ادامهٔ نصب یا بازیابی <bdi><?=esc($target)?></bdi></button><a class="action-button exit" href="Dashboard.php">بازگشت به داشبورد</a></div></form>
<?php if (!$error): ?><script>
const advance=document.querySelector('#advance');
advance.addEventListener('submit',()=>{clearTimeout(timer);advance.hidden=true});
addEventListener('pageshow',e=>{if(e.persisted)location.reload()});
let timer=setTimeout(()=>{if(navigator.onLine && !document.querySelector('.recovery[open]'))advance.requestSubmit()},900);
addEventListener('offline',()=>{clearTimeout(timer);advance.hidden=false;document.querySelector('#work-hint').textContent='ارتباط قطع شد. پس از اتصال، ادامه را بزنید.'});
</script><?php endif; ?>
<?php if (in_array($phase,['ready','apply'],true)): ?><details class="recovery"><summary>گزینه‌های بازیابی</summary><form method="post"><?php csrfField($csrf); ?><label><input type="checkbox" required name="confirm_restore" value="yes"> ارتقا متوقف و فایل‌های قبلی بازگردانده شوند.</label><button type="button" onclick="this.closest(\x27details\x27).open=false">انصراف از بازیابی</button><button name="action" value="restore">تأیید بازگردانی</button></form></details>
<script>document.querySelector('.recovery').addEventListener('toggle',e=>{if(e.target.open){if(typeof timer!=='undefined')clearTimeout(timer);document.querySelector('#advance').hidden=true;document.querySelector('#work-hint').textContent='برای ادامهٔ عملیات، بخش بازیابی را ببندید.'}else{document.querySelector('#advance').hidden=false;document.querySelector('#work-hint').textContent='برای ادامهٔ همین عملیات، دکمهٔ ادامه را بزنید.'}})</script><?php endif;?></section>
<?php else: ?><section class="up-card"><h2>نسخهٔ نصب‌شده <bdi><?=esc($current)?></bdi></h2>
<?php if ($phase==='done' && $target===$current): ?>
<p><?=esc(runtimeReport($root))?> <a href="Webhook.php">مدیریت وب‌هوک</a></p><p role="status">ارتقا <?php if($from): ?>از <bdi><?=esc($from)?></bdi> <?php endif;?>به <bdi><?=esc($target)?></bdi> با موفقیت انجام شد.</p><p>آخرین ارتقای موفق · <time><?=esc(releaseTimeTehran(gmdate('Y-m-d\TH:i:s\Z',$state['time'])))?></time> به وقت تهران</p>
<?php elseif ($phase==='done'): ?><p role="alert">نسخهٔ ثبت‌شده در گزارش ارتقا با نسخهٔ نصب‌شده تفاوت دارد.</p>
<?php elseif ($phase==='restored'): ?><p>نسخهٔ قبلی بازیابی شد.</p><?php endif;?></section>
<?php if (!$finished || !in_array($phase,['done','restored'],true)): ?>
<section class="up-card"><h2>انتخاب کانال</h2>
<nav class="channels" aria-label="کانال انتشار"><?php foreach (['stable'=>'پایدار','preview'=>'آزمایشی'] as $key=>$name): $checked=$browse && $key===$channel; ?><a href="?channel=<?=$key?>" aria-current="<?=$checked?'true':'false'?>"><?=$checked?'✓ ':''?><?=$name?></a><?php endforeach;?></nav>
<?php if (!$browse): ?><p>برای دیدن نسخه‌های قابل نصب، یک کانال را انتخاب کنید.</p><?php endif;?></section>
<?php if ($browse && !$listError): ?><section class="up-card"><h2>نسخه‌های <?=$channelName?></h2>
<?php if (!$error && !$rows): ?><p>در این کانال نسخه‌ای جدیدتر از نسخهٔ نصب‌شده موجود نیست.</p><?php endif;?>
<?php foreach ($rows as $row): $marked=$selection && $selection['id']===$row['id']; ?>
<article class="release"><a class="release-choice" href="<?=esc($self)?>&amp;pick=<?=(int)$row['id']?>#decision" aria-current="<?=$marked?'true':'false'?>"><?=$marked?'✓ انتخاب شده':'انتخاب نسخه'?> <bdi><?=esc($row['version'])?></bdi></a>
<p>انتشار · <time><?=esc(releaseTimeTehran($row['published_at']))?></time> به وقت تهران</p>
<details><summary>مشاهدهٔ تغییرات</summary><pre><?=esc($row['body'] ?: 'توضیحی ثبت نشده است.')?></pre></details></article><?php endforeach;?></section><?php endif;endif;?>
<div id="decision">
<?php if ($selection): ?><p>نسخهٔ نصب‌شده <bdi><?=esc($current)?></bdi> · مقصد <bdi><?=esc($selection['version'])?></bdi> · <?=$channelName?></p>
<form id="install" method="post" action="<?=esc($self)?>" class="tm-actions"><?php csrfField($csrf); ?>
<input type="hidden" name="action" value="start"><input type="hidden" name="release" value="<?=(int)$selection['id']?>"><input type="hidden" name="version" value="<?=esc($selection['version'])?>"><input type="hidden" name="digest" value="<?=esc($selection['asset_digest'])?>">
<button class="action-button save">نصب نسخهٔ <bdi><?=esc($selection['version'])?></bdi></button><a class="action-button exit" href="<?=esc($self)?>">انصراف از انتخاب</a></form>
<p id="starting" role="status" hidden>در حال دریافت و بررسی بسته…</p>
<script>document.getElementById('install').addEventListener('submit',function(e){if(this.hidden){e.preventDefault();return}this.hidden=true;document.querySelector('#starting').hidden=false})</script>
<?php else: ?><form class="tm-actions" method="post"><?php csrfField($csrf); if($listError): ?><button class="action-button save" name="action" value="refresh">دریافت دوبارهٔ فهرست</button><?php endif;?><a class="action-button exit" href="Dashboard.php">بازگشت به داشبورد</a></form><?php endif;?></div>
<script>
document.querySelectorAll('.channels a').forEach(link=>link.addEventListener('click',event=>{
    if(event.ctrlKey || event.shiftKey || event.metaKey || event.altKey) return;
    document.querySelector('#decision').textContent='در حال دریافت فهرست کانال '+link.textContent.replace('✓ ','')+'…';
    document.querySelectorAll('.release').forEach(row=>row.hidden=true);
}));
addEventListener('pageshow',event=>{if(event.persisted)location.reload()});</script>
<?php $is_included = true; echo include __DIR__.'/Footer.php'; endif;?></main></body></html>

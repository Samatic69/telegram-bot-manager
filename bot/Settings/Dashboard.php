<?php
declare(strict_types=1);
session_start();
if (($_SESSION['is_authenticated'] ?? false) !== true) { header('Location: login.php'); exit; }
$upgradeNotice = '';
if (in_array(strtolower($_SESSION['role'] ?? ''), ['owner','admin'], true)) {
    require_once dirname(__DIR__).'/app/Upgrade.php';
    require_once dirname(__DIR__).'/app/ReleaseTime.php';
    try {
        $status = (new Upgrade(dirname(__DIR__)))->state();
        if (in_array($status['phase'], ['ready','apply','rollback','finalizing'], true)) {
            $upgradeNotice = 'عملیات نسخهٔ '.$status['version'].' نیمه‌تمام است · مشاهده و ادامه';
        } elseif ($status['phase'] === 'done') {
            $installed = trim((string)@file_get_contents(dirname(__DIR__).'/RELEASE'));
            $upgradeNotice = $installed === $status['version']
                ? 'آخرین ارتقای موفق · '.$installed.' · '.releaseTimeTehran(gmdate('Y-m-d\TH:i:s\Z',$status['time'])).' به وقت تهران'
                : 'نسخهٔ نصب‌شده با گزارش ارتقا مطابقت ندارد · بررسی وضعیت';
        }
    } catch (Throwable) {
        $upgradeNotice = 'وضعیت ارتقا قابل خواندن نیست · بررسی وضعیت';
    }
}
$buttons=[];
$config=__DIR__.'/Dashboard_config.php';
if (is_file($config)) { require $config; }
$buttons=is_array($buttons??null)?$buttons:[];
if (!in_array('Update.php',array_column($buttons,'link'),true)) {
    $buttons[]=['label'=>'به‌روزرسانی برنامه','link'=>'Update.php','order'=>90,'emoji'=>'🔄'];
}
usort($buttons,static fn($a,$b)=>(int)($a['order']??0)<=>(int)($b['order']??0));
usort($buttons,static fn($a,$b)=>(int)($a['order']??0)<=>(int)($b['order']??0));
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>داشبورد مدیریت ربات</title><link rel="stylesheet" href="ui.css?v=1.0.5"><style>
body{padding:clamp(16px,4vw,40px)!important}.dash{max-width:1120px;margin:0 auto}.hero{padding:clamp(22px,5vw,42px);border-radius:24px;background:linear-gradient(130deg,#2449c7,#3978f5);color:white;box-shadow:0 18px 40px #2449c733;margin-bottom:26px}.hero h1{font-size:clamp(1.6rem,4vw,2.4rem);margin:0}.hero p{margin:8px 0 0;color:#e8efff}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr));gap:16px}.tile{min-height:114px;display:flex;align-items:center;justify-content:space-between;gap:14px;padding:22px;border:1px solid var(--tm-line);border-radius:19px;background:white;color:var(--tm-ink);text-decoration:none;box-shadow:var(--tm-shadow);font-weight:700;transition:transform .2s,box-shadow .2s}.tile:hover{transform:translateY(-3px);box-shadow:0 18px 34px #2035571c}.tile .emoji{font-size:1.7rem}.tile.queue{border-color:#b9c9ff;background:linear-gradient(135deg,#fff,#f2f5ff)}.foot{margin-top:22px;color:var(--tm-muted);font-size:.9rem}@media(max-width:480px){.grid{grid-template-columns:1fr}.tile{min-height:82px;padding:18px}}
</style>
</head><body><main class="dash"><header class="hero"><h1>📊 داشبورد مدیریت</h1><p><?php if (is_file(dirname(__DIR__)."/tmp/upgrade-active") || in_array($status["phase"]??"",["ready","apply","rollback","finalizing"],true)): ?>ارتقا هنوز کامل نشده است<?php else: ?>نسخهٔ <?= htmlspecialchars(trim((string)file_get_contents(is_file(__DIR__."/../RELEASE") ? __DIR__."/../RELEASE" : __DIR__."/../VERSION")), ENT_QUOTES, "UTF-8") ?><?php endif ?></p></header><?php if ($upgradeNotice): ?><p><a class="tile" href="UpdatePanel.php"><?=htmlspecialchars($upgradeNotice,ENT_QUOTES,"UTF-8")?></a></p><?php endif;?><nav class="grid" aria-label="بخش‌های مدیریت">
<?php foreach($buttons as $button): $link=(string)($button['link']??'#'); if (!preg_match('/^[A-Za-z0-9_.-]+\.php$/D',$link)) $link='#'; $label=(string)($button['label']??'بخش'); $isQueue=$link==='queue.php'; if ($link==='Update.php' && is_file(__DIR__.'/UpdatePanel.php')) $link='UpdatePanel.php'; ?>
<a class="tile<?= $isQueue?' queue':'' ?>" href="<?=htmlspecialchars($link,ENT_QUOTES,'UTF-8')?>"><span><?=htmlspecialchars($label,ENT_QUOTES,'UTF-8')?></span><?php if(!empty($button['emoji'])):?><span class="emoji" aria-hidden="true"><?=htmlspecialchars((string)$button['emoji'],ENT_QUOTES,'UTF-8')?></span><?php endif;?></a>
<?php endforeach;?></nav><p class="foot">نسخه <?=htmlspecialchars(trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')),ENT_QUOTES,'UTF-8')?> · پنل مدیریت</p></main></body></html>

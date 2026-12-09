<?php
declare(strict_types=1);

$_SERVER['HTTPS'] = 'on';
session_start();
$_SESSION['installer_130_list_time'] = time();
$row = ['date'=>'2026-12-09','tag'=>'hosting-test','notes'=>'<sample>', 'digest'=>'fixture'];
$_SESSION['installer_130_choices'] = [
    10 => ['label'=>'v1.0.3','preview'=>false] + $row,
    12 => ['label'=>'v1.0.6-rc.1','preview'=>true] + $row,
    11 => ['label'=>'v1.0.1','preview'=>false] + $row,
];
ob_start();
require __DIR__.'/../installer-v1.3.0.php';
$page = ob_get_clean();
foreach (['نصب نسخهٔ پایدار','نصب نسخهٔ آزمایشی','value="12"','v1.0.6-rc.1','نسخه‌های قبلی پایدار','&lt;sample&gt;'] as $expected) {
    if (!str_contains($page, $expected)) throw new RuntimeException('Installer rendering regression: '.$expected);
}
if (str_contains($page,'<sample>')) throw new RuntimeException('Unescaped release notes');

<?php
declare(strict_types=1);

$_SERVER['HTTPS'] = 'on';
session_start();
$_SESSION['installer_131_list_time'] = time();
$row = ['date'=>'2026-12-09T22:45:19Z','tag'=>'hosting-test','notes'=>'<sample>', 'digest'=>'fixture'];
$_SESSION['installer_131_choices'] = [
    10 => ['label'=>'v1.0.3','preview'=>false] + $row,
    12 => ['label'=>'v1.0.6-rc.1','preview'=>true] + $row,
    11 => ['label'=>'v1.0.1','preview'=>false] + $row,
];
ob_start();
require __DIR__.'/../installer-v1.3.1.php';
$page = ob_get_clean();
foreach (['نصب نسخهٔ پایدار','نصب نسخهٔ آزمایشی','value="12"','v1.0.6-rc.1','نسخه‌های قبلی پایدار','&lt;sample&gt;','2026-12-10 02:15'] as $expected) {
    if (!str_contains($page, $expected)) throw new RuntimeException('Installer rendering regression: '.$expected);
}
if (str_contains($page,'<sample>')) throw new RuntimeException('Unescaped release notes');

if (releaseTimeTehran('') !== 'نامشخص') throw new RuntimeException('Missing timestamp');

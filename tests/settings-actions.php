<?php
declare(strict_types=1);
require dirname(__DIR__).'/bot/Settings/panel-actions.php';
foreach ([['queue',false,'30'],['update',false,'stable'],['update',true,'preview']] as [$page,$preview,$selected]) {
    ob_start();
    panelActions($page,$preview);
    $html = ob_get_clean();
    foreach (['>ذخیره<','>بروزرسانی<','href="Dashboard.php">بازگشت<','value="'.$selected.'" selected'] as $required) {
        if (!str_contains($html,$required)) throw new RuntimeException($page.' action missing');
    }
}

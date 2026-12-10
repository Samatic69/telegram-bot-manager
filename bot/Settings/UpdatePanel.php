<?php
declare(strict_types=1);

// The original controller also serves as the recovery entry point during upgrades.
if (!isset($_GET['channel']) && ($_COOKIE['tbm_update_channel'] ?? '') === 'preview') {
    $_GET['channel'] = 'preview';
}
ob_start();
require __DIR__.'/Update.php';
$html = ob_get_clean();
require_once __DIR__.'/panel-actions.php';
ob_start();
panelActions('update', $preview);
$toolbar = ob_get_clean();
echo str_replace(
    ['href="ui.css"', '<main><a href="Dashboard.php">داشبورد</a>', '</main>'],
    ['href="ui.css?v=rc5"', '<main class="tm-settings tm-update">', $toolbar.'</main>'],
    $html
);

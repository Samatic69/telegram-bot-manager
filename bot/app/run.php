<?php
declare(strict_types=1);
require_once __DIR__.'/services.php';
require_once __DIR__.'/WorkQueue.php';
function processNext(): bool {
    $settings = new SettingsManager(dirname(__DIR__).'/Settings/config.php');
    [, $callbacks] = services($settings);
    return (new WorkQueue())->runOne($callbacks);
}
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    processNext();
    file_put_contents(dirname(__DIR__).'/tmp/cron-last', (string)time(), LOCK_EX);
}

<?php
declare(strict_types=1);
require_once __DIR__.'/UpgradeGate.php';
enterBotRuntime();
require_once __DIR__.'/services.php';
require_once __DIR__.'/WorkQueue.php';
function processNext(string $source = 'panel'): bool {
    $settings = new SettingsManager(dirname(__DIR__).'/Settings/config.php');
    [$files, $callbacks, , $logger] = services($settings);
    $files->maintenance();
    return (new WorkQueue())->runOne($callbacks, $logger, $source);
}
function processOutgoing():bool {
    try {
        require_once __DIR__.'/ChatPanel.php';
        $config=require dirname(__DIR__).'/Settings/config.php';
        return ChatPanel::pump($config['telegram']['API_KEY']);
    } catch(Throwable $e){error_log('outbox '.get_class($e));return false;}
}
function processBatch(int $maxSeconds = 45, int $maxJobs = 40, string $source = 'cli'): int {
    $start = microtime(true);
    $processed = 0;
    while ($processed < max(1, $maxJobs)) {
        if ($processed > 0 && microtime(true) - $start >= max(1, $maxSeconds)) break;
        $received=processNext($source);
        if ($received) $processed++;
        if (microtime(true)-$start >= $maxSeconds) break;
        $sent=$processed<$maxJobs && processOutgoing();
        if ($sent) $processed++;
        if (!$received && !$sent) break;
        if ($source==='webhook' && $sent) break;
    }
    return $processed;
}
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    processBatch(45, 40);
    file_put_contents(dirname(__DIR__).'/tmp/cron-last', (string)time(), LOCK_EX);
}

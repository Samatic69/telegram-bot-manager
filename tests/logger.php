<?php
declare(strict_types=1);
require_once __DIR__.'/../bot/modules/Core/Logger.php';

date_default_timezone_set('UTC');

foreach (['normal','debug','disabled','linear'] as $mode) {
    $name = 'test-'.bin2hex(random_bytes(8)).'.json';
    $path = __DIR__.'/../bot/tmp/logs/'.$name;
    $logger = new Logger(['log'=>[
        'log_file_name'=>$name,
        'timezone'=>'Asia/Tehran',
        'log_file'=>$mode === 'disabled' ? 'no' : 'yes',
        'log_debug'=>$mode === 'debug' ? 'yes' : 'no',
        'log_type'=>$mode === 'linear' ? 'linear' : 'advanced',
    ]]);
    try {
        $context = ['job'=>'sample-job','elapsed_ms'=>12,'otp'=>'sensitive-marker','url'=>'https://example.com/sensitive-marker','resp'=>['text'=>'sensitive-marker']];
        $logger->debug('queue_step_finished', $context);
        $logger->info('file_ready', $context);
        $logger->warning('job_retry_scheduled', $context);
        $logger->error('job_failed', $context + ['written'=>2048,'http'=>206,'write_failed'=>false,'limit_exceeded'=>true,'exception'=>'UnexpectedValueException']);
        if ($mode === 'disabled') {
            if (file_exists($path)) throw new RuntimeException('Logging was disabled');
            continue;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $levels = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (str_contains($line,'sensitive-marker') || $row['context']['job_id'] !== 'sample-job') throw new RuntimeException('Unsafe or uncorrelated event');
            if (isset($row['context']['elapsed_ms']) !== ($mode !== 'linear' || in_array($row['level'], ['WARNING', 'ERROR'], true))) throw new RuntimeException('Unexpected context format');
            if (!str_ends_with($row['timestamp'], '+03:30')) throw new RuntimeException('Unexpected log timezone');
            if ($row['level'] === 'ERROR' && (($row['context']['written'] ?? null) !== 2048
                || ($row['context']['http_code'] ?? null) !== 206
                || ($row['context']['write_failed'] ?? null) !== false
                || ($row['context']['limit_exceeded'] ?? null) !== true
                || ($row['context']['exception'] ?? null) !== 'UnexpectedValueException')) {
                throw new RuntimeException('Missing safe download diagnostics');
            }
            $levels[] = $row['level'];
        }
        $expected = ['INFO','WARNING','ERROR'];
        if ($mode === 'debug') array_unshift($expected,'DEBUG');
        if ($levels !== $expected) throw new RuntimeException('Unexpected levels: '.$mode);
    } finally {
        if (is_file($path)) unlink($path);
    }
}
echo "logger modes verified\n";

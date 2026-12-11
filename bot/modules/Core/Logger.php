<?php
//modules/Core/Logger.php
declare(strict_types=1);

final class Logger {
    private bool $enabled;
    private string $file;
    private bool $advanced;
    private bool $debugEnabled;
    private DateTimeZone $timezone;

    public function __construct(private SettingsManager|array $settings) {
        $cfg = is_array($settings) ? $settings : $settings->all();
        $log = $cfg['log'] ?? [];
        $this->enabled  = (($log['log_file'] ?? 'yes') === 'yes');
        $this->advanced = (($log['log_type'] ?? 'advanced') === 'advanced');
        $this->debugEnabled = ($log['log_debug'] ?? 'no') === 'yes';
        try {
            $this->timezone = new DateTimeZone((string)($log['timezone'] ?? 'Asia/Tehran'));
        } catch (Exception) {
            $this->timezone = new DateTimeZone('Asia/Tehran');
        }
        $name = $log['log_file_name'] ?? 'system.json';

        // two levels up (modules/Core -> modules -> bot)
        $root = dirname(__DIR__, 2); // /.../bot
        $this->file = rtrim($root, '/') . '/tmp/logs/' . $name;

        if (!is_dir(dirname($this->file))) {
            @mkdir(dirname($this->file), 0775, true);
        }
    }

    private function writeRow(string $level, string $message, array $context=[]): void {
        if (!$this->enabled) return;
        $row = [
            'timestamp'=>(new DateTimeImmutable('now', $this->timezone))->format('Y-m-d\TH:i:s.uP'),
            'level'=>strtoupper($level),
            'message'=>$message
        ];
        // Only application-owned identifiers and diagnostic measurements may leave the request.
        $safe = [];
        $id = $context['job_id'] ?? $context['job'] ?? null;
        if (is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $id)) $safe['job_id'] = $id;
        if ($this->advanced || ($this->debugEnabled && $level === 'DEBUG')) {
            foreach (['bytes','size','limit','attempt','retry_seconds','elapsed_ms','speed_bytes_per_s','http_code','error_code','errno','count','jobs_count'] as $key) {
                if (isset($context[$key]) && is_int($context[$key])) $safe[$key] = $context[$key];
            }
            foreach (['source'=>['webhook','cli','panel'], 'reason'=>['interrupted','delivery_retry','processing_error','access_or_input']] as $key=>$values) {
                if (in_array($context[$key] ?? null, $values, true)) $safe[$key] = $context[$key];
            }
        }
        if ($level === 'WARNING' || $level === 'ERROR') {
            foreach (['bytes', 'written', 'offset', 'expected', 'limit', 'http_code', 'error_code', 'errno', 'elapsed_ms', 'retry_seconds'] as $key) {
                if (is_int($context[$key] ?? null)) $safe[$key] = $context[$key];
            }
            if (is_int($context['http'] ?? null)) $safe['http_code'] = $context['http'];
            foreach (['limit_exceeded', 'write_failed', 'resume_rejected'] as $key) {
                if (is_bool($context[$key] ?? null)) $safe[$key] = $context[$key];
            }
            if (in_array($context['method'] ?? null, ['sendMessage', 'editMessageText', 'editMessageReplyMarkup', 'answerCallbackQuery', 'forwardMessage'], true)) $safe['method'] = $context['method'];
            if (in_array($context['exception'] ?? null, ['PDOException', 'UnexpectedValueException', 'DomainException', 'RuntimeException', 'JsonException', 'TypeError', 'Error', 'Throwable'], true)) $safe['exception'] = $context['exception'];
        }
        if ($safe) $row['context'] = $safe;
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
        @file_put_contents($this->file, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
    public function debug(string $m, array $c=[]): void {
        if ($this->debugEnabled) $this->writeRow('DEBUG', $m, $c);
    }
    public function info(string $m, array $c=[]): void    { $this->writeRow('INFO',    $m, $c); }
    public function warning(string $m, array $c=[]): void { $this->writeRow('WARNING', $m, $c); }
    public function error(string $m, array $c=[]): void   { $this->writeRow('ERROR',   $m, $c); }
}

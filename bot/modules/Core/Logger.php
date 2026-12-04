<?php
//modules/Core/Logger.php
declare(strict_types=1);

final class Logger {
    private bool $enabled;
    private string $file;
    private bool $advanced;

    public function __construct(private SettingsManager|array $settings) {
        $cfg = is_array($settings) ? $settings : $settings->all();
        $log = $cfg['log'] ?? [];
        $this->enabled  = (($log['log_file'] ?? 'yes') === 'yes');
        $this->advanced = (($log['log_type'] ?? 'advanced') === 'advanced');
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
            'timestamp'=>date('Y-m-d H:i:s'),
            'level'=>strtoupper($level),
            'message'=>$message
        ];
        if ($this->advanced && !empty($context)) $row['context'] = $context;
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
        error_log($json . PHP_EOL, 3, $this->file);
    }
    public function info(string $m, array $c=[]): void    { $this->writeRow('INFO',    $m, $c); }
    public function warning(string $m, array $c=[]): void { $this->writeRow('WARNING', $m, $c); }
    public function error(string $m, array $c=[]): void   { $this->writeRow('ERROR',   $m, $c); }
}

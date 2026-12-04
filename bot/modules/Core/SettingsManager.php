<?php
//modules/Core/SettingsManager.php
declare(strict_types=1);

final class SettingsManager {
    private array $data = [];
    public function __construct(string $filePath) {
        if (is_file($filePath)) {
            $loaded = include $filePath;
            if (is_array($loaded)) $this->data = $loaded;
        }
    }
    public function all(): array { return $this->data; }
    public function get(string $path, mixed $default=null): mixed {
        $parts = explode('.', $path);
        $cur = $this->data;
        foreach ($parts as $p) {
            if (!is_array($cur) || !array_key_exists($p, $cur)) return $default;
            $cur = $cur[$p];
        }
        return $cur;
    }
}
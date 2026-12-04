<?php

declare(strict_types=1);

function generate_server_info(): string {
    // مسیرهای فایل
    $cacheDir = dirname(__DIR__) . '/tmp/cache';
    $cacheFile = $cacheDir . '/server_info.cache';
    $cacheTime = 86400; // 24 ساعت
    
    // ایجاد خودکار پوشه کش اگر وجود نداشت
    if (!file_exists($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }

    // اگر کش معتبر است استفاده کن
    if (file_exists($cacheFile) && 
        (time() - filemtime($cacheFile)) < $cacheTime) {
        return file_get_contents($cacheFile);
    }

    // محاسبات اطلاعات سرور
    $get_size = function() {
        $size = ini_get('upload_max_filesize');
        $unit = strtoupper(substr($size, -1));
        $value = (int)$size;
        return match ($unit) {
            'G' => $value * 1024,
            'M' => $value,
            'K' => (int)ceil($value / 1024),
            default => $value,
        };
    };

    $uploadMaxMB = $get_size();
    $uploadSize = $uploadMaxMB >= 1024 ? 
        number_format($uploadMaxMB / 1024, 1) . ' گیگابایت' : 
        $uploadMaxMB . ' مگابایت';

    $phpVersion = phpversion();
    $phpColor = version_compare($phpVersion, '8.0.0', '<') ? 'danger' : 'success';
    $phpIcon = version_compare($phpVersion, '8.0.0', '<') ? '⚠️' : '✅';

    // ساخت HTML
    $html = <<<HTML
    <footer class="server-info mt-4 border-top pt-3">
        <div class="row justify-content-center small">
            <div class="col-auto">
                <span class="badge bg-light text-dark border">
                    <i class="bi bi-upload me-1"></i> {$uploadSize}
                </span>
            </div>
            <div class="col-auto">
                <span class="badge bg-light text-{$phpColor} border">
                    {$phpIcon} PHP v{$phpVersion}
                </span>
            </div>
        </div>
    </footer>
HTML;

    // ذخیره در کش
    file_put_contents($cacheFile, $html, LOCK_EX);
    return $html;
}

// اگر مستقیما باز شد اطلاعات را نمایش بده
if (!isset($is_included)) {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (($_SESSION['is_authenticated'] ?? false) !== true) {
        http_response_code(403);
        exit('دسترسی غیرمجاز');
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html dir="rtl"><head>';
    echo '<title>اطلاعات سرور</title>';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">';
    echo '</head><body class="p-3">';
    echo generate_server_info();
    echo '</body></html>';
    exit;
}

return generate_server_info();

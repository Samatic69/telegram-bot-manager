<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

const ALLOWED_ACTIONS = ['check', 'set'];
const CONFIG_FILE_EXTENSION = '*.php';
const WEBHOOK_FILE_PATH = '../';

// AJAX handler برای بروزرسانی لیست فایل‌ها
if (isset($_POST['ajax_refresh'])) {
    $data = [
        'config_files'   => getConfigFiles(),
        'webhook_files'  => getWebhookFiles()
    ];
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function setWebhook(string $apiKey, string $webhookUrl, string $secret = ''): array {
    $ch = curl_init("https://api.telegram.org/bot{$apiKey}/setWebhook");
    $payload = ['url' => $webhookUrl];
    if ($secret !== '') $payload['secret_token'] = $secret;
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POSTFIELDS => http_build_query($payload),
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode((string)$response, true);
    return is_array($decoded) ? $decoded : ['ok' => false, 'description' => 'ارتباط با API تلگرام برقرار نشد', 'http' => $status];
}

function checkWebhookStatus(string $apiKey): array {
    $url = "https://api.telegram.org/bot{$apiKey}/getWebhookInfo";
    $response = @file_get_contents($url);
    return $response ? json_decode($response, true) : ['ok' => false, 'description' => 'ارتباط با API تلگرام برقرار نشد'];
}

function getConfigFiles(): array {
    $files = glob(CONFIG_FILE_EXTENSION);
    $preferredFile = 'config.php';
    if (in_array($preferredFile, $files)) {
        $files = array_diff($files, [$preferredFile]);
        array_unshift($files, $preferredFile);
    } else {
        sort($files);
    }
    return $files;
}

function getWebhookFiles(): array {
    $files = glob(WEBHOOK_FILE_PATH . '*.php');
    $files = array_map('basename', $files);
    $files = array_filter($files, fn($file) => strpos($file, 'bot') !== false || strpos($file, 'webhook') !== false);
    sort($files);
    return $files;
}

function buildWebhookUrl(string $domain, string $fileName): string {
    $parentPath = dirname(dirname($_SERVER['SCRIPT_NAME']));
    return "https://{$domain}{$parentPath}/{$fileName}";
}

function getCsrfToken(): string {
    if (!isset($_SESSION['csrf_token']) || empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCsrfToken(string $token): bool {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// متغیرهای اولیه
$webhookInfo = $result = $error = $generatedWebhookUrl = null;
$csrfToken = getCsrfToken();

// پردازش درخواست‌های فرم
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['step'], $_POST['csrf_token']) && validateCsrfToken($_POST['csrf_token'])) {
    $step = (int) $_POST['step'];

    if ($step === 1) {
        if (!empty($_POST['selectedFile']) && !empty($_POST['action']) && in_array($_POST['action'], ALLOWED_ACTIONS)) {
            $selectedFile = htmlspecialchars($_POST['selectedFile'], ENT_QUOTES, 'UTF-8');
            if (file_exists($selectedFile)) {
                $config = include $selectedFile;
                $apiKey = $config['telegram']['API_KEY'] ?? '';
                if (!empty($apiKey)) {
                    $_SESSION['selectedFile']  = $selectedFile;
                    $_SESSION['action']        = htmlspecialchars($_POST['action'], ENT_QUOTES, 'UTF-8');
                    $_SESSION['currentApiKey'] = $apiKey;
                    $_SESSION['currentWebhookSecret'] = (string)($config['telegram']['webhook_secret'] ?? '');
                } else {
                    $error = '❌ کلید API در فایل کانفیگ یافت نشد!';
                }
            } else {
                $error = '❌ فایل کانفیگ انتخاب‌شده وجود ندارد!';
            }
        } else {
            $error = '❌ لطفاً فایل کانفیگ و نوع عملیات را انتخاب کنید!';
        }
    } elseif ($step === 2) {
        if (isset($_SESSION['currentApiKey'], $_SESSION['action']) && in_array($_SESSION['action'], ALLOWED_ACTIONS)) {
            $apiKey = $_SESSION['currentApiKey'];
            if ($_SESSION['action'] === 'check') {
                $webhookInfo = checkWebhookStatus($apiKey);
            } elseif ($_SESSION['action'] === 'set' && !empty($_POST['defaultProgram'])) {
                $defaultProgram = htmlspecialchars($_POST['defaultProgram'], ENT_QUOTES, 'UTF-8');
                if (file_exists(WEBHOOK_FILE_PATH . $defaultProgram)) {
                    $domain = $_SERVER['HTTP_HOST'];
                    $webhookUrl = buildWebhookUrl($domain, $defaultProgram);
                    $generatedWebhookUrl = $webhookUrl;
                    $result = setWebhook($apiKey, $webhookUrl, (string)($_SESSION['currentWebhookSecret'] ?? ''));
                } else {
                    $error = '❌ فایل مقصد وب‌هوک در پوشه پدر یافت نشد!';
                }
            } else {
                $error = '❌ لطفاً فایل وب‌هوک را انتخاب کنید!';
            }
            // پاکسازی session بعد از عملیات
            $isAuthenticated = $_SESSION['is_authenticated'] ?? false;
            session_destroy();
            session_start();
            $_SESSION['is_authenticated'] = $isAuthenticated;
        } else {
            $error = '❌ اطلاعات جلسه نامعتبر است!';
            session_destroy();
            session_start();
            $_SESSION['is_authenticated'] = true;
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['ajax_refresh'])) {
    $error = '❌ توکن CSRF نامعتبر است!';
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت وب‌هوک تلگرام</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        .form-container { max-width: 800px; margin: 2rem auto; padding: 2rem; background: #fff; border-radius: 10px; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1); }
        .token-preview, .pre-style { background: #f8f9fa; padding: 1rem; border-radius: 8px; direction: ltr; font-family: 'Courier New', Courier, monospace; }
        .json-result { max-height: 300px; overflow-y: auto; border: 1px solid #dee2e6; }
        .step-header { border-bottom: 2px solid #007bff; padding-bottom: 1rem; margin-bottom: 2rem; }
        .action-button { padding: 0.75rem 1.5rem; color: white; border: none; border-radius: 0.5rem; font-size: 1rem; font-weight: 600; cursor: pointer; transition: all 0.3s ease; box-shadow: 0 4px 8px rgba(0,0,0,0.1); margin: 0.5rem; position: relative; }
        .action-button.save { background: #28a745; }
        .action-button.save:hover { background: #218838; transform: translateY(-2px); }
        .action-button.refresh { background: #0d6efd; }
        .action-button.refresh:hover { background: #1e88e5; transform: translateY(-2px); }
        .action-button.exit { background: #6c757d; }
        .action-button.exit:hover { background: #5c636a; transform: translateY(-2px); }
        .action-button:active { transform: translateY(0); box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .button-group { display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: flex-end; align-items: center; }
    </style>
</head>
<body class="bg-light">
<div class="container">
    <div class="form-container">
        <header class="step-header">
            <h1 class="text-center mb-4"><i class="bi bi-telegram"></i> مدیریت وب‌هوک تلگرام</h1>
            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <strong>خطا:</strong> <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
        </header>

        <?php if (!isset($_SESSION['currentApiKey'])): ?>
            <!-- مرحله 1 -->
            <form method="POST" class="needs-validation" novalidate>
                <input type="hidden" name="step" value="1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="card mb-4 border-0 shadow-sm">
                    <div class="card-body">
                        <h2 class="h5 mb-4">📁 مرحله 1: انتخاب فایل کانفیگ</h2>
                        <div class="mb-3">
                            <label for="selectedFile" class="form-label">فایل پیکربندی:</label>
                            <select id="selectedFile" name="selectedFile" class="form-select" required>
                                <option value="" disabled selected>یک فایل انتخاب کنید</option>
                                <?php foreach (getConfigFiles() as $file): ?>
                                    <option value="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>" <?= $file === 'config.php' ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="card mb-4 border-0 shadow-sm">
                    <div class="card-body">
                        <h2 class="h5 mb-4">⚡ انتخاب نوع عملیات</h2>
                        <select name="action" class="form-select" required>
                            <option value="" disabled selected>یک عملیات انتخاب کنید</option>
                            <option value="check">بررسی وضعیت وب‌هوک</option>
                            <option value="set">تنظیم وب‌هوک جدید</option>
                        </select>
                    </div>
                </div>
                <div class="button-group">
                    <button type="submit" class="action-button save"><i class="bi bi-check-circle"></i> تأیید و ادامه</button>
                    <button type="button" onclick="refreshFiles();" class="action-button refresh"><i class="bi bi-arrow-repeat"></i> بروزرسانی</button>
                    <button type="button" onclick="window.location.href='Dashboard.php'" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
                </div>
            </form>
        <?php else: ?>
            <!-- مرحله 2 -->
            <form method="POST" class="needs-validation" novalidate>
                <input type="hidden" name="step" value="2">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h2 class="h5 text-muted">مرحله 2 از 2</h2>
                    <button type="button" onclick="window.location.href='Dashboard.php'" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
                </div>
                <div class="card mb-4 border-0 shadow-sm">
                    <div class="card-body">
                        <h2 class="h5 mb-4">🔑 اطلاعات شناسایی‌شده</h2>
                        <div class="mb-3">
                            <label class="form-label">فایل انتخابی:</label>
                            <div class="form-control-plaintext fw-bold"><?= htmlspecialchars($_SESSION['selectedFile'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">کلید API:</label>
                            <div class="token-preview"><?= htmlspecialchars($_SESSION['currentApiKey'], ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    </div>
                </div>
                <?php if ($_SESSION['action'] === 'set'): ?>
                    <div class="card mb-4 border-0 shadow-sm">
                        <div class="card-body">
                            <h2 class="h5 mb-4">🎯 تنظیمات نهایی</h2>
                            <div class="mb-3">
                                <label for="defaultProgram" class="form-label">فایل مقصد وب‌هوک:</label>
                                <select id="defaultProgram" name="defaultProgram" class="form-select" required>
                                    <option value="" disabled selected>یک فایل انتخاب کنید</option>
                                    <?php foreach (getWebhookFiles() as $file): ?>
                                        <option value="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="button-group">
                    <button type="submit" class="action-button save"><i class="bi bi-check-circle"></i> تأیید و ادامه</button>
                    <button type="button" onclick="refreshFiles();" class="action-button refresh"><i class="bi bi-arrow-repeat"></i> بروزرسانی</button>
                    <button type="button" onclick="window.location.href='Dashboard.php'" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
                </div>
            </form>
        <?php endif; ?>

        <?php if ($webhookInfo || $result): ?>
            <div class="card mt-4 border-0 shadow-sm">
                <div class="card-body">
                    <h2 class="h5 mb-4">📊 نتایج اجرا</h2>
                    <?php if ($generatedWebhookUrl): ?>
                        <div class="mb-3">
                            <label class="form-label">آدرس وب‌هوک ساخته‌شده:</label>
                            <div class="token-preview"><?= htmlspecialchars($generatedWebhookUrl, ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                    <?php endif; ?>
                    <div class="pre-style json-result mb-3">
                        <pre><?= htmlspecialchars(json_encode($webhookInfo ?? $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?></pre>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function refreshFiles() {
    fetch('<?php echo $_SERVER['PHP_SELF']; ?>', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax_refresh=true'
    })
    .then(response => response.json())
    .then(data => {
        const configSelect = document.getElementById('selectedFile');
        if (configSelect) {
            const selectedValue = configSelect.value;
            configSelect.innerHTML = '<option value="" disabled selected>یک فایل انتخاب کنید</option>';
            data.config_files.forEach(file => {
                const option = document.createElement('option');
                option.value = file;
                option.textContent = file;
                if (file === 'config.php') option.selected = true;
                if (file === selectedValue) option.selected = true;
                configSelect.appendChild(option);
            });
        }
        const webhookSelect = document.getElementById('defaultProgram');
        if (webhookSelect) {
            const selectedValue = webhookSelect.value;
            webhookSelect.innerHTML = '<option value="" disabled selected>یک فایل انتخاب کنید</option>';
            data.webhook_files.forEach(file => {
                const option = document.createElement('option');
                option.value = file;
                option.textContent = file;
                if (file === selectedValue) option.selected = true;
                webhookSelect.appendChild(option);
            });
        }
    })
    .catch(error => { alert('خطا در بروزرسانی لیست فایل‌ها: ' + error.message); });
}
</script>
</body>
</html>

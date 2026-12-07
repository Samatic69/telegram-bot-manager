<?php
declare(strict_types=1);

/**
 * Settings page:
 * - Stores config in: config.php
 * - Saves relay secret in nested structure:
 *   'mtproto' => ['relay_secret' => '...']
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

const CONFIG_FILE = __DIR__ . '/config.php';
const DEFAULT_CONFIG = [
    'mtproto' => [
        'relay_secret' => '',
    ],
];

/**
 * Load config.php (returns array) and merge with defaults.
 * Also supports legacy key migration:
 *   mtworker_no_relay_secret -> mtproto.relay_secret
 */
function load_config(): array
{
    $config = DEFAULT_CONFIG;

    if (file_exists(CONFIG_FILE)) {
        $loaded = include CONFIG_FILE;
        if (is_array($loaded)) {
            $config = array_replace_recursive(DEFAULT_CONFIG, $loaded);
        }
    }

    // Legacy migration (اگر قبلاً با کلید قدیمی ذخیره شده)
    if (
        (!isset($config['mtproto']['relay_secret']) || $config['mtproto']['relay_secret'] === '')
        && isset($config['mtworker_no_relay_secret'])
        && is_string($config['mtworker_no_relay_secret'])
        && $config['mtworker_no_relay_secret'] !== ''
    ) {
        $config['mtproto']['relay_secret'] = $config['mtworker_no_relay_secret'];
        // کلید قدیمی را نگه نمی‌داریم (اختیاری). اگر می‌خواهی نگه دارد، این خط را حذف کن.
        unset($config['mtworker_no_relay_secret']);
    }

    return $config;
}

function generate_csrf_token(): void
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); // 64 hex chars
    }
}

/**
 * Validate and normalize POST input for mtproto.relay_secret
 */
function validate_input(array $data): array
{
    $errors = [];

    $token = trim((string)($data['mtproto_relay_secret'] ?? ''));

    if ($token === '') {
        $errors[] = 'توکن اتصال نمی‌تواند خالی باشد';
    } elseif (mb_strlen($token) > 512) {
        $errors[] = 'طول توکن بیش از حد مجاز است';
    }

    if (!empty($errors)) {
        throw new InvalidArgumentException(implode('<br>', $errors));
    }

    return [
        'mtproto' => [
            'relay_secret' => $token,
        ],
    ];
}

try {
    generate_csrf_token();
    $config = load_config();

    $relaySecret = (string)($config['mtproto']['relay_secret'] ?? '');

    $error   = null;
    $success = false;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['exit'])) {
            header('Location: Dashboard.php');
            exit;
        }

        if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('خطای امنیتی: توکن نامعتبر!');
        }

        $validated = validate_input($_POST);

        // فقط مقدار mtproto.relay_secret آپدیت شود؛ سایر تنظیمات حفظ شوند
        $newConfig = $config;
        $newConfig['mtproto']['relay_secret'] = $validated['mtproto']['relay_secret'];

        // (اختیاری) اگر کلید قدیمی مانده باشد پاک شود
        if (isset($newConfig['mtworker_no_relay_secret'])) {
            unset($newConfig['mtworker_no_relay_secret']);
        }

        $configContent = "<?php\nreturn " . var_export($newConfig, true) . ";\n";
        if (file_put_contents(CONFIG_FILE, $configContent, LOCK_EX) === false) {
            throw new RuntimeException('خطا در ذخیره تنظیمات!');
        }

        // توکن CSRF جدید
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $success = true;
        $relaySecret = $newConfig['mtproto']['relay_secret'];

        // رفرش صفحه بعد از 2 ثانیه
        header('Refresh: 2');
    }
} catch (Exception $e) {
    $error = $e->getMessage();
    $success = false;

    // اگر load_config موفق شده باشد، حداقل مقدار را از config نمایش بده
    $relaySecret = $relaySecret ?? '';
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت تنظیمات</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        .form-container {
            max-width: 700px;
            margin: 2rem auto;
            padding: 2rem;
            background: #fff;
            border-radius: 1rem;
            box-shadow: 0 .5rem 1.5rem rgba(0,0,0,.1);
        }
        .form-label i { margin-left: 8px; vertical-align: middle; }
        .action-button {
            padding: 0.75rem 1.5rem; color: #fff; border: none; border-radius: 0.5rem;
            font-size: 1rem; font-weight: 600; cursor: pointer; transition: all .3s ease;
            box-shadow: 0 4px 8px rgba(0,0,0,.1); margin: .5rem;
        }
        .action-button.save { background: #28a745; }
        .action-button.save:hover { background: #218838; transform: translateY(-2px); }
        .action-button.refresh { background: #0d6efd; }
        .action-button.refresh:hover { background: #1e88e5; transform: translateY(-2px); }
        .action-button.exit { background: #6c757d; }
        .action-button.exit:hover { background: #5c636a; transform: translateY(-2px); }
        @media (max-width: 640px) {
            .form-container { padding: 1.5rem; }
            .action-button { font-size: .9rem; padding: .6rem 1rem; }
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.5">
</head>
<body class="bg-light">
<div class="container">
    <div class="form-container">
        <h2 class="text-center mb-5 text-primary">
            <i class="bi bi-gear-fill"></i> تنظیمات
        </h2>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <?php echo $error; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php elseif (!empty($success)): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="bi bi-check-circle-fill"></i> تغییرات با موفقیت ذخیره شد!
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

            <!-- فقط یک فیلد: mtproto.relay_secret -->
            <div class="mb-3">
                <label class="form-label" for="mtproto_relay_secret">
                    <i class="bi bi-shield-lock"></i> توکن اتصال
                </label>

                <div class="input-group">
                    <input
                        type="text"
                        name="mtproto_relay_secret"
                        id="mtproto_relay_secret"
                        class="form-control"
                        value="<?php echo htmlspecialchars($relaySecret, ENT_QUOTES, 'UTF-8'); ?>"
                        placeholder="توکن اتصال را وارد کنید"
                        required
                    >
                    <button type="button" id="btn-generate-secret" class="btn btn-outline-primary">
                        <i class="bi bi-key-fill"></i> تولید توکن
                    </button>
                </div>

                <div class="form-text text-muted mt-2">
                    این مقدار در فایل <code>config.php</code> با مسیر
                    <code>mtproto.relay_secret</code>
                    ذخیره می‌شود.
                </div>
            </div>

            <!-- دکمه‌ها -->
            <div class="d-flex flex-wrap justify-content-end gap-2">
                <button type="submit" class="action-button save"><i class="bi bi-save"></i> ذخیره</button>
                <button type="button" onclick="location.reload();" class="action-button refresh"><i class="bi bi-arrow-repeat"></i> بروزرسانی</button>
                <button type="submit" name="exit" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
(function () {
    const input = document.getElementById('mtproto_relay_secret');
    const btn = document.getElementById('btn-generate-secret');

    function bytesToHex(bytes) {
        return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    }

    function generateSecretHex(byteLen) {
        const bytes = new Uint8Array(byteLen);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
        }
        return bytesToHex(bytes);
    }

    if (btn && input) {
        btn.addEventListener('click', function () {
            // 32 bytes => 64 hex chars
            input.value = generateSecretHex(32);
            input.focus();
        });
    }
})();
</script>
</body>
</html>

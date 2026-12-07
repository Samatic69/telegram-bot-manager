<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// بررسی ورود کاربر
if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

// نمایش خطاها در محیط توسعه
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// فایل کانفیگ و مقادیر پیش‌فرض
const CONFIG_FILE = __DIR__ . '/config.php';
const DEFAULT_CONFIG = [
    'otp' => [
        'length'          => 6,  // تعداد ارقام رمز
        'ttl_otp'         => 60, // مدت اعتبار رمز (ثانیه)
        'resend_cooldown' => 60, // فاصله ارسال مجدد (ثانیه)
        'max_attempts'    => 3,  // حداکثر دفعات تلاش
    ],
];

// بارگذاری تنظیمات
function load_config(): array {
    if (!file_exists(CONFIG_FILE)) {
        return DEFAULT_CONFIG;
    }
    $config = include CONFIG_FILE;
    return is_array($config) ? array_replace_recursive(DEFAULT_CONFIG, $config) : DEFAULT_CONFIG;
}

// تولید CSRF Token
function generate_csrf_token(): void {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

// اعتبارسنجی ورودی‌ها
function validate_input(array $data): array {
    $length          = (int)($data['length'] ?? DEFAULT_CONFIG['otp']['length']);
    $ttl_otp         = (int)($data['ttl_otp'] ?? DEFAULT_CONFIG['otp']['ttl_otp']);
    $resend_cooldown = (int)($data['resend_cooldown'] ?? DEFAULT_CONFIG['otp']['resend_cooldown']);
    $max_attempts    = (int)($data['max_attempts'] ?? DEFAULT_CONFIG['otp']['max_attempts']);

    if ($length < 4 || $length > 12) {
        throw new InvalidArgumentException("تعداد ارقام رمز باید بین ۴ تا ۱۲ باشد");
    }
    if ($ttl_otp < 30) {
        throw new InvalidArgumentException("مدت اعتبار رمز باید حداقل ۳۰ ثانیه باشد");
    }
    if ($resend_cooldown < 10) {
        throw new InvalidArgumentException("فاصله ارسال مجدد نمی‌تواند کمتر از ۱۰ ثانیه باشد");
    }
    if ($max_attempts <= 0) {
        throw new InvalidArgumentException("حداکثر دفعات تلاش باید حداقل ۱ باشد");
    }

    return [
        'length'          => $length,
        'ttl_otp'         => $ttl_otp,
        'resend_cooldown' => $resend_cooldown,
        'max_attempts'    => $max_attempts,
    ];
}

try {
    generate_csrf_token();
    $config = load_config();
    $error = null;
    $success = false;

    // پردازش فرم
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['exit'])) {
            header('Location: Dashboard.php');
            exit;
        }

        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('خطای امنیتی: توکن نامعتبر!');
        }

        $valid = validate_input($_POST);
        $newConfig = $config;
        $newConfig['otp'] = array_merge($config['otp'], $valid);

        $configContent = "<?php\nreturn " . var_export($newConfig, true) . ";\n";
        if (file_put_contents(CONFIG_FILE, $configContent, LOCK_EX) === false) {
            throw new RuntimeException('خطا در ذخیره تنظیمات!');
        }

        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $success = true;
        header('Refresh: 2');
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

$is_included = true;
$serverFooter = include __DIR__ . '/Footer.php';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت تنظیمات OTP</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        .form-container {
            max-width: 800px;
            margin: 2rem auto;
            padding: 2rem;
            background: #fff;
            border-radius: 1rem;
            box-shadow: 0 .5rem 1.5rem rgba(0,0,0,.1);
        }
        .form-label i { margin-left: 8px; vertical-align: middle; }
        .server-info { font-size: 0.9rem; margin-top: 2rem; text-align: center; color: #1f2937; }
        .action-button {
            padding: 0.75rem 1.5rem; color: white; border: none; border-radius: 0.5rem;
            font-size: 1rem; font-weight: 600; cursor: pointer; transition: all 0.3s ease;
            box-shadow: 0 4px 8px rgba(0,0,0,0.1); position: relative; overflow: hidden; margin: 0.5rem;
        }
        .action-button.save { background: #28a745; }
        .action-button.save:hover { background: #218838; transform: translateY(-2px); box-shadow: 0 6px 12px rgba(0,0,0,0.15); }
        .action-button.refresh { background: #0d6efd; }
        .action-button.refresh:hover { background: #1e88e5; transform: translateY(-2px); box-shadow: 0 6px 12px rgba(0,0,0,0.15); }
        .action-button.exit { background: #6c757d; }
        .action-button.exit:hover { background: #5c636a; transform: translateY(-2px); box-shadow: 0 6px 12px rgba(0,0,0,0.15); }
        .action-button:active { transform: translateY(0); box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .action-button::before {
            content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.2), transparent); transition: 0.5s;
        }
        .action-button:hover::before { left: 100%; }
        .button-group { display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: flex-end; align-items: center; }
        @media (max-width: 640px) {
            .form-container { padding: 1.5rem; }
            .action-button { font-size: 0.9rem; padding: 0.6rem 1rem; }
            .server-info { font-size: 0.8rem; }
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.5">
</head>
<body class="bg-light">
    <div class="container">
        <div class="form-container">
            <h2 class="text-center mb-5 text-primary"><i class="bi bi-gear-fill"></i> پنل مدیریت تنظیمات OTP</h2>

            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <i class="bi bi-exclamation-triangle-fill"></i> <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php elseif ($success): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <i class="bi bi-check-circle-fill"></i> تغییرات با موفقیت ذخیره شد!
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

                <div class="card border-primary mb-4">
                    <div class="card-header bg-primary text-white"><i class="bi bi-shield-lock"></i> تنظیمات OTP</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-123"></i> تعداد ارقام رمز</label>
                                <input type="number" name="length" class="form-control"
                                    value="<?php echo $config['otp']['length']; ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-hourglass-split"></i> مدت اعتبار رمز</label>
                                <input type="number" name="ttl_otp" class="form-control"
                                    value="<?php echo $config['otp']['ttl_otp']; ?>" required>
                                <small class="text-muted">مقدار بر حسب ثانیه</small>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-clock-history"></i> فاصله ارسال مجدد</label>
                                <input type="number" name="resend_cooldown" class="form-control"
                                    value="<?php echo $config['otp']['resend_cooldown']; ?>" required>
                                <small class="text-muted">مقدار بر حسب ثانیه</small>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-shield-check"></i> حداکثر دفعات تلاش</label>
                                <input type="number" name="max_attempts" class="form-control"
                                    value="<?php echo $config['otp']['max_attempts']; ?>" required>
                                <small class="text-muted">حداکثر دفعاتی که کاربر می‌تواند کُد اشتباه وارد کند</small>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="button-group">
                    <button type="submit" class="action-button save"><i class="bi bi-save"></i> ذخیره</button>
                    <button type="button" onclick="location.reload();" class="action-button refresh"><i class="bi bi-arrow-repeat"></i> بروزرسانی</button>
                    <button type="submit" name="exit" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
                </div>
            </form>

            <div class="server-info">
                <?php echo $serverFooter; ?>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const elements = document.querySelectorAll('.card, .action-button, .alert, .server-info');
            elements.forEach((el, index) => {
                el.style.opacity = '0';
                el.style.transform = 'scale(0.9)';
                setTimeout(() => {
                    el.style.transition = 'opacity 0.6s ease, transform 0.6s ease';
                    el.style.opacity = '1';
                    el.style.transform = 'scale(1)';
                }, index * 100);
            });
        });
    </script>
</body>
</html>

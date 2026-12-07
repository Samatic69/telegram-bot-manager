<?php
// Ftp_config_edit.php

declare(strict_types=1);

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
    'ftp' => [
        'ip' => '127.0.0.1',
        'domain' => 'example.com',
        'username' => 'user',
        'password' => '',
        'port' => 21,
        'directory' => '/',
        'space' => 1000,
    ],
];

function load_config(): array {
    if (!file_exists(CONFIG_FILE)) {
        return DEFAULT_CONFIG;
    }
    $config = include CONFIG_FILE;
    return is_array($config) ? array_replace_recursive(DEFAULT_CONFIG, $config) : DEFAULT_CONFIG;
}

function generate_csrf_token(): void {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function validate_input(array $data): array {
    $rules = [
        'ip' => FILTER_VALIDATE_IP,
        'domain' => ['filter' => FILTER_SANITIZE_URL],
        'username' => ['filter' => FILTER_SANITIZE_FULL_SPECIAL_CHARS, 'flags' => FILTER_FLAG_STRIP_LOW],
        'password' => ['filter' => FILTER_SANITIZE_FULL_SPECIAL_CHARS, 'flags' => FILTER_FLAG_STRIP_LOW],
        'port' => ['filter' => FILTER_VALIDATE_INT, 'options' => ['min_range' => 1, 'max_range' => 65535]],
        'directory' => ['filter' => FILTER_SANITIZE_FULL_SPECIAL_CHARS, 'flags' => FILTER_FLAG_STRIP_LOW],
        'space' => ['filter' => FILTER_VALIDATE_INT, 'options' => ['min_range' => 1]],
    ];

    $filtered = filter_var_array($data, $rules);

    foreach (['ip', 'domain', 'username', 'password', 'directory', 'space'] as $field) {
        if ($filtered[$field] === null || $filtered[$field] === false) {
            throw new InvalidArgumentException("مقدار نامعتبر برای {$field}");
        }
    }

    if ($filtered['port'] === false || $filtered['port'] < 1 || $filtered['port'] > 65535) {
        throw new RangeException("پورت باید بین 1 تا 65535 باشد");
    }

    if ($filtered['space'] < 1) {
        throw new RangeException("فضای اختصاصی باید حداقل 1 مگابایت باشد");
    }

    $filtered['domain'] = preg_replace('#^https?://#', '', $filtered['domain']);
    $filtered['domain'] = rtrim($filtered['domain'], '/');

    return $filtered;
}

try {
    generate_csrf_token();
    $config = load_config();
    $error = null;
    $success = false;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['exit'])) {
            header('Location: Dashboard.php');
            exit;
        }

        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('خطای امنیتی: توکن نامعتبر!');
        }

        $newConfig = $config;
        $newConfig['ftp'] = array_merge($config['ftp'], validate_input($_POST));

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
    <title>مدیریت تنظیمات FTP</title>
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
        .form-label i {
            margin-left: 8px;
            vertical-align: middle;
        }
        .server-info {
            font-size: 0.9rem;
            margin-top: 2rem;
            text-align: center;
            color: #1f2937;
        }
        .action-button {
            padding: 0.75rem 1.5rem;
            color: white;
            border: none;
            border-radius: 0.5rem;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            position: relative;
            overflow: hidden;
            margin: 0.5rem;
        }
        .action-button.save {
            background: #28a745;
        }
        .action-button.save:hover {
            background: #218838;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button.refresh {
            background: #0d6efd;
        }
        .action-button.refresh:hover {
            background: #1e88e5;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button.exit {
            background: #6c757d;
        }
        .action-button.exit:hover {
            background: #5c636a;
            transform: translateY(-2px);
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.15);
        }
        .action-button:active {
            transform: translateY(0);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        .action-button::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.2), transparent);
            transition: 0.5s;
        }
        .action-button:hover::before {
            left: 100%;
        }
        .button-group {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            justify-content: flex-end;
            align-items: center;
        }
        @media (max-width: 640px) {
            .form-container {
                padding: 1.5rem;
            }
            .action-button {
                font-size: 0.9rem;
                padding: 0.6rem 1rem;
            }
            .server-info {
                font-size: 0.8rem;
            }
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.4">
</head>
<body class="bg-light">
    <div class="container">
        <div class="form-container">
            <h2 class="text-center mb-5 text-primary"><i class="bi bi-gear-fill"></i> پنل مدیریت تنظیمات FTP</h2>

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
                    <div class="card-header bg-primary text-white"><i class="bi bi-sliders"></i> تنظیمات FTP</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-server"></i> آی‌پی سرور</label>
                                <input type="text" name="ip" class="form-control"
                                    value="<?php echo htmlspecialchars($config['ftp']['ip'], ENT_QUOTES, 'UTF-8'); ?>"
                                    required pattern="\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-globe"></i> دامنه</label>
                                <input type="text" name="domain" class="form-control"
                                    value="<?php echo htmlspecialchars($config['ftp']['domain'], ENT_QUOTES, 'UTF-8'); ?>"
                                    required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-person"></i> نام کاربری</label>
                                <input type="text" name="username" class="form-control"
                                    value="<?php echo htmlspecialchars($config['ftp']['username'], ENT_QUOTES, 'UTF-8'); ?>"
                                    required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-lock"></i> رمز عبور</label>
                                <input type="password" name="password" class="form-control"
                                    value="<?php echo htmlspecialchars($config['ftp']['password'], ENT_QUOTES, 'UTF-8'); ?>"
                                    required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-plug"></i> پورت</label>
                                <input type="number" name="port" class="form-control"
                                    value="<?php echo htmlspecialchars((string)$config['ftp']['port'], ENT_QUOTES, 'UTF-8'); ?>"
                                    min="1" max="65535" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-folder"></i> مسیر دایرکتوری</label>
                                <input type="text" name="directory" class="form-control"
                                    value="<?php echo htmlspecialchars($config['ftp']['directory'], ENT_QUOTES, 'UTF-8'); ?>"
                                    required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><i class="bi bi-hdd"></i> فضای اختصاصی (MB)</label>
                                <input type="number" name="space" class="form-control"
                                    value="<?php echo htmlspecialchars((string)$config['ftp']['space'], ENT_QUOTES, 'UTF-8'); ?>"
                                    min="1" required>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="button-group">
                    <button type="submit" class="action-button save">
                        <i class="bi bi-save"></i> ذخیره
                    </button>
                    <button type="button" onclick="location.reload();" class="action-button refresh">
                        <i class="bi bi-arrow-repeat"></i> بروزرسانی
                    </button>
                    <button type="submit" name="exit" class="action-button exit">
                        <i class="bi bi-box-arrow-right"></i> بازگشت
                    </button>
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

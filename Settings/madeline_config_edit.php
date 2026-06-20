<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('log_errors', '1');

const CONFIG_FILE = __DIR__ . '/config.php';
const DEFAULT_CONFIG = [
    'madeline_folder' => ['Folder' => ''],
    'app_username'    => '',
    'app_id'          => '',
    'server_domain'   => '',
];

/**
 * بارگذاری تنظیمات
 */
function load_config(): array {
    if (!file_exists(CONFIG_FILE)) {
        return DEFAULT_CONFIG;
    }
    $config = include CONFIG_FILE;
    return is_array($config) ? array_replace_recursive(DEFAULT_CONFIG, $config) : DEFAULT_CONFIG;
}

/**
 * CSRF
 */
function generate_csrf_token(): void {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

/**
 * اعتبارسنجی
 */
function validate_input(array $data): array {
    $errors = [];

    $folder        = trim($data['folder'] ?? '');
    $app_username  = trim($data['app_username'] ?? '');
    $app_id_raw    = trim($data['app_id'] ?? '');
    $server_domain = trim($data['server_domain'] ?? '');

    $app_id = preg_replace('/\D+/', '', $app_id_raw ?? '');
    $app_id = $app_id === null ? '' : $app_id;

    if ($folder === '') {
        $errors[] = 'نام پوشه نمی‌تواند خالی باشد';
    }
    if ($app_username === '') {
        $errors[] = 'یوزرنیم برنامه الزامی است';
    } elseif (mb_strlen($app_username) > 50) {
        $errors[] = 'یوزرنیم برنامه حداکثر ۵۰ کاراکتر باشد';
    }
    if ($app_id === '') {
        $errors[] = 'App ID الزامی است';
    } elseif (!ctype_digit($app_id)) {
        $errors[] = 'App ID باید فقط شامل عدد باشد';
    } elseif (strlen($app_id) > 15) {
        $errors[] = 'App ID طول غیرمجاز دارد';
    }
    if ($server_domain === '') {
        $errors[] = 'دامین سرور الزامی است';
    }

    if (!empty($errors)) {
        throw new InvalidArgumentException(implode('<br>', $errors));
    }

    return [
        'folder'        => htmlspecialchars($folder, ENT_QUOTES, 'UTF-8'),
        'app_username'  => htmlspecialchars($app_username, ENT_QUOTES, 'UTF-8'),
        'app_id'        => $app_id,
        'server_domain' => htmlspecialchars($server_domain, ENT_QUOTES, 'UTF-8'),
    ];
}

try {
    generate_csrf_token();
    $config = load_config();

    $madeline_folder = $config['madeline_folder']['Folder'] ?? '';
    $app_username    = $config['app_username'] ?? '';
    $app_id          = $config['app_id'] ?? '';
    $server_domain   = $config['server_domain'] ?: ($_SERVER['HTTP_HOST'] ?? '');

    $error   = null;
    $success = false;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['exit'])) {
            header('Location: Dashboard.php');
            exit;
        }

        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('خطای امنیتی: توکن نامعتبر!');
        }

        $validated = validate_input($_POST);

        // ⚡ فقط مقادیر موردنظر آپدیت بشن
        $newConfig = $config;
        $newConfig['madeline_folder']['Folder'] = $validated['folder'];
        $newConfig['app_username']              = $validated['app_username'];
        $newConfig['app_id']                    = $validated['app_id'];
        $newConfig['server_domain']             = $validated['server_domain'];

        // ذخیره کامل config
        $configContent = "<?php\nreturn " . var_export($newConfig, true) . ";\n";
        if (file_put_contents(CONFIG_FILE, $configContent, LOCK_EX) === false) {
            throw new RuntimeException('خطا در ذخیره تنظیمات!');
        }

        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $success         = true;
        $madeline_folder = $validated['folder'];
        $app_username    = $validated['app_username'];
        $app_id          = $validated['app_id'];
        $server_domain   = $validated['server_domain'];

        header('Refresh: 2');
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت تنظیمات برنامه</title>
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
</head>
<body class="bg-light">
<div class="container">
    <div class="form-container">
        <h2 class="text-center mb-5 text-primary"><i class="bi bi-gear-fill"></i> پنل تنظیمات مدیالاین</h2>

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

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

            <div class="mb-3">
                <label class="form-label"><i class="bi bi-folder"></i> نام پوشه برنامه</label>
                <input type="text" name="folder" class="form-control"
                       value="<?php echo htmlspecialchars($madeline_folder); ?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label"><i class="bi bi-person-badge"></i> یوزرنیم برنامه</label>
                <input type="text" name="app_username" class="form-control"
                       value="<?php echo htmlspecialchars($app_username); ?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label"><i class="bi bi-key"></i> App ID</label>
                <input type="text" name="app_id" class="form-control"
                       value="<?php echo htmlspecialchars($app_id); ?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label"><i class="bi bi-globe"></i> دامین سرور</label>
                <input type="text" name="server_domain" class="form-control"
                       value="<?php echo htmlspecialchars($server_domain); ?>" required>
            </div>

            <div class="d-flex flex-wrap justify-content-end gap-2">
                <button type="submit" class="action-button save"><i class="bi bi-save"></i> ذخیره</button>
                <button type="button" onclick="location.reload();" class="action-button refresh"><i class="bi bi-arrow-repeat"></i> بروزرسانی</button>
                <button type="submit" name="exit" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
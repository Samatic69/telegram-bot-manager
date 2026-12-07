<?php
//Member_config_edit.php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

// ==============================================
// Configuration Manager
// ==============================================
final class ConfigManager
{
    private const CONFIG_FILE = __DIR__ . '/config.php';

    /**
     * Loads the configuration from the config.php file.
     *
     * @return array Configuration array with normalized member data
     * @throws RuntimeException If the configuration file cannot be loaded
     */
    public static function loadConfig(): array
    {
        if (!file_exists(self::CONFIG_FILE)) {
            self::createDefaultConfig();
        }

        $config = include self::CONFIG_FILE;
        if (!is_array($config)) {
            throw new RuntimeException('فایل پیکربندی نامعتبر است');
        }

        return self::normalizeConfig($config);
    }

    /**
     * Updates only the Members section of the configuration and saves it.
     *
     * @param array $members Updated Members array
     * @return bool True on success, false on failure
     * @throws RuntimeException If the file is not writable
     */
    public static function saveConfig(array $members): bool
    {
        // Load existing config to preserve other data
        $existingConfig = file_exists(self::CONFIG_FILE) ? (include self::CONFIG_FILE) : [];
        if (!is_array($existingConfig)) {
            $existingConfig = [];
        }

        // Update only the Members section
        $existingConfig['Members'] = self::normalizeConfig(['Members' => $members])['Members'];

        $exported = var_export($existingConfig, true);
        $content = "<?php\nreturn {$exported};";

        if (!is_writable(self::CONFIG_FILE) && !is_writable(dirname(self::CONFIG_FILE))) {
            throw new RuntimeException('فایل پیکربندی قابل نوشتن نیست');
        }

        return file_put_contents(self::CONFIG_FILE, $content, LOCK_EX) !== false;
    }

    /**
     * Creates a default configuration file with an empty members array.
     *
     * @throws RuntimeException If the file cannot be created
     */
    private static function createDefaultConfig(): void
    {
        $default = ['Members' => [], 'other_settings' => []]; // Preserve structure for other data
        $exported = var_export($default, true);
        $content = "<?php\nreturn {$exported};";

        if (!file_put_contents(self::CONFIG_FILE, $content, LOCK_EX)) {
            throw new RuntimeException('خطا در ایجاد فایل پیکربندی');
        }
    }

    /**
     * Normalizes the configuration array to ensure consistent structure.
     *
     * @param array $config Raw configuration array
     * @return array Normalized configuration array
     */
    private static function normalizeConfig(array $config): array
    {
        $normalized = [];
        foreach ($config['Members'] ?? [] as $member) {
            $normalized[] = [
                'id' => (int)($member['id'] ?? 0),
                'name' => (string)($member['name'] ?? ''),
            ];
        }
        return ['Members' => $normalized];
    }
}

// ==============================================
// Security Service
// ==============================================
final class SecurityService
{
    /**
     * Generates or retrieves a CSRF token for form submissions.
     *
     * @return string CSRF token
     */
    public static function generateToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Validates a CSRF token against the session token.
     *
     * @param string $token Token to validate
     * @return bool True if valid, false otherwise
     */
    public static function validateToken(string $token): bool
    {
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }
}

// ==============================================
// User Validator
// ==============================================
final class UserValidator
{
    /**
     * Validates user input data.
     *
     * @param int $id User ID
     * @param string $username Username
     * @return array List of validation errors (empty if valid)
     */
    public static function validate(int $id, string $username): array
    {
        $errors = [];

        if ($id <= 0) {
            $errors[] = 'آیدی کاربر باید عددی مثبت باشد';
        }

        $username = trim($username);
        if ($username === '') {
            $errors[] = 'نام کاربری الزامی است';
        } elseif (mb_strlen($username) > 50) {
            $errors[] = 'نام کاربری حداکثر ۵۰ کاراکتر مجاز است';
        }

        return $errors;
    }
}

// ==============================================
// Main Application
// ==============================================
try {
    $config = ConfigManager::loadConfig();
    $members = $config['Members'];
} catch (Throwable $e) {
    die('خطا در بارگذاری تنظیمات: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

$message = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['exit'])) {
            header('Location: Dashboard.php');
            exit;
        }

        // Validate CSRF token
        if (!SecurityService::validateToken($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('خطای امنیتی: توکن نامعتبر!');
        }

        // Process user deletion
        if (isset($_POST['action']) && $_POST['action'] === 'delete' && isset($_POST['index'])) {
            $index = (int)$_POST['index'];
            if (isset($members[$index])) {
                unset($members[$index]);
                $members = array_values($members); // Reindex array
                $message['success'] = 'کاربر با موفقیت حذف شد';
            } else {
                $message['error'] = 'کاربر موردنظر یافت نشد';
            }
        }
        // Process user addition
        elseif (isset($_POST['action']) && $_POST['action'] === 'add') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $username = trim(htmlspecialchars(
                $_POST['username'] ?? '',
                ENT_QUOTES,
                'UTF-8'
            ));

            $errors = UserValidator::validate($userId, $username);
            if (!empty($errors)) {
                throw new InvalidArgumentException(implode('<br>', $errors));
            }

            $members[] = [
                'id' => $userId,
                'name' => $username,
            ];
            $message['success'] = 'کاربر جدید با موفقیت افزوده شد';
        }

        // Save changes to Members only
        if (!empty($message)) {
            if (!ConfigManager::saveConfig($members)) {
                throw new RuntimeException('خطا در ذخیره اطلاعات');
            }
        }

    } catch (Throwable $e) {
        $message['error'] = $e->getMessage();
    }

    // Redirect to avoid form resubmission
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}
?>

<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت کاربران</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        :root {
            --primary-color: #2c3e50;
            --hover-color: #f8f9fa;
        }

        body {
            background-color: #f4f6f9;
        }

        .card {
            border-radius: 15px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        }

        .table-container {
            max-height: 400px;
            overflow-y: auto;
            border: 1px solid #dee2e6;
            border-radius: 0.5rem;
            padding: 1rem;
            background: #f8f9fa;
        }

        .table-hover tbody tr:hover {
            background-color: var(--hover-color);
        }

        .alert-auto-close {
            animation: fadeOut 3s forwards;
        }

        @keyframes fadeOut {
            0% {
                opacity: 1;
            }
            90% {
                opacity: 1;
            }
            100% {
                opacity: 0;
                display: none;
            }
        }

        .form-control {
            border-radius: 8px;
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

        .icon-button {
            width: 2rem;
            height: 2rem;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            transition: all 0.3s ease;
        }
        .icon-button.add {
            background: #28a745;
        }
        .icon-button.add:hover {
            background: #218838;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.15);
        }
        .icon-button.remove {
            background: #dc3545;
        }
        .icon-button.remove:hover {
            background: #c82333;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.15);
        }
        .icon-button:active {
            transform: translateY(0);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .button-group {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            justify-content: flex-end;
            align-items: center;
        }

        .add-user-container {
            margin-bottom: 1rem;
        }

        @media (max-width: 640px) {
            .action-button {
                font-size: 0.9rem;
                padding: 0.6rem 1rem;
            }
            .icon-button {
                width: 1.8rem;
                height: 1.8rem;
                font-size: 1rem;
            }
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.4">
</head>
<body>
    <div class="container py-5">
        <div class="card shadow">
            <div class="card-header bg-primary text-white">
                <h4 class="mb-0"><i class="bi bi-people"></i> مدیریت کاربران</h4>
            </div>

            <div class="card-body">
                <?php if (!empty($message)): ?>
                    <div class="alert alert-<?= isset($message['error']) ? 'danger' : 'success' ?> alert-auto-close">
                        <i class="bi bi-<?= isset($message['error']) ? 'exclamation-triangle-fill' : 'check-circle-fill' ?>"></i>
                        <?= htmlspecialchars($message['error'] ?? $message['success'], ENT_QUOTES, 'UTF-8') ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <!-- Add User Form -->
                <form method="post" class="mb-4">
                    <input type="hidden" name="csrf_token" value="<?= SecurityService::generateToken() ?>">
                    <input type="hidden" name="action" value="add">
                    <div class="add-user-container">
                        <button type="submit" class="icon-button add" title="افزودن کاربر جدید">
                            <i class="bi bi-plus"></i>
                        </button>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <input type="number"
                                   name="user_id"
                                   class="form-control"
                                   placeholder="آیدی کاربر"
                                   min="1"
                                   required>
                        </div>
                        <div class="col-md-6">
                            <input type="text"
                                   name="username"
                                   class="form-control"
                                   placeholder="نام کاربری"
                                   maxlength="50"
                                   required>
                        </div>
                    </div>
                </form>

                <!-- User List -->
                <div class="table-responsive table-container">
                    <table class="table table-hover">
                        <thead class="table-light">
                            <tr>
                                <th>ردیف</th>
                                <th>آیدی</th>
                                <th>نام کاربری</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($members as $index => $user): ?>
                                <tr>
                                    <td><?= $index + 1 ?></td>
                                    <td><?= htmlspecialchars((string)$user['id'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($user['name'] ?: 'بدون نام', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <form method="post" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?= SecurityService::generateToken() ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="index" value="<?= $index ?>">
                                            <button type="submit"
                                                    class="icon-button remove"
                                                    title="حذف کاربر"
                                                    onclick="return confirm('آیا مطمئن هستید؟')">
                                                <i class="bi bi-dash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Action Buttons -->
                <div class="button-group">
                    <button type="button" onclick="document.forms[0].submit();" class="action-button save">
                        <i class="bi bi-save"></i> ذخیره
                    </button>
                    <button type="button" onclick="location.reload();" class="action-button refresh">
                        <i class="bi bi-arrow-repeat"></i> بروزرسانی
                    </button>
                    <button type="submit" name="exit" class="action-button exit" form="exitForm">
                        <i class="bi bi-box-arrow-right"></i> بازگشت
                    </button>
                </div>
                <form id="exitForm" method="post">
                    <input type="hidden" name="exit" value="1">
                    <input type="hidden" name="csrf_token" value="<?= SecurityService::generateToken() ?>">
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const elements = document.querySelectorAll('.card, .action-button, .icon-button, .alert, .table-container');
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
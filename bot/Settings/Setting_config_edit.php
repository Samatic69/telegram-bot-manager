<?php
// Setting_config_edit.php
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
    'log' => [
        'log_file'       => 'yes',
        'log_file_name'  => 'system.log',
        'extra_security' => 'no',
        'log_debug'      => 'no',
        'size_file_tl'   => 10,
        'size_file_pr'   => 5,
        'ttl_forwarding' => 1440,   // دقیقه
        'log_type'       => 'linear',
        // 🔚 آخرین پارامتر در آرایه log:
        'timezone'       => 'Asia/Tehran',
    ],
];

function load_config(): array {
    if (!file_exists(CONFIG_FILE)) return DEFAULT_CONFIG;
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
        'log_file'        => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
        'log_file_name'   => ['filter' => FILTER_SANITIZE_FULL_SPECIAL_CHARS, 'flags' => FILTER_FLAG_STRIP_LOW],
        'extra_security'  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
        'log_debug'       => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
        'log_type'        => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
        'size_file_tl'    => FILTER_VALIDATE_INT,
        'size_file_pr'    => FILTER_VALIDATE_INT,
        'ttl_forwarding'  => FILTER_VALIDATE_INT,
        // ✅ موقعیت مکانی (ذخیره داخل log)
        'timezone'        => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
    ];
    $filtered = filter_var_array($data, $rules);

    // ✅ yes/no فیلدها
    foreach (['log_file', 'extra_security', 'log_debug'] as $field) {
        if (!isset($filtered[$field])) {
            throw new InvalidArgumentException("فیلد {$field} الزامی است");
        }
        $val = strtolower((string)$filtered[$field]);
        if (!in_array($val, ['yes', 'no'], true)) {
            throw new InvalidArgumentException("مقدار نامعتبر برای {$field}");
        }
        $filtered[$field] = $val;
    }

    // ✅ نوع لاگ
    if (!isset($filtered['log_type'])) {
        throw new InvalidArgumentException("فیلد log_type الزامی است");
    }
    $lt = strtolower((string)$filtered['log_type']);
    if (!in_array($lt, ['linear', 'advanced'], true)) {
        throw new InvalidArgumentException("مقدار نامعتبر برای log_type");
    }
    $filtered['log_type'] = $lt;

    // ✅ نام فایل در صورت فعال بودن لاگ فایل
    if ($filtered['log_file'] === 'yes') {
        if (empty($filtered['log_file_name'])) {
            throw new InvalidArgumentException('نام فایل لاگ الزامی است');
        }
        if (!preg_match('/^[A-Za-z0-9_\-\.]+$/', (string)$filtered['log_file_name'])) {
            throw new InvalidArgumentException('نام فایل لاگ فقط شامل حروف، اعداد، نقطه، خط‌تیره و زیرخط باشد');
        }
    } else {
        $filtered['log_file_name'] = (string)($filtered['log_file_name'] ?? '');
    }

    // ✅ اعداد صحیح با بازه
    foreach (['size_file_tl', 'size_file_pr'] as $field) {
        if ($filtered[$field] === false || $filtered[$field] === null) {
            throw new InvalidArgumentException("فیلد {$field} باید عدد صحیح باشد");
        }
        if ($filtered[$field] < 1 || $filtered[$field] > 10000) {
            throw new RangeException("مقدار {$field} باید بین 1 تا 10000 باشد");
        }
    }

    if ($filtered['ttl_forwarding'] === false || $filtered['ttl_forwarding'] === null) {
        throw new InvalidArgumentException("فیلد ttl_forwarding باید عدد صحیح (دقیقه) باشد");
    }
    if ($filtered['ttl_forwarding'] < 1) {
        throw new RangeException("مقدار ttl_forwarding باید حداقل 1 دقیقه باشد");
    }

    // ✅ timezone: معتبر و از لیست تایم‌زون‌ها
    if (empty($filtered['timezone'])) {
        throw new InvalidArgumentException("فیلد موقعیت مکانی الزامی است");
    }
    if (!in_array($filtered['timezone'], timezone_identifiers_list(), true)) {
        throw new InvalidArgumentException("مقدار نامعتبر برای موقعیت مکانی");
    }

    return [
        'log_file'        => $filtered['log_file'],
        'log_file_name'   => (string)$filtered['log_file_name'],
        'extra_security'  => $filtered['extra_security'],
        'log_debug'       => $filtered['log_debug'],
        'size_file_tl'    => (int)$filtered['size_file_tl'],
        'size_file_pr'    => (int)$filtered['size_file_pr'],
        'ttl_forwarding'  => (int)$filtered['ttl_forwarding'],
        'log_type'        => $filtered['log_type'],
        // 🔚 آخرین کلید:
        'timezone'        => (string)$filtered['timezone'],
    ];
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

        $validated = validate_input($_POST);

        // ادغام در سکشن log (timezone هم به‌عنوان آخرین کلید داخل log می‌ماند)
        $newConfig = $config;
        $newConfig['log'] = array_merge($config['log'], $validated);

        // ذخیره در فایل config.php
        $configContent = "<?php\nreturn " . var_export($newConfig, true) . ";\n";
        if (file_put_contents(CONFIG_FILE, $configContent, LOCK_EX) === false) {
            throw new RuntimeException('خطا در ذخیره تنظیمات!');
        }

        // چرخش CSRF و رفرش ملایم
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $success = true;
        header('Refresh: 2');
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

// Footer.php ممکن است خروجی بدهد
$is_included = true;
$serverFooter = include __DIR__ . '/Footer.php';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>مدیریت تنظیمات</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        :root {
            --card-radius: 1rem;
            --shadow-1: 0 .5rem 1.5rem rgba(0,0,0,.08);
            --shadow-2: 0 .75rem 2rem rgba(0,0,0,.12);
        }
        body { background: #f6f8fb; }
        .form-container {
            max-width: 860px; margin: 2rem auto; padding: 2rem;
            background: #fff; border-radius: var(--card-radius); box-shadow: var(--shadow-1);
        }
        .form-label { display: flex; flex-direction: row; align-items: center; gap: .4rem; font-weight: 600; margin-bottom: .25rem; }
        .form-label i { font-size: 1rem; }
        .form-select {
            text-align: right;
            text-align-last: right;
            padding-right: 1rem;
            padding-left: 2rem;
            background-position: left .75rem center;
            background-size: 16px 12px;
        }
        .action-button {
            padding: .75rem 1.5rem; color: #fff; border: none; border-radius: .5rem;
            font-size: 1rem; font-weight: 600; cursor: pointer; transition: all .25s ease;
            box-shadow: 0 4px 8px rgba(0,0,0,.1); position: relative; overflow: hidden; margin: .5rem;
        }
        .action-button.save { background: #2fb36e; }
        .action-button.save:hover { background: #27a061; transform: translateY(-2px); box-shadow: var(--shadow-2); }
        .action-button.refresh { background: #0d6efd; }
        .action-button.refresh:hover { background: #1e88e5; transform: translateY(-2px); box-shadow: var(--shadow-2); }
        .action-button.exit { background: #6c757d; }
        .action-button.exit:hover { background: #5c636a; transform: translateY(-2px); box-shadow: var(--shadow-2); }
        .action-button::before {
            content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,.22), transparent); transition: .5s;
        }
        .action-button:hover::before { left: 100%; }
        @media (max-width: 576px) {
          .form-container { padding: 1rem; }
          .form-label { font-size: 0.9rem; }
          .form-control, .form-select { font-size: 0.9rem; padding: .4rem .6rem; }
          .action-button { font-size: .85rem; padding: .5rem 1rem; }
        }
        .form-text.mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.3">
</head>
<body>
<div class="container">
    <div class="form-container">
        <h2 class="text-center mb-5 text-primary"><i class="bi bi-gear-fill"></i> پنل مدیریت تنظیمات</h2>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php elseif (!empty($success)): ?>
            <div class="alert alert-success">تغییرات با موفقیت ذخیره شد!</div>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

            <div class="card border-primary mb-4">
                <div class="card-header bg-primary text-white">
                    <i class="bi bi-sliders"></i> تنظیمات اصلی سیستم
                </div>
                <div class="card-body">
                    <div class="row g-3">

                        <!-- 🟦 موقعیت مکانی (Timezone) - ذخیره داخل log به‌عنوان آخرین کلید -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-geo-alt-fill"></i><span>موقعیت مکانی</span></label>
                            <select name="timezone" class="form-select" required>
                                <?php
                                $selectedTz = $config['log']['timezone'] ?? 'Asia/Tehran';
                                foreach (timezone_identifiers_list() as $tz):
                                ?>
                                    <option value="<?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?>" <?= $tz === $selectedTz ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($tz, ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- محدودیت حجم تلگرام -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-file-arrow-up"></i><span>محدودیت حجم تلگرام (MB)</span></label>
                            <input type="number" name="size_file_tl" class="form-control"
                                   value="<?= htmlspecialchars((string)$config['log']['size_file_tl'], ENT_QUOTES, 'UTF-8') ?>"
                                   min="1" max="10000" required>
                        </div>

                        <!-- محدودیت حجم لینک -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-link-45deg"></i><span>محدودیت حجم لینک (MB)</span></label>
                            <input type="number" name="size_file_pr" class="form-control"
                                   value="<?= htmlspecialchars((string)$config['log']['size_file_pr'], ENT_QUOTES, 'UTF-8') ?>"
                                   min="1" max="10000" required>
                        </div>

                        <!-- مهلت پاسخ -->
                        <div class="col-12">
                            <label class="form-label"><i class="bi bi-clock"></i><span>مهلت پاسخ به پیام (دقیقه)</span></label>
                            <input type="number" name="ttl_forwarding" class="form-control"
                                   value="<?= htmlspecialchars((string)$config['log']['ttl_forwarding'], ENT_QUOTES, 'UTF-8') ?>"
                                   min="1" step="1" required>
                            <div class="form-text"><span id="ttlHuman"></span></div>
                        </div>

                        <!-- دکمه نمایش تنظیمات پیشرفته -->
                        <div class="col-12">
                            <button type="button" id="toggleAdvanced" class="btn btn-outline-secondary w-100">
                                <i class="bi bi-caret-down-square"></i> نمایش تنظیمات پیشرفته
                            </button>
                        </div>
                    </div>

                    <!-- ⚙️ بخش تنظیمات پیشرفته -->
                    <div id="advancedFields" class="row g-3 d-none mt-3">

                        <!-- امنیت پیشرفته -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-shield-lock"></i><span>امنیت پیشرفته</span></label>
                            <select name="extra_security" class="form-select" required>
                                <option value="yes" <?= $config['log']['extra_security'] === 'yes' ? 'selected' : '' ?>>فعال</option>
                                <option value="no"  <?= $config['log']['extra_security'] === 'no'  ? 'selected' : '' ?>>غیرفعال</option>
                            </select>
                        </div>

                        <!-- ثبت وقایع -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-file-earmark-text"></i><span>ثبت وقایع</span></label>
                            <select name="log_file" class="form-select" required>
                                <option value="yes" <?= $config['log']['log_file'] === 'yes' ? 'selected' : '' ?>>فعال</option>
                                <option value="no"  <?= $config['log']['log_file'] === 'no'  ? 'selected' : '' ?>>غیرفعال</option>
                            </select>
                        </div>

                        <!-- نوع لاگ -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-journal-text"></i><span>نوع لاگ</span></label>
                            <select name="log_type" class="form-select" required>
                                <option value="linear"   <?= $config['log']['log_type'] === 'linear'   ? 'selected' : '' ?>>خطی</option>
                                <option value="advanced" <?= $config['log']['log_type'] === 'advanced' ? 'selected' : '' ?>>پیشرفته</option>
                            </select>
                        </div>

                        <!-- حالت دیباگ -->
                        <div class="col-12 col-lg-6">
                            <label class="form-label"><i class="bi bi-bug-fill"></i><span>حالت دیباگ</span></label>
                            <select name="log_debug" class="form-select" required>
                                <option value="yes" <?= $config['log']['log_debug'] === 'yes' ? 'selected' : '' ?>>فعال</option>
                                <option value="no"  <?= $config['log']['log_debug'] === 'no'  ? 'selected' : '' ?>>غیرفعال</option>
                            </select>
                        </div>

                        <!-- نام فایل لاگ -->
                        <div class="col-12 col-lg-6" id="logFileNameField">
                            <label class="form-label"><i class="bi bi-file-font"></i><span>نام فایل لاگ</span></label>
                            <input type="text" name="log_file_name" class="form-control"
                                   value="<?= htmlspecialchars($config['log']['log_file_name'], ENT_QUOTES, 'UTF-8') ?>"
                                   pattern="[A-Za-z0-9_\-\.]+"
                                   <?= $config['log']['log_file'] === 'yes' ? 'required' : '' ?>>
                        </div>

                    </div>
                </div>
            </div>

            <div class="text-end">
                <button type="submit" class="action-button save"><i class="bi bi-save"></i> ذخیره</button>
                <button type="button" onclick="location.reload();" class="action-button refresh"><i class="bi bi-arrow-repeat"></i> بروزرسانی</button>
                <button type="submit" name="exit" class="action-button exit"><i class="bi bi-box-arrow-right"></i> بازگشت</button>
            </div>
        </form>

        <div class="server-info"><?= $serverFooter ?></div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const logFileSelect     = document.querySelector('select[name="log_file"]');
    const logFileNameField  = document.getElementById('logFileNameField');
    const ttlInput          = document.querySelector('input[name="ttl_forwarding"]');
    const ttlHuman          = document.getElementById('ttlHuman');
    const toggleBtn         = document.getElementById('toggleAdvanced');
    const advancedFields    = document.getElementById('advancedFields');
    let open = false;

    function toggleLogFileName() {
        if (logFileSelect.value === 'no') {
            logFileNameField.classList.add('d-none');
            logFileNameField.querySelector('input').removeAttribute('required');
        } else {
            logFileNameField.classList.remove('d-none');
            logFileNameField.querySelector('input').setAttribute('required', 'required');
        }
    }
    function minutesToHuman(m) {
        const mins = Number(m); if (!mins || mins < 1) return '';
        const hours = Math.floor(mins / 60), days = Math.floor(hours / 24);
        const remHours = hours % 24, remMins = mins % 60;
        if (mins < 60) return `${mins} دقیقه`;
        if (hours < 24) return `${hours} ساعت${remMins ? ' و ' + remMins + ' دقیقه' : ''}`;
        let txt = `${days} روز`; if (remHours) txt += ` و ${remHours} ساعت`; if (remMins) txt += ` و ${remMins} دقیقه`;
        return txt;
    }
    function updateTtlHuman() { ttlHuman.textContent = minutesToHuman(ttlInput.value); }

    logFileSelect.addEventListener('change', toggleLogFileName);
    ttlInput.addEventListener('input', updateTtlHuman);
    toggleLogFileName(); updateTtlHuman();

    // نمایش/مخفی‌سازی تنظیمات پیشرفته
    toggleBtn.addEventListener('click', function() {
        open = !open;
        if (open) {
            advancedFields.classList.remove('d-none');
            toggleBtn.innerHTML = '<i class="bi bi-caret-up-square"></i> مخفی کردن تنظیمات پیشرفته';
        } else {
            advancedFields.classList.add('d-none');
            toggleBtn.innerHTML = '<i class="bi bi-caret-down-square"></i> نمایش تنظیمات پیشرفته';
        }
    });

    // افکت ورود عناصر
    const elements = document.querySelectorAll('.card, .action-button, .alert, .server-info');
    elements.forEach((el, index) => {
        el.style.opacity = '0';
        el.style.transform = 'translateY(6px)';
        setTimeout(() => {
            el.style.transition = 'opacity .5s ease, transform .5s ease';
            el.style.opacity = '1';
            el.style.transform = 'translateY(0)';
        }, index * 100);
    });
});
</script>
</body>
</html>

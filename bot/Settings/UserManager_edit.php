<?php
// Settings/UserManager_edit.php
// سازنده‌ی فایل Settings/UserManager.php (سازگار با PHP 8+)
// نویسنده: seyedahmad mousavi
declare(strict_types=1);

session_start();
if (($_SESSION['is_authenticated'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

$umFile = __DIR__ . '/UserManager.php';

/** نقش‌های مجاز (همه lowercase) */
const ALLOWED_ROLES = ['owner', 'admin', 'user', 'system'];

/** وضعیت‌های مجاز (همه lowercase) */
const ALLOWED_STATUS = ['active', 'disabled', 'expired'];

/** یک توکن ساده برای فرم */
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

/**
 * بارگذاری امن UserManager.php
 * اگر فایل parse error بدهد، catch می‌شود و فایل خراب backup می‌شود.
 */
function loadUserManager(string $file): array
{
    if (!is_file($file)) {
        return ['users' => []];
    }

    try {
        /** @var mixed $data */
        $data = include $file;
        if (!is_array($data)) {
            return ['users' => []];
        }
        if (!isset($data['users']) || !is_array($data['users'])) {
            $data['users'] = [];
        }
        return $data;
    } catch (Throwable $e) {
        // فایل خراب است → بکاپ + ریست
        $bak = $file . '.broken_' . date('Ymd_His') . '.bak';
        @copy($file, $bak);
        return ['users' => []];
    }
}

/**
 * ذخیره‌سازی اتمیک و امن به صورت PHP-return array
 */
function saveUserManager(string $file, array $data): void
{
    // نرمال‌سازی نهایی قبل از ذخیره
    $data = normalizeDb($data);

    $export = var_export($data, true);

    $php = "<?php\n";
    $php .= "declare(strict_types=1);\n";
    $php .= "return " . $export . ";\n";

    $tmp = $file . '.tmp_' . bin2hex(random_bytes(6));
    file_put_contents($tmp, $php, LOCK_EX);
    @chmod($tmp, 0644);

    // atomic replace
    rename($tmp, $file);
}

/**
 * نرمال‌سازی کل دیتابیس: همه‌ی کلیدها و مقادیر تضمین‌شده (int/string)
 * این قسمت مهم‌ترین بخش برای جلوگیری از Owner/constant است.
 */
function normalizeDb(array $db): array
{
    $users = $db['users'] ?? [];
    if (!is_array($users)) {
        $users = [];
    }

    $out = [];
    foreach ($users as $u) {
        if (!is_array($u)) continue;

        $id = (int)($u['id'] ?? 0);
        if ($id <= 0) continue;

        $username = trim((string)($u['username'] ?? ''));
        $username = ltrim($username, '@');

        $role = strtolower(trim((string)($u['role'] ?? 'user')));
        if (!in_array($role, ALLOWED_ROLES, true)) {
            // اگر مثلاً "Owner" یا "OWNER" آمده باشد
            if (strcasecmp($role, 'Owner') === 0) $role = 'owner';
            elseif (strcasecmp($role, 'Admin') === 0) $role = 'admin';
            else $role = 'user';
        }

        $status = strtolower(trim((string)($u['status'] ?? 'active')));
        if (!in_array($status, ALLOWED_STATUS, true)) {
            $status = 'active';
        }

        $systemType = trim((string)($u['system_type'] ?? ''));
        $description = trim((string)($u['description'] ?? ''));

        // برای نقش غیر system، system_type را خالی می‌کنیم تا دیتابیس تمیز بماند
        if ($role !== 'system') {
            $systemType = '';
        }

        $out[] = [
            'id'          => $id,
            'username'    => $username,
            'role'        => $role,
            'system_type' => $systemType,
            'status'      => $status,
            'description' => $description,
        ];
    }

    // مرتب‌سازی (اختیاری) بر اساس id
    usort($out, fn($a, $b) => ($a['id'] <=> $b['id']));

    return ['users' => $out];
}

/**
 * دریافت امن فیلد از POST
 */
function postStr(string $key, int $maxLen = 200): string
{
    $v = $_POST[$key] ?? '';
    if (!is_string($v)) return '';
    $v = trim($v);
    if (mb_strlen($v) > $maxLen) {
        $v = mb_substr($v, 0, $maxLen);
    }
    return $v;
}

// بارگذاری دیتابیس
$db = loadUserManager($umFile);

// عملیات‌ها
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // csrf
    if (($_POST['csrf'] ?? '') !== ($_SESSION['csrf'] ?? '')) {
        $msg = 'خطا: توکن فرم نامعتبر است.';
    } else {
        $action = postStr('action', 30);

        if ($action === 'add') {
            $id = (int)($_POST['id'] ?? 0);
            $username = postStr('username', 100);
            $role = postStr('role', 30);
            $status = postStr('status', 30);
            $systemType = postStr('system_type', 50);
            $description = postStr('description', 200);

            $db['users'][] = [
                'id' => $id,
                'username' => $username,
                'role' => $role,
                'status' => $status,
                'system_type' => $systemType,
                'description' => $description,
            ];

            saveUserManager($umFile, $db);
            $db = loadUserManager($umFile);
            $msg = 'کاربر اضافه شد.';

        } elseif ($action === 'edit') {
            $index = (int)($_POST['index'] ?? -1);
            if (isset($db['users'][$index]) && is_array($db['users'][$index])) {
                $db['users'][$index]['id'] = (int)($_POST['id'] ?? 0);
                $db['users'][$index]['username'] = postStr('username', 100);
                $db['users'][$index]['role'] = postStr('role', 30);
                $db['users'][$index]['status'] = postStr('status', 30);
                $db['users'][$index]['system_type'] = postStr('system_type', 50);
                $db['users'][$index]['description'] = postStr('description', 200);

                saveUserManager($umFile, $db);
                $db = loadUserManager($umFile);
                $msg = 'ویرایش انجام شد.';
            } else {
                $msg = 'خطا: کاربر برای ویرایش پیدا نشد.';
            }

        } elseif ($action === 'delete') {
            $index = (int)($_POST['index'] ?? -1);
            if (isset($db['users'][$index])) {
                unset($db['users'][$index]);
                // reindex
                $db['users'] = array_values($db['users']);
                saveUserManager($umFile, $db);
                $db = loadUserManager($umFile);
                $msg = 'حذف شد.';
            } else {
                $msg = 'خطا: کاربر برای حذف پیدا نشد.';
            }

        } elseif ($action === 'export_json') {
            // خروجی JSON برای بکاپ
            $db = normalizeDb($db);
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="UserManager_backup_' . date('Ymd_His') . '.json"');
            echo json_encode($db, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            exit;

        } elseif ($action === 'import_json') {
            if (!empty($_FILES['json_file']['tmp_name']) && is_uploaded_file($_FILES['json_file']['tmp_name'])) {
                $raw = file_get_contents($_FILES['json_file']['tmp_name']) ?: '';
                $json = json_decode($raw, true);
                if (is_array($json)) {
                    saveUserManager($umFile, $json);
                    $db = loadUserManager($umFile);
                    $msg = 'ایمپورت انجام شد.';
                } else {
                    $msg = 'فایل JSON معتبر نیست.';
                }
            } else {
                $msg = 'فایل برای ایمپورت انتخاب نشده است.';
            }

        } elseif ($action === 'rebuild') {
            // بازسازی کامل از روی normalizeDb (پاکسازی نقش/وضعیت‌ها)
            saveUserManager($umFile, $db);
            $db = loadUserManager($umFile);
            $msg = 'بازسازی و پاکسازی انجام شد.';
        }
    }
}

// برای نمایش
$db = normalizeDb($db);
$users = $db['users'];

?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>مدیریت کاربران</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
  <link rel="stylesheet" href="ui.css?v=rc4">
</head>
<body class="bg-light">
<div class="container py-4">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white">
            مدیریت کاربران (سازگار با PHP 8+)
        </div>
        <div class="card-body">

            <?php if ($msg !== ''): ?>
                <div class="alert alert-info"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <form method="post" class="row g-2 align-items-end">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="add">

                <div class="col-md-2">
                    <label class="form-label">ID</label>
                    <input name="id" type="number" class="form-control" required>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Username</label>
                    <input name="username" type="text" class="form-control" placeholder="مثلاً sahmadmousavii">
                </div>

                <div class="col-md-2">
                    <label class="form-label">Role</label>
                    <select name="role" class="form-select">
                        <option value="owner">owner</option>
                        <option value="admin">admin</option>
                        <option value="user" selected>user</option>
                        <option value="system">system</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label">System Type</label>
                    <input name="system_type" type="text" class="form-control" placeholder="مثلاً receiver">
                </div>

                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="active" selected>active</option>
                        <option value="disabled">disabled</option>
                        <option value="expired">expired</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label">توضیحات</label>
                    <input name="description" type="text" class="form-control" placeholder="اختیاری">
                </div>

                <div class="col-12">
                    <button class="btn btn-success w-100">افزودن کاربر</button>
                </div>
            </form>

            <hr>

            <div class="d-flex gap-2 flex-wrap mb-3">
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="rebuild">
                    <button class="btn btn-warning">پاکسازی/بازسازی فایل</button>
                </form>

                <form method="post">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="export_json">
                    <button class="btn btn-secondary">Export JSON</button>
                </form>

                <form method="post" enctype="multipart/form-data" class="d-flex gap-2">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="import_json">
                    <input type="file" name="json_file" class="form-control" accept="application/json" required>
                    <button class="btn btn-primary">Import JSON</button>
                </form>
            </div>

            <div class="table-responsive">
                <table class="table table-striped align-middle">
                    <thead>
                    <tr>
                        <th>#</th>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Role</th>
                        <th>System Type</th>
                        <th>Status</th>
                        <th>توضیحات</th>
                        <th>عملیات</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($users as $i => $u): ?>
                        <tr>
                            <td><?= $i ?></td>
                            <td><?= (int)$u['id'] ?><br><?php if(strtolower($u['status'])==='active' && strtolower($u['role'])!=='system'): ?>
<a class="btn btn-sm btn-primary" href="Destinations.php?user=<?= (int)$u['id'] ?>"><?= strtolower($u['role'])==='user'?'ارتقای کاربر و خدمات':'مدیریت مقصدها' ?></a>
<?php endif ?></td>
                            <td>@<?= htmlspecialchars((string)$u['username'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$u['role'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$u['system_type'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$u['status'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars((string)$u['description'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="d-flex gap-2">
                                <!-- Delete -->
                                <form method="post" onsubmit="return confirm('حذف شود؟');">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="index" value="<?= $i ?>">
                                    <button class="btn btn-danger btn-sm">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (count($users) === 0): ?>
                        <tr><td colspan="8" class="text-center text-muted">کاربری ثبت نشده است.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="mt-3 text-muted small">
                مسیر فایل: <code><?= htmlspecialchars($umFile, ENT_QUOTES, 'UTF-8') ?></code>
            </div>
        </div>
    </div>
</div>
</body>
</html>

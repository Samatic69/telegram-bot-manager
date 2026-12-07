<?php
// File_config_edit.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['is_authenticated']) || $_SESSION['is_authenticated'] !== true) {
    header('Location: login.php');
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', 0);

$configFile = __DIR__ . '/config.php';

// --- خواندن تنظیمات از فایل config.php ---
$configs = file_exists($configFile) ? include $configFile : [];
if (!is_array($configs)) {
    $configs = [];
}
$folders = $configs['folders'] ?? [];

// مدیریت CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = null;
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['exit'])) {
            header('Location: Dashboard.php');
            exit;
        }

        if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
            throw new Exception('خطای امنیتی: توکن نامعتبر!');
        }

        $newFolders = [];
        $processed = [];

        if (!empty($_POST['folders']) && is_array($_POST['folders'])) {
            foreach ($_POST['folders'] as $folder) {
                $oldName = isset($folder['old']) ? preg_replace('/[^\w\-آ-ی]/u', '', $folder['old']) : '';
                $newName = isset($folder['new']) ? preg_replace('/[^\w\-آ-ی]/u', '', $folder['new']) : '';
                
                if (empty($newName)) continue;
                
                if (isset($processed[$newName])) {
                    throw new Exception("نام '{$newName}' تکراری است!");
                }

                $newFolders[$newName] = true;
                $processed[$newName] = true;
            }
        }

        // به‌روزرسانی تنظیمات و ذخیره در config.php
        $configs['folders'] = $newFolders;
        file_put_contents($configFile, "<?php\nreturn " . var_export($configs, true) . ";\n");
        $success = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت پوشه‌ها</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        .folder-item { transition: all 0.3s; }
        .folder-container {
            max-height: 400px;
            overflow-y: auto;
            padding-right: 0.5rem;
            border: 1px solid #dee2e6;
            border-radius: 0.5rem;
            padding: 1rem;
            background: #f8f9fa;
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
        .action-button.save { background: #28a745; }
        .action-button.save:hover { background: #218838; transform: translateY(-2px); }
        .action-button.refresh { background: #0d6efd; }
        .action-button.refresh:hover { background: #1e88e5; transform: translateY(-2px); }
        .action-button.exit { background: #6c757d; }
        .action-button.exit:hover { background: #5c636a; transform: translateY(-2px); }
        .icon-button {
            width: 2rem; height: 2rem;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.2rem;
            transition: all 0.3s ease;
        }
        .icon-button.add { background: #28a745; color: #fff; }
        .icon-button.add:hover { background: #218838; transform: translateY(-2px); }
        .icon-button.remove { background: #dc3545; color: #fff; }
        .icon-button.remove:hover { background: #c82333; transform: translateY(-2px); }
        .button-group {
            display: flex; flex-wrap: wrap;
            gap: 0.5rem; justify-content: flex-end; align-items: center;
        }
        .add-folder-container { margin-bottom: 1rem; }
        @media (max-width: 640px) {
            .action-button { font-size: 0.9rem; padding: 0.6rem 1rem; }
            .icon-button { width: 1.8rem; height: 1.8rem; font-size: 1rem; }
        }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.5">
</head>
<body class="bg-light">
<div class="container py-5">
    <div class="card shadow-sm mx-auto" style="max-width: 800px;">
        <div class="card-header bg-primary text-white">
            <h3 class="card-title mb-0"><i class="bi bi-folder"></i> مدیریت پوشه‌ها</h3>
        </div>
        
        <div class="card-body">
            <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php elseif ($success): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="bi bi-check-circle-fill"></i> تغییرات با موفقیت اعمال شد
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                
                <div class="add-folder-container">
                    <button type="button" onclick="addNewFolder()" class="icon-button add" title="افزودن پوشه جدید">
                        <i class="bi bi-plus"></i>
                    </button>
                </div>

                <div id="folderContainer" class="folder-container mb-4">
                    <?php if (!empty($folders) && is_array($folders)): ?>
                        <?php foreach ($folders as $name => $v): ?>
                        <div class="folder-item mb-3 p-3 border rounded">
                            <div class="row g-2 align-items-center">
                                <div class="col-10">
                                    <input type="hidden" name="folders[][old]" value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="text" 
                                           name="folders[][new]" 
                                           value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                                           class="form-control"
                                           pattern="[\w\-آ-ی]+"
                                           required>
                                </div>
                                <div class="col-2 text-center">
                                    <button type="button" class="icon-button remove" title="حذف پوشه">
                                        <i class="bi bi-dash"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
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
        </div>
    </div>
</div>

<script>
function addNewFolder() {
    const container = document.getElementById('folderContainer');
    const newItem = document.createElement('div');
    newItem.className = 'folder-item mb-3 p-3 border rounded';
    newItem.innerHTML = `
        <div class="row g-2 align-items-center">
            <div class="col-10">
                <input type="text" name="folders[][new]" placeholder="نام پوشه جدید" class="form-control" pattern="[\\w\\-آ-ی]+" required>
            </div>
            <div class="col-2 text-center">
                <button type="button" class="icon-button remove" title="حذف پوشه">
                    <i class="bi bi-dash"></i>
                </button>
            </div>
        </div>`;
    container.appendChild(newItem);
}

document.addEventListener('click', (e) => {
    if (e.target.closest('.remove')) {
        e.target.closest('.folder-item').remove();
    }
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

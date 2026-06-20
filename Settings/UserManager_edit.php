<?php
// UserManager_edit.php
// نویسنده: seyedahmad mousavi
declare(strict_types=1);
session_start();

$umFile = __DIR__ . "/UserManager.php";

// اگر فایل دیتابیس نبود → بساز
if (!file_exists($umFile)) {
    $default = ['users' => []];
    $export  = var_export($default, true);
    file_put_contents($umFile, "<?php\nreturn {$export};", LOCK_EX);
}
$users = require $umFile;

// ذخیره تغییرات
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['ajax'])) {
    if (isset($_POST['exit'])) {
        header("Location: Dashboard.php");
        exit;
    }

    $action      = $_POST['action'] ?? '';
    $id          = (int)($_POST['id'] ?? 0);
    $username    = trim($_POST['username'] ?? '');
    $role        = $_POST['role'] ?? 'User';
    $status      = $_POST['status'] ?? 'active';
    $description = trim($_POST['description'] ?? '');
    $systemType  = $role === 'System' ? ($_POST['system_type'] ?? null) : null;

    if ($action === 'add' && $id > 0 && $username !== '') {
        $users['users'][] = [
            'id'          => $id,
            'username'    => $username,
            'role'        => $role,
            'system_type' => $systemType,
            'status'      => $status,
            'description' => $description,
        ];
    }

    if ($action === 'update' && isset($_POST['index'])) {
        $index = (int)$_POST['index'];
        if (isset($users['users'][$index])) {
            $users['users'][$index]['id']          = $id;
            $users['users'][$index]['username']    = $username;
            $users['users'][$index]['role']        = $role;
            $users['users'][$index]['system_type'] = $systemType;
            $users['users'][$index]['status']      = $status;
            $users['users'][$index]['description'] = $description;
        }
    }

    if ($action === 'delete' && isset($_POST['index'])) {
        $index = (int)$_POST['index'];
        if (isset($users['users'][$index])) {
            unset($users['users'][$index]);
            $users['users'] = array_values($users['users']);
        }
    }

    $export = var_export($users, true);
    file_put_contents($umFile, "<?php\nreturn {$export};", LOCK_EX);
    header("Location: ".$_SERVER['PHP_SELF']);
    exit;
}

// 📌 Ajax: گرفتن ID از تلگرام
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');

    $config = require __DIR__ . "/config.php";
    $token  = $config['telegram']['API_KEY'];

    $username = trim($_POST['username'] ?? '');
    if (!$username) {
        echo json_encode(['ok'=>false,'error'=>'یوزرنیم خالی است']);
        exit;
    }

    $chat_id = (strpos($username,'@')===0) ? $username : "@".$username;
    $url = "https://api.telegram.org/bot{$token}/getChat?chat_id={$chat_id}";
    $res = @file_get_contents($url);
    $data = json_decode($res ?: '', true);

    if ($data && ($data['ok'] ?? false)) {
        echo json_encode(['ok'=>true,'id'=>$data['result']['id']]);
    } else {
        $msg = $data['description'] ?? 'کاربر یافت نشد (ممکن است هنوز به ربات پیام نداده باشد)';
        echo json_encode(['ok'=>false,'error'=>$msg]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>مدیریت کاربران</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
<style>
    body { background:#f4f6f9; }
    .card { border-radius:15px; box-shadow:0 4px 12px rgba(0,0,0,0.1); overflow:hidden; animation:fadeInUp .6s ease; }
    .card-header { background:#007bff; color:#fff; }
    @keyframes fadeInUp { from {opacity:0;transform:translateY(20px);} to {opacity:1;transform:translateY(0);} }
    .btn-icon{width:36px;height:36px;display:inline-flex;align-items:center;justify-content:center;border-radius:50%;color:#fff;}
    .btn-del{background:#dc3545;} .btn-del:hover{background:#c82333;}
    .btn-edit{background:#ffc107;color:#000;} .btn-edit:hover{background:#e0a800;color:#000;}
    @media(max-width:768px){
        table thead{display:none;}
        table tbody tr{display:block;margin-bottom:1rem;border:1px solid #ddd;border-radius:10px;padding:.5rem;background:#fff;}
        table tbody td{display:flex;justify-content:space-between;padding:.25rem .5rem;}
        table tbody td::before{content:attr(data-label);font-weight:bold;color:#333;}
    }
    .button-group { display:flex; justify-content:center; gap:.5rem; flex-wrap:wrap; margin-top:1rem; }
    .action-button { flex:1 1 150px; max-width:200px; padding:0.75rem 1.5rem; color:white; border:none; border-radius:0.5rem; font-size:1rem; font-weight:600; cursor:pointer; transition:all 0.3s ease; box-shadow:0 4px 8px rgba(0,0,0,0.1); position:relative; overflow:hidden; text-align:center; }
    .action-button.save { background:#28a745; } .action-button.save:hover { background:#218838; }
    .action-button.refresh { background:#0d6efd; } .action-button.refresh:hover { background:#1e88e5; }
    .action-button.exit { background:#6c757d; } .action-button.exit:hover { background:#5c636a; }
    .action-button.import { background:#ff7f0e; } .action-button.import:hover { background:#e06f0d; }
</style>
</head>
<body>
<div class="container py-4">
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0"><i class="bi bi-people"></i> مدیریت کاربران</h5>
        </div>
        <div class="card-body">
            <!-- فرم افزودن/ویرایش -->
            <form method="post" class="row g-2 align-items-center" id="userForm">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="index" value="">

                <div class="col-md-2">
                    <input type="number" name="id" class="form-control" placeholder="ID" required>
                </div>
                <div class="col-md-3 d-flex">
                    <input type="text" name="username" class="form-control" placeholder="یوزرنیم" required>
                    <button type="button" class="btn btn-info ms-2" onclick="lookupId(this)">
                        <i class="bi bi-arrow-repeat"></i>
                    </button>
                </div>

                <!-- نقش -->
                <div class="col-md-2">
                    <select name="role" class="form-select" id="roleSelect">
                        <option value="User">User</option>
                        <option value="System">System</option>
                        <option value="Admin">Admin</option>
                        <option value="Owner">Owner</option>
                    </select>
                </div>

                <!-- نوع سیستم (فقط برای System) -->
                <div class="col-md-2 d-none" id="sysTypeBox">
                    <select name="system_type" id="sysType" class="form-select">
                        <option value="bot">bot</option>
                        <option value="madeline">madeline</option>
                        <option value="api">api</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <select name="status" class="form-select">
                        <option value="active">فعال</option>
                        <option value="expired">منقضی</option>
                        <option value="disabled">غیرفعال</option>
                    </select>
                </div>

                <!-- توضیحات -->
                <div class="col-md-3">
                    <input type="text" name="description" id="descInput" class="form-control" placeholder="توضیحات">
                </div>

                <div class="col-md-12 d-grid mt-2">
                    <button type="submit" class="btn btn-success">
                        <i class="bi bi-plus-circle"></i> <span id="btnText">افزودن</span>
                    </button>
                </div>
            </form>

            <!-- جدول -->
            <div class="table-responsive mt-3">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>ID</th>
                            <th>یوزرنیم</th>
                            <th>سطح</th>
                            <?php if (!empty(array_filter($users['users'], fn($u) => $u['role'] === 'System'))): ?>
                                <th>نوع سیستم</th>
                            <?php endif; ?>
                            <th>وضعیت</th>
                            <th>توضیحات</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if(!empty($users['users'])): foreach($users['users'] as $i=>$u): ?>
                        <tr>
                            <td data-label="ID"><?=htmlspecialchars((string)$u['id'])?></td>
                            <td data-label="یوزرنیم"><?=htmlspecialchars($u['username'])?></td>
                            <td data-label="سطح"><?=htmlspecialchars($u['role'])?></td>

                            <?php if ($u['role'] === 'System'): ?>
                                <td data-label="نوع سیستم"><?=htmlspecialchars($u['system_type'] ?? '')?></td>
                            <?php endif; ?>

                            <td data-label="وضعیت"><?=htmlspecialchars($u['status'])?></td>
                            <td data-label="توضیحات"><?=htmlspecialchars($u['description'] ?? '')?></td>
                            <td data-label="عملیات" class="d-flex gap-2">
                                <button type="button" class="btn-icon btn-edit" onclick='editUser(<?=$i?>, <?=json_encode($u, JSON_UNESCAPED_UNICODE)?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="index" value="<?=$i?>">
                                    <!-- ✅ اصلاح نقل‌قول‌ها -->
                                    <button type="submit" class="btn-icon btn-del" onclick="return confirm('حذف شود؟')">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; else: ?>
                        <tr><td colspan="7" class="text-center text-muted">هیچ کاربری ثبت نشده.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- فوتر با دکمه‌های اکشن -->
        <div class="card-footer">
            <div class="button-group">
                <button type="button" onclick="document.getElementById('userForm').submit();" class="action-button save">
                    <i class="bi bi-save"></i> ذخیره
                </button>
                <button type="button" onclick="location.reload();" class="action-button refresh">
                    <i class="bi bi-arrow-repeat"></i> بروزرسانی
                </button>
                <!-- ✅ دکمهٔ درون‌ریزی از لاگ (فقط یک دکمه؛ اسکریپت کنار فایل اجرا می‌شود) -->
                <button type="button" class="action-button import" id="importBtn" onclick="importFromLog(this)">
                    <i class="bi bi-journal-arrow-down"></i> درون‌ریزی از لاگ
                </button>
                <form method="post" id="exitForm" style="display:inline;">
                    <input type="hidden" name="exit" value="1">
                    <button type="submit" class="action-button exit">
                        <i class="bi bi-box-arrow-right"></i> بازگشت
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
// تغییر نقش → نمایش یا پنهان‌سازی system_type
const roleSelect = document.getElementById('roleSelect');
const sysTypeBox = document.getElementById('sysTypeBox');
const sysTypeSel = document.getElementById('sysType');
const descInput  = document.getElementById('descInput');

roleSelect.addEventListener('change', function(){
    if(this.value === 'System'){
        sysTypeBox.classList.remove('d-none');
    } else {
        sysTypeBox.classList.add('d-none');
        sysTypeSel.value = '';
    }
});

// ویرایش کاربر
function editUser(index, user){
    const form = document.getElementById('userForm');
    form.querySelector('input[name="action"]').value = 'update';
    form.querySelector('input[name="index"]').value = index;
    form.querySelector('input[name="id"]').value = user.id;
    form.querySelector('input[name="username"]').value = user.username;
    form.querySelector('select[name="role"]').value = user.role;
    form.querySelector('select[name="status"]').value = user.status;
    form.querySelector('input[name="description"]').value = user.description || '';

    if(user.role === "System"){
        sysTypeSel.value = user.system_type || 'bot';
        sysTypeBox.classList.remove('d-none');
    } else {
        sysTypeBox.classList.add('d-none');
    }

    document.getElementById('btnText').innerText = 'ذخیره تغییرات';
}

// 📥 دکمه "درون‌ریزی از لاگ" → اجرای اسکریپت کنار همین فایل
async function importFromLog(btn){
    try{
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> در حال درون‌ریزی...';

        const res = await fetch('ImportFromLog.php', {method: 'POST'});
        const text = await res.text();
        alert(text.trim() || 'انجام شد.');
        location.reload();
    }catch(e){
        alert('خطا در درون‌ریزی از لاگ');
        console.error(e);
    }finally{
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-journal-arrow-down"></i> درون‌ریزی از لاگ';
    }
}

// (اختیاری) تابع lookupId اگر داشتی، اینجا ایمپورت/تعریف کن
function lookupId(btn){
    const form = document.getElementById('userForm');
    const username = form.querySelector('input[name="username"]').value.trim();
    if(!username){ alert('یوزرنیم را وارد کنید'); return; }

    const fd = new FormData();
    fd.append('ajax', 'lookup');
    fd.append('username', username);

    fetch('', { method:'POST', body:fd })
        .then(r=>r.json()).then(j=>{
            if(j.ok){
                form.querySelector('input[name="id"]').value = j.id;
            }else{
                alert(j.error || 'خطا در دریافت ID');
            }
        }).catch(()=>alert('خطا در ارتباط'));
}
</script>
</body>
</html>
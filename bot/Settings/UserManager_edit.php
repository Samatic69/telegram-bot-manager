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
    if (file_put_contents($tmp,$php,LOCK_EX)!==strlen($php)) { @unlink($tmp);throw new RuntimeException(); }
    @chmod($tmp, 0644);

    // atomic replace
    if (!rename($tmp,$file)) { @unlink($tmp);throw new RuntimeException(); }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file,true);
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
$db=normalizeDb($db);
$dir=dirname(__DIR__).'/tmp/destinations';
if (!is_dir($dir)) @mkdir($dir,0700,true);
$access=null;
try {
    $access=new PDO('sqlite:'.$dir.'/profiles.sqlite');
    $access->exec('PRAGMA busy_timeout=3000; CREATE TABLE IF NOT EXISTS grants(uid INTEGER PRIMARY KEY,ftp INTEGER,email INTEGER)');
} catch(Throwable){$access=null;}
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // csrf
    if (($_POST['csrf'] ?? '') !== ($_SESSION['csrf'] ?? '')) {
        $msg = 'خطا: توکن فرم نامعتبر است.';
    } else {
        $action = postStr('action', 30);

        $managed=in_array($action,['add','edit','delete'],true);
        $saved=false;
        try {
        if ($managed) {
            if (!$access) throw new RuntimeException();
            $access->beginTransaction();
            $access->exec('UPDATE grants SET uid=uid WHERE 0');
            $db=normalizeDb(loadUserManager($umFile));
            $before=$db;
        }
        $id=(int)($_POST['id']??0);
        $idx=(int)($_POST['index']??-1);
        if (in_array($action,['edit','delete']) && (int)($db['users'][$idx]['id']??-1)!==$id) {
            $msg='فهرست تغییر کرد. دوباره انتخاب کنید.';
        } elseif ($action==='add' && ($id<=0 || in_array($id,array_column($db['users'],'id')))) {
            $msg='شناسه نامعتبر یا تکراری است.';
        } elseif ($action === 'add') {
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
        if ($access && in_array($msg,['کاربر اضافه شد.','ویرایش انجام شد.','حذف شد.'],true)) {
            $user=$action!=='delete' && postStr('role')==='user';
            $saved=true;
            $access->prepare('INSERT OR REPLACE INTO grants VALUES(?,?,?)')->execute([$id,(int)($user && isset($_POST['ftp'])),(int)($user && isset($_POST['email']))]);
        }
        if ($managed) $access->commit();
        } catch(Throwable $e) {
            if ($access && $access->inTransaction()) $access->rollBack();
            if ($saved) saveUserManager($umFile,$before);
            $db=loadUserManager($umFile);
            $msg='ذخیره انجام نشد. فضای دیسک و دسترسی پایگاه داده را بررسی کنید.';
        }
    }
}

// برای نمایش
$db = normalizeDb($db);
$users = $db['users'];

?>
<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>مدیریت کاربران</title>
<link rel="stylesheet" href="ui.css?v=10">
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f7fb;color:#142d46;font:15px/1.8 Tahoma,sans-serif}main{max-width:1120px;margin:auto;padding:clamp(12px,3vw,36px)}header,.tools,.stats,.row,.pair,footer{display:flex;align-items:center;gap:12px}header,.row{justify-content:space-between}h1,h2{margin:10px 0;font-size:1.35rem}button,select,input{font:inherit;min-height:44px;background:white;color:inherit;padding:7px 12px;border:1px solid #d5dfed;border-radius:12px;max-width:100%;min-width:0}button,summary{cursor:pointer}button:hover,button[aria-pressed=true]{border-color:#2270c4;background:#e6f2ff}.primary{background:#1456ad;color:white}.primary:hover{background:#103e81}a{color:#185da6;text-decoration:none}.stats{margin:16px 0}.stats button{flex:1;text-align:right;padding:14px}.stats b{display:block;color:#12695c;font-size:24px}.tools input{flex:1}.list{margin:16px 0;background:white;border-radius:18px;overflow:hidden}.row{margin:0;padding:16px;border-bottom:1px solid #e4ebf3;display:grid;grid-template-columns:2fr 1fr 1fr 1.4fr 100px;overflow-wrap:anywhere}.row small{display:block;color:#60758b}.row span{font-size:14px}.ok{color:#08725a}.off,#del{color:#b33737}.head{background:#e8eff7;color:#496583;font-size:13px}.row[hidden], [hidden]{display:none!important}dialog{border:none;border-radius:20px;padding:22px;width:min(460px,100%);max-width:100%;max-height:95dvh;color:inherit}dialog::backdrop{background:#0d253883}dialog input:not([type=checkbox]),dialog select{width:100%;font-size:16px}label{display:block;flex:1;min-width:0;margin:6px 0}input[type=checkbox]{vertical-align:middle;width:21px;accent-color:#12695c}footer{position:sticky;bottom:0;background:white;padding:12px 0}footer button{flex:1}.notice{padding:10px;background:#dff5ef;border-radius:12px}details form{margin:10px 0}.pair>*{flex:1}
@media(min-width:1000px){dialog{margin:0 0 0 auto;height:100dvh;max-height:100dvh;border-radius:20px 0 0 20px}}
@media(max-width:899px){.list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;background:none}.row{background:white;border-radius:16px;grid-template-columns:1fr auto}.row button{grid-column:span 2}.head{display:none}.tools{flex-wrap:wrap}.tools input{flex:1 1 100%}.tools select{flex:1}}
@media(max-width:600px){.list{grid-template-columns:1fr}.stats{display:grid;grid-template-columns:1fr 1fr;gap:8px}.stats button{padding:8px 14px}.stats b{float:left;font-size:18px}dialog{margin:auto 0 0;width:100%;border-radius:20px 20px 0 0}input{font-size:16px}header button{padding:7px}h1{font-size:18px}}
</style>
<main><a href="Dashboard.php">بازگشت به داشبورد</a>
<header><h1>مدیریت کاربران</h1><button class="primary" onclick="openUser(-1)">＋ افزودن کاربر</button></header>
<?php
$grants=$access?$access->query('SELECT * FROM grants')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC):[];
foreach($users as &$u){
    $all=in_array($u['role'],['owner','admin']);
    foreach(['email','ftp'] as $k) $u[$k]=$all || ($u['role']==='user' && !empty($grants[$u['id']][$k]));
    $u['level']=$all?'مدیر':($u['role']==='system'?'سیستمی':($u['ftp']&&$u['email']?'ویژه':($u['ftp']||$u['email']?'سفارشی':'عادی')));
}
unset($u);
$esc=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$token='<input type=hidden name=csrf value="'.$esc($_SESSION['csrf']).'">';
if($msg || !$access) echo '<div class=notice role=status>'.$esc($msg).(!$access?' دسترسی خدمات در دسترس نیست.':'').'</div>';
?>
<div class="stats" id="stats"></div>
<div class="tools"><input type=search id="query" placeholder="نام کاربری یا شناسه تلگرام" aria-label="جست‌وجو"><select id="statusFilter" aria-label="وضعیت"><option value="">همه وضعیت‌ها</option><option value="active">فعال</option><option value="off">غیرفعال یا منقضی</option></select><select id="level" aria-label="سطح"><option value="">همه سطوح</option><option>عادی</option><option>ویژه</option><option>سفارشی</option><option>مدیر</option><option>سیستمی</option></select></div>
<div class="list"><div class="row head"><b>کاربر</b><b>وضعیت</b><b>سطح</b><b>مجوزها</b><b>عملیات</b></div>
<?php foreach($users as $i=>$u): ?>
<div class="row member"><div><b dir=auto><?=$esc($u['username']?:'بدون نام')?></b><small dir=ltr style="text-align:right"><?=$esc($u['id'])?></small></div>
<span class="<?=$u['status']==='active'?'ok':'off'?>"><?= ['active'=>'● فعال','expired'=>'منقضی','disabled'=>'غیرفعال'][$u['status']]?></span>
<span><?=$esc($u['level'])?></span><span><?=implode(' · ',array_filter([$u['ftp']?'FTP':'',$u['email']?'ایمیل':'']))?:'—'?></span>
<button onclick="openUser(<?=$i?>)">مدیریت</button></div>
<?php endforeach ?></div><p id="count"></p>
<details><summary>ابزارهای پیشرفته</summary>
<form method=post><?=$token?><button name=action value=export_json>خروجی JSON</button></form>
<form method=post enctype="multipart/form-data" onsubmit="return confirm('فهرست فعلی جایگزین شود؟')"><?=$token?><input type=file name=json_file required><button name=action value=import_json>ورود JSON</button></form>
<form method=post onsubmit="return confirm('اطلاعات بازسازی شود؟')"><?=$token?><button name=action value=rebuild>بازسازی اطلاعات</button></form></details>
<dialog id="drawer"><form method=post id="editor"><?=$token?><input type=hidden name=index><input type=hidden name=action>
<header><h2 id="title"></h2><button type=button onclick="drawer.close()">بستن</button></header>
<label>شناسه تلگرام<input name=id required inputmode=numeric dir=ltr pattern="[0-9]+"></label>
<label>نام کاربری<input name=username dir=ltr maxlength=100></label>
<div class=pair><label>نقش<select name=role><option value=user>کاربر</option><option value=admin>مدیر</option><option value=owner>مالک</option><option value=system>سیستم</option></select></label>
<label>وضعیت<select name=status><option value=active>فعال</option><option value=disabled>غیرفعال</option><option value=expired>منقضی</option></select></label></div>
<fieldset id="permissions"><legend>دسترسی خدمات</legend><div class=pair><button type=button onclick="grant(false)">عادی</button><button type=button onclick="grant(true)">ارتقا به ویژه</button></div>
<div class=pair><label><input type=checkbox name=ftp> ارسال FTP</label><label><input type=checkbox name=email> ارسال ایمیل</label></div></fieldset>
<a id=targets>مقصدها و گزارش خطا</a>
<label>توضیحات<input name=description maxlength=200></label><label id=system>نوع سیستم<input name=system_type></label>
<footer><button class=primary>ذخیره تغییرات</button><button type=button id=del>حذف کاربر</button></footer></form></dialog>
<script>
const users=<?=json_encode($users,JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE)?>, el=id=>document.getElementById(id), f=el('editor').elements, rows=[...document.querySelectorAll('.member')], filters=['query','statusFilter','level'].map(el);
function grant(on){f.ftp.checked=f.email.checked=on}
function role(){el('permissions').hidden=f.role.value!=='user';el('system').hidden=f.role.value!=='system'}
f.role.onchange=role;
function openUser(i){
 const u=users[i]||{role:'user',status:'active'};
 el('editor').reset();f.index.value=i;f.action.value=i<0?'add':'edit';
 for(const key of ['id','username','role','status','description','system_type']) f[key].value=u[key]??'';
 f.id.readOnly=i>=0;f.id.setCustomValidity('');f.ftp.checked=!!u.ftp;f.email.checked=!!u.email;
 el('title').textContent=i<0?'افزودن کاربر':'مدیریت کاربر';
 el('targets').hidden=i<0||u.status!=='active'||u.role==='system';el('targets').href='Destinations.php?user='+u.id;
 el('del').hidden=i<0;role();el('drawer').showModal()
}
f.id.oninput=()=>f.id.setCustomValidity(users.some(u=>String(u.id)===f.id.value)?'شناسه تکراری است':'');
el('del').onclick=()=>{if(confirm('کاربر '+f.id.value+' حذف شود؟')){f.action.value='delete';el('editor').requestSubmit()}};
function filter(){
 const [q,s,l]=filters.map(e=>e.value.trim().toLowerCase());let n=0;
 users.forEach((u,i)=>{rows[i].hidden=!(String(u.username+' '+u.id).toLowerCase().includes(q)&&(!s||(s==='active')===(u.status==='active'))&&(!l||l===u.level));if(!rows[i].hidden)n++});
 el('count').textContent=n+' کاربر'
}
for(const [label,s,l] of [['کل کاربران','',''],['فعال','active',''],['ویژه','','ویژه'],['غیرفعال','off','']]){
 const b=document.createElement('button');b.textContent=label;const n=document.createElement('b');
 n.textContent=users.filter(u=>(!s||(s==='active')===(u.status==='active'))&&(!l||l===u.level)).length.toLocaleString('fa');b.append(n);
 b.onclick=()=>{filters[0].value='';filters[1].value=s;filters[2].value=l;filter()};el('stats').append(b)
}
filters.forEach(e=>e.oninput=filter);
document.addEventListener('submit',()=>sessionStorage.setItem('memberView',JSON.stringify([filters.map(e=>e.value),scrollY])));
const saved=JSON.parse(sessionStorage.getItem('memberView')||'null');if(saved){filters.forEach((e,i)=>e.value=saved[0][i]);sessionStorage.removeItem('memberView')}
filter();if(saved)requestAnimationFrame(()=>scrollTo(0,saved[1]));
</script></main></html>
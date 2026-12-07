<?php
// session_whoami.php
declare(strict_types=1);

/**
 * این اسکریپت:
 *  - فقط از طریق وب قابل اجراست (CLI مسدود است)
 *  - سشن را با تنظیمات امن راه‌اندازی می‌کند
 *  - تلاش می‌کند اطلاعات کاربر لاگین‌شده را از سشن استخراج کند (چند الگوی رایج)
 *  - اگر کاربر لاگین باشد، نام/آیدی/نقش را نشان می‌دهد؛ اگر نباشد 401 می‌دهد
 *  - اگر هدر Accept: application/json بدهید، خروجی JSON برمی‌گرداند
 */

// 1) جلوگیری از اجرای CLI
if (PHP_SAPI === 'cli') {
    http_response_code(403);
    exit("Forbidden: This script must be run via a web server.\n");
}

// 2) راه‌اندازی سشن با تنظیمات امن
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
       || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);

if (session_status() !== PHP_SESSION_ACTIVE) {
    // در صورت نیاز می‌توانید نام سشن را سفارشی کنید
    // session_name('MYAPPSESSID');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (($_SESSION['is_authenticated'] ?? false) !== true) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'unauthenticated'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3) تابع کمکی: استخراج کاربر از سشن
function extractUserFromSession(array $s): ?array {
    // اول: ساختارهای رایج به صورت آبجکت/آرایه
    $containers = ['user', 'auth', 'account', 'current_user', 'me'];
    foreach ($containers as $key) {
        if (!empty($s[$key]) && is_array($s[$key])) {
            $u = $s[$key];
            $id   = $u['id']       ?? $u['user_id'] ?? $u['uid']     ?? null;
            $name = $u['username'] ?? $u['name']    ?? $u['login']   ?? $u['email'] ?? null;
            $role = $u['role']     ?? $u['type']    ?? $u['scope']   ?? null;
            $at   = $u['login_at'] ?? $u['logged_in_at'] ?? $u['time'] ?? null;
            if ($id !== null || $name !== null) {
                return [
                    'id'       => $id,
                    'username' => $name,
                    'role'     => $role,
                    'login_at' => $at,
                    'source'   => $key,
                ];
            }
        }
    }

    // دوم: کلیدهای تخت در خود $_SESSION
    $id   = $s['user_id'] ?? $s['uid'] ?? null;
    $name = $s['username'] ?? $s['user_name'] ?? $s['email'] ?? null;
    $role = $s['role'] ?? null;
    $at   = $s['login_at'] ?? $s['logged_in_at'] ?? null;
    if ($id !== null || $name !== null) {
        return [
            'id'       => $id,
            'username' => $name,
            'role'     => $role,
            'login_at' => $at,
            'source'   => 'flat_session',
        ];
    }

    return null;
}

// 4) تشخیص JSON یا HTML
$wantsJson = false;
if (!empty($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
    $wantsJson = true;
}
if (isset($_GET['format']) && $_GET['format'] === 'json') {
    $wantsJson = true;
}

// 5) منطق اصلی
$user = extractUserFromSession($_SESSION);

// 6) خروجی
if ($user) {
    // موفق
    $payload = [
        'status'      => 'ok',
        'session_id'  => session_id(),
        'user'        => [
            'id'       => $user['id'],
            'username' => $user['username'],
            'role'     => $user['role'],
            'login_at' => $user['login_at'],
            'source'   => $user['source'],
        ],
    ];

    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    // HTML
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!doctype html>
    <html lang="fa" dir="rtl">
    <head>
        <meta charset="utf-8">
        <title>وضعیت سشن</title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <style>
            body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background:#0f172a; color:#e2e8f0; padding:24px; }
            .card { max-width:680px; margin:auto; background:#111827; border:1px solid #1f2937; border-radius:14px; padding:20px; }
            .ok { color:#34d399; }
            .muted { color:#94a3b8; font-size:14px; }
            .row { display:flex; gap:16px; flex-wrap:wrap; }
            .item { flex:1 1 220px; background:#0b1220; border:1px solid #1f2937; padding:12px; border-radius:10px; }
            code { background:#0b1220; padding:2px 6px; border-radius:6px; }
        </style>
      <link rel="stylesheet" href="ui.css?v=1.0.5">
</head>
    <body>
        <div class="card">
            <h2>🔐 سشن فعال</h2>
            <p class="ok">سشن با کاربر
                <strong><?= htmlspecialchars((string)($user['username'] ?? $user['id'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></strong>
                ساخته و فعال است.
            </p>

            <div class="row">
                <div class="item"><div class="muted">شناسه کاربر</div><div><?= htmlspecialchars((string)($user['id'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="item"><div class="muted">نام کاربری</div><div><?= htmlspecialchars((string)($user['username'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="item"><div class="muted">نقش</div><div><?= htmlspecialchars((string)($user['role'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="item"><div class="muted">منبع</div><div><?= htmlspecialchars((string)($user['source'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div></div>
            </div>

            <p class="muted" style="margin-top:16px;">Session ID: <code><?= htmlspecialchars(session_id(), ENT_QUOTES, 'UTF-8') ?></code></p>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// عدم وجود کاربر لاگین
http_response_code(401);
$payload = [
    'status'     => 'unauthenticated',
    'message'    => 'هیچ کاربری در سشن یافت نشد یا کاربر لاگین نکرده است.',
    'session_id' => session_id(),
];

if ($wantsJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

// HTML
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>عدم احراز هویت</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background:#0f172a; color:#e2e8f0; padding:24px; }
        .card { max-width:680px; margin:auto; background:#111827; border:1px solid #1f2937; border-radius:14px; padding:20px; }
        .warn { color:#fbbf24; }
        .muted { color:#94a3b8; font-size:14px; }
        code { background:#0b1220; padding:2px 6px; border-radius:6px; }
    </style>
  <link rel="stylesheet" href="ui.css?v=1.0.5">
</head>
<body>
    <div class="card">
        <h2>⚠️ کاربر لاگین نیست</h2>
        <p class="warn">هیچ کاربری در سشن فعال یافت نشد. لطفاً ابتدا لاگین کنید.</p>
        <p class="muted">Session ID: <code><?= htmlspecialchars(session_id(), ENT_QUOTES, 'UTF-8') ?></code></p>
    </div>
</body>
</html>
<?php

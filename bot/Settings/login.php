<?php
// bot/Settings/login.php
declare(strict_types=1);
ob_start();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == '443');
    session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}

/* ---------- Paths (relative) ---------- */
$settingsDir = __DIR__;                 // /bot/Settings
$rootDir     = dirname(__DIR__);        // /bot

$configFile  = $settingsDir . '/config.php';
$userDbFile  = $settingsDir . '/UserManager.php';
$otpDir      = $rootDir . '/tmp/otp';

require_once $rootDir . '/modules/Login/Logger.php';
require_once $rootDir . '/modules/Login/Security.php';

/* ---------- Load config ---------- */
$config = is_file($configFile) ? (require $configFile) : null;
if (!is_array($config)) exit("❌ config.php نامعتبر است.");

$logger = new Logger($config);

/* ---------- OTP dir forced (bot/tmp/otp) ---------- */
if (!is_dir($otpDir)) @mkdir($otpDir, 0750, true);
if (!is_dir($otpDir) || !is_writable($otpDir)) exit("❌ پوشه OTP قابل استفاده نیست: ../tmp/otp");

/* ---------- Read OTP settings ---------- */
$otpConf         = $config['otp'] ?? [];
$OTP_LENGTH      = (int)($otpConf['length'] ?? 6);
$OTP_TTL         = (int)($otpConf['ttl_otp'] ?? 60);
$RESEND_COOLDOWN = (int)($otpConf['resend_cooldown'] ?? 60);
$MAX_ATTEMPTS    = (int)($otpConf['max_attempts'] ?? 3);

/* ---------- Telegram key ---------- */
$telegramKey = trim((string)($config['telegram']['API_KEY'] ?? ''));
if ($telegramKey === '') exit("❌ telegram.API_KEY در config تنظیم نشده است.");

/* ---------- Security module ---------- */
try {
    $security = new Security($otpDir, $OTP_TTL, $MAX_ATTEMPTS, $logger);
} catch (Throwable $e) {
    $logger->error("Security init failed", ['msg' => $e->getMessage()]);
    exit("❌ خطا در بارگذاری ماژول امنیت.");
}

/* ---------- Helpers ---------- */
const ALLOWED_ROLES = ['owner','admin','user','system'];
const ALLOWED_STATUS = ['active','disabled','expired'];

function normalize_username(string $u): string {
    $u = trim($u);
    $u = ltrim($u, '@');
    return $u;
}

function loadUserManagerSafe(string $file): array {
    if (!is_file($file)) return ['users' => []];
    try {
        $data = include $file; // ParseError هم Throwable است
        if (!is_array($data)) return ['users' => []];
        if (!isset($data['users']) || !is_array($data['users'])) $data['users'] = [];
        return $data;
    } catch (Throwable $e) {
        // فایل خراب: بکاپ بگیر و خالی برگردان
        $bak = $file . '.broken_' . date('Ymd_His') . '.bak';
        @copy($file, $bak);
        return ['users' => []];
    }
}

function normalizeDb(array $db): array {
    $users = $db['users'] ?? [];
    if (!is_array($users)) $users = [];

    $out = [];
    foreach ($users as $u) {
        if (!is_array($u)) continue;

        $id = (int)($u['id'] ?? 0);
        if ($id <= 0) continue;

        $username = normalize_username((string)($u['username'] ?? ''));

        $role = strtolower(trim((string)($u['role'] ?? 'user')));
        if (!in_array($role, ALLOWED_ROLES, true)) {
            // سازگاری با Owner/Admin/System
            if (strcasecmp($role, 'Owner') === 0) $role = 'owner';
            elseif (strcasecmp($role, 'Admin') === 0) $role = 'admin';
            elseif (strcasecmp($role, 'System') === 0) $role = 'system';
            else $role = 'user';
        }

        $status = strtolower(trim((string)($u['status'] ?? 'active')));
        if (!in_array($status, ALLOWED_STATUS, true)) $status = 'active';

        $systemType = trim((string)($u['system_type'] ?? ''));
        $description = trim((string)($u['description'] ?? ''));

        $out[] = [
            'id'          => $id,
            'username'    => $username,
            'role'        => $role,
            'system_type' => $systemType,
            'status'      => $status,
            'description' => $description,
        ];
    }

    usort($out, fn($a, $b) => ($a['id'] <=> $b['id']));
    return ['users' => $out];
}

function findUserByUsername(array $users, string $username): ?array {
    $needle = strtolower(normalize_username($username));
    foreach ($users as $u) {
        $uName = strtolower((string)($u['username'] ?? ''));
        if ($uName === $needle) return $u;
    }
    return null;
}

function tg_send_message(string $apiKey, int $chatId, string $text): array {
    $url = "https://api.telegram.org/bot{$apiKey}/sendMessage";
    $payload = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        return ['ok' => false, 'kind' => 'network', 'description' => $error, 'errno' => $errno];
    }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode($resp, true);
    if (!is_array($j)) return ['ok' => false, 'kind' => 'response', 'description' => 'پاسخ تلگرام قابل خواندن نبود.', 'http_code' => $code];
    return [
        'ok' => ($code === 200 && !empty($j['ok'])),
        'kind' => 'telegram',
        'description' => (string)($j['description'] ?? ''),
        'error_code' => (int)($j['error_code'] ?? 0),
        'parameters' => is_array($j['parameters'] ?? null) ? $j['parameters'] : [],
    ];
}

/* ---------- CSRF ---------- */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
function csrf_ok(?string $t): bool {
    return is_string($t) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
}

/* ---------- Already logged in ---------- */
if (!empty($_SESSION['is_authenticated'])) {
    header('Location: Dashboard.php');
    exit;
}

/* ---------- State ---------- */
$pendingUser   = $_SESSION['pending_user'] ?? null;
$otpSentAt     = (int)($_SESSION['otp_sent_at'] ?? 0);
$remaining     = max(0, ($otpSentAt + $RESEND_COOLDOWN) - time());

/* ---------- Flash ---------- */
$flashErr = $_SESSION['flash_error'] ?? '';
$flashOk  = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

/* ---------- Handle POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok($_POST['csrf'] ?? null)) {
        $_SESSION['flash_error'] = "❌ خطای امنیتی (CSRF).";
        header("Location: ?t=" . time()); exit;
    }

    $setupPending=null;
    if (is_file($rootDir.'/tmp/setup-key.php') || is_file($rootDir.'/tmp/setup-pending.php')) {
        $setupLock=fopen($rootDir.'/tmp/setup.lock','c');
        if (!$setupLock || !flock($setupLock,LOCK_EX)) exit('دسترسی به قفل نصب ممکن نیست.');
        if (!is_file($rootDir.'/tmp/installed.lock')) {
            $setupPending=is_file($rootDir.'/tmp/setup-pending.php') ? require $rootDir.'/tmp/setup-pending.php' : [];
            if (empty($setupPending['nonce']) || (int)($setupPending['owner'] ?? 0) <= 0) exit('اطلاعات نصب اولیه ناقص است. از صفحهٔ نصب، اتصال تلگرام را دوباره بررسی کنید.');
        }
    }
    $step = (string)($_POST['step'] ?? '');

    // مرحله درخواست OTP
    if ($step === 'request') {
        $username = normalize_username((string)($_POST['username'] ?? ''));

        if ($username === '') {
            $_SESSION['flash_error'] = "❌ نام کاربری را وارد کنید.";
            header("Location: ?t=" . time()); exit;
        }
        if ($remaining > 0) {
            $_SESSION['flash_error'] = "⏱ لطفاً {$remaining} ثانیه صبر کنید و دوباره تلاش کنید.";
            header("Location: ?t=" . time()); exit;
        }

        if (!$security->allowOtpRequest('ip:' . Security::clientIp(), 10, 600)) {
            $_SESSION['flash_error'] = '⏱ درخواست ورود از این اتصال موقتاً محدود شده است؛ کمی بعد دوباره تلاش کنید.';
            header('Location: ?t=' . time()); exit;
        }

        $db = normalizeDb(loadUserManagerSafe($userDbFile));
        $user = findUserByUsername($db['users'], $username);

        if (!$user) {
            $_SESSION['flash_error'] = "⛔️ کاربر یافت نشد.";
            header("Location: ?t=" . time()); exit;
        }
        if (($user['status'] ?? '') !== 'active') {
            $_SESSION['flash_error'] = "⛔️ کاربر غیرفعال است.";
            header("Location: ?t=" . time()); exit;
        }

        $role = (string)($user['role'] ?? 'user');
        if (!in_array($role, ['owner','admin'], true)) {
            $_SESSION['flash_error'] = "⛔️ فقط owner/admin مجاز به ورود هستند.";
            header("Location: ?t=" . time()); exit;
        }

        $chatId = (int)($user['id'] ?? 0);
        if ($chatId <= 0) {
            $_SESSION['flash_error'] = '❌ شناسه کاربر معتبر نیست.';
            header('Location: ?t=' . time()); exit;
        }
        $rateIdentity = 'user:' . $chatId;
        if (!$security->allowOtpRequest($rateIdentity, 3, 300)) {
            $_SESSION['flash_error'] = '⏱ درخواست کد برای این حساب از حد مجاز گذشته است؛ چند دقیقه دیگر دوباره تلاش کنید.';
            header('Location: ?t=' . time()); exit;
        }
        try {
            $otp = $security->generateOtp($OTP_LENGTH);
            $otpKey='login_'.strtolower($username).'_'.$chatId.'_'.($setupPending['nonce']??'active');
            $security->storeOtp($otpKey, $otp);
        } catch (Throwable $e) {
            $logger->error("OTP create/store failed", ['msg' => $e->getMessage()]);
            $_SESSION['flash_error'] = "❌ خطا در ساخت OTP.";
            header("Location: ?t=" . time()); exit;
        }

        $text = "🔐 ورود امن\n\nکُد ورود شما:\n👉 <code>{$otp}</code>\n\n⏱ اعتبار: {$OTP_TTL} ثانیه\n⚠️ این کد را به هیچ‌کس ندهید.";
        $sendResult = tg_send_message($telegramKey, $chatId, $text);
        if (empty($sendResult['ok'])) {
            $description = strtolower((string)($sendResult['description'] ?? ''));
            if (($sendResult['error_code'] ?? 0) === 401) {
                $sendMessage = 'توکن ربات توسط تلگرام پذیرفته نشد. توکن را در تنظیمات بررسی کنید.';
            } elseif (str_contains($description, 'chat not found')) {
                $sendMessage = 'ربات را در تلگرام باز کنید و در گفت‌وگوی خصوصی /start بفرستید؛ سپس ارسال کد را دوباره بزنید. این مرحله به دریافت وب‌هوک وابسته نیست. اگر باز هم خطا ماند، شناسهٔ عددی مدیر را در تنظیمات نصب بررسی کنید.';
            } elseif (str_contains($description, 'bot was blocked') || str_contains($description, 'user is deactivated')) {
                $sendMessage = 'ارسال کد ممکن نیست؛ ربات را از حالت مسدود خارج کنید و دوباره تلاش کنید.';
            } elseif (($sendResult['error_code'] ?? 0) === 429) {
                $retryAfter = max(1, (int)($sendResult['parameters']['retry_after'] ?? 10));
                $sendMessage = "تلگرام موقتاً درخواست‌ها را محدود کرده است؛ {$retryAfter} ثانیه بعد دوباره تلاش کنید.";
            } elseif (($sendResult['kind'] ?? '') === 'network') {
                $sendMessage = 'هاست نتوانست به تلگرام وصل شود. اتصال خروجی HTTPS و cURL هاست را بررسی کنید.';
                $logger->error('OTP delivery network failure', ['errno' => $sendResult['errno'] ?? null, 'method' => 'sendMessage']);
            } else {
                $sendMessage = 'تلگرام کد را نپذیرفت. وضعیت ربات و شناسهٔ عددی مدیر را بررسی کنید.';
                $logger->error('OTP delivery rejected', ['error_code' => $sendResult['error_code'] ?? 0, 'description' => $sendResult['description'] ?? '']);
            }
            $_SESSION['flash_error'] = '❌ ' . $sendMessage;
            header("Location: ?t=" . time()); exit;
        }

        $_SESSION['pending_user'] = $username;
        $_SESSION['otp_sent_at']  = time();
        $_SESSION['flash_success'] = "✅ کُد برای شما ارسال شد.";
        header("Location: ?t=" . time()); exit;
    }

    // مرحله بررسی OTP
    if ($step === 'verify') {
        $pending = (string)($_SESSION['pending_user'] ?? '');
        $otp = trim((string)($_POST['otp'] ?? ''));

        if ($pending === '') {
            $_SESSION['flash_error'] = "❌ نشست منقضی شده است.";
            header("Location: ?t=" . time()); exit;
        }

        if ($otp === '') {
            $_SESSION['flash_error'] = "❌ کُد را وارد کنید.";
            header("Location: ?t=" . time()); exit;
        }

        $loggedInUser = findUserByUsername(normalizeDb(loadUserManagerSafe($userDbFile))['users'], $pending);
        if (!$loggedInUser || $loggedInUser['status']!=='active' || !in_array($loggedInUser['role'],['owner','admin'],true)) exit('دسترسی مدیر فعال نیست.');
        $id=(int)$loggedInUser['id'];
        $otpKey='login_'.strtolower($pending).'_'.$id.'_'.($setupPending['nonce']??'active');
        if ($security->verifyOtp($otpKey, $otp)) {
            if ($setupPending!==null) {
                if ($setupPending['owner']!==$id || file_put_contents($rootDir.'/tmp/installed.lock','installed',LOCK_EX)===false) exit('ثبت نهایی نصب انجام نشد.');
                foreach (['setup-key.php','setup-seen','setup-pending.php'] as $name) {
                    $setupPath = $rootDir.'/tmp/'.$name;
                    if (is_file($setupPath) && !@unlink($setupPath) && is_file($setupPath)) {
                        error_log('Setup cleanup failed: '.$name);
                    }
                }
            }
            session_regenerate_id(true);
            $_SESSION['is_authenticated'] = true;
            $_SESSION['auth_user'] = $pending;
            $_SESSION['username'] = $pending;
            $_SESSION['login_at'] = time();
            $loggedInUser = findUserByUsername(normalizeDb(loadUserManagerSafe($userDbFile))['users'], $pending);
            if ($loggedInUser) {
                $_SESSION['user_id'] = (int)($loggedInUser['id'] ?? 0);
                $_SESSION['role'] = (string)($loggedInUser['role'] ?? 'admin');
            }
            unset($_SESSION['pending_user'], $_SESSION['otp_sent_at']);
            header("Location: Dashboard.php?t=" . time());
            exit;
        }

        $_SESSION['flash_error'] = "❌ کُد اشتباه یا منقضی شده است.";
        header("Location: ?t=" . time()); exit;
    }
}

/* ---------- UI ---------- */
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <title>ورود</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    body{font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:#f3f4f6;margin:0;display:flex;align-items:center;justify-content:center;min-height:100vh}
    .card{background:#fff;border-radius:12px;padding:24px 20px;box-shadow:0 10px 25px rgba(15,23,42,0.12);max-width:420px;width:100%}
    h1{margin:0 0 6px;font-size:1.15rem;color:#111827}
    .sub{margin:0 0 16px;color:#6b7280;font-size:.9rem}
    .alert{padding:10px 12px;border-radius:8px;margin-bottom:12px;font-size:.9rem}
    .err{background:#fee2e2;color:#991b1b}
    .ok{background:#dcfce7;color:#166534}
    input,button{width:100%;padding:10px 12px;border-radius:10px;font-size:1rem}
    input{border:1px solid #e5e7eb;outline:none}
    button{border:none;background:#2563eb;color:#fff;cursor:pointer;margin-top:10px}
    button.secondary{background:#111827}
    button:disabled{opacity:.5;cursor:not-allowed}
    .hint{font-size:.8rem;color:#6b7280;margin-top:10px}
  </style>
  <link rel="stylesheet" href="ui.css?v=rc4">
</head>
<body>
  <div class="card">
    <?php if(is_file($rootDir.'/tmp/setup-pending.php') && !is_file($rootDir.'/tmp/installed.lock')): ?><p>برای دریافت کد، ربات باید قبلاً در گفت‌وگوی خصوصی با شما شروع شده باشد. اگر تلگرام پیام را نپذیرفت، /start بفرستید و دوباره تلاش کنید. ثبت وب‌هوک شرط ورود نیست و پس از ورود از بخش «مدیریت وب‌هوک» قابل بررسی و اصلاح است.</p><?php endif; ?>
    <h1>ورود امن</h1>
    <p class="sub">OTP از طریق تلگرام ارسال می‌شود.</p>

    <?php if ($flashErr !== ''): ?><div class="alert err"><?= htmlspecialchars($flashErr, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($flashOk  !== ''): ?><div class="alert ok"><?= htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <?php if (!$pendingUser): ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="step" value="request">
        <input name="username" placeholder="نام کاربری" autocomplete="username" required>
        <button type="submit">ارسال کد</button>
        <div class="hint">کد را از گفت‌وگوی خصوصی ربات دریافت کنید.</div>
      </form>
    <?php else: ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="step" value="verify">
        <input name="otp" placeholder="کُد OTP" inputmode="numeric" autocomplete="one-time-code" required>
        <button type="submit">تأیید</button>
      </form>

      <form method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="step" value="request">
        <input type="hidden" name="username" value="<?= htmlspecialchars((string)$pendingUser, ENT_QUOTES, 'UTF-8') ?>">
        <button class="secondary" <?= $remaining>0 ? 'disabled' : '' ?>>ارسال مجدد</button>
        <?php if ($remaining>0): ?><div class="hint">ارسال مجدد پس از <?= (int)$remaining ?> ثانیه</div><?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
</body>
</html>

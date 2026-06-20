<?php
// Settings/login.php
declare(strict_types=1);
ob_start();

/* ---------- Error Reporting ---------- */
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

/* ---------- Security Headers ---------- */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

/* ---------- Helpers ---------- */
function normalize_user_input(string $v): string {
    $v = trim($v);
    $v = str_replace(["\r", "\n", "\t"], ' ', $v);
    $v = preg_replace('/\s+/', ' ', $v);
    return $v;
}

/* ---------- Session ---------- */
session_start();
if (session_status() === PHP_SESSION_NONE) die("❌ Session inactive.");

/* ---------- Dependencies ---------- */
require_once __DIR__ . '/../modules/Login/Logger.php';
require_once __DIR__ . '/../modules/Login/Security.php';
require_once __DIR__ . '/../modules/Login/UserModule.php';

/* ---------- Load Config ---------- */
$config = include __DIR__ . '/config.php';
$logger = new Logger($config);
$otpConf = $config['otp'] ?? [];
$telegramKey = trim((string)($config['telegram']['API_KEY'] ?? ''));
$foldersConf = $config['folders'] ?? [];
$userDbPath = __DIR__ . '/UserManager.php';
if ($telegramKey === '') {
    $logger->error("Telegram API key missing");
    exit("❌ کلید API تلگرام در فایل config تنظیم نشده است.");
}

/* ---------- OTP Settings ---------- */
$OTP_LENGTH = (int)($otpConf['length'] ?? 6);
$OTP_TTL = (int)($otpConf['ttl_otp'] ?? 60);
$RESEND_COOLDOWN = (int)($otpConf['resend_cooldown'] ?? 60);
$MAX_ATTEMPTS = (int)($otpConf['max_attempts'] ?? 3);

/* ---------- Active Folder ---------- */
$activeFolder = null;
foreach ($foldersConf as $name => $enabled) {
    if ($enabled === true) {
        $activeFolder = dirname(__DIR__) . '/' . $name;
        if (!is_dir($activeFolder)) mkdir($activeFolder, 0750, true);
        break;
    }
}
if (!$activeFolder) exit("❌ پوشه فعال یافت نشد.");

/* ---------- Modules ---------- */
try {
    $security = new Security($activeFolder, $OTP_TTL, $MAX_ATTEMPTS, $logger);
    $userStore = new UserModule($logger, $userDbPath);
} catch (Throwable $e) {
    $logger->error("Module init failed", ['msg' => $e->getMessage()]);
    exit("❌ خطا در بارگذاری ماژول‌ها.");
}

/* ---------- CSRF ---------- */
const CSRF_TTL = 300;

function csrf_get(): string {
    if (empty($_SESSION['csrf_token']) || time() - ($_SESSION['csrf_time'] ?? 0) > CSRF_TTL) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_time'] = time();
    }
    return $_SESSION['csrf_token'];
}

function csrf_check(?string $token): bool {
    if (empty($_SESSION['csrf_token'])) return false;
    if (time() - ($_SESSION['csrf_time'] ?? 0) > CSRF_TTL) return false;

    return hash_equals($_SESSION['csrf_token'], (string)$token);
}

function csrf_regenerate(): void {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['csrf_time'] = time();
}

/* ---------- Telegram API Helper ---------- */
function tg_request(string $method, array $payload, string $apiKey): array {
    $url = "https://api.telegram.org/bot{$apiKey}/{$method}";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['ok' => false, 'error' => $err];
    }
    curl_close($ch);
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'invalid json'];
    }
    return $data;
}

/* ---------- Handle POST ---------- */
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $csrf = $_POST['csrf_token'] ?? null;
        if (!csrf_check($csrf)) {
            $_SESSION['flash_error'] = "❌ درخواست نامعتبر (CSRF)";
            header("Location: ?t=" . time());
            exit;
        }

        $ip = Security::clientIp();

        /* مرحله اول: دریافت نام کاربری */
        if (($_POST['step'] ?? '') === 'username') {
            $username = normalize_user_input($_POST['username'] ?? '');
            if ($username === '') {
                $_SESSION['flash_error'] = "❌ لطفاً نام کاربری را وارد کنید.";
                header("Location: ?t=" . time());
                exit;
            }

            $userRow = $userStore->canReceiveOtp($username);
            if (!$userRow) {
                $_SESSION['flash_error'] = "⛔️ کاربر یافت نشد یا مجاز نیست.";
                header("Location: ?t=" . time());
                exit;
            }

            $role = strtolower($userRow['role'] ?? '');
            if (!in_array($role, ['admin', 'owner'], true)) {
                $_SESSION['flash_error'] = "⛔️ سطح دسترسی شما مجاز نیست.";
                header("Location: ?t=" . time());
                exit;
            }

            $chatId = $userRow['id'] ?? null;
            if (!$chatId) {
                $_SESSION['flash_error'] = "❌ شناسه کاربر معتبر نیست.";
                header("Location: ?t=" . time());
                exit;
            }

            $otp = $security->generateOtp($OTP_LENGTH);
            $security->storeOtp('login_' . $username, $otp);

            $payload = [
                'chat_id' => $chatId,
                'text' => "🔐 ورود امن با OTP\n\nکُد ورود شما:\n👉 {$otp}\n\n⏱ اعتبار کُد: {$OTP_TTL} ثانیه\n\n⚠️ این کُد را در اختیار هیچ‌کس قرار ندهید.",
                'parse_mode' => 'HTML'
            ];

            $r = tg_request('sendMessage', $payload, $telegramKey);
            if (!($r['ok'] ?? false)) {
                $_SESSION['flash_error'] = "❌ ارسال کُد شکست خورد.";
            } else {
                $_SESSION['pending_user'] = $username;
                $_SESSION['otp_sent_at'] = time();
                $_SESSION['flash_success'] = "✅ کُد ورود برای شما در تلگرام ارسال شد.";
            }
            header("Location: ?t=" . time());
            exit;
        }

        /* مرحله دوم: دریافت و بررسی OTP */
        if (($_POST['step'] ?? '') === 'otp') {
            $pending = $_SESSION['pending_user'] ?? null;
            $otp     = normalize_user_input($_POST['otp'] ?? '');
            if (!$pending) {
                $_SESSION['flash_error'] = "❌ نشست منقضی شده است.";
            } elseif ($otp === '') {
                $_SESSION['flash_error'] = "❌ لطفاً کُد را وارد کنید.";
            } elseif ($security->verifyOtp('login_' . $pending, $otp)) {
                $_SESSION['is_authenticated'] = true;
                $_SESSION['auth_user']        = $pending;
                csrf_regenerate(); // 🔁 بازسازی توکن فقط پس از ورود موفق
                header("Location: Dashboard.php?t=" . time());
                exit;
            } else {
                $_SESSION['flash_error'] = "❌ کُد اشتباه یا منقضی شده است.";
            }
            header("Location: ?t=" . time());
            exit;
        }

    }
} catch (Throwable $e) {
    $logger->error('login_fatal', ['msg' => $e->getMessage()]);
    $_SESSION['flash_error'] = "❌ خطای غیرمنتظره رخ داد.";
    header("Location: ?t=" . time());
    exit;
}

/* ---------- Flash Messages ---------- */
$flashError   = $_SESSION['flash_error']   ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

/* ---------- State ---------- */
$pendingUser   = $_SESSION['pending_user']  ?? null;
$otpSentAt     = (int)($_SESSION['otp_sent_at'] ?? 0);
$canResendFrom = $otpSentAt + $RESEND_COOLDOWN;
$now           = time();
$remaining     = max(0, $canResendFrom - $now);

/* ---------- HTML ---------- */
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <title>ورود امن مدیریت ربات</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    body{
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      background:#f3f4f6;
      margin:0;
      padding:0;
      display:flex;
      align-items:center;
      justify-content:center;
      min-height:100vh;
    }
    .card{
      background:#fff;
      border-radius:12px;
      padding:24px 20px;
      box-shadow:0 10px 25px rgba(15,23,42,0.12);
      max-width:420px;
      width:100%;
    }
    h1{
      margin:0 0 4px;
      font-size:1.2rem;
      color:#111827;
    }
    p.sub{
      margin:0 0 16px;
      font-size:.85rem;
      color:#6b7280;
    }
    .alert{
      padding:10px 12px;
      border-radius:8px;
      margin-bottom:12px;
      font-size:.85rem;
    }
    .alert.error{
      background:#fef2f2;
      color:#b91c1c;
      border:1px solid #fecaca;
    }
    .alert.success{
      background:#ecfdf3;
      color:#166534;
      border:1px solid #bbf7d0;
    }
    label{
      font-size:.85rem;
      color:#374151;
      display:block;
      margin-bottom:4px;
    }
    input[type="text"]{
      width:100%;
      padding:8px 10px;
      border-radius:8px;
      border:1px solid #d1d5db;
      font-size:.9rem;
      box-sizing:border-box;
    }
    input[type="text"]:focus{
      outline:none;
      border-color:#2563eb;
      box-shadow:0 0 0 1px rgba(37,99,235,0.2);
    }
    button{
      margin-top:12px;
      width:100%;
      border:none;
      border-radius:8px;
      padding:9px 12px;
      font-size:.9rem;
      cursor:pointer;
      display:inline-flex;
      align-items:center;
      justify-content:center;
      gap:6px;
    }
    button.primary{
      background:#2563eb;
      color:#fff;
    }
    button.primary:disabled{
      opacity:.6;
      cursor:default;
    }
    button.secondary{
      background:#e5e7eb;
      color:#111827;
    }
    .meta{
      margin-top:10px;
      font-size:.8rem;
      color:#6b7280;
      display:flex;
      justify-content:space-between;
      align-items:center;
    }
    .meta .ip{
      direction:ltr;
      font-family:monospace;
      font-size:.78rem;
    }
    .countdown{
      font-size:.78rem;
      color:#f97316;
    }
  </style>
</head>
<body>
<div class="card">
  <h1>ورود امن مدیریت ربات</h1>
  <p class="sub">برای ورود، نام کاربری پنل را وارد کنید تا کُد ورود از طریق تلگرام برای شما ارسال شود.</p>

  <?php if ($flashError): ?>
    <div class="alert error"><?= htmlspecialchars($flashError, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if ($flashSuccess): ?>
    <div class="alert success"><?= htmlspecialchars($flashSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if (!$pendingUser): ?>
    <!-- مرحله ۱: فرم نام کاربری -->
    <form method="post" action="">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_get(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="step" value="username">
      <label for="username">نام کاربری</label>
      <input type="text" id="username" name="username" autocomplete="off" required>
      <button type="submit" class="primary">
        <span>ارسال کُد ورود</span>
      </button>
    </form>
  <?php else: ?>
    <!-- مرحله ۲: فرم کُد OTP -->
    <form method="post" action="">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_get(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="step" value="otp">
      <label for="otp">کُد ارسال‌شده برای «<?= htmlspecialchars($pendingUser, ENT_QUOTES, 'UTF-8') ?>»</label>
      <input type="text" id="otp" name="otp" autocomplete="one-time-code" inputmode="numeric" required>
      <button type="submit" class="primary">
        <span>تأیید و ورود</span>
      </button>
    </form>

    <form method="post" action="" style="margin-top:8px;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_get(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="step" value="username">
      <input type="hidden" name="username" value="<?= htmlspecialchars($pendingUser, ENT_QUOTES, 'UTF-8') ?>">
      <button type="submit" class="secondary" id="resendBtn">
        🔄 ارسال مجدد کُد
      </button>
    </form>
  <?php endif; ?>

  <div class="meta">
    <span class="countdown" id="countdown"></span>
    <span class="ip">IP: <?= htmlspecialchars(Security::clientIp(), ENT_QUOTES, 'UTF-8') ?></span>
  </div>
</div>
<script>
(function(){
  var remaining = <?= (int)$remaining ?>;
  var countdownEl = document.getElementById('countdown');
  var resendBtn = document.getElementById('resendBtn');

  if (remaining > 0 && countdownEl) {
    (function tick(){
      if(remaining>0){
        countdownEl.textContent="⏱ ارسال مجدد پس از "+remaining+" ثانیه";
        if(resendBtn) resendBtn.disabled=true;
        remaining--;
        setTimeout(tick,1000);
      }else{
        countdownEl.textContent="";
        if(resendBtn) resendBtn.disabled=false;
      }
    })();
  }
})();
</script>
</body>
</html>
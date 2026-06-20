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
    $v = preg_replace('/\s+/', ' ', $v) ?? $v;
    return $v;
}

/* ---------- Session ---------- */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ---------- Paths ---------- */
$baseDir    = dirname(__DIR__);
$configPath = $baseDir . '/Settings/config.php';
$userDbPath = $baseDir . '/Settings/users.json';
$logDir     = $baseDir . '/Settings/logs';

if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}

/* ---------- Load Config ---------- */
if (!file_exists($configPath)) {
    exit("❌ فایل تنظیمات پیدا نشد: {$configPath}");
}
$config = require $configPath;
if (!is_array($config)) {
    exit("❌ تنظیمات نامعتبر است.");
}

/* ---------- Logger (Simple) ---------- */
class SimpleLogger {
    private string $file;
    public function __construct(string $file) {
        $this->file = $file;
    }
    public function log(string $level, string $message, array $context = []): void {
        $ts = date('Y-m-d H:i:s');
        $ctx = $context ? json_encode($context, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : '';
        file_put_contents($this->file, "[$ts] [$level] $message $ctx\n", FILE_APPEND);
    }
    public function info(string $m, array $c = []): void { $this->log('INFO', $m, $c); }
    public function error(string $m, array $c = []): void { $this->log('ERROR', $m, $c); }
}
$logger = new SimpleLogger($logDir . '/login.log');

/* ---------- OTP Settings ---------- */
$otpConf         = $config['otp'] ?? [];
$OTP_LENGTH      = (int)($otpConf['length'] ?? 6);
$OTP_TTL         = (int)($otpConf['ttl_otp'] ?? 60);
$RESEND_COOLDOWN = (int)($otpConf['resend_cooldown'] ?? 60);
$MAX_ATTEMPTS    = (int)($otpConf['max_attempts'] ?? 3);

/* ---------- Active Folder ---------- */
$folders = $config['folders'] ?? [];
$activeFolder = null;
foreach ($folders as $fo) {
    if (!empty($fo['active'])) {
        $activeFolder = $fo['path'] ?? null;
        break;
    }
}
if (!$activeFolder) exit("❌ پوشه فعال برای ذخیره OTP تنظیم نشده است.");

/* ---------- Includes (Security, UserModule) ---------- */
$securityFile = $baseDir . '/modules/Security.php';
$userFile     = $baseDir . '/modules/UserModule.php';
if (!file_exists($securityFile) || !file_exists($userFile)) {
    exit("❌ ماژول‌های Security یا UserModule یافت نشدند.");
}
require_once $securityFile;
require_once $userFile;

try {
    $security  = new Security($activeFolder, $OTP_TTL, $MAX_ATTEMPTS, $logger);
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
        $_SESSION['csrf_time']  = time();
    }
    return $_SESSION['csrf_token'];
}
function csrf_check(string $token): bool {
    if (empty($_SESSION['csrf_token']) || hash_equals($_SESSION['csrf_token'], $token) === false) {
        return false;
    }
    if (time() - ($_SESSION['csrf_time'] ?? 0) > CSRF_TTL) {
        return false;
    }
    return true;
}

/* ---------- Login Status ---------- */
if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: index.php');
    exit;
}

/* ---------- Process Form ---------- */
$now = time();
$flashError   = $_SESSION['flash_error']   ?? null;
$flashSuccess = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

$pendingUser = $_SESSION['pending_user'] ?? null;
$otpSentAt   = (int)($_SESSION['otp_sent_at'] ?? 0);

/* cooldown برای ارسال مجدد */
$canResendFrom = $otpSentAt + $RESEND_COOLDOWN;
$remaining     = max(0, $canResendFrom - $now);

/* ---------- Handle POST ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $step      = $_POST['step'] ?? '';
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (!csrf_check($csrfToken)) {
        $_SESSION['flash_error'] = "⛔️ نشست احراز هویت منقضی شده است. لطفاً دوباره تلاش کنید.";
        header('Location: ?t=' . time());
        exit;
    }

    if ($step === 'username') {
        $username = normalize_user_input($_POST['username'] ?? '');
        if ($username === '') {
            $_SESSION['flash_error'] = "❌ لطفاً نام کاربری را وارد کنید.";
            header("Location: ?t=" . time());
            exit;
        }

        try {
            $userRow = $userStore->findByUsername($username);
        } catch (Throwable $e) {
            $logger->error("User lookup error", ['msg' => $e->getMessage()]);
            $_SESSION['flash_error'] = "❌ خطا در بررسی نام کاربری.";
            header("Location: ?t=" . time());
            exit;
        }

        if (!$userRow) {
            $_SESSION['flash_error'] = "❌ نام کاربری یافت نشد.";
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

        if ($remaining > 0) {
            $_SESSION['flash_error'] = "⏱ لطفاً کمی صبر کنید و سپس دوباره تلاش کنید.";
            header("Location: ?t=" . time());
            exit;
        }

        try {
            $otp = $security->generateOtp($OTP_LENGTH);
            $security->storeOtp('login_' . $username, $otp);
        } catch (Throwable $e) {
            $logger->error("OTP generate/store failed", ['msg' => $e->getMessage()]);
            $_SESSION['flash_error'] = "❌ خطا در ایجاد کُد ورود.";
            header("Location: ?t=" . time());
            exit;
        }

        try {
            $botToken = $config['bot']['token'] ?? '';
            $apiUrl = "https://api.telegram.org/bot{$botToken}/sendMessage";
            $msgText = "🔐 ورود امن با OTP\n\n"
                . "کُد ورود شما:\n"
                . "👉 <code>{$otp}</code>\n\n"
                . "⏰ اعتبار: {$OTP_TTL} ثانیه\n\n"
                . "⚠️ این کُد را در اختیار هیچ‌کس قرار ندهید.";

            $payload = [
                'chat_id'    => $chatId,
                'text'       => $msgText,
                'parse_mode' => 'HTML',
            ];
            $ch = curl_init($apiUrl);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            $resp = curl_exec($ch);
            if ($resp === false) {
                $logger->error("Telegram sendMessage error", ['err' => curl_error($ch)]);
                $_SESSION['flash_error'] = "❌ خطا در ارسال کُد ورود.";
                header("Location: ?t=" . time());
                curl_close($ch);
                exit;
            }
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode !== 200) {
                $logger->error("Telegram API non-200", ['code' => $httpCode, 'resp' => $resp]);
                $_SESSION['flash_error'] = "❌ سرور پیام‌رسان در دسترس نیست.";
                header("Location: ?t=" . time());
                exit;
            }
        } catch (Throwable $e) {
            $logger->error("Telegram API exception", ['msg' => $e->getMessage()]);
            $_SESSION['flash_error'] = "❌ خطا در ارتباط با سرور پیام‌رسان.";
            header("Location: ?t=" . time());
            exit;
        }

        $_SESSION['pending_user'] = $username;
        $_SESSION['otp_sent_at']  = time();
        $_SESSION['flash_success'] = "✅ کُد ورود برای شما ارسال شد.";
        header("Location: ?t=" . time());
        exit;
    }

    if ($step === 'otp') {
        $pending = $_SESSION['pending_user'] ?? null;
        if (!$pending) {
            $_SESSION['flash_error'] = "⛔️ نشست ورود معتبر نیست. دوباره تلاش کنید.";
            header("Location: ?t=" . time());
            exit;
        }

        $otp = normalize_user_input($_POST['otp'] ?? '');
        if ($otp === '') {
            $_SESSION['flash_error'] = "❌ لطفاً کُد ورود را وارد کنید.";
            header("Location: ?t=" . time());
            exit;
        }

        try {
            if ($security->verifyOtp('login_' . $pending, $otp)) {
                $_SESSION['admin_logged_in'] = true;
                unset($_SESSION['pending_user'], $_SESSION['otp_sent_at']);
                $_SESSION['flash_success'] = "✅ ورود با موفقیت انجام شد.";
                header("Location: index.php");
                exit;
            } else {
                $_SESSION['flash_error'] = "❌ کُد ورود نادرست یا منقضی است.";
                header("Location: ?t=" . time());
                exit;
            }
        } catch (Throwable $e) {
            $logger->error("OTP verify error", ['msg' => $e->getMessage()]);
            $_SESSION['flash_error'] = "❌ خطا در بررسی کُد ورود.";
            header("Location: ?t=" . time());
            exit;
        }
    }
}

/* ---------- Prepare View Vars ---------- */
$flashError   = $_SESSION['flash_error']   ?? $flashError;
$flashSuccess = $_SESSION['flash_success'] ?? $flashSuccess;
$pendingUser  = $_SESSION['pending_user']  ?? $pendingUser;
$otpSentAt    = (int)($_SESSION['otp_sent_at'] ?? $otpSentAt);
$now          = time();
$canResendFrom = $otpSentAt + $RESEND_COOLDOWN;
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
    * {
      box-sizing: border-box;
    }
    body {
      margin: 0;
      padding: 0;
      font-family: "IRANYekan", -apple-system, BlinkMacSystemFont,
                   "SF Pro Display", "Segoe UI", sans-serif;
      background: linear-gradient(135deg, #e8ecf3, #ffffff);
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .card {
      width: min(380px, 94vw);
      padding: 26px 22px 22px;
      border-radius: 24px;
      background: rgba(255,255,255,0.35);
      backdrop-filter: blur(18px);
      box-shadow: 0 8px 20px rgba(0,0,0,0.08);
    }
    h1 {
      margin: 0 0 6px;
      font-size: 20px;
      color: #111827;
      text-align: center;
    }
    .sub {
      margin: 0 0 18px;
      font-size: 13px;
      color: #4b5563;
      text-align: center;
      line-height: 1.7;
    }
    form {
      margin: 0;
    }
    label {
      display: block;
      margin-bottom: 6px;
      font-size: 13px;
      color: #374151;
    }
    .input-text {
      width: 100%;
      padding: 10px 12px;
      border-radius: 14px;
      border: none;
      outline: none;
      font-size: 14px;
      background: rgba(255,255,255,0.8);
      box-shadow: inset 0 0 6px rgba(0,0,0,0.06);
      transition: 0.18s ease;
    }
    .input-text:focus {
      background: rgba(255,255,255,0.95);
      box-shadow: inset 0 0 6px rgba(0,0,0,0.18);
    }
    .pin-wrapper {
      display: flex;
      justify-content: center;
      gap: 10px;
      width: 100%;
      margin-bottom: 14px;
    }
    .pin-box {
      width: calc((100% - ((var(--pin-length) - 1) * 10px)) / var(--pin-length));
      height: 48px;
      border-radius: 14px;
      border: none;
      outline: none;
      font-size: 22px;
      text-align: center;
      background: rgba(255,255,255,0.8);
      box-shadow: inset 0 0 6px rgba(0,0,0,0.08);
      transition: 0.18s ease;
    }
    .pin-box:focus {
      background: rgba(255,255,255,0.98);
      box-shadow: inset 0 0 6px rgba(0,0,0,0.2);
    }
    .primary {
      width: 100%;
      margin-top: 10px;
      border: none;
      border-radius: 16px;
      padding: 10px 0;
      font-size: 14px;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      background: linear-gradient(135deg, #2f80ed, #56ccf2);
      color: #fff;
      box-shadow: 0 6px 14px rgba(47,128,237,0.35);
      transition: 0.15s ease;
    }
    .primary:active {
      transform: translateY(1px);
      box-shadow: 0 3px 10px rgba(47,128,237,0.35);
    }
    .secondary {
      width: 100%;
      margin-top: 8px;
      border-radius: 16px;
      padding: 9px 0;
      font-size: 13px;
      cursor: pointer;
      border: 1px solid rgba(148,163,184,0.7);
      background: rgba(255,255,255,0.7);
      color: #111827;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      transition: 0.15s ease;
    }
    .secondary:disabled {
      opacity: 0.6;
      cursor: default;
    }
    .alert {
      padding: 8px 10px;
      border-radius: 14px;
      margin-bottom: 10px;
      font-size: 12px;
      line-height: 1.6;
    }
    .alert.error {
      background: rgba(248,113,113,0.1);
      color: #b91c1c;
      border: 1px solid rgba(248,113,113,0.6);
    }
    .alert.success {
      background: rgba(34,197,94,0.08);
      color: #166534;
      border: 1px solid rgba(34,197,94,0.55);
    }
    .meta {
      margin-top: 14px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 11px;
      color: #6b7280;
    }
    .countdown {
      color: #f97316;
    }
    .ip {
      direction: ltr;
      font-family: "SF Mono", ui-monospace, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
      font-size: 11px;
    }
  </style>
</head>
<body>
<div class="card" style="--pin-length: <?= (int)$OTP_LENGTH ?>;">
  <h1>ورود امن مدیریت ربات</h1>

  <?php if (!$pendingUser): ?>
    <p class="sub">
      برای ورود، نام کاربری پنل را وارد کنید تا کُد ورود یک‌بارمصرف از طریق تلگرام برای شما ارسال شود.
    </p>
  <?php else: ?>
    <p class="sub">
      کُد ورود <?= (int)$OTP_LENGTH ?> رقمی ارسال‌شده برای
      «<?= htmlspecialchars($pendingUser, ENT_QUOTES, 'UTF-8') ?>»
      را وارد کنید.
    </p>
  <?php endif; ?>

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
      <input type="text" id="username" name="username" class="input-text" autocomplete="off" required>
      <button type="submit" class="primary">
        <span>ارسال کُد ورود</span>
      </button>
    </form>
  <?php else: ?>
    <!-- مرحله ۲: فرم کُد OTP با باکس‌های iOS-style -->
    <form method="post" action="" id="otpForm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_get(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="step" value="otp">
      <input type="hidden" name="otp" id="otpHidden">
      <label for="otpBox-0">کُد ورود <?= (int)$OTP_LENGTH ?> رقمی</label>

      <div class="pin-wrapper">
        <?php for ($i = 0; $i < $OTP_LENGTH; $i++): ?>
          <input
            type="password"
            id="otpBox-<?= $i ?>"
            class="pin-box"
            inputmode="numeric"
            pattern="[0-9]*"
            maxlength="1"
            autocomplete="one-time-code"
            data-index="<?= $i ?>"
          >
        <?php endfor; ?>
      </div>

      <button type="submit" class="primary">
        <span>تأیید و ورود</span>
      </button>
    </form>

    <!-- فرم ارسال مجدد کُد -->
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
  // شمارش معکوس برای ارسال مجدد
  var remaining   = <?= (int)$remaining ?>;
  var countdownEl = document.getElementById('countdown');
  var resendBtn   = document.getElementById('resendBtn');

  if (remaining > 0 && countdownEl) {
    (function tick(){
      if (remaining > 0) {
        countdownEl.textContent = "⏱ ارسال مجدد پس از " + remaining + " ثانیه";
        if (resendBtn) resendBtn.disabled = true;
        remaining--;
        setTimeout(tick, 1000);
      } else {
        countdownEl.textContent = "";
        if (resendBtn) resendBtn.disabled = false;
      }
    })();
  }

  // رفتار باکس‌های OTP فقط در مرحله دوم
  var otpForm = document.getElementById('otpForm');
  if (otpForm) {
    var boxes       = Array.prototype.slice.call(document.querySelectorAll('.pin-box'));
    var hiddenInput = document.getElementById('otpHidden');
    var pinLength   = boxes.length;

    if (boxes.length > 0) {
      boxes[0].focus();
    }

    function updateHidden() {
      var value = boxes.map(function(box){ return box.value; }).join('');
      hiddenInput.value = value;
      return value;
    }

    boxes.forEach(function(box, index){
      box.addEventListener('input', function(e){
        var v = box.value.replace(/\D/g, '').slice(0,1);
        box.value = v;

        if (v !== '' && index < pinLength - 1) {
          boxes[index + 1].focus();
        }

        var full = updateHidden();
        if (full.length === pinLength) {
          otpForm.submit();
        }
      });

      box.addEventListener('keydown', function(e){
        if (e.key === 'Backspace' && box.value === '' && index > 0) {
          boxes[index - 1].focus();
        }
      });
    });

    otpForm.addEventListener('submit', function(e){
      updateHidden();
    });
  }
})();
</script>
</body>
</html>
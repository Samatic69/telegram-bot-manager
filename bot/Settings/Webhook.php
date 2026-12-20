<?php
declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');
session_start();

if (($_SESSION['is_authenticated'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (!in_array(strtolower((string)($_SESSION['role'] ?? '')), ['owner', 'admin'], true)) {
    http_response_code(403);
    exit('دسترسی به مدیریت وب‌هوک فقط برای مدیران مجاز است.');
}

$root = dirname(__DIR__);
$configPath = __DIR__ . '/config.php';
$config = is_file($configPath) ? require $configPath : [];
$token = (string)($config['telegram']['API_KEY'] ?? '');
$secret = (string)($config['telegram']['webhook_secret'] ?? '');
$target = trim((string)($config['telegram']['webhook_url'] ?? ''));

if ($target === '') {
    $webBase = rtrim((string)($config['tmp']['web_base'] ?? ''), '/');
    if ($webBase !== '' && str_ends_with($webBase, '/tmp')) {
        $target = substr($webBase, 0, -4) . '/bot.php';
    }
}
if ($target === '') {
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $appPath = dirname(dirname($script));
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/D', $host) && $appPath !== '.') {
        $target = 'https://' . $host . rtrim($appPath, '/') . '/bot.php';
    }
}

function webhookTelegramCall(string $token, string $method, array $params = []): array
{
    if (!extension_loaded('curl')) return ['ok' => false, 'error' => 'افزونهٔ cURL روی هاست فعال نیست.'];
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 18,
    ]);
    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'error' => 'ارتباط خروجی هاست با تلگرام برقرار نشد: ' . $curlError];
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) return ['ok' => false, 'error' => 'پاسخ تلگرام قابل خواندن نبود (HTTP ' . $httpCode . ').'];
    if (empty($data['ok'])) return ['ok' => false, 'error' => (string)($data['description'] ?? 'تلگرام درخواست را نپذیرفت.'), 'error_code' => (int)($data['error_code'] ?? 0)];
    return ['ok' => true, 'result' => (array)($data['result'] ?? [])];
}

if (empty($_SESSION['webhook_csrf'])) $_SESSION['webhook_csrf'] = bin2hex(random_bytes(24));
$csrf = (string)$_SESSION['webhook_csrf'];
$error = '';
$notice = '';
$info = null;
$action = 'check';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'check');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $error = 'نشست امنیتی منقضی شده است. صفحه را تازه کنید.';
    } elseif (!in_array($action, ['check', 'set'], true)) {
        $error = 'درخواست نامعتبر است.';
    } elseif ($token === '' || str_contains($token, 'REPLACE_WITH')) {
        $error = 'توکن ربات در تنظیمات ثبت نشده است.';
    } elseif (!filter_var($target, FILTER_VALIDATE_URL) || parse_url($target, PHP_URL_SCHEME) !== 'https') {
        $error = 'نشانی وب‌هوک این نصب مشخص نیست. از پشتیبانی بخواهید نصب را بررسی کند.';
    } elseif ($action === 'set') {
        if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secret)) {
            $error = 'secret وب‌هوک معتبر نیست. نصب یا تنظیمات تلگرام را بررسی کنید.';
        } else {
            $set = webhookTelegramCall($token, 'setWebhook', [
                'url' => $target,
                'secret_token' => $secret,
                'allowed_updates' => '["message","callback_query"]',
            ]);
            if (empty($set['ok'])) {
                $error = 'ثبت وب‌هوک ناموفق بود: ' . (string)($set['error'] ?? 'خطای نامشخص');
            } else {
                $notice = 'درخواست ثبت وب‌هوک موفق بود. وضعیت نهایی را از تلگرام دوباره دریافت کنید.';
            }
        }
    }

    if ($error === '') {
        $check = webhookTelegramCall($token, 'getWebhookInfo');
        if (empty($check['ok'])) {
            $error = 'خواندن وضعیت وب‌هوک ناموفق بود: ' . (string)($check['error'] ?? 'خطای نامشخص');
        } else {
            $info = $check['result'];
        }
    }
} else {
    if ($token !== '' && !str_contains($token, 'REPLACE_WITH')) {
        $check = webhookTelegramCall($token, 'getWebhookInfo');
        if (!empty($check['ok'])) $info = $check['result'];
        else $error = (string)($check['error'] ?? 'خواندن وضعیت وب‌هوک ناموفق بود.');
    } else {
        $error = 'توکن ربات در تنظیمات ثبت نشده است.';
    }
}

$actualUrl = (string)($info['url'] ?? '');
$urlMatches = $actualUrl !== '' && hash_equals($target, $actualUrl);
$lastError = (string)($info['last_error_message'] ?? '');
$pendingCount = (int)($info['pending_update_count'] ?? 0);
$lastErrorDate = (int)($info['last_error_date'] ?? 0);
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>سلامت اتصال تلگرام</title>
  <style>
    *{box-sizing:border-box}body{margin:0;background:#f3f6fb;color:#172033;font:15px/1.9 Tahoma,Arial,sans-serif;padding:24px}
    main{max-width:760px;margin:0 auto}.card{background:#fff;border:1px solid #e5eaf2;border-radius:18px;padding:24px;margin:16px 0;box-shadow:0 10px 28px rgba(20,35,60,.06)}
    h1{font-size:1.55rem;margin:0 0 6px}.muted{color:#65718a;margin:0}.row{display:flex;justify-content:space-between;gap:14px;padding:12px 0;border-bottom:1px solid #edf0f5;align-items:flex-start}.row:last-child{border:0}.label{color:#65718a}.value{font-weight:600;text-align:left;overflow-wrap:anywhere;direction:ltr;max-width:68%}
    .pill{display:inline-block;border-radius:99px;padding:2px 12px;font-size:.88rem}.good{color:#087443;background:#e8f7ef}.bad{color:#ad2525;background:#fff0f0}.warn{color:#8a5a00;background:#fff7df}
    .alert{padding:13px 15px;border-radius:12px;margin:14px 0}.alert.error{color:#922626;background:#fff0f0}.alert.ok{color:#08633b;background:#e8f7ef}
    .actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}button,a.button{border:0;border-radius:11px;padding:11px 17px;font:inherit;text-decoration:none;cursor:pointer;background:#2459d3;color:#fff}.secondary{background:#e8eefb!important;color:#173b8c!important}
    code{direction:ltr;unicode-bidi:embed;overflow-wrap:anywhere}.hint{font-size:.9rem;color:#59657a}.footer{margin-top:18px}
    @media(max-width:560px){body{padding:12px}.card{padding:18px}.row{display:block}.value{max-width:100%;text-align:right;direction:ltr;margin-top:4px}h1{font-size:1.3rem}}
  </style>
  <link rel="stylesheet" href="ui.css?v=rc5">
</head>
<body><main class="tm-settings">
  <section class="card">
  <?php $in=json_decode((string)@file_get_contents($root.'/tmp/inbound-status.json'),true)?:[];
  $desc=['start_reply'=>'درخواست شروع رسید و پاسخ آماده شد','file_handled'=>'پردازش اولیه فایل پایان یافت','link_handled'=>'پردازش پیام متنی پایان یافت','panel_handled'=>'درخواست پنل پردازش شد','setup_pending'=>'نصب کامل نشده است','services'=>'آماده‌سازی صف و سرویس‌ها','dispatch_handled'=>'پردازش دکمه پایان یافت'];
  $code=$in['stage']??'';
  ?>
  <div class="row"><span class="label">آخرین درخواست معتبر</span><span class="value"><?=htmlspecialchars($code?($desc[$code]??$code).' · '.date('Y-m-d H:i:s',(int)$in['time']).' '.($in['location']??''):'هنوز در این نسخه ثبت نشده است',ENT_QUOTES,'UTF-8')?></span></div>
  <?php if(is_file($root.'/tmp/upgrade-active')): ?><p>ارتقا در جریان است. وضعیت را در بخش به‌روزرسانی بررسی کنید.</p><?php endif ?>
    <h1>سلامت اتصال تلگرام</h1>
    <p class="muted">وضعیت وب‌هوک همین نصب را ببینید یا دوباره تنظیم کنید. توکن و secret نمایش داده نمی‌شوند.</p>
    <?php if ($error !== ''): ?><div class="alert error" role="alert"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="alert ok" role="status"><?=htmlspecialchars($notice, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
    <?php if (is_array($info)): ?>
      <div class="row"><span class="label">وب‌هوک مورد انتظار این نصب</span><code class="value"><?=htmlspecialchars($target, ENT_QUOTES, 'UTF-8')?></code></div>
      <div class="row"><span class="label">وب‌هوک ثبت‌شده در تلگرام</span><code class="value"><?=htmlspecialchars($actualUrl !== '' ? $actualUrl : 'ثبت نشده', ENT_QUOTES, 'UTF-8')?></code></div>
      <div class="row"><span class="label">تطبیق نشانی</span><span class="pill <?=$urlMatches?'good':'bad'?>"><?=$urlMatches?'درست':'نیازمند اصلاح'?></span></div>
      <div class="row"><span class="label">پیام‌های معوق</span><span class="value" dir="rtl"><?=number_format($pendingCount)?></span></div>
      <div class="row"><span class="label">آخرین خطای تحویل</span><span class="value" dir="rtl"><?=$lastError!==''?htmlspecialchars($lastError, ENT_QUOTES, 'UTF-8'):'گزارشی ثبت نشده'?></span></div>
      <?php if ($lastErrorDate > 0): ?><div class="row"><span class="label">زمان آخرین خطا</span><span class="value" dir="rtl"><?=date('Y-m-d H:i:s', $lastErrorDate)?></span></div><?php endif; ?>
      <?php if (!$urlMatches): ?><p class="hint">اگر این ربات قبلاً به برنامهٔ دیگری وصل بوده، ثبت دوباره وب‌هوک، مقصد دریافت پیام‌های همان ربات را به این نصب منتقل می‌کند.</p><?php endif; ?>
      <?php if ($lastError !== ''): ?><p class="hint">پاسخ <code>forbidden</code> هنگام بازکردن مستقیم <code>bot.php</code> در مرورگر، به‌تنهایی نشانهٔ خرابی نیست؛ این فایل درخواست معتبر تلگرام را می‌پذیرد.</p><?php endif; ?>
    <?php endif; ?>
    </section><form method="post" class="tm-actions">
      <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')?>">
      <button class="action-button refresh" name="action" value="check">بررسی دوباره</button>
      <button class="action-button save" name="action" value="set">تنظیم و اصلاح وب‌هوک</button>
      <a class="button secondary action-button exit" href="Dashboard.php">بازگشت به پنل</a>
    </form>
  <p class="hint footer">پس از اصلاح، در گفت‌وگوی خصوصی ربات <code>/start</code> بفرستید. ورود مدیر به دریافت این پیام از وب‌هوک وابسته نیست؛ اما برای دریافت پیام‌های جدید ربات، وب‌هوک باید سالم باشد.</p>
</main></body></html>

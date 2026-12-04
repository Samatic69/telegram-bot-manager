<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
ini_set('display_errors', '0');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('نشست نصب منقضی شده است. صفحه را تازه کنید.');
        $token = trim((string)($_POST['token'] ?? ''));
        if (!preg_match('/^(github_pat_|ghp_)[A-Za-z0-9_]{20,}$/', $token)) throw new RuntimeException('توکن گیت‌هاب را بررسی کنید.');
        if (!extension_loaded('curl') || !class_exists('ZipArchive')) throw new RuntimeException('هاست باید افزونه‌های cURL و ZipArchive را فعال داشته باشد.');
        $root = __DIR__.'/bot';
        if (is_dir($root) && !is_file($root.'/tmp/installed.lock')) throw new RuntimeException('پوشهٔ bot از قبل وجود دارد. نام آن را تغییر دهید یا نصب موجود را بررسی کنید.');
        if (is_file($root.'/tmp/installed.lock')) throw new RuntimeException('برنامه نصب شده است. برای دریافت نسخهٔ جدید از صفحهٔ به‌روزرسانی داخل پنل استفاده کنید.');
        $archive = tempnam(sys_get_temp_dir(), 'bot-release-');
        $api = static function(string $url, ?string $file = null) use ($token): string {
            $ch = curl_init($url);
            $headers=['Accept: '.($file===null?'application/vnd.github+json':'application/octet-stream'),'X-GitHub-Api-Version: 2022-11-28','Authorization: Bearer '.$token,'User-Agent: Telegram-Bot-Manager-Installer'];
            $location='';
            curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION=>$file===null, CURLOPT_MAXREDIRS=>3, CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>$headers, CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>30, CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$location):int{if(stripos($line,'Location:')===0)$location=trim(substr($line,9));return strlen($line);}]);
            $result=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
            if($file!==null && $status===302 && filter_var($location,FILTER_VALIDATE_URL) && parse_url($location,PHP_URL_SCHEME)==='https' && in_array(parse_url($location,PHP_URL_HOST),['release-assets.githubusercontent.com','objects.githubusercontent.com'],true)) {
                $out=fopen($file,'wb');if(!$out)throw new RuntimeException('ساخت فایل موقت ناموفق بود.');$download=curl_init($location);curl_setopt_array($download,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_FILE=>$out,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>120]);$result=curl_exec($download);$status=(int)curl_getinfo($download,CURLINFO_RESPONSE_CODE);curl_close($download);fclose($out);
            }
            if($result===false || $status<200 || $status>=300) { if($file!==null) @unlink($file); throw new RuntimeException($status===401 || $status===404 ? 'توکن به مخزن خصوصی دسترسی ندارد یا منقضی شده است.' : 'دریافت نسخه از گیت‌هاب ناموفق بود.'); }
            return is_string($result)?$result:'';
        };
        $release=json_decode($api('https://api.github.com/repos/Samatic69/telegram-bot-manager/releases/latest'),true,512,JSON_THROW_ON_ERROR);
        $asset=null; foreach(($release['assets']??[]) as $item) if(($item['name']??'')==='telegram-bot-manager-nutgram.zip') {$asset=$item;break;}
        if(!$asset) throw new RuntimeException('بستهٔ نصب در آخرین نسخه پیدا نشد.');
        $api('https://api.github.com/repos/Samatic69/telegram-bot-manager/releases/assets/'.$asset['id'],$archive);
        $version=(string)($release['tag_name']??'latest');
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) throw new RuntimeException('بستهٔ دریافتی از گیت‌هاب باز نشد.');
        $stage = $root.'.stage-'.bin2hex(random_bytes(5));
        for ($i=0; $i<$zip->numFiles; $i++) {
            $name=$zip->getNameIndex($i);
            if ($name===false || str_contains($name,'../') || str_starts_with($name,'/')) throw new RuntimeException('مسیر فایل در بستهٔ نصب معتبر نیست.');
        }
        if (!$zip->extractTo($stage)) throw new RuntimeException('بازکردن بستهٔ نصب ناموفق بود.');
        $zip->close();
        @unlink($archive);
        $entries = is_dir($stage.'/bot') ? [$stage.'/bot'] : [];
        if (count($entries) !== 1 || !is_file($entries[0].'/install.php')) throw new RuntimeException('ساختار بستهٔ نسخه معتبر نیست.');
        if (!rename($entries[0], $root)) throw new RuntimeException('ساخت پوشهٔ برنامه ناموفق بود. دسترسی نوشتن هاست را بررسی کنید.');
        $credential = $root.'/tmp/github-token.php';
        if (!is_dir(dirname($credential))) mkdir(dirname($credential), 0750, true);
        $temp = $credential.'.new';
        if (file_put_contents($temp, "<?php return ".var_export($token, true).";\n", LOCK_EX) === false || !rename($temp, $credential)) throw new RuntimeException('ذخیرهٔ امن توکن روی هاست ناموفق بود.');
        chmod($credential, 0600);
        $_SESSION = [];
        session_destroy();
        header('Location: bot/install.php?release='.rawurlencode($version), true, 303);
        exit;
    } catch (Throwable $e) { $error = $e->getMessage(); }
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب ربات</title>
<style>body{font:16px/1.8 Tahoma,sans-serif;max-width:38rem;margin:3rem auto;padding:1rem;color:#182230}input,button{box-sizing:border-box;width:100%;padding:.8rem;margin:.5rem 0}button{cursor:pointer}code{direction:ltr}</style>
<h1>نصب ربات تلگرام</h1><p>نصب‌کننده آخرین بستهٔ منتشرشده را از مخزن خصوصی دریافت می‌کند. توکن در گیت‌هاب یا گزارش‌ها ذخیره نمی‌شود.</p>
<?php if($error!==''): ?><p role="alert"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8')?>"><label for="token">توکن خواندنی گیت‌هاب</label><input id="token" name="token" type="password" autocomplete="off" required><button>دریافت و نصب آخرین نسخه</button></form></html>

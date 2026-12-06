<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
if (empty($_SESSION['is_authenticated']) || !in_array(strtolower($_SESSION['role'] ?? ''), ['owner','admin'], true)) { http_response_code(403); exit('دسترسی ندارید.'); }
$root=dirname(__DIR__);
require_once $root.'/app/GitHubRelease.php';
$_SESSION['update_csrf']??=bin2hex(random_bytes(24));
$error='';$version='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($_SESSION['update_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('نشست منقضی شده است. صفحه را تازه کنید.');
  $archive=tempnam(sys_get_temp_dir(),'bot-update-');
  $version=(new GitHubRelease())->latestPackage($archive);
  $zip=new ZipArchive();if($zip->open($archive)!==true)throw new RuntimeException('بستهٔ به‌روزرسانی باز نشد.');
  $stage=$root.'-update-'.bin2hex(random_bytes(5));for($i=0;$i<$zip->numFiles;$i++){$name=$zip->getNameIndex($i);if($name===false||str_contains($name,'../')||str_starts_with($name,'/'))throw new RuntimeException('مسیر فایل بسته معتبر نیست.');}if(!$zip->extractTo($stage))throw new RuntimeException('بازکردن بسته ناموفق بود.');$zip->close();@unlink($archive);
  $source=$stage.'/bot';
  if(!is_file($source.'/install.php'))throw new RuntimeException('ساختار نسخه معتبر نیست.');
  $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
  foreach($iterator as $item){
   $relative=substr($item->getPathname(),strlen($source)+1);
   if(in_array(str_replace('\\','/',$relative),['Settings/config.php','Settings/Dashboard_config.php','Settings/.htaccess'],true) || $relative==='tmp' || str_starts_with($relative,'tmp'.DIRECTORY_SEPARATOR)) continue;
   $target=$root.'/'.$relative;
   if($item->isDir()){if(!is_dir($target)&&!mkdir($target,0750,true))throw new RuntimeException('ساخت پوشهٔ نسخه جدید ناموفق بود.');}
   else {if(!is_dir(dirname($target))&&!mkdir(dirname($target),0750,true))throw new RuntimeException('ساخت مسیر نسخه جدید ناموفق بود.');if(!copy($item->getPathname(),$target))throw new RuntimeException('جایگزینی یکی از فایل‌ها ناموفق بود.');}
  }
  @unlink($root.'/tmp/github-token.php');
  header('Location: Update.php?done='.rawurlencode($version),true,303);exit;
 }catch(Throwable $e){$error=$e->getMessage();}
}
$done=(string)($_GET['done']??'');
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>به‌روزرسانی</title><link rel="stylesheet" href="ui.css?v=1.0.3"><style>body{padding:24px!important}main{max-width:760px;margin:6vh auto;background:#fff;border:1px solid #e4eaf2;border-radius:22px;padding:clamp(20px,5vw,36px);box-shadow:0 12px 32px #20355714}p{color:#66758b}button{background:#315eea;color:#fff;border:0;padding:12px 18px;font-weight:700;cursor:pointer}form{margin:20px 0}</style>  <link rel="stylesheet" href="ui.css?v=1.0.3">
</head><body><main>
<h1>به‌روزرسانی برنامه</h1><?php if($done!==''):?><p>نسخهٔ <?=htmlspecialchars($done,ENT_QUOTES,'UTF-8')?> نصب شد.</p><?php endif;?>
<?php if($error!==''):?><p role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
<p>به‌روزرسانی، فایل‌های برنامه را با آخرین نسخهٔ گیت‌هاب جایگزین می‌کند و تنظیمات و داده‌های فعلی را نگه می‌دارد.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['update_csrf'],ENT_QUOTES,'UTF-8')?>"><button>بررسی و نصب آخرین نسخه</button></form>
<a href="Dashboard.php">بازگشت به داشبورد</a></main></body></html>

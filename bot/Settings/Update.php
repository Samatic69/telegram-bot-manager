<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store');
if (empty($_SESSION['is_authenticated']) || !in_array(strtolower($_SESSION['role'] ?? ''), ['owner','admin'], true)) { http_response_code(403); exit('دسترسی ندارید.'); }
$root=dirname(__DIR__);
require_once $root.'/app/GitHubRelease.php';
$_SESSION['update_csrf']??=bin2hex(random_bytes(24));
$error=''; $version='';
function installLatestPackage(string $root): string {
    $archive=tempnam(sys_get_temp_dir(),'bot-update-');
    $stage=$root.'-stage-'.bin2hex(random_bytes(6));
    $backup=$root.'-backup-'.bin2hex(random_bytes(6));
    $copied=[]; $saved=[]; $success=false;
    try {
        $version=(new GitHubRelease())->latestPackage($archive);
        $zip=new ZipArchive();
        if($zip->open($archive)!==true) throw new RuntimeException('بستهٔ به‌روزرسانی باز نشد.');
        for($i=0;$i<$zip->numFiles;$i++){
            $name=$zip->getNameIndex($i);
            if(!is_string($name)||str_contains($name,"\0")||str_starts_with($name,'/')||preg_match('~(^|[/\\\\])\\.\\.([/\\\\]|$)~',$name)) throw new RuntimeException('مسیر فایل بسته معتبر نیست.');
            $zip->getExternalAttributesIndex($i,$opsys,$attr);
            if((($attr >> 16) & 0170000)===0120000) throw new RuntimeException('بسته شامل پیوند نمادین غیرمجاز است.');
        }
        if(!@mkdir($stage,0750,true)||!$zip->extractTo($stage)){ $zip->close(); throw new RuntimeException('بازکردن بسته ناموفق بود.'); }
        $zip->close(); $source=$stage.'/bot';
        if(!is_file($source.'/install.php')) throw new RuntimeException('ساختار نسخه معتبر نیست.');
        $preserve=['Settings/config.php','Settings/Dashboard_config.php','Settings/UserManager.php','Settings/.htaccess'];
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $item){
            $relative=str_replace('\\','/',substr($item->getPathname(),strlen($source)+1));
            if(in_array($relative,$preserve,true)||$relative==='tmp'||str_starts_with($relative,'tmp/')) continue;
            if($item->isLink()) throw new RuntimeException('بسته شامل پیوند نمادین غیرمجاز است.');
            if($item->isDir()) continue;
            $target=$root.'/'.$relative;
            if(is_file($target)){
                $backupFile=$backup.'/'.$relative;
                if(!is_dir(dirname($backupFile))&&!mkdir(dirname($backupFile),0750,true)) throw new RuntimeException('ساخت نسخه پشتیبان ناموفق بود.');
                if(!copy($target,$backupFile)) throw new RuntimeException('تهیه نسخه پشتیبان ناموفق بود.');
                $saved[$relative]=$backupFile;
            }
            $copied[]=$relative;
            if(!is_dir(dirname($target))&&!mkdir(dirname($target),0750,true)) throw new RuntimeException('ساخت مسیر نسخه جدید ناموفق بود.');
            if(!copy($item->getPathname(),$target)) throw new RuntimeException('جایگزینی یکی از فایل‌ها ناموفق بود.');
        }
        @unlink($root.'/tmp/github-token.php'); $success=true; return $version;
    } catch(Throwable $e) {
        foreach(array_reverse($copied) as $relative){
            $target=$root.'/'.$relative;
            if(isset($saved[$relative])) @copy($saved[$relative],$target); else @unlink($target);
        }
        throw $e;
    } finally {
        if(is_file($archive)) @unlink($archive);
        foreach([$stage,$backup] as $dir){ if(is_dir($dir)){ $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $item){$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());} @rmdir($dir); } }
    }
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($_SESSION['update_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('نشست منقضی شده است. صفحه را تازه کنید.');
  $version=installLatestPackage($root);
  header('Location: Update.php?done='.rawurlencode($version),true,303); exit;
 }catch(Throwable $e){$error=$e->getMessage();}
}
$done=(string)($_GET['done']??'');
?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>به‌روزرسانی</title><link rel="stylesheet" href="ui.css?v=1.0.4"><style>body{padding:24px!important}main{max-width:760px;margin:6vh auto;background:#fff;border:1px solid #e4eaf2;border-radius:22px;padding:clamp(20px,5vw,36px);box-shadow:0 12px 32px #20355714}p{color:#66758b}button{background:#315eea;color:#fff;border:0;padding:12px 18px;font-weight:700;cursor:pointer}form{margin:20px 0}</style>
</head><body><main>
<h1>به‌روزرسانی برنامه</h1><?php if($done!==''):?><p>نسخهٔ <?=htmlspecialchars($done,ENT_QUOTES,'UTF-8')?> نصب شد.</p><?php endif;?>
<?php if($error!==''):?><p role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
<p>به‌روزرسانی، فایل‌های برنامه را با آخرین نسخهٔ گیت‌هاب جایگزین می‌کند و تنظیمات و داده‌های فعلی را نگه می‌دارد.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['update_csrf'],ENT_QUOTES,'UTF-8')?>"><button>بررسی و نصب آخرین نسخه</button></form>
<a href="Dashboard.php">بازگشت به داشبورد</a></main></body></html>

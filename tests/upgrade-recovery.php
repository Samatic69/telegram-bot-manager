<?php
declare(strict_types=1);
// Isolated fixture. No external services or production state.
require __DIR__.'/../bot/app/Upgrade.php';
final class GitHubRelease {
    public function __construct(private string $zip) {}
    public function downloadPackage(int $id,string $path): array {
        copy($this->zip,$path);
        return ['id'=>1,'version'=>'1.2.0','asset_digest'=>'fixture','published_at'=>'2026-12-09T00:00:00Z'];
    }
}
function checkUpgrade(bool $ok): void { if (!$ok) throw new LogicException('Regression'); }
$fixture=sys_get_temp_dir().'/upgrade-test-'.bin2hex(random_bytes(8));
$root=$fixture.'/web/bot';
$_SERVER['DOCUMENT_ROOT']=$fixture.'/web';
foreach (['tmp','Settings','app','vendor'] as $dir) mkdir($root.'/'.$dir,0700,true);
file_put_contents($root.'/RELEASE','1.1.0');
file_put_contents($root.'/Settings/config.php','private');
$zip=new ZipArchive();$zip->open($fixture.'/test.zip',ZipArchive::CREATE);
for ($i=0;$i<100;$i++) $zip->addFromString('bot/app/test'.$i.'.txt','new');
foreach (['Settings/Update.php','app/Upgrade.php','app/UpgradeGate.php'] as $p) {
    copy(__DIR__.'/../bot/'.$p,$root.'/'.$p);
    $zip->addFile($root.'/'.$p,'bot/'.$p);
}
foreach (['VERSION'=>'1.2.0','RELEASE'=>'1.2.0','bot.php'=>'<?php','vendor/autoload.php'=>'<?php','app/WorkQueue.php'=>'<?php class WorkQueue {}','Settings/config.php'=>'replace','tmp/downloads/.htaccess'=>'Require all denied'] as $p=>$data)
    $zip->addFromString('bot/'.$p,$data);
$zip->close();
$c=new GitHubRelease($fixture.'/test.zip');$up=new Upgrade($root);
foreach (['restore','finish'] as $scenario) {
    $up->action('start',['id'=>1,'asset_digest'=>'fixture'],$c);
    $up->action('next',null,$c);
    checkUpgrade(is_file($root.'/tmp/upgrade-active'));
    $up=new Upgrade($root);
    if ($scenario==='restore') $up->action('restore',null,$c);
    while (in_array($up->state()['phase'],['apply','rollback'],true)) $up->action('next',null,$c);
    checkUpgrade(file_get_contents($root.'/Settings/config.php')==='private');
    checkUpgrade(!is_file($root.'/tmp/upgrade-active'));
    checkUpgrade(file_get_contents($root.'/RELEASE')===($scenario==='restore'?'1.1.0':'1.2.0'));
    checkUpgrade(is_file($root.'/app/test0.txt')===($scenario==='finish'));
}
echo "PASS recovery and upgrade\n";

<?php
declare(strict_types=1);

require_once __DIR__ . '/../scripts/ReleaseManifest.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$package = tempnam(sys_get_temp_dir(), 'manifest-test-');
if ($package === false) throw new RuntimeException('Unable to create fixture.');
file_put_contents($package, "PK\\x03\\x04release-fixture");
$config = [
    'product_id'=>'telegram-bot-manager',
    'repository'=>'Samatic69/telegram-bot-manager',
    'package_asset'=>'telegram-bot-manager-nutgram.zip',
    'minimum_php'=>'8.2.0',
    'required_extensions'=>['curl','zip'],
    'tested_php'=>['8.2','8.3'],
    'min_updater_version'=>'1.1.0',
];
try {
    $manifest = ReleaseManifest::build($config,'1.0.5','1.0.5-rc.2','preview','v1.0.5-rc.2',$package);
    verify($manifest['schema_version'] === 1, 'Schema version is required.');
    verify($manifest['package']['size_bytes'] === filesize($package), 'Package size must match.');
    verify($manifest['package']['sha256'] === hash_file('sha256',$package), 'Package digest must match.');
    verify($manifest['channel'] === 'preview', 'Preview channel must be kept.');
    $failed = false;
    try { ReleaseManifest::build($config,'1.0.5','1.0.6','preview','v1.0.6',$package); }
    catch (RuntimeException) { $failed = true; }
    verify($failed, 'Manifest must reject mismatched app and release versions.');
} finally {
    @unlink($package);
}
echo "Release manifest checks passed.\n";

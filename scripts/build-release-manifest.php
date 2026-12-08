<?php
declare(strict_types=1);

require_once __DIR__ . '/ReleaseManifest.php';

$root = dirname(__DIR__);
$configPath = $root . '/release-config.json';
$configRaw = @file_get_contents($configPath);
if (!is_string($configRaw)) { fwrite(STDERR, "release-config.json پیدا نشد.\n"); exit(1); }
try { $config = json_decode($configRaw, true, 512, JSON_THROW_ON_ERROR); }
catch (Throwable) { fwrite(STDERR, "release-config.json معتبر نیست.\n"); exit(1); }
$version = trim((string) @file_get_contents($root . '/bot/VERSION'));
$releaseVersion = (string) (getenv('RELEASE_VERSION') ?: $version);
$channel = (string) (getenv('RELEASE_CHANNEL') ?: 'snapshot');
$tag = (string) (getenv('RELEASE_TAG') ?: 'snapshot-' . substr((string) (getenv('GITHUB_SHA') ?: bin2hex(random_bytes(4))), 0, 8));
$package = $root . '/' . (string) ($config['package_asset'] ?? '');
try {
    $manifest = ReleaseManifest::build((array) $config, $version, $releaseVersion, $channel, $tag, $package);
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($root . '/release-manifest.json', $json, LOCK_EX) === false) throw new RuntimeException('نوشتن release-manifest.json ناموفق بود.');
    fwrite(STDOUT, "release-manifest.json ساخته شد برای " . $releaseVersion . " (" . $channel . ").\n");
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

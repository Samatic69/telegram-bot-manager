<?php
declare(strict_types=1);

require_once __DIR__ . '/../bot/app/GitHubRelease.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$asset = static function (int $id, string $name, ?string $digest = null): array {
    $digest ??= 'sha256:' . str_repeat('a', 64);
    return [
        'id' => $id,
        'name' => $name,
        'size' => 1024,
        'digest' => $digest,
        'browser_download_url' => 'https://github.com/Samatic69/telegram-bot-manager/releases/download/v1.2.0/' . $name,
    ];
};
$rows = [
    ['id'=>1,'tag_name'=>'v1.2.0','name'=>'Telegram Bot Manager v1.2.0','draft'=>false,'prerelease'=>false,'published_at'=>'2026-12-01T00:00:00Z','assets'=>[$asset(11,'telegram-bot-manager-nutgram.zip')]],
    ['id'=>2,'tag_name'=>'v1.3.0-rc.1','name'=>'Telegram Bot Manager v1.3.0-rc.1','draft'=>false,'prerelease'=>true,'published_at'=>'2026-12-02T00:00:00Z','assets'=>[$asset(12,'telegram-bot-manager-nutgram.zip')]],
    ['id'=>3,'tag_name'=>'v1.4.0','name'=>'draft','draft'=>true,'prerelease'=>false,'published_at'=>'2026-12-03T00:00:00Z','assets'=>[$asset(13,'telegram-bot-manager-nutgram.zip')]],
    ['id'=>4,'tag_name'=>'v1.5.0','name'=>'missing asset','draft'=>false,'prerelease'=>false,'published_at'=>'2026-12-04T00:00:00Z','assets'=>[$asset(14,'other.zip')]],
    ['id'=>5,'tag_name'=>'v1.6.0','name'=>'bad digest','draft'=>false,'prerelease'=>false,'published_at'=>'2026-12-05T00:00:00Z','assets'=>[$asset(15,'telegram-bot-manager-nutgram.zip','md5:bad')]],
    ['id'=>6,'tag_name'=>'hosting-oldsha','name'=>'Telegram Bot Manager v1.1.0 — Shared Hosting','draft'=>false,'prerelease'=>false,'published_at'=>'2026-11-30T00:00:00Z','assets'=>[$asset(16,'telegram-bot-manager-nutgram.zip')]],
];
$stable = GitHubRelease::filterInstallable($rows,'Samatic69/telegram-bot-manager','telegram-bot-manager-nutgram.zip',false);
check(count($stable) === 2, 'Stable catalog must omit drafts, previews, invalid assets, and invalid digests.');
check($stable[0]['version'] === '1.2.0' && $stable[1]['version'] === '1.1.0', 'Catalog must parse semver tags and legacy release names.');
$all = GitHubRelease::filterInstallable($rows,'Samatic69/telegram-bot-manager','telegram-bot-manager-nutgram.zip',true);
check(count($all) === 3 && $all[0]['version'] === '1.3.0-rc.1', 'Preview catalog must include valid prereleases.');

echo "Release catalog checks passed.\\n";

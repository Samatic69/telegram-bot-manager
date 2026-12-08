<?php
declare(strict_types=1);

final class ReleaseManifest
{
    public static function build(array $config, string $appVersion, string $releaseVersion, string $channel, string $releaseTag, string $packagePath): array
    {
        $productId = (string) ($config['product_id'] ?? '');
        $repository = (string) ($config['repository'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $productId)
            || !preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository)) {
            throw new RuntimeException('شناسهٔ محصول یا مخزن در release-config.json معتبر نیست.');
        }
        if (!preg_match('/^(\d+\.\d+\.\d+)(?:-([0-9A-Za-z][0-9A-Za-z.-]*))?$/D', $releaseVersion, $match)) {
            throw new RuntimeException('شمارهٔ انتشار باید به شکل نسخهٔ معنایی باشد.');
        }
        if ($match[1] !== $appVersion) throw new RuntimeException('نسخهٔ انتشار با bot/VERSION هم‌خوان نیست.');
        if (!in_array($channel, ['stable', 'preview', 'snapshot'], true)) throw new RuntimeException('کانال انتشار معتبر نیست.');
        $hasPrerelease = isset($match[2]) && $match[2] !== '';
        if (($channel === 'stable' && $hasPrerelease) || ($channel === 'preview' && !$hasPrerelease)) {
            throw new RuntimeException('شمارهٔ نسخه و کانال stable/preview با هم سازگار نیستند.');
        }
        if (!preg_match('/^[A-Za-z0-9._+-]{3,100}$/D', $releaseTag)) throw new RuntimeException('برچسب انتشار نامعتبر است.');
        if (($channel === 'stable' || $channel === 'preview') && $releaseTag !== 'v' . $releaseVersion) {
            throw new RuntimeException('برچسب Git باید دقیقاً با شمارهٔ نسخه برابر باشد.');
        }
        $asset = (string) ($config['package_asset'] ?? '');
        if ($asset === '' || basename($asset) !== $asset || !is_file($packagePath)) throw new RuntimeException('بستهٔ انتشار پیدا نشد.');
        $size = filesize($packagePath);
        $digest = hash_file('sha256', $packagePath);
        if (!is_int($size) || $size < 4 || !is_string($digest)) throw new RuntimeException('محاسبهٔ مشخصات بسته ناموفق بود.');
        $extensions = $config['required_extensions'] ?? [];
        $tested = $config['tested_php'] ?? [];
        if (!is_array($extensions) || !is_array($tested)) throw new RuntimeException('پیش‌نیازهای محیط در پیکربندی انتشار معتبر نیستند.');

        return [
            'schema_version' => 1,
            'product_id' => $productId,
            'repository' => $repository,
            'app_version' => $appVersion,
            'release_version' => $releaseVersion,
            'release_tag' => $releaseTag,
            'channel' => $channel,
            'published_at' => gmdate(DATE_ATOM),
            'requires' => [
                'php' => (string) ($config['minimum_php'] ?? '8.2.0'),
                'extensions' => array_values(array_map('strval', $extensions)),
            ],
            'tested_php' => array_values(array_map('strval', $tested)),
            'min_updater_version' => (string) ($config['min_updater_version'] ?? '1.0.0'),
            'package' => [
                'name' => $asset,
                'size_bytes' => $size,
                'sha256' => strtolower($digest),
            ],
        ];
    }
}

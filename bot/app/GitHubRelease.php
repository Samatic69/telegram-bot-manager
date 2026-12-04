<?php
declare(strict_types=1);

final class GitHubRelease
{
    private const API = 'https://api.github.com';
    private const REPOSITORY = 'Samatic69/telegram-bot-manager';

    public function __construct(private string $token)
    {
        if (!preg_match('/^(github_pat_|ghp_)[A-Za-z0-9_]{20,}$/', $token)) {
            throw new RuntimeException('توکن خواندنی گیت‌هاب معتبر نیست.');
        }
    }

    private function request(string $url, ?string $destination = null): string
    {
        $handle = curl_init($url);
        $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'];
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_RETURNTRANSFER => $destination === null,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Authorization: Bearer '.$this->token, 'User-Agent: Telegram-Bot-Manager-Updater']),
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
        ]);
        if ($destination !== null) {
            $stream = fopen($destination, 'wb');
            if (!$stream) throw new RuntimeException('ساخت فایل موقت بستهٔ به‌روزرسانی ناموفق بود.');
            curl_setopt($handle, CURLOPT_FILE, $stream);
        }
        $result = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (isset($stream)) fclose($stream);
        if ($result === false || $status < 200 || $status >= 300) {
            if ($destination !== null) @unlink($destination);
            if ($status === 401 || $status === 404) throw new RuntimeException('توکن به مخزن خصوصی دسترسی ندارد یا منقضی شده است. توکن خواندنی را بررسی کنید.');
            throw new RuntimeException('دریافت نسخه از گیت‌هاب ناموفق بود. اتصال هاست را بررسی و دوباره تلاش کنید.');
        }
        return is_string($result) ? $result : '';
    }

    public function latestPackage(string $destination): string
    {
        $data = json_decode($this->request(self::API.'/repos/'.self::REPOSITORY.'/releases/latest'), true, 512, JSON_THROW_ON_ERROR);
        $asset = null;
        foreach (($data['assets'] ?? []) as $candidate) {
            if (($candidate['name'] ?? '') === 'telegram-bot-manager-nutgram.zip') { $asset = $candidate; break; }
        }
        if (!$asset || empty($asset['id'])) throw new RuntimeException('بستهٔ نصب در آخرین نسخهٔ گیت‌هاب پیدا نشد.');
        $this->downloadAsset(self::API.'/repos/'.self::REPOSITORY.'/releases/assets/'.$asset['id'], $destination);
        return (string)($data['tag_name'] ?? 'latest');
    }

    private function downloadAsset(string $url, string $destination): void
    {
        $location='';
        $handle=curl_init($url);
        curl_setopt_array($handle,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Accept: application/octet-stream','Authorization: Bearer '.$this->token,'User-Agent: Telegram-Bot-Manager-Updater'],CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$location):int{if(stripos($line,'Location:')===0)$location=trim(substr($line,9));return strlen($line);},CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>30]);
        curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);curl_close($handle);
        if($status!==302 || !filter_var($location,FILTER_VALIDATE_URL) || parse_url($location,PHP_URL_SCHEME)!=='https' || !in_array(parse_url($location,PHP_URL_HOST),['release-assets.githubusercontent.com','objects.githubusercontent.com'],true)) throw new RuntimeException('دریافت بستهٔ نسخه از گیت‌هاب ناموفق بود.');
        $file=fopen($destination,'wb');if(!$file)throw new RuntimeException('ساخت فایل موقت بسته ناموفق بود.');
        $handle=curl_init($location);curl_setopt_array($handle,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_FILE=>$file,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>120]);$ok=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);curl_close($handle);fclose($file);
        if($ok===false || $status!==200){@unlink($destination);throw new RuntimeException('دانلود بستهٔ نسخه کامل نشد.');}
    }
}

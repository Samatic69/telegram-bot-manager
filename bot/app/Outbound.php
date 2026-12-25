<?php
declare(strict_types=1);

final class Outbound {
    public static function email(string $to, string $subject, string $body, array $headers=[]):void {
        if (!filter_var($to,FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/',$to) || !function_exists('mail') || !@mail($to,$subject,$body,$headers)) {
            throw new DomainException('سرویس ایمیل هاست پیام را نپذیرفت. تنظیمات ارسال ایمیل هاست را بررسی کن.');
        }
    }

    public static function attach(string $to,string $path,string $name,callable $progress):void {
        $size=filesize($path);
        if ($size>5242880) throw new DomainException('سقف پیوست ایمیل در این نسخه ۵ مگابایت است. برای فایل بزرگ‌تر FTP را انتخاب کن.');
        $b=bin2hex(random_bytes(16));
        $body="--$b\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"file.bin\"; filename*=UTF-8''".rawurlencode($name)."\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $fp=fopen($path,'rb');
        while (!feof($fp)) {
            $bytes=fread($fp,57*1024);
            if ($bytes===false) throw new RuntimeException();
            $body.=chunk_split(base64_encode($bytes));
            $progress(ftell($fp),$size);
        }
        if (ftell($fp)!==$size) throw new RuntimeException();
        fclose($fp);
        self::email($to,'Your Telegram file',$body."--$b--\r\n",['MIME-Version'=>'1.0','Content-Type'=>'multipart/mixed; boundary="'.$b.'"']);
    }

    public static function upload(array $p,?string $path=null,string $name='',?callable $progress=null,string $part="",bool $resume=false):void {
        $host=$p['address'];
        $port=(int)$p['port'];
        $ip=gethostbyname($host);
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) throw new DomainException('DNS · نشانی سرور به IPv4 تبدیل نشد. دامنه FTP را بررسی کن.');
        if ($ip===($_SERVER['SERVER_ADDR']??'')) throw new DomainException('نشانی مقصد با سرور ربات یکی است. این اتصال مجاز نیست.');
        if (!defined('FILTER_FLAG_GLOBAL_RANGE') || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)
            || $ip===($_SERVER['SERVER_ADDR']??'') || !preg_match('/^[a-z0-9.-]+$/iD',$host)
            || (preg_match('/^[0-9.]+$/D',$host) && $ip!==$host)
            || preg_match('/[\x00-\x1f\\\\]/',$p['folder'].$p['login'].$p['password']) || in_array('..',explode('/',$p['folder']),true))
            throw new DomainException('دامنه یا IPv4 عمومی سرور را بررسی کن.');
        $probe=$path===null;
        $fp=fopen($path??'php://temp',$probe?'w+b':'rb');
        if ($probe) {fwrite($fp,random_bytes(32));rewind($fp);}
        $size=fstat($fp)['size'];
        $temp='upload-'.($part?:bin2hex(random_bytes(12))).'.part';
        $folder=implode('/',array_map('rawurlencode',array_filter(explode('/',$p['folder']),'strlen')));
        $url="ftp://$host:$port/".($folder!==''?$folder.'/':'').$temp;
        $ch=curl_init($url);
        $phase=0;
        $base=[
            CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>["$host:$port:$ip"],CURLOPT_FTP_SKIP_PASV_IP=>true,
            CURLOPT_USE_SSL=>CURLUSESSL_ALL,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERNAME=>$p['login'],CURLOPT_PASSWORD=>$p['password'],

            CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>$probe?12:22,
        ];
        $offset=0;
        if ($resume) {
            $head=curl_init($url);
            curl_setopt_array($head,$base+[CURLOPT_NOBODY=>true]);
            if (curl_exec($head)===false) {
                if (curl_getinfo($head,CURLINFO_RESPONSE_CODE)!==550) throw new DomainException('اندازه فایل ناقص مشخص نشد. پشتیبانی SIZE را بررسی کن.');
            } else {
                $offset=(int)curl_getinfo($head,CURLINFO_CONTENT_LENGTH_DOWNLOAD);
                if ($offset<0 || $offset>$size || fseek($fp,$offset)!==0) throw new DomainException('اندازه فایل مقصد معتبر نیست.');
            }
        }
        $mode=$offset===$size && $offset>0 ? [CURLOPT_NOBODY=>true] :
            [CURLOPT_UPLOAD=>true,CURLOPT_APPEND=>$offset>0,CURLOPT_INFILE=>$fp,CURLOPT_INFILESIZE=>$size-$offset];
        if (!curl_setopt_array($ch,$base+$mode+[
            CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$phase){
                if (preg_match('/^(226|250|350) /',$line,$m)) {
                    if ($m[1]==='226') $phase=1;
                    elseif ($phase && $m[1]==='350') $phase=2;
                    elseif ($phase>=2 && $m[1]==='250') $phase++;
                }
                return strlen($line);
            },
            CURLOPT_POSTQUOTE=>$probe?["RNFR $temp","RNTO $temp.ok","DELE $temp.ok"]:["RNFR $temp","RNTO $name"],
        ])) throw new DomainException('تنظیم اتصال FTPS روی هاست انجام نشد.');
        if ($progress) curl_setopt_array($ch,[CURLOPT_NOPROGRESS=>false,CURLOPT_PROGRESSFUNCTION=>static function($ch,$dt,$dn,$total,$now)use($progress,$size,$offset){
            return $progress($offset+(int)$now,$size)===false?1:0;
        }]);
        $ok=curl_exec($ch);
        fclose($fp);
        if ($ok===false || (int)curl_getinfo($ch,CURLINFO_SIZE_UPLOAD)!==$size-$offset) throw new DomainException('FTPS · cURL '.curl_errno($ch).' · FTP '.curl_getinfo($ch,CURLINFO_RESPONSE_CODE)."\n".match(curl_errno($ch)){
            7=>'اتصال به پورت برقرار نشد. پورت و دسترسی خروجی هاست را بررسی کن.',
            21=>$phase>=3?'حذف فایل آزمایشی انجام نشد. مجوز حذف را بررسی کن.':'تغییر نام فایل انجام نشد. مجوز تغییر نام را بررسی کن.',
            9,78=>'پوشه پیدا نشد یا قابل دسترسی نیست.',
            25=>'سرور نوشتن فایل را نپذیرفت.',
            10,13,14,15,30=>'ارتباط داده FTP برقرار نشد. تنظیمات Passive را بررسی کن.',
            67=>'نام کاربری یا رمز صحیح نیست.',
            28=>'سرور در زمان مجاز پاسخ نداد.',
            35,60,64=>'گواهی یا پشتیبانی FTPS صریح روی سرور را بررسی کن.',
            default=>'اتصال امن برقرار نشد. آدرس، پورت و دسترسی FTP هاست را بررسی کن.'
        });
    }
}

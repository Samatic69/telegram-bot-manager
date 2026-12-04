<?php
declare(strict_types=1);

/** Validates and pins public HTTP(S) hosts before making outbound requests. */
final class RemoteUrlGuard
{
    public static function resolve(string $url): ?array
    {
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        if (!is_array($parts)) return null;
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) return null;
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) return null;
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) return null;

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) || !self::publicIp($host)) return null;
            $ips = [$host];
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (!is_array($records) || !$records) {
                $fallbackIp = @gethostbyname($host);
                if ($fallbackIp === $host || !filter_var($fallbackIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return null;
                $records = [['ip' => $fallbackIp]];
            }
            $ips = [];
            foreach ($records as $record) {
                $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
                if ($ip === '') continue;
                if (!self::publicIp($ip)) return null;
                // Pin public IPv4 answers; public IPv6 answers are validated but not used by this client.
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $ips[] = $ip;
            }
            if (!$ips) return null;
        }

        return ['host' => $host, 'port' => $port, 'ips' => array_values(array_unique($ips))];
    }

    public static function curlResolve(string $url): ?array
    {
        $resolved = self::resolve($url);
        if ($resolved === null) return null;
        return array_map(static fn(string $ip): string => $resolved['host'] . ':' . $resolved['port'] . ':' . $ip, $resolved['ips']);
    }

    private static function publicIp(string $ip): bool
    {
        return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}

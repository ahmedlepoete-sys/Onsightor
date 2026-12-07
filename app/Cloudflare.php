<?php
declare(strict_types=1);

/**
 * Cloudflare's published address ranges (https://www.cloudflare.com/ips/). A request that really comes from one of
 * these may be believed about the visitor's address (CF-Connecting-IP) and country (CF-IPCountry); anyone else's
 * headers are ignored. So a site behind Cloudflare works with no setting at all, and nobody can fake an address.
 */
final class Cloudflare
{
    public const RANGES = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14',
        '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32'];

    public static function owns(string $ip): bool
    {
        return self::inRanges($ip, self::RANGES);
    }

    /** Is this address inside one of these CIDR ranges? (IPv4 and IPv6.) */
    public static function inRanges(string $ip, array $ranges): bool
    {
        $a = @inet_pton($ip);
        if ($a === false) return false;
        foreach ($ranges as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $b = @inet_pton($net);
            if ($b === false || strlen($a) !== strlen($b)) continue;
            $bits = (int)$bits;
            $full = intdiv($bits, 8);
            if (strncmp($a, $b, $full) !== 0) continue;
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($a[$full]) ^ ord($b[$full])) >> (8 - $rest)) === 0) return true;
        }
        return false;
    }
}

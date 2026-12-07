<?php
declare(strict_types=1);

/**
 * Meta's own server networks (AS32934, the source Meta names for verifying its crawlers). When a link is posted on
 * Facebook, Instagram or WhatsApp, Meta's servers open it to build the preview and check it for malware, and some of
 * those checks pose as an ordinary Chrome browser. People never browse from these addresses (the apps run on their
 * phones), so a hit from here is counted as a bot. The address is only compared, never stored.
 */
final class MetaNet
{
    public const RANGES = ['31.13.24.0/21', '31.13.64.0/18', '45.64.40.0/22', '57.141.0.0/16', '57.144.0.0/14', '66.220.144.0/20',
        '69.63.176.0/20', '69.171.224.0/19', '74.119.76.0/22', '102.132.96.0/20', '103.4.96.0/22', '129.134.0.0/16',
        '157.240.0.0/16', '163.70.128.0/17', '173.252.64.0/18', '179.60.192.0/22', '185.60.216.0/22', '185.89.216.0/22',
        '204.15.20.0/22', '2a03:2880::/29', '2620:0:1c00::/40'];

    public static function owns(string $ip): bool
    {
        return $ip !== '' && Cloudflare::inRanges($ip, self::RANGES);
    }
}

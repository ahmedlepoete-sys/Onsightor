<?php
declare(strict_types=1);

/** Plain value object so the collector can be tested without a web server. */
final class TrackRequest
{
    public function __construct(
        public string $body,
        public string $ip,
        public string $userAgent,
        public ?string $origin = null,
        public ?string $cfCountry = null,
        public ?int $now = null,
    ) {}

    public static function fromGlobals(): self
    {
        $proxy = (string)config('trusted_proxy', 'none');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $cf = null;
        // Behind Cloudflare without having said so: recognised from Cloudflare's own addresses, so the visitor's real
        // address and country are used instead of the Cloudflare server's (which made visits look French, German…).
        if ($proxy === 'none' && Cloudflare::owns((string)$ip)) $proxy = 'cloudflare';
        if ($proxy === 'cloudflare') {
            if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
            $cf = $_SERVER['HTTP_CF_IPCOUNTRY'] ?? null;
        } elseif ($proxy === 'xff' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        } elseif ($proxy === 'x-real-ip' && !empty($_SERVER['HTTP_X_REAL_IP'])) {
            $ip = $_SERVER['HTTP_X_REAL_IP'];
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        // A relay on the tracked site's own domain (see Relay) passes on the visitor's address and page origin.
        // They are believed only when the relay proves it knows this install's relay key.
        $rk = (string)($_SERVER['HTTP_X_ONSIGHTOR_RELAY'] ?? '');
        if ($rk !== '' && Relay::check($rk)) {
            $rip = (string)($_SERVER['HTTP_X_ONSIGHTOR_IP'] ?? '');
            if (filter_var($rip, FILTER_VALIDATE_IP) !== false) $ip = $rip;
            // An older relay file on a site behind Cloudflare sends Cloudflare's address, not the visitor's: its
            // country would be wrong, so leave the country unknown rather than guess.
            $relayedCf = Cloudflare::owns($rip);
            $ro = (string)($_SERVER['HTTP_X_ONSIGHTOR_ORIGIN'] ?? '');
            if (preg_match('~^https?://[^/\s]+$~i', $ro)) $origin = $ro;
            // Cloudflare's country header here describes the relay's server, not the visitor: drop it, and use the
            // country the relay saw (when its own site is behind Cloudflare) or, failing that, the visitor's address.
            $cf = null;
            $rc = strtoupper((string)($_SERVER['HTTP_X_ONSIGHTOR_COUNTRY'] ?? ''));
            if (preg_match('~^[A-Z]{2}$~', $rc)) $cf = $rc;
            elseif ($relayedCf) $cf = '--';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) $ip = '0.0.0.0';
        $body = (string)file_get_contents('php://input', false, null, 0, 16385);
        return new self($body, $ip, (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), $origin, $cf);
    }
}

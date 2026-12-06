<?php
declare(strict_types=1);

/** RFC 6238 time-based one-time passwords (Google Authenticator, Authy, 1Password, Bitwarden…). */
final class Totp
{
    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        return self::b32encode(random_bytes(20));
    }

    public static function b32encode(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= self::B32[bindec(str_pad($chunk, 5, '0'))];
        return $out;
    }

    public static function b32decode(string $s): string
    {
        $s = strtoupper(preg_replace('~[^A-Za-z2-7]~', '', $s));
        $bits = '';
        foreach (str_split($s) as $c) $bits .= str_pad(decbin(strpos(self::B32, $c)), 5, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
        return $out;
    }

    public static function code(string $secret, int $step): string
    {
        $h = hash_hmac('sha1', pack('J', $step), self::b32decode($secret), true);
        $o = ord($h[19]) & 0x0F;
        $n = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a code (±30 s clock drift). Returns the matched time step, or null.
     * Pass the last accepted step to block re-use of the same code.
     */
    public static function verify(string $secret, string $code, int $lastStep = 0, ?int $now = null): ?int
    {
        $code = preg_replace('~\s~', '', $code);
        if (!preg_match('~^\d{6}$~', $code)) return null;
        $step = intdiv($now ?? time(), 30);
        foreach ([0, -1, 1] as $d) {
            $s = $step + $d;
            if ($s > $lastStep && hash_equals(self::code($secret, $s), $code)) return $s;
        }
        return null;
    }

    public static function uri(string $secret, string $account, string $issuer = 'Analytics'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** @return array{0:string[],1:string} [plain codes to show once, JSON of hashes to store] */
    public static function recoveryCodes(): array
    {
        $plain = []; $hashes = [];
        for ($i = 0; $i < 8; $i++) {
            $c = strtolower(bin2hex(random_bytes(5)));
            $c = substr($c, 0, 5) . '-' . substr($c, 5);
            $plain[] = $c;
            $hashes[] = password_hash($c, PASSWORD_DEFAULT);
        }
        return [$plain, json_encode($hashes)];
    }
}

<?php
declare(strict_types=1);

/**
 * Read-only keys: let another app (the WordPress plugin) read a website's summary from read.php.
 * They can't change anything, can't see visits one by one, and can be revoked at any time. Stored hashed.
 */
final class ReadKeys
{
    public static function create(int $siteId): string
    {
        $key = 'rk_' . bin2hex(random_bytes(20));
        Db::setSetting('read_key:' . $siteId, hash('sha256', $key));
        return $key;
    }

    public static function revoke(int $siteId): void
    {
        Db::setSetting('read_key:' . $siteId, '');
    }

    public static function exists(int $siteId): bool
    {
        return (string)Db::setting('read_key:' . $siteId, '') !== '';
    }

    public static function check(int $siteId, string $key): bool
    {
        $h = (string)Db::setting('read_key:' . $siteId, '');
        return $h !== '' && str_starts_with($key, 'rk_') && hash_equals($h, hash('sha256', $key));
    }
}

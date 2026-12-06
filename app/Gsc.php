<?php
declare(strict_types=1);

/**
 * Google Search Console keywords are part of Onsightor Premium.
 * The free edition ships this placeholder so the rest of the app works unchanged.
 */
final class Gsc
{
    public const KEY_FILE = '/config/gsc-service-account.json';

    public static function keyPath(): string { return APP_ROOT . self::KEY_FILE; }
    public static function credentials(): ?array { return null; }
    public static function configured(): bool { return false; }
    public static function saveKey(string $json): string { throw new RuntimeException('Search Console keywords are a Premium feature.'); }
    public static function removeKey(): void {}
    public static function properties(): array { return []; }
    public static function guessProperty(string $domain, array $props): ?string { return null; }
    public static function syncSite(array $site, int $maxDays = 480, ?int $now = null): int { return 0; }
    public static function syncAll(): array { return []; }
    public static function dueLazy(array $site): bool { return false; }
}

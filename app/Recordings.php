<?php
declare(strict_types=1);

/**
 * Session recordings are part of Onsightor Premium.
 * The free edition ships this placeholder so the rest of the app works unchanged.
 */
final class Recordings
{
    public const MAX_CHUNK = 0;
    public const MAX_PAGES = 0;
    public const IDLE_MS = 3000;

    public static function enabled(array $site): bool { return false; }
    public static function clientConfig(array $site, string $ip, string $ua, ?int $now = null, mixed $v = null): array { return ['on' => 0]; }
    public static function accept(string $body, string $ip, string $ua, ?string $origin, bool $gz = false, ?int $now = null): string { return 'off'; }
    public static function get(int $id): ?array { return null; }
    public static function forSession(string $sessionId): array { return []; }
    public static function mapForSessions(array $sessionIds): array { return []; }
    public static function visitEvents(array $rec, int $maxBytes = 0): array { return []; }
    public static function squeezeIdle(array $events, int $idle = self::IDLE_MS): array { return [$events, 0]; }
    public static function delete(array $rec): void {}
    public static function purge(?int $now = null): int { return 0; }
    public static function deleteSite(int $siteId): void {}
    public static function deleteAll(): int { return 0; }
    public static function statsBySite(): array { return []; }
    public static function stats(?int $siteId = null): array { return ['n' => 0, 'b' => 0]; }
}

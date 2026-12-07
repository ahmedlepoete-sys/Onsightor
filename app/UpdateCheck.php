<?php
declare(strict_types=1);

/**
 * One-click updates for Onsightor builds (free or premium).
 * Once a day it asks onsightor.com which version is the newest (sending only the installed version number),
 * shows a bell in the header when there is a newer one, and can download it straight into the updater:
 * signature checked, files and database backed up, one-click rollback.
 * A private copy (edition "full") checks only once its owner has pasted a private update key (from onsightor.com
 * Admin → Updates); its releases are kept private on onsightor.com and must carry the owner's signature too.
 */
final class UpdateCheck
{
    public const MAX_BYTES = 30 * 1048576;

    public static function supported(): bool
    {
        return !is_demo() && self::url() !== '' && (edition() !== 'full' || self::privateKey() !== '');
    }

    /** A private copy can be linked to its private release channel on onsightor.com. */
    public static function canLink(): bool
    {
        return !is_demo() && edition() === 'full';
    }

    public static function privateKey(): string
    {
        return (string)Db::setting('private_update_key', '');
    }

    public static function setPrivateKey(string $key): void
    {
        $key = trim($key);
        if ($key !== '' && !preg_match('~^pk_[a-f0-9]{40}$~', $key)) throw new InvalidArgumentException('That is not a private update key (it starts with pk_).');
        Db::setSetting('private_update_key', $key);
        Db::setSetting('update_latest', '');
        Db::setSetting('update_checked', '0');
    }

    /** @return string[] extra request headers */
    private static function headers(): array
    {
        return edition() === 'full' && self::privateKey() !== '' ? ['X-Onsightor-Key: ' . self::privateKey()] : [];
    }

    public static function enabled(): bool
    {
        return self::supported() && Db::setting('update_check', '1') === '1';
    }

    private static function url(): string
    {
        return (string)config('update_url', 'https://onsightor.com/latest');
    }

    /** The newest version known from the last check, if it's newer than this install. */
    public static function available(): ?array
    {
        if (!self::enabled()) return null;
        $l = json_decode((string)Db::setting('update_latest', ''), true);
        return is_array($l) && isset($l['version']) && version_compare((string)$l['version'], APP_VERSION, '>') ? $l : null;
    }

    public static function lastChecked(): int
    {
        return (int)Db::setting('update_checked', '0');
    }

    /** Asks onsightor.com at most once a day (or now, with $force). Returns a line for the maintenance log. */
    public static function run(bool $force = false): string
    {
        if (!self::enabled()) return 'update check: off';
        if (!$force && self::lastChecked() > time() - 86400) return 'update check: done recently';
        Db::setSetting('update_checked', (string)time());
        $q = '?v=' . rawurlencode(APP_VERSION) . (edition() === 'full' ? '&e=full' : '');
        [$code, $body] = self::get(self::url() . $q, 65536, 8);
        if ($code === 403 && edition() === 'full') return 'update check: private key refused';
        $d = $code === 200 ? json_decode($body, true) : null;
        if (!is_array($d) || !preg_match('~^\d+\.\d+\.\d+$~', (string)($d['version'] ?? '')) || !self::trustedUrl((string)($d['url'] ?? ''))) {
            return 'update check: no answer (' . $code . ')';
        }
        $latest = [
            'version' => (string)$d['version'],
            'released' => mb_substr((string)($d['released'] ?? ''), 0, 40),
            'notes' => mb_substr((string)($d['notes'] ?? ''), 0, 4000),
            'url' => (string)$d['url'],
            'sha256' => preg_match('~^[a-f0-9]{64}$~', (string)($d['sha256'] ?? '')) ? (string)$d['sha256'] : '',
            'size' => max(0, (int)($d['size'] ?? 0)),
        ];
        Db::setSetting('update_latest', json_encode($latest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return 'update check: newest ' . $latest['version'] . (self::available() ? ' (update available)' : '');
    }

    /** Downloads would only ever come from the same site as the check (onsightor.com), over HTTPS. */
    private static function trustedUrl(string $u): bool
    {
        $check = parse_url(self::url());
        $p = parse_url($u);
        return is_array($p) && is_array($check) && isset($p['scheme'], $p['host'], $check['scheme'], $check['host'])
            && $p['scheme'] === $check['scheme'] && ($p['scheme'] === 'https' || in_array($p['host'], ['127.0.0.1', 'localhost'], true))
            && strtolower($p['host']) === strtolower($check['host']) && ($p['port'] ?? null) === ($check['port'] ?? null);
    }

    /**
     * Downloads the newest version into storage/updates/pending.zip and checks it (checksum, signature, every file).
     * Nothing is installed here; Updater::apply() does that after its own backups.
     */
    public static function download(): array
    {
        $l = self::available();
        if (!$l) throw new RuntimeException('There is no newer version to install.');
        if (!self::trustedUrl((string)$l['url'])) throw new RuntimeException('The update address is not on onsightor.com. Nothing was downloaded.');
        if ($l['size'] > self::MAX_BYTES) throw new RuntimeException('The update is larger than 30 MB. Download it from onsightor.com and upload it below.');
        $pending = Updater::dir() . '/pending.zip';
        @unlink($pending);
        [$code, $body] = self::get($l['url'], self::MAX_BYTES);
        if ($code !== 200 || $body === '') throw new RuntimeException('Could not download the update from onsightor.com (' . $code . '). Try again later, or download it and upload it below.');
        if ($l['sha256'] !== '' && !hash_equals($l['sha256'], hash('sha256', $body))) throw new RuntimeException('The download was damaged on the way (checksum mismatch). Nothing was changed. Try again.');
        if (file_put_contents($pending, $body) === false) throw new RuntimeException('Could not save the download in storage/updates (permissions). Nothing was changed.');
        try {
            $pkg = Updater::inspect($pending, true);   // downloads must be signed, private copies included
        } catch (Throwable $e) {
            @unlink($pending);
            throw $e;
        }
        if ((string)$pkg['manifest']['version'] !== $l['version']) { @unlink($pending); throw new RuntimeException('The download is not the announced version. Nothing was changed.'); }
        return $pkg;
    }

    /** @return array{0:int,1:string} */
    private static function get(string $url, int $max, int $timeout = 60): array
    {
        $ua = 'Onsightor/' . APP_VERSION;
        if (function_exists('curl_init')) {
            $buf = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => self::headers(),
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $max) {
                    $buf .= $chunk;
                    return strlen($buf) > $max ? 0 : strlen($chunk);   // stop oversized answers
                }]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return [strlen($buf) > $max ? 0 : $code, $buf];
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0, 'user_agent' => $ua, 'header' => implode("\r\n", self::headers())]]);
        $body = @file_get_contents($url, false, $ctx, 0, $max + 1);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) $code = (int)$m[1];
        return [is_string($body) && strlen($body) <= $max ? $code : 0, is_string($body) ? $body : ''];
    }
}

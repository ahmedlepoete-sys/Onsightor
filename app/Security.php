<?php
declare(strict_types=1);

final class Security
{
    public static function isHttps(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    }

    /** Headers for dashboard / installer pages. */
    public static function sendPageHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
        header('Cache-Control: no-store');
        if (!demo_indexable()) header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
        if (self::isHttps()) header('Strict-Transport-Security: max-age=31536000');
        header_remove('X-Powered-By');
    }

    /**
     * Real test: drop a temporary file in database/ and try to download it over HTTP.
     * @param string $publicUrl URL of the public/ folder (e.g. https://example.com/onsightor/public)
     * @return bool|null true = protected, false = downloadable, null = could not test
     */
    public static function probePrivate(string $publicUrl): ?bool
    {
        $token = bin2hex(random_bytes(8));
        $file = APP_ROOT . '/database/_probe-' . $token . '.txt';
        if (@file_put_contents($file, $token) === false) return null;
        $parts = parse_url(rtrim($publicUrl, '/'));
        if (!$parts || empty($parts['host'])) { @unlink($file); return null; }
        $scheme = $parts['scheme'] ?? 'https';
        $hostPort = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $appPath = rtrim(dirname($parts['path'] ?? '/public'), '/');
        if ($appPath === '\\' || $appPath === '.') $appPath = '';
        $url = $scheme . '://' . $hostPort . $appPath . '/database/_probe-' . $token . '.txt';
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $result = null;
        foreach ([true, false] as $local) {   // via this server first (no DNS/NAT issues), then the public address
            $body = null; $code = 0;
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_FOLLOWLOCATION => false];
                if ($local) $opts += [CURLOPT_RESOLVE => [$parts['host'] . ':' . $port . ':127.0.0.1'], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
                curl_setopt_array($ch, $opts);
                $body = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
            } elseif (!$local) {
                $ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true, 'follow_location' => 0]]);
                $body = @file_get_contents($url, false, $ctx);
                $hdr = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
                if (isset($hdr[0]) && preg_match('~\s(\d{3})\s~', $hdr[0], $m)) $code = (int)$m[1];
            }
            if ($code === 0) continue;
            $result = !($code === 200 && is_string($body) && str_contains($body, $token));
            break;
        }
        @unlink($file);
        return $result;
    }

    /** Checklist for Settings → Security. Each: [label, status ok|warn|bad, detail] */
    public static function checks(): array
    {
        $out = [];
        $https = self::isHttps();
        $out[] = ['HTTPS', $https ? 'ok' : 'bad', $https ? 'Dashboard is served over HTTPS (HSTS enabled).' : 'Use HTTPS so passwords and session cookies are encrypted.'];

        $uid = (int)($_SESSION['uid'] ?? 0);
        $st = Db::get()->prepare('SELECT totp_secret FROM admin_users WHERE id = ?'); $st->execute([$uid]);
        $tfa = (bool)$st->fetchColumn();
        $out[] = ['Two-factor sign-in', $tfa ? 'ok' : 'warn', $tfa ? 'Enabled.' : 'Recommended: protects you if your password leaks.'];

        $inst = is_file(APP_ROOT . '/public/install.php');
        $out[] = ['Installer removed', $inst ? 'warn' : 'ok', $inst ? 'public/install.php still exists (it is locked, but deleting it is cleaner).' : 'install.php is gone.'];

        if (ServerGuide::dataOutsideApp()) {
            $out[] = ['Database not downloadable', 'ok', 'Your data is kept outside the app folder (' . dirname((string)config('db_path')) . '), out of reach of the web.'];
        } else {
            $probe = self::probePrivate((string)config('app_url'));
            $out[] = ['Database not downloadable', $probe === true ? 'ok' : ($probe === false ? 'bad' : 'warn'),
                $probe === true ? 'Live test: a file in database/ could not be downloaded.'
                : ($probe === false ? 'Live test SUCCEEDED: anyone can download your data. ' . (ServerGuide::readsHtaccess()
                    ? 'Your host ignores the .htaccess files: ask them to allow .htaccess (AllowOverride All), or set the web root to the public folder.'
                    : 'Add this line to the site\'s nginx configuration: ' . ServerGuide::nginxLines(rtrim(dirname((string)parse_url((string)config('app_url'), PHP_URL_PATH) ?: '/public'), '/')) . ' — ' . implode(' ', ServerGuide::nginxSteps()))
                : 'Could not run the live test from the server. Check manually that /database/ returns 403 or 404.')];
        }

        $disp = filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) && ini_get('display_errors') !== 'stderr';
        $out[] = ['Errors hidden from visitors', 'ok', 'PHP errors are logged to storage/logs, never shown.' . ($disp ? ' (php.ini display_errors is on; the app turns it off for itself.)' : '')];

        $cfgPerm = @fileperms(APP_ROOT . '/config/config.php');
        $worldRead = $cfgPerm !== false && PHP_OS_FAMILY !== 'Windows' && ($cfgPerm & 0x0004);
        $out[] = ['Config file permissions', $worldRead ? 'warn' : 'ok', $worldRead ? 'config/config.php is readable by other server users. Run: chmod 640 config/config.php' : 'Only the site user can read config.php.'];

        $sdOk = session_save_path() === Auth::sessionDir();
        $out[] = ['Sign-in sessions', $sdOk ? 'ok' : 'warn', $sdOk
            ? 'Kept in storage/sessions, so you stay signed in for ' . intdiv(Auth::sessionSeconds(), 30 * 86400) . ' month(s).'
            : 'storage/sessions is not writable, so the server may sign you out within minutes. Make storage/ writable by the site user.'];

        $supported = PHP_VERSION_ID >= 80200;
        $out[] = ['PHP version', $supported ? 'ok' : 'bad', 'PHP ' . PHP_VERSION . ($supported ? '' : ' — please upgrade to 8.2+')];

        $keyAge = (int)Db::setting('password_changed_at', Db::setting('installed_at', (string)time()));
        $out[] = ['Password age', time() - $keyAge > 365 * 86400 ? 'warn' : 'ok', 'Last changed ' . View::ago($keyAge) . '.'];
        return $out;
    }
}

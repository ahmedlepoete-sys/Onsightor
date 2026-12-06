<?php
declare(strict_types=1);

final class Auth
{
    public const SESSION_MONTHS = [1, 2, 3, 6, 12];
    private const ROTATE_EVERY = 86400;   // a fresh session ID every day, so a stolen old cookie stops working

    /** How long a sign-in lasts, in seconds (Security → Stay signed in). */
    public static function sessionSeconds(): int
    {
        $m = 3;
        try { $m = (int)Db::setting('session_months', '3'); } catch (Throwable $e) {}
        if (!in_array($m, self::SESSION_MONTHS, true)) $m = 3;
        return $m * 30 * 86400;
    }

    /** Session files live in the app's own folder: the server's PHP clean-up deletes its shared ones after ~24 minutes. */
    public static function sessionDir(): string
    {
        return APP_ROOT . '/storage/sessions';
    }

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = Security::isHttps();
        $life = self::sessionSeconds();
        $dir = self::sessionDir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
        // __Host- prefix: browser only accepts it over HTTPS, for this exact host, path "/" — cannot be set by subdomains.
        session_name($https ? '__Host-pa_admin' : 'pa_admin');
        session_set_cookie_params(['lifetime' => $life, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string)$life);
        ini_set('session.gc_probability', '0');   // old files are removed by maintenance instead
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        session_start();
        $now = time();
        if (isset($_SESSION['uid'])) {
            $expired = ($now - ($_SESSION['login_at'] ?? 0)) > $life;
            if ($expired || !self::fingerprintValid()) {
                self::logout();
                session_start();
            } elseif ($now - ($_SESSION['rotated'] ?? 0) > self::ROTATE_EVERY || ($_SESSION['life'] ?? 0) !== $life) {
                // New ID; this also re-sends the cookie with the current expiry (e.g. after the setting changes).
                session_regenerate_id(true);
                $_SESSION['rotated'] = $now;
                $_SESSION['life'] = $life;
            }
        }
        $_SESSION['seen'] = $now;
    }

    /** Remove session files nobody used for longer than a sign-in can last. */
    public static function purgeSessions(): int
    {
        $n = 0; $cut = time() - self::sessionSeconds() - 86400;
        foreach (glob(self::sessionDir() . '/sess_*') ?: [] as $f) {
            if (@filemtime($f) < $cut && @unlink($f)) $n++;
        }
        return $n;
    }

    /** Sign out every browser except this one. */
    public static function signOutOthers(): void
    {
        Db::setSetting('session_epoch', bin2hex(random_bytes(8)));
        self::refreshFingerprint();
    }

    public static function check(): bool { return isset($_SESSION['uid']); }

    /** Session is bound to the current password hash: changing the password signs out every other session. */
    private static function fingerprint(string $passwordHash): string
    {
        return substr(hash_hmac('sha256', $passwordHash . (string)Db::setting('session_epoch', ''), (string)config('secret', '')), 0, 32);
    }

    private static function fingerprintValid(): bool
    {
        $st = Db::get()->prepare('SELECT password_hash FROM admin_users WHERE id = ?');
        $st->execute([(int)$_SESSION['uid']]);
        $h = $st->fetchColumn();
        return $h !== false && hash_equals(self::fingerprint((string)$h), (string)($_SESSION['fp'] ?? ''));
    }

    public static function clientKey(): string
    {
        return substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . config('secret', '')), 0, 20);
    }

    private static function user(int $id): ?array
    {
        $st = Db::get()->prepare('SELECT * FROM admin_users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    // ---- sign-in lockout: after N failed attempts (password or code), this browser's network address
    // is blocked for M minutes. Both are set on the Security page. Only a hash of the address is kept.
    public const LOCK_ATTEMPTS = [3, 20, 5];      // min, max, default
    public const LOCK_MINUTES  = [1, 1440, 15];

    public static function lockAttempts(): int
    {
        [$lo, $hi, $def] = self::LOCK_ATTEMPTS;
        return max($lo, min($hi, (int)Db::setting('login_max_attempts', (string)$def)));
    }

    public static function lockMinutes(): int
    {
        [$lo, $hi, $def] = self::LOCK_MINUTES;
        return max($lo, min($hi, (int)Db::setting('login_lock_minutes', (string)$def)));
    }

    /** @return array{0:int,1:int} [failed attempts counted, time of the last one] */
    private static function failures(?int $now = null): array
    {
        $now ??= time();
        $st = Db::get()->prepare('SELECT n, win FROM rate_limits WHERE k = ?');
        $st->execute(['lockout:' . self::clientKey()]);
        $r = $st->fetch();
        if (!$r) return [0, 0];
        // A run of failures is forgotten once a full lock period passes without a new one.
        if ($now - (int)$r['win'] >= self::lockMinutes() * 60) return [0, 0];
        return [(int)$r['n'], (int)$r['win']];
    }

    /** Seconds until this client may try again; 0 when not locked. */
    public static function lockedFor(?int $now = null): int
    {
        $now ??= time();
        [$n, $last] = self::failures($now);
        if ($n < self::lockAttempts()) return 0;
        return max(0, $last + self::lockMinutes() * 60 - $now);
    }

    public static function lockMessage(int $secs): string
    {
        $m = (int)ceil($secs / 60);
        return 'Too many failed sign-in attempts. Try again in ' . ($m <= 1 ? '1 minute' : $m . ' minutes') . '.';
    }

    /** Count a failure; returns the message to show (with attempts left, or the lock notice). */
    private static function fail(string $msg, string $who, ?int $now = null): string
    {
        $now ??= time();
        [$n] = self::failures($now);
        $n++;
        Db::get()->prepare('INSERT INTO rate_limits(k, win, n) VALUES(?, ?, ?)
            ON CONFLICT(k) DO UPDATE SET n = excluded.n, win = excluded.win')->execute(['lockout:' . self::clientKey(), $now, $n]);
        $max = self::lockAttempts();
        app_log('Failed sign-in (' . $n . '/' . $max . ') for "' . mb_substr($who, 0, 40) . '" from ' . self::clientKey());
        if ($n >= $max) {
            unset($_SESSION['pending']);
            app_log('Sign-in locked for ' . self::lockMinutes() . ' min for ' . self::clientKey());
            if (class_exists('Alerts') && Alerts::configured()) {
                try { Alerts::send('🔒 <b>Analytics sign-in locked</b>' . "\n" . $n . ' failed attempts in a row. That address is blocked for ' . self::lockMinutes() . ' minutes.'); } catch (Throwable $e) {}
            }
            return self::lockMessage(self::lockMinutes() * 60);
        }
        $left = $max - $n;
        return $msg . ($left <= 2 ? ' ' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left before sign-in is blocked for ' . self::lockMinutes() . ' minutes.' : '');
    }

    private static function clearFailures(): void
    {
        Db::get()->prepare('DELETE FROM rate_limits WHERE k IN (?, ?)')->execute(['lockout:' . self::clientKey(), 'login:' . self::clientKey()]);
    }

    /** @return string|null error message; null on success; '2fa' when a code is needed next. */
    public static function attempt(string $user, string $pass): ?string
    {
        if ($wait = self::lockedFor()) return self::lockMessage($wait);
        // Backstop against floods of requests, separate from the lockout.
        if (!Db::rateLimit('login:' . self::clientKey(), 30, 900)) return self::lockMessage(900);
        $st = Db::get()->prepare('SELECT * FROM admin_users WHERE username = ?');
        $st->execute([$user]);
        $row = $st->fetch();
        // The free version has one account: the one created by the installer.
        if ($row && !has_premium() && (int)$row['id'] !== (int)Db::get()->query('SELECT MIN(id) FROM admin_users')->fetchColumn()) $row = false;
        $hash = $row['password_hash'] ?? password_hash(random_bytes(8), PASSWORD_DEFAULT);
        if (!password_verify($pass, $hash) || !$row) {
            return self::fail('Incorrect username or password.', $user);
        }
        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            Db::get()->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $row['id']]);
            $row = self::user((int)$row['id']);
        }
        if (!empty($row['totp_secret'])) {
            session_regenerate_id(true);
            $_SESSION['pending'] = ['uid' => (int)$row['id'], 'at' => time()];
            return '2fa';
        }
        self::complete($row);
        return null;
    }

    public static function pending2fa(): bool
    {
        return isset($_SESSION['pending']) && time() - $_SESSION['pending']['at'] < 300;
    }

    /** Second step: 6-digit code from the app, or a one-time recovery code. */
    public static function verify2fa(string $code): ?string
    {
        if (!self::pending2fa()) { unset($_SESSION['pending']); return 'Session expired. Sign in again.'; }
        if ($wait = self::lockedFor()) { unset($_SESSION['pending']); return self::lockMessage($wait); }
        if (!Db::rateLimit('login:' . self::clientKey(), 30, 900)) return self::lockMessage(900);
        $row = self::user((int)$_SESSION['pending']['uid']);
        if (!$row || empty($row['totp_secret'])) return 'Sign in again.';
        $code = trim($code);
        $step = Totp::verify($row['totp_secret'], $code, (int)$row['totp_last']);
        if ($step !== null) {
            Db::get()->prepare('UPDATE admin_users SET totp_last = ? WHERE id = ?')->execute([$step, $row['id']]);
        } elseif (preg_match('~^[a-f0-9]{5}-?[a-f0-9]{5}$~i', $code)) {
            $norm = strtolower(substr(str_replace('-', '', $code), 0, 5) . '-' . substr(str_replace('-', '', $code), 5));
            $hashes = json_decode((string)$row['recovery_codes'], true) ?: [];
            $used = null;
            foreach ($hashes as $i => $h) if (password_verify($norm, $h)) { $used = $i; break; }
            if ($used === null) return self::fail('Invalid code.', $row['username']);
            unset($hashes[$used]);
            Db::get()->prepare('UPDATE admin_users SET recovery_codes = ? WHERE id = ?')->execute([json_encode(array_values($hashes)), $row['id']]);
            View::flash('You used a recovery code. ' . count($hashes) . ' left — generate new ones in Settings if you are running low.', 'warn');
        } else {
            return self::fail('Invalid code.', $row['username']);
        }
        unset($_SESSION['pending']);
        self::complete($row);
        return null;
    }

    private static function complete(array $row): void
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$row['id'];
        $_SESSION['login_at'] = time();
        $_SESSION['rotated'] = time();
        $_SESSION['life'] = self::sessionSeconds();
        $_SESSION['fp'] = self::fingerprint($row['password_hash']);
        $_SESSION['prev_login'] = $row['last_login_at'] ? (int)$row['last_login_at'] : null;
        unset($_SESSION['csrf']);
        Db::get()->prepare('UPDATE admin_users SET last_login_at = ? WHERE id = ?')->execute([time(), $row['id']]);
        self::clearFailures();
    }

    /** Re-check the password before sensitive actions (updates, 2FA changes). */
    public static function confirmPassword(string $pass): bool
    {
        if (!Db::rateLimit('reauth:' . self::clientKey(), 10, 900)) return false;
        $row = self::user((int)($_SESSION['uid'] ?? 0));
        return $row && password_verify($pass, $row['password_hash']);
    }

    public static function currentUser(): ?array
    {
        return isset($_SESSION['uid']) ? self::user((int)$_SESSION['uid']) : null;
    }

    /** After the user changes their password: keep this session valid, all others become invalid. */
    public static function refreshFingerprint(): void
    {
        $row = self::user((int)$_SESSION['uid']);
        if ($row) $_SESSION['fp'] = self::fingerprint($row['password_hash']);
        session_regenerate_id(true);
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        session_destroy();
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . h(self::csrfToken()) . '">';
    }

    public static function verifyCsrf(): bool
    {
        $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        return is_string($t) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
    }
}

<?php
declare(strict_types=1);

/**
 * Works out how this copy is hosted (web server, control panel, own site or subfolder) so the installer and the
 * Security page can say exactly what to do, and finds a folder outside the website for the data when the app's
 * own folder is reachable from the web.
 */
final class ServerGuide
{
    public static function server(): string
    {
        $s = strtolower((string)($_SERVER['SERVER_SOFTWARE'] ?? ''));
        foreach (['litespeed', 'apache', 'nginx', 'caddy'] as $n) if (str_contains($s, $n)) return $n;
        return 'other';
    }

    /** .htaccess files protect the private folders by themselves on these. */
    public static function readsHtaccess(): bool
    {
        return in_array(self::server(), ['apache', 'litespeed'], true);
    }

    public static function docRoot(): string
    {
        return rtrim((string)(realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: ''), '/');
    }

    /** Control panel guessed from the folder layout. */
    public static function panel(?string $path = null): string
    {
        $p = $path ?? (self::docRoot() ?: APP_ROOT);
        return match (true) {
            (bool)preg_match('~^/home/[^/]+/htdocs/~', $p) => 'cloudpanel',
            (bool)preg_match('~^/var/www/vhosts/~', $p) => 'plesk',
            (bool)preg_match('~^/www/wwwroot/~', $p) => 'aapanel',
            (bool)preg_match('~^/home/[^/]+/web/[^/]+/public_html~', $p) => 'hestia',
            (bool)preg_match('~^/home/[^/]+/webapps/~', $p) => 'runcloud',
            (bool)preg_match('~^/home/[^/]+/public_html~', $p) => 'cpanel',
            (bool)preg_match('~^/home/[^/]+/domains/[^/]+/public_html~', $p) => 'shared',
            default => 'other',
        };
    }

    /** URL path of the app folder (the folder that holds public/), e.g. "/test", or "" at the site's root. */
    public static function appPath(): string
    {
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/public/index.php'));
        $p = rtrim(dirname(dirname($script)), '/');
        return $p === '.' ? '' : $p;
    }

    /** Is the app folder itself inside the web root (so app/, database/, storage/ have web addresses)? */
    public static function appExposed(): bool
    {
        $root = self::docRoot();
        $app = rtrim((string)(realpath(APP_ROOT) ?: APP_ROOT), '/');
        return $root !== '' && ($app === $root || str_starts_with($app . '/', $root . '/'));
    }

    /** nginx lines that block the private folders of this copy. */
    public static function nginxLines(?string $appPath = null): string
    {
        $p = preg_quote($appPath ?? self::appPath(), '~');
        return "location ~ ^{$p}/(app|config|database|storage|cron|deploy)(/|\$) { deny all; return 404; }";
    }

    /** Where to paste the nginx lines, for the panel in use. @return string[] steps */
    public static function nginxSteps(?string $panel = null): array
    {
        return match ($panel ?? self::panel()) {
            'cloudpanel' => ['In CloudPanel, open Sites → your site → Vhost.',
                'Find the line {{settings}} (in the server block that listens on 443) and paste the line on a new line right after it, not inside another { } block.',
                'Click Save. If CloudPanel says the Vhost is not valid, the line ended up inside another block: undo and try again.'],
            'plesk' => ['In Plesk, open Websites & Domains → your domain → Apache & nginx Settings (or Hosting & DNS → Apache & nginx).',
                'Paste the line into "Additional nginx directives".', 'Click OK.'],
            'aapanel' => ['In aaPanel, open Website → your site → Conf (configuration file).',
                'Paste the line inside the server { } block, on a new line right after the root line.', 'Click Save.'],
            'runcloud' => ['In RunCloud (or Ploi / Forge), open your web app → NGINX Config, and add a custom config of type "location.root" (Ploi/Forge: edit the nginx configuration).',
                'Paste the line, then save.'],
            'hestia' => ['HestiaCP has no field for extra nginx lines in the web interface. Ask your server admin to add the line to a custom nginx include for this domain, or install Onsightor on its own subdomain with its folder as the web root.'],
            default => ['Open your site\'s nginx configuration (the server { } block for this domain).',
                'Paste the line inside the server block, before the first location block, then reload nginx (nginx -t && systemctl reload nginx).'],
        };
    }

    /**
     * A data folder outside the website: next to the user's home rather than under the web root.
     * Returns a new, writable folder path, or null when the host doesn't allow it.
     */
    public static function outsideDataDir(): ?string
    {
        $root = self::docRoot();
        if ($root === '') return null;
        $cands = [];
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $pw = @posix_getpwuid(posix_geteuid());
            if (!empty($pw['dir'])) $cands[] = (string)$pw['dir'];
        }
        if ($h = getenv('HOME')) $cands[] = (string)$h;
        if (preg_match('~^(/home/[^/]+)/~', $root, $m)) $cands[] = $m[1];
        if (preg_match('~^(/var/www/vhosts/[^/]+)/~', $root, $m)) $cands[] = $m[1];
        $cands[] = dirname($root);
        foreach (array_unique($cands) as $c) {
            $real = @realpath($c);
            if (!$real || $real === '/' || !@is_dir($real) || !@is_writable($real)) continue;
            if (str_starts_with($real . '/', $root . '/')) continue;              // must not be under the web root
            if (in_array(basename($real), ['public_html', 'htdocs', 'www', 'httpdocs', 'wwwroot', 'web', 'html'], true)) continue;
            // One folder per app copy, so reloading the installer reuses it (it's outside the web, so it needn't be secret).
            $dir = $real . '/onsightor-data-' . substr(sha1((string)(realpath(APP_ROOT) ?: APP_ROOT)), 0, 6);
            if (!self::makeData($dir)) continue;
            return $dir;
        }
        return null;
    }

    /** Creates the data folder layout and proves it can be written. */
    public static function makeData(string $dir): bool
    {
        foreach (['database', 'storage/logs', 'storage/backups', 'storage/updates', 'storage/favicons', 'storage/recordings', 'storage/sessions'] as $d) {
            if (!is_dir("$dir/$d") && !@mkdir("$dir/$d", 0750, true)) return false;
        }
        $t = "$dir/database/.write-test";
        if (@file_put_contents($t, 'ok') !== 2) return false;
        @unlink($t);
        @file_put_contents("$dir/README.txt", "Onsightor data: database, backups, logs and sessions.\nKeep it outside the website. When moving servers, copy this folder too; config/config.php says where it is.\n");
        return true;
    }

    /** Is the data of this install (database and storage) outside the app's folder? */
    public static function dataOutsideApp(): bool
    {
        $db = dirname((string)config('db_path', APP_ROOT . '/database/x'));
        $app = rtrim((string)(realpath(APP_ROOT) ?: APP_ROOT), '/');
        $inApp = fn(string $p) => str_starts_with(rtrim((string)(realpath($p) ?: $p), '/') . '/', $app . '/');
        return !$inApp($db) && !$inApp(storage_dir());
    }
}

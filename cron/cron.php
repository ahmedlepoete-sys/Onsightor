<?php
/**
 * Background jobs. Run it EVERY HOUR (needed for Telegram alerts). Each job decides itself whether it is due:
 *   - maintenance (retention, salts, backup, optimise): once a day
 *   - Google Search Console keywords: every 6 hours per website
 *   - GeoIP database: checked daily, downloaded when DB-IP publishes a new month (if enabled)
 *   - daily summary tables (fast long periods): every run, a few minutes at most
 *   - website favicons: fetched when a site is added; missing ones retried every 6 h, others refreshed weekly
 *   - cloud backups (Dropbox, S3-compatible, FTP/SFTP): hourly, daily or weekly, as set on the Backups page
 *   - Telegram: "tracking stopped" alerts every run, weekly summary on Monday morning
 *
 * CloudPanel: Sites → your site → Cron Jobs → add (every hour at minute 17):
 *   17 * * * *  php /home/USER/htdocs/SITE/onsightor/cron/cron.php >/dev/null 2>&1
 * Options: --force (run daily jobs now), --no-backup, --no-gsc
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/app/bootstrap.php';
if (!is_installed()) { fwrite(STDERR, "Not installed\n"); exit(1); }
@set_time_limit(0);

$force = in_array('--force', $argv, true);
$out = [];
Db::setSetting('last_cron_at', (string)time());

if ($force || Maintenance::dueLazy()) {
    try { array_push($out, ...Maintenance::run(!in_array('--no-backup', $argv, true))); } catch (Throwable $e) { $out[] = 'maintenance failed: ' . $e->getMessage(); }
}
if (has_premium() && !in_array('--no-gsc', $argv, true)) {
    foreach (Sites::all() as $s) {
        if ($force ? (Gsc::configured() && !empty($s['gsc_property'])) : Gsc::dueLazy($s)) {
            try { $out[] = 'GSC ' . $s['domain'] . ': ' . Gsc::syncSite($s) . ' rows'; } catch (Throwable $e) { $out[] = 'GSC ' . $s['domain'] . ' failed: ' . $e->getMessage(); }
        }
    }
}
if (Ping::due()) { try { $out[] = Ping::run(); } catch (Throwable $e) { $out[] = 'install report failed: ' . $e->getMessage(); } }
if (!in_array('--no-backup', $argv, true) && ($force ? CloudBackup::ready() : CloudBackup::due())) {
    try { $out[] = CloudBackup::run(); } catch (Throwable $e) { $out[] = 'cloud backup failed: ' . $e->getMessage(); }
}
if ($force ? GeoUpdate::mode() !== 'off' : GeoUpdate::due()) {
    try { $out[] = GeoUpdate::run(); } catch (Throwable $e) { $out[] = 'GeoIP update failed: ' . $e->getMessage(); }
}
array_push($out, ...(new Aggregator())->catchUpAll(240.0));   // daily summaries for fast long periods
array_push($out, ...Favicons::refreshDue($force));
$n = Favicons::prefetchRefs(60);   // icons of new referring sites, so dashboards show them instantly
if ($n) $out[] = "Fetched $n referrer icon(s)";   // website icons: missing ones every 6 h, others weekly
array_push($out, ...Alerts::run());

foreach ($out as $line) echo $line, "\n";

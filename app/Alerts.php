<?php
declare(strict_types=1);

/**
 * Telegram notifications (free, reliable, no mail server needed):
 *  - "Tracking stopped": a site that normally receives data has had no hit for N hours (+ a message when it's back)
 *  - Weekly summary on Monday morning (your dashboard timezone)
 * Runs from the hourly cron job.
 */
final class Alerts
{
    /** @var callable|null fn(string $url, array $post): array{0:int,1:string} — injectable for tests */
    public static $transport = null;

    public static function configured(): bool
    {
        return Db::setting('tg_token', '') !== '' && Db::setting('tg_chat', '') !== '';
    }

    public static function validToken(string $t): bool
    {
        return (bool)preg_match('~^\d{5,15}:[A-Za-z0-9_-]{30,60}$~', $t);
    }

    private static function call(string $token, string $method, array $post = []): array
    {
        $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
        if (self::$transport) { [$code, $body] = (self::$transport)($url, $post); }
        else {
            if (!function_exists('curl_init')) throw new RuntimeException('The PHP curl extension is needed for Telegram.');
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($body === false) throw new RuntimeException('Could not reach Telegram: ' . $err);
        }
        $j = json_decode((string)$body, true);
        if ($code !== 200 || empty($j['ok'])) throw new RuntimeException('Telegram: ' . ($j['description'] ?? "HTTP $code"));
        return $j['result'] ?? [];
    }

    /** Find the chat of whoever last wrote to the bot (you send it any message first). */
    public static function detectChat(string $token): ?array
    {
        $updates = self::call($token, 'getUpdates');
        for ($i = count($updates) - 1; $i >= 0; $i--) {
            $chat = $updates[$i]['message']['chat'] ?? ($updates[$i]['channel_post']['chat'] ?? null);
            if ($chat) return ['id' => (string)$chat['id'], 'name' => trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? '')) ?: ($chat['title'] ?? (string)$chat['id'])];
        }
        return null;
    }

    public static function send(string $html, ?string $token = null, ?string $chat = null): void
    {
        $token ??= (string)Db::setting('tg_token', '');
        $chat ??= (string)Db::setting('tg_chat', '');
        if ($token === '' || $chat === '') throw new RuntimeException('Telegram is not set up.');
        foreach (self::split($html) as $part) {
            self::call($token, 'sendMessage', ['chat_id' => $chat, 'text' => $part, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true']);
        }
    }

    /** Telegram messages are limited to 4096 characters: split on lines. */
    private static function split(string $s): array
    {
        if (mb_strlen($s) <= 4000) return [$s];
        $parts = []; $cur = '';
        foreach (explode("\n", $s) as $line) {
            if (mb_strlen($cur) + mb_strlen($line) + 1 > 4000) { $parts[] = $cur; $cur = ''; }
            $cur .= ($cur === '' ? '' : "\n") . $line;
        }
        if ($cur !== '') $parts[] = $cur;
        return $parts;
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    private static function hours(int $s): string
    {
        return $s < 7200 ? intdiv($s, 60) . ' min' : ($s < 172800 ? intdiv($s, 3600) . ' h' : intdiv($s, 86400) . ' days');
    }

    /** "Tracking stopped" and "back" messages. @return string[] log */
    public static function checkStopped(?int $now = null): array
    {
        $now ??= time();
        $log = [];
        $default = (int)Db::setting('alert_hours', '24');
        foreach (Sites::all() as $s) {
            $hours = $s['alert_hours'] !== null ? (int)$s['alert_hours'] : $default;
            $last = (int)($s['last_event_at'] ?? 0);
            if ($hours <= 0 || $last === 0) continue;               // disabled, or never received data
            $silent = $now - $last;
            if (empty($s['alert_sent_at']) && $silent > $hours * 3600) {
                self::send("⚠️ <b>" . self::e($s['name']) . "</b> (" . self::e($s['domain']) . ")\nNo analytics data for " . self::hours($silent)
                    . ".\nLast hit: " . date('j M Y, H:i', $last) . ".\n\nCheck that the tracking code is still on the site and that the site is up.");
                Db::get()->prepare('UPDATE websites SET alert_sent_at = ? WHERE id = ?')->execute([$now, $s['id']]);
                $log[] = 'alert sent: ' . $s['domain'];
            } elseif (!empty($s['alert_sent_at']) && $last > (int)$s['alert_sent_at']) {
                self::send("✅ <b>" . self::e($s['name']) . "</b> is receiving data again (since " . date('j M, H:i', $last) . ').');
                Db::get()->prepare('UPDATE websites SET alert_sent_at = NULL WHERE id = ?')->execute([$s['id']]);
                $log[] = 'recovery sent: ' . $s['domain'];
            }
        }
        return $log;
    }

    private static function pct(float $cur, float $prev): string
    {
        if ($prev == 0) return $cur > 0 ? ' (new)' : '';
        $p = ($cur - $prev) / $prev * 100;
        return ' (' . ($p >= 0 ? '+' : '') . number_format($p, 0) . '%)';
    }

    /** Build the weekly summary text (last 7 full days vs the 7 before). */
    public static function weeklyText(?int $now = null): string
    {
        $now ??= time();
        $lines = ['📊 <b>Weekly analytics summary</b>'];
        foreach (Sites::all() as $s) {
            $tz = new DateTimeZone($s['timezone']);
            $end = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
            $t = $end->getTimestamp(); $f = $end->modify('-7 days')->getTimestamp(); $pf = $end->modify('-14 days')->getTimestamp();
            $st = new Stats((int)$s['id']);
            $k = $st->kpis($f, $t); $p = $st->kpis($pf, $f);
            $lines[] = '';
            $lines[] = '<b>' . self::e($s['name']) . '</b>';
            $lines[] = 'Visitors: ' . number_format($k['visitors']) . self::pct($k['visitors'], $p['visitors'])
                . ' · Pageviews: ' . number_format($k['pageviews']) . self::pct($k['pageviews'], $p['pageviews']);
            if ($k['pageviews'] === 0) { $lines[] = '<i>No visits this week.</i>'; continue; }
            $src = $st->report('sources', $f, $t, 3);
            if ($src) $lines[] = 'Top sources: ' . self::e(implode(', ', array_map(fn($r) => $r['label'] . ' ' . $r['sessions'], $src)));
            $pg = $st->report('pages', $f, $t, 3);
            if ($pg) $lines[] = 'Top pages: ' . self::e(implode(', ', array_map(fn($r) => $r['label'] . ' ' . $r['pageviews'], $pg)));
            $ai = $st->report('ai', $f, $t, 3);
            if ($ai) $lines[] = 'AI assistants: ' . self::e(implode(', ', array_map(fn($r) => $r['label'] . ' ' . $r['sessions'], $ai)));
            foreach (array_slice(Goals::all((int)$s['id']), 0, 5) as $g) {
                $gs = $st->goalSummary($g, $f, $t); $gp = $st->goalSummary($g, $pf, $f);
                $lines[] = '🎯 ' . self::e($g['name']) . ': ' . $gs['conversions'] . self::pct($gs['conversions'], $gp['conversions']) . ' · ' . $gs['rate'] . '%';
            }
            if (!empty($s['gsc_property'])) {
                $ss = new SearchStats((int)$s['id'], $tz);
                $sk = $ss->kpis($f, $t); $sp = $ss->kpis($pf, $f);
                if ($sk['impressions'] > 0) $lines[] = '🔎 Google: ' . number_format($sk['clicks']) . ' clicks' . self::pct($sk['clicks'], $sp['clicks'])
                    . ', position ' . $sk['position'];
            }
        }
        $url = rtrim((string)config('app_url'), '/');
        if ($url) $lines[] = "\n" . self::e($url);
        return implode("\n", $lines);
    }

    /** Send the summary once per week, Monday from 08:00 (dashboard timezone). */
    public static function weekly(?int $now = null): array
    {
        $now ??= time();
        if (Db::setting('weekly_summary', '1') !== '1') return [];
        $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone((string)config('timezone', 'UTC')));
        if ($local->format('N') !== '1' || (int)$local->format('G') < 8) return [];
        $week = $local->format('o-W');
        if (Db::setting('weekly_sent', '') === $week) return [];
        self::send(self::weeklyText($now));
        Db::setSetting('weekly_sent', $week);
        return ['weekly summary sent'];
    }

    /** Everything, never throws. */
    public static function run(?int $now = null): array
    {
        if (!self::configured()) return [];
        $log = [];
        foreach (['checkStopped', 'weekly'] as $fn) {
            try { array_push($log, ...self::$fn($now)); }
            catch (Throwable $e) { $log[] = "telegram $fn failed: " . $e->getMessage(); app_log('Alerts: ' . $e->getMessage()); }
        }
        return $log;
    }
}

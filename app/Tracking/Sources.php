<?php
declare(strict_types=1);

/**
 * Classifies a visit into a channel. Precedence (first match wins):
 *   paid → email → ai → search → social → referral → direct
 */
final class Sources
{
    private static ?array $lists = null;

    public static function lists(): array
    {
        return self::$lists ??= require APP_ROOT . '/config/sources.php';
    }

    private static function matchDomain(string $domain, array $map): ?string
    {
        if ($domain === '') return null;
        foreach ($map as $key => $name) {
            if (!str_contains($key, '.')) {
                // bare brand key (google, yandex): match brand.tld or sub.brand.tld
                if (preg_match('~(^|\.)' . preg_quote($key, '~') . '\.[a-z.]{2,8}$~', $domain)) return $name;
                continue;
            }
            if ($domain === $key || str_ends_with($domain, '.' . $key)) return $name;
        }
        return null;
    }

    private static function matchUtm(string $utm, array $map): ?string
    {
        if ($utm === '') return null;
        $u = strtolower($utm);
        foreach ($map as $key => $name) {
            if ($u === $key || $u === strtolower($name) || (str_contains($key, '.') && str_ends_with($u, '.' . $key))) return $name;
        }
        // bare brand keys like "google"
        $first = preg_replace('~\..*$~', '', $u);
        foreach ($map as $key => $name) if ($first === $key) return $name;
        return null;
    }

    /**
     * @param string $refDomain referrer domain without www ('' if none or internal)
     * @param array  $utm       ['source'=>..,'medium'=>..]
     * @return array{0:string,1:?string} [channel, friendly source name]
     */
    /** Android apps send "android-app://<package>/" as referrer: map common packages to their website. */
    public const ANDROID_APPS = [
        'com.google.android.googlequicksearchbox' => 'google.com', 'com.google.android.gm' => 'mail.google.com',
        'com.google.android.youtube' => 'youtube.com', 'com.google.android.apps.searchlite' => 'google.com',
        'com.google.android.apps.bard' => 'gemini.google.com', 'com.openai.chatgpt' => 'chatgpt.com',
        'com.facebook.katana' => 'facebook.com', 'com.facebook.lite' => 'facebook.com', 'com.facebook.orca' => 'messenger.com',
        'com.instagram.android' => 'instagram.com', 'com.whatsapp' => 'whatsapp.com', 'com.whatsapp.w4b' => 'whatsapp.com',
        'org.telegram.messenger' => 't.me', 'org.thunderdog.challegram' => 't.me', 'com.twitter.android' => 'x.com',
        'com.linkedin.android' => 'linkedin.com', 'com.reddit.frontpage' => 'reddit.com', 'com.pinterest' => 'pinterest.com',
        'com.zhiliaoapp.musically' => 'tiktok.com', 'com.ss.android.ugc.trill' => 'tiktok.com', 'com.snapchat.android' => 'snapchat.com',
        'com.microsoft.bing' => 'bing.com', 'com.duckduckgo.mobile.android' => 'duckduckgo.com', 'ru.yandex.searchplugin' => 'yandex.ru',
        'com.microsoft.office.outlook' => 'outlook.live.com', 'com.yahoo.mobile.client.android.mail' => 'mail.yahoo.com',
        'com.discord' => 'discord.com', 'com.quora.android' => 'quora.com',
    ];

    /** Referrer URL → host, understanding android-app:// referrers ('' if none). */
    public static function refHost(string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') return '';
        if (stripos($ref, 'android-app://') === 0) {
            $pkg = strtolower((string)parse_url($ref, PHP_URL_HOST));
            return self::ANDROID_APPS[$pkg] ?? ($pkg !== '' ? mb_substr($pkg, 0, 120) : '');
        }
        $h = strtolower((string)parse_url($ref, PHP_URL_HOST));
        return (string)preg_replace('~^www\.~', '', $h);
    }

    public static function classify(string $refDomain, array $utm, bool $hasClickId, ?string $socialClick = null): array
    {
        $L = self::lists();
        $src = strtolower(trim($utm['source'] ?? ''));
        $med = strtolower(trim($utm['medium'] ?? ''));

        $refName = null;
        foreach (['ai', 'search', 'social', 'email'] as $cat) {
            $refName ??= self::matchDomain($refDomain, $L[$cat]);
        }
        $utmName = null;
        foreach (['ai', 'search', 'social', 'email'] as $cat) {
            $utmName ??= self::matchUtm($src, $L[$cat]);
        }
        $name = $utmName ?? $refName ?? ($src !== '' ? $src : ($refDomain !== '' ? $refDomain : null));

        if ($hasClickId || in_array($med, $L['paid_mediums'], true)) return ['paid', $name];
        if (in_array($med, $L['email_mediums'], true) || self::matchUtm($src, $L['email']) || self::matchDomain($refDomain, $L['email'])) {
            return ['email', $name];
        }
        foreach (['ai', 'search', 'social'] as $cat) {
            if (($u = self::matchUtm($src, $L[$cat])) !== null) return [$cat, $u];
        }
        foreach (['ai', 'search', 'social'] as $cat) {
            if (($r = self::matchDomain($refDomain, $L[$cat])) !== null) return [$cat, $r];
        }
        if ($socialClick !== null && $src === '') return ['social', $socialClick];   // e.g. fbclid from the Facebook app, no referrer
        if (in_array($med, $L['social_mediums'], true)) return ['social', $name];
        if ($src !== '' || $refDomain !== '') return ['referral', $name];
        return ['direct', null];
    }
}

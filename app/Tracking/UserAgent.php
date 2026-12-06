<?php
declare(strict_types=1);

final class UserAgent
{
    private const BOT_RE = '~bot\b|bot/|crawl|spider|slurp|scrape|headless|phantomjs|puppeteer|playwright|selenium|'
        . 'lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|statuscake|curl/|wget/|python-|python/|httpx|aiohttp|'
        . 'java/|okhttp|go-http|axios/|node-fetch|undici|libwww|guzzle|postman|insomnia|facebookexternalhit|'
        . 'meta-externalagent|embedly|preview|whatsapp|telegrambot|discordbot|slackbot|skypeuripreview|bingpreview|'
        . 'yandex|baiduspider|petalbot|bytespider|gptbot|chatgpt-user|oai-searchbot|claudebot|claude-web|anthropic|'
        . 'perplexitybot|ccbot|amazonbot|applebot|semrush|ahrefs|mj12|dotbot|screaming frog|seznambot|rogerbot~i';

    public static function isBot(string $ua): bool
    {
        if ($ua === '' || strlen($ua) < 20 || strlen($ua) > 1000) return true;
        return (bool)preg_match(self::BOT_RE, $ua);
    }

    /**
     * In-app browsers often open pages with no referrer. When that happens the app itself tells us where the
     * visitor came from. @return array{0:string,1:string}|null [channel, source]
     */
    public static function inAppSource(string $ua): ?array
    {
        return match (true) {
            (bool)preg_match('~ GSA/~', $ua)                          => ['search', 'Google app'],
            (bool)preg_match('~Instagram~', $ua)                      => ['social', 'Instagram'],
            (bool)preg_match('~FBAN|FBAV~', $ua)                      => ['social', 'Facebook'],
            (bool)preg_match('~BytedanceWebview|musical_ly|TikTok~i', $ua) => ['social', 'TikTok'],
            (bool)preg_match('~Snapchat~', $ua)                       => ['social', 'Snapchat'],
            (bool)preg_match('~LinkedInApp~', $ua)                    => ['social', 'LinkedIn'],
            (bool)preg_match('~Pinterest~', $ua)                      => ['social', 'Pinterest'],
            (bool)preg_match('~Twitter for|TwitterAndroid~', $ua)     => ['social', 'X (Twitter)'],
            default                                                   => null,
        };
    }

    /** @return array{device:string,browser:string,os:string} */
    public static function parse(string $ua, ?int $screenW = null): array
    {
        $browser = match (true) {
            (bool)preg_match('~Edg(e|A|iOS)?/~', $ua)        => 'Edge',
            (bool)preg_match('~OPR/|Opera~', $ua)            => 'Opera',
            (bool)preg_match('~SamsungBrowser~', $ua)        => 'Samsung Internet',
            (bool)preg_match('~YaBrowser~', $ua)             => 'Yandex Browser',
            (bool)preg_match('~UCBrowser~', $ua)             => 'UC Browser',
            (bool)preg_match('~Vivaldi~', $ua)               => 'Vivaldi',
            (bool)preg_match('~Brave~', $ua)                 => 'Brave',
            (bool)preg_match('~FBAN|FBAV|Instagram~', $ua)   => 'In-app (Meta)',
            (bool)preg_match('~ GSA/~', $ua)                 => 'Google app',
            (bool)preg_match('~BytedanceWebview|musical_ly|TikTok~i', $ua) => 'TikTok',
            (bool)preg_match('~Snapchat~', $ua)              => 'Snapchat',
            (bool)preg_match('~LinkedInApp~', $ua)           => 'LinkedIn',
            (bool)preg_match('~Pinterest~', $ua)             => 'Pinterest',
            (bool)preg_match('~Twitter for|TwitterAndroid~', $ua) => 'X',
            (bool)preg_match('~ Line/~', $ua)                => 'LINE',
            (bool)preg_match('~Firefox/|FxiOS~', $ua)        => 'Firefox',
            (bool)preg_match('~Chrome/|CriOS~', $ua)         => 'Chrome',
            (bool)preg_match('~Safari/~', $ua)               => 'Safari',
            default                                          => 'Other',
        };
        $os = match (true) {
            (bool)preg_match('~iPhone|iPad|iPod~', $ua)      => 'iOS',
            (bool)preg_match('~Android~', $ua)               => 'Android',
            (bool)preg_match('~Windows~', $ua)               => 'Windows',
            (bool)preg_match('~CrOS~', $ua)                  => 'ChromeOS',
            (bool)preg_match('~Mac OS X|Macintosh~', $ua)    => 'macOS',
            (bool)preg_match('~Linux~', $ua)                 => 'Linux',
            default                                          => 'Other',
        };
        $device = 'desktop';
        if (preg_match('~iPad|Tablet|PlayBook|Silk|Kindle~i', $ua) || ($os === 'Android' && !str_contains($ua, 'Mobile'))) {
            $device = 'tablet';
        } elseif (preg_match('~Mobi|iPhone|iPod|Android|Windows Phone~i', $ua)) {
            $device = 'mobile';
        }
        // iPadOS reports itself as macOS; a touch-sized screen tells us otherwise.
        if ($device === 'desktop' && $screenW !== null && $screenW > 0 && $screenW < 1100 && $os === 'macOS') $device = 'tablet';
        if ($device === 'desktop' && $screenW !== null && $screenW > 0 && $screenW < 600) $device = 'mobile';
        return ['device' => $device, 'browser' => $browser, 'os' => $os];
    }
}

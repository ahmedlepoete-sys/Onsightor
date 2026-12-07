<?php
/**
 * Traffic source lists — edit freely to add new platforms.
 * Keys are referrer domains (without "www."); a key also matches its subdomains.
 * Values are the friendly names shown in reports.
 * utm_source values are matched against the same keys AND the friendly names (case-insensitive).
 */
return [
    'ai' => [
        'chatgpt.com' => 'ChatGPT', 'chat.openai.com' => 'ChatGPT', 'openai.com' => 'ChatGPT',
        'claude.ai' => 'Claude', 'gemini.google.com' => 'Gemini', 'bard.google.com' => 'Gemini',
        'perplexity.ai' => 'Perplexity', 'copilot.microsoft.com' => 'Copilot', 'copilot.cloud.microsoft' => 'Copilot',
        'chat.deepseek.com' => 'DeepSeek', 'deepseek.com' => 'DeepSeek', 'grok.com' => 'Grok', 'x.ai' => 'Grok',
        'meta.ai' => 'Meta AI', 'chat.mistral.ai' => 'Mistral', 'you.com' => 'You.com', 'poe.com' => 'Poe',
        'phind.com' => 'Phind', 'kimi.com' => 'Kimi', 'chat.qwen.ai' => 'Qwen',
    ],
    'search' => [
        'google' => 'Google',   // special: any google.* domain
        'bing.com' => 'Bing', 'duckduckgo.com' => 'DuckDuckGo', 'search.yahoo.com' => 'Yahoo', 'yahoo.com' => 'Yahoo',
        'yandex' => 'Yandex',   // special: any yandex.* domain
        'baidu.com' => 'Baidu', 'ecosia.org' => 'Ecosia', 'search.brave.com' => 'Brave Search',
        'qwant.com' => 'Qwant', 'startpage.com' => 'Startpage', 'naver.com' => 'Naver', 'seznam.cz' => 'Seznam',
        'yahoo.co.jp' => 'Yahoo Japan', 'sogou.com' => 'Sogou', 'so.com' => '360 Search',
    ],
    'social' => [
        'facebook.com' => 'Facebook', 'fb.com' => 'Facebook', 'fb.me' => 'Facebook', 'm.me' => 'Messenger',
        'instagram.com' => 'Instagram', 'threads.net' => 'Threads', 'threads.com' => 'Threads',
        't.co' => 'X (Twitter)', 'twitter.com' => 'X (Twitter)', 'x.com' => 'X (Twitter)',
        'linkedin.com' => 'LinkedIn', 'lnkd.in' => 'LinkedIn', 'reddit.com' => 'Reddit', 'pinterest.com' => 'Pinterest',
        'pin.it' => 'Pinterest', 'youtube.com' => 'YouTube', 'youtu.be' => 'YouTube', 'tiktok.com' => 'TikTok',
        't.me' => 'Telegram', 'telegram.org' => 'Telegram', 'web.telegram.org' => 'Telegram',
        'whatsapp.com' => 'WhatsApp', 'wa.me' => 'WhatsApp', 'quora.com' => 'Quora', 'vk.com' => 'VK',
        'snapchat.com' => 'Snapchat', 'discord.com' => 'Discord', 'bsky.app' => 'Bluesky', 'mastodon.social' => 'Mastodon',
        'news.ycombinator.com' => 'Hacker News', 'medium.com' => 'Medium', 'tumblr.com' => 'Tumblr',
    ],
    'email' => [
        'mail.google.com' => 'Gmail', 'outlook.live.com' => 'Outlook', 'outlook.office.com' => 'Outlook',
        'outlook.office365.com' => 'Outlook', 'mail.yahoo.com' => 'Yahoo Mail', 'mail.proton.me' => 'Proton Mail',
    ],
    // utm_medium values that mean paid / email traffic
    'paid_mediums'  => ['cpc', 'ppc', 'paid', 'paidsearch', 'paid_search', 'paid-search', 'paidsocial', 'paid_social', 'paid-social', 'display', 'cpm', 'cpv', 'banner', 'ads', 'ad'],
    'email_mediums' => ['email', 'e-mail', 'e_mail', 'newsletter', 'mail'],
    'social_mediums'=> ['social', 'social-network', 'social_network', 'sm'],
    // Ad click IDs: only ever added to ad clicks, so their presence marks a visit as paid. Values are never stored.
    'click_ids'     => ['gclid', 'gbraid', 'wbraid', 'msclkid', 'li_fat_id', 'dclid'],
    // Click IDs these networks add to every outgoing link, ads and ordinary posts alike: they only say where the
    // visitor came from. A Facebook ad still counts as paid when its link carries utm_medium=paid (or cpc, ...).
    'social_click_ids' => ['fbclid' => 'Facebook', 'igshid' => 'Instagram', 'ttclid' => 'TikTok', 'twclid' => 'X (Twitter)'],
];

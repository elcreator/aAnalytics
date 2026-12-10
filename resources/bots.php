<?php

/**
 * Known bots by user agent, for Classify\Bots.
 *
 * Written for aAnalytics in the style of crawler-user-agents (one regex per bot) and released
 * under the MIT licence, separately from the package licence, so it may be copied into other
 * lists. Sites add or replace entries through the `bots.extra` / `bots.list` settings.
 *
 * Each entry: [name, class, pattern, verify domains]. The pattern is a case-insensitive regex
 * body without delimiters (`~` must not appear in it). The first matching entry wins, so more
 * specific names come before broader ones. Verify domains are the reverse-DNS suffixes the
 * operator documents; only entries with domains are checked by `aa:verify-bots`.
 *
 * Classes: search, seo, ai, social, monitor, feed, library, headless.
 */
return [
    // AI crawlers and AI assistants fetching on a user's behalf.
    ['GPTBot', 'ai', 'GPTBot', []],
    ['ChatGPT-User', 'ai', 'ChatGPT-User', []],
    ['OAI-SearchBot', 'ai', 'OAI-SearchBot', []],
    ['ClaudeBot', 'ai', 'ClaudeBot', []],
    ['Claude-User', 'ai', 'Claude-User', []],
    ['Claude-SearchBot', 'ai', 'Claude-SearchBot', []],
    ['anthropic-ai', 'ai', 'anthropic-ai', []],
    ['PerplexityBot', 'ai', 'PerplexityBot', []],
    ['Perplexity-User', 'ai', 'Perplexity-User', []],
    ['CCBot', 'ai', 'CCBot', []],
    ['Bytespider', 'ai', 'Bytespider', []],
    ['Amazonbot', 'ai', 'Amazonbot', []],
    ['Applebot-Extended', 'ai', 'Applebot-Extended', []],
    ['meta-externalagent', 'ai', 'meta-externalagent', []],
    ['meta-externalfetcher', 'ai', 'meta-externalfetcher', []],
    ['Google-CloudVertexBot', 'ai', 'Google-CloudVertexBot', []],
    ['GoogleOther', 'ai', 'GoogleOther', ['googlebot.com', 'google.com']],
    ['cohere-ai', 'ai', 'cohere-(?:ai|training-data-crawler)', []],
    ['Diffbot', 'ai', 'Diffbot', []],
    ['YouBot', 'ai', 'YouBot', []],
    ['AI2Bot', 'ai', 'AI2Bot', []],
    ['Timpibot', 'ai', 'Timpibot', []],
    ['ImagesiftBot', 'ai', 'ImagesiftBot', []],
    ['DuckAssistBot', 'ai', 'DuckAssistBot', []],
    ['MistralAI-User', 'ai', 'MistralAI-User', []],
    ['omgili', 'ai', 'omgili', []],
    ['Kangaroo Bot', 'ai', 'Kangaroo Bot', []],
    ['PanguBot', 'ai', 'PanguBot', []],

    // Search engines.
    ['Googlebot-Image', 'search', 'Googlebot-Image', ['googlebot.com', 'google.com']],
    ['Googlebot-Video', 'search', 'Googlebot-Video', ['googlebot.com', 'google.com']],
    ['Googlebot-News', 'search', 'Googlebot-News', ['googlebot.com', 'google.com']],
    ['Google-InspectionTool', 'search', 'Google-InspectionTool', ['googlebot.com', 'google.com']],
    ['AdsBot-Google', 'search', 'AdsBot-Google', ['googlebot.com', 'google.com']],
    ['Mediapartners-Google', 'search', 'Mediapartners-Google', ['googlebot.com', 'google.com']],
    ['Storebot-Google', 'search', 'Storebot-Google', ['googlebot.com', 'google.com']],
    ['Googlebot', 'search', 'Googlebot', ['googlebot.com', 'google.com']],
    ['bingbot', 'search', 'bingbot|BingPreview|adidxbot', ['search.msn.com']],
    ['Applebot', 'search', 'Applebot', ['applebot.apple.com']],
    ['YandexBot', 'search', 'Yandex(?:Bot|Images|Mobile|Accessibility|Metrika|News|Video|Webmaster)?/', ['yandex.ru', 'yandex.net', 'yandex.com']],
    ['Baiduspider', 'search', 'Baiduspider', ['baidu.com', 'baidu.jp']],
    ['DuckDuckBot', 'search', 'DuckDuckBot', []],
    ['PetalBot', 'search', 'PetalBot', ['petalsearch.com']],
    ['SeznamBot', 'search', 'SeznamBot', ['seznam.cz']],
    ['Yahoo! Slurp', 'search', 'Slurp', ['crawl.yahoo.net']],
    // Not bare `Sogou`: SogouMobileBrowser is a browser.
    ['Sogou', 'search', 'Sogou.{0,20}spider', []],
    ['Qwantbot', 'search', 'Qwantify|Qwantbot', []],
    ['NaverBot', 'search', 'Yeti/|NaverBot', []],
    ['coccocbot', 'search', 'coccocbot', []],
    ['Mail.RU_Bot', 'search', 'Mail\.RU_Bot', []],
    ['MojeekBot', 'search', 'MojeekBot', []],
    ['Exabot', 'search', 'Exabot', []],

    // SEO tools.
    ['AhrefsBot', 'seo', 'AhrefsBot|AhrefsSiteAudit', []],
    ['SemrushBot', 'seo', 'SemrushBot|SiteAuditBot', []],
    ['MJ12bot', 'seo', 'MJ12bot', []],
    ['DotBot', 'seo', 'DotBot', []],
    ['rogerbot', 'seo', 'rogerbot', []],
    ['BLEXBot', 'seo', 'BLEXBot', []],
    ['DataForSeoBot', 'seo', 'DataForSeoBot', []],
    ['serpstatbot', 'seo', 'serpstatbot', []],
    ['SeekportBot', 'seo', 'SeekportBot', []],
    ['Screaming Frog', 'seo', 'Screaming Frog', []],
    ['Sitebulb', 'seo', 'Sitebulb', []],
    ['Barkrowler', 'seo', 'Barkrowler', []],
    ['linkdexbot', 'seo', 'linkdexbot', []],
    ['SEOkicks', 'seo', 'SEOkicks', []],
    ['MegaIndex', 'seo', 'MegaIndex', []],
    ['ZoominfoBot', 'seo', 'ZoominfoBot', []],

    // Link previews in social networks and messengers (Telegram's UA says "like TwitterBot").
    ['facebookexternalhit', 'social', 'facebookexternalhit|facebookcatalog', []],
    ['TelegramBot', 'social', 'TelegramBot', []],
    ['Twitterbot', 'social', 'Twitterbot', []],
    ['LinkedInBot', 'social', 'LinkedInBot', []],
    ['Slackbot', 'social', 'Slackbot|Slack-ImgProxy', []],
    ['WhatsApp', 'social', 'WhatsApp', []],
    ['Discordbot', 'social', 'Discordbot', []],
    // Not bare `Pinterest/`: the in-app browser appends `[Pinterest/iOS]`.
    ['Pinterestbot', 'social', 'Pinterestbot|Pinterest/0\.', []],
    ['redditbot', 'social', 'redditbot', []],
    ['vkShare', 'social', 'vkShare', []],
    ['SkypeUriPreview', 'social', 'SkypeUriPreview', []],
    ['Iframely', 'social', 'Iframely', []],
    ['Embedly', 'social', 'Embedly', []],
    ['Mastodon', 'social', 'Mastodon/', []],
    ['Bluesky Cardyb', 'social', 'Cardyb', []],

    // Uptime and performance monitors.
    ['UptimeRobot', 'monitor', 'UptimeRobot', []],
    ['Pingdom', 'monitor', 'Pingdom', []],
    ['StatusCake', 'monitor', 'StatusCake', []],
    ['Site24x7', 'monitor', 'Site24x7', []],
    ['Better Uptime', 'monitor', 'Better ?Uptime|Betteruptime', []],
    ['Uptime-Kuma', 'monitor', 'Uptime-Kuma', []],
    ['Freshping', 'monitor', 'Freshping', []],
    ['NewRelicPinger', 'monitor', 'NewRelicPinger', []],
    ['Datadog Synthetics', 'monitor', 'DatadogSynthetics', []],
    ['Checkly', 'monitor', 'Checkly', []],
    ['HetrixTools', 'monitor', 'HetrixTools', []],
    ['GTmetrix', 'monitor', 'GTmetrix', []],
    ['Chrome-Lighthouse', 'monitor', 'Chrome-Lighthouse|Lighthouse', []],
    ['PageSpeed Insights', 'monitor', 'Google Page Speed|PageSpeed', []],

    // Feed readers and fetchers.
    ['Feedly', 'feed', 'Feedly', []],
    ['Inoreader', 'feed', 'Inoreader', []],
    ['NewsBlur', 'feed', 'NewsBlur', []],
    ['Feedbin', 'feed', 'Feedbin', []],
    ['Feedfetcher-Google', 'feed', 'Feedfetcher-Google', []],
    ['FreshRSS', 'feed', 'FreshRSS', []],
    ['Tiny Tiny RSS', 'feed', 'Tiny Tiny RSS', []],
    ['The Old Reader', 'feed', 'theoldreader', []],
    ['Miniflux', 'feed', 'Miniflux', []],
    ['NetNewsWire', 'feed', 'NetNewsWire', []],

    // Automation and headless browsers that say so.
    ['HeadlessChrome', 'headless', 'HeadlessChrome', []],
    ['PhantomJS', 'headless', 'PhantomJS', []],
    ['Selenium', 'headless', 'Selenium', []],
    ['Puppeteer', 'headless', 'Puppeteer', []],
    ['Playwright', 'headless', 'Playwright', []],

    // HTTP libraries and command-line clients.
    ['curl', 'library', '^curl/', []],
    ['Wget', 'library', '^Wget', []],
    ['python-requests', 'library', 'python-requests', []],
    ['python-httpx', 'library', 'python-httpx', []],
    ['aiohttp', 'library', 'aiohttp', []],
    ['Python-urllib', 'library', 'Python-urllib', []],
    ['Scrapy', 'library', 'Scrapy', []],
    ['Go-http-client', 'library', 'Go-http-client', []],
    ['okhttp', 'library', 'okhttp', []],
    ['Apache-HttpClient', 'library', 'Apache-HttpClient', []],
    ['Java', 'library', '^Java/', []],
    ['libwww-perl', 'library', 'libwww-perl', []],
    ['axios', 'library', 'axios/', []],
    ['node-fetch', 'library', 'node-fetch', []],
    ['undici', 'library', 'undici', []],
    ['GuzzleHttp', 'library', 'GuzzleHttp', []],
    ['PostmanRuntime', 'library', 'PostmanRuntime', []],
    ['HTTPie', 'library', 'HTTPie', []],
    ['WinHttp', 'library', 'WinHttp', []],
    ['reqwest', 'library', 'reqwest', []],
];

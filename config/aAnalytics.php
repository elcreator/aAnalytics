<?php

/**
 * aAnalytics defaults, merged under `cms.settings.aAnalytics`. A site overrides any key in
 * `core/custom/config/cms/settings/aAnalytics.php`. Nothing here is a secret.
 */
return [
    'enable' => true,

    // Neutral names on purpose: blocklists match "analytics", "track" and "collect".
    'collector_path' => '/_e',
    'script_path' => '/assets/e.js',

    'collector' => [
        // Largest beacon body accepted, in bytes, and the most items one beacon may carry.
        'max_bytes' => 8192,
        'max_items' => 20,
        // Beacons per minute per client IP (APCu, else per-process memory); 0 turns the limit off.
        'rate_limit' => 120,
        // Hosts besides the request's own and site_url whose pages may send beacons (multisite domains).
        'hosts' => [],
        // Refuse a beacon that carries neither Origin nor Referer (browsers send Origin on every POST).
        'require_origin' => true,
    ],

    'beacon' => [
        // Add the e.js tag before </body> of HTML documents (OnWebPagePrerender). Off: place
        // [[aaBeacon]], @aaBeacon or {aaBeacon} in the layout yourself.
        'inject' => true,
        // Signed-in managers are not counted: the tag is left out (or taken out) for them.
        'skip_managers' => true,
        // Count history API navigations (pushState, popstate) as pageviews: single-page apps.
        'spa' => false,
    ],

    // A source=server hit per document request (OnWebPageInit), for no-JS clients and bot analysis.
    // Never counted as a pageview: the beacon is the source of truth for humans.
    'server_hits' => [
        'enable' => true,
        // Share of document requests recorded, 0..1, for busy sites. 404s are never sampled.
        'sample' => 1.0,
    ],

    // Record real 404s: checked at the end of the request, so routers on OnPageNotFound
    // (sSeo redirects, sCommerce product URLs) that answer 200 or 301 are not counted.
    'not_found' => true,

    // Country lookup without aCloudflare: path to a MaxMind GeoLite2/GeoIP2 Country database
    // (needs geoip2/geoip2). Empty means no lookup.
    'geoip' => [
        'database' => '',
    ],

    // Traffic channels (Collect\Channel): direct, organic, paid, social, email, referral, internal.
    // Each list may be overridden on its own; a list left out keeps these defaults. Hosts with a
    // trailing dot match any TLD (google. = google.com, google.co.uk); others match with subdomains.
    'channels' => [
        'click_ids' => ['gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'yclid', 'ttclid', 'twclid', 'li_fat_id'],
        'paid_mediums' => ['cpc', 'ppc', 'paid', 'paidsearch', 'paid_search', 'paid-search', 'paid_social', 'paidsocial', 'display', 'cpm', 'cpv', 'banner', 'retargeting'],
        'email_mediums' => ['email', 'e-mail', 'e_mail', 'newsletter', 'mail'],
        'social_mediums' => ['social', 'social-network', 'social_network', 'social-media', 'sm'],
        'organic_mediums' => ['organic'],
        'referral_mediums' => ['referral', 'affiliate', 'partner'],
        'search' => ['google.', 'bing.com', 'yandex.', 'ya.ru', 'duckduckgo.com', 'baidu.com', 'yahoo.', 'ecosia.org', 'search.brave.com', 'seznam.cz', 'naver.com', 'qwant.com', 'startpage.com', 'ask.com', 'aol.com', 'so.com', 'sogou.com', 'go.mail.ru', 'perplexity.ai'],
        'social' => ['facebook.com', 'fb.com', 'fb.me', 'instagram.com', 't.co', 'twitter.com', 'x.com', 'linkedin.com', 'lnkd.in', 'reddit.com', 'pinterest.', 'tiktok.com', 'youtube.com', 'youtu.be', 'vk.com', 'ok.ru', 't.me', 'telegram.org', 'threads.net', 'bsky.app', 'mastodon.', 'quora.com', 'tumblr.com', 'discord.com', 'whatsapp.com'],
        'email' => ['mail.google.com', 'com.google.android.gm', 'outlook.live.com', 'outlook.office.com', 'outlook.office365.com', 'mail.yahoo.com', 'mail.yandex.ru', 'mail.yandex.com', 'e.mail.ru', 'mail.proton.me', 'mail.aol.com', 'mail.zoho.com', 'webmail.'],
        // Other hosts of the same site whose referrals count as internal (collector.hosts count too).
        'internal' => [],
    ],

    'reports' => [
        // A session is a bounce when it has at most this many pageviews and less engaged
        // (visible) time than bounce_engaged_s in total; 0 seconds turns the time rule off.
        'bounce_pageviews' => 1,
        'bounce_engaged_s' => 10,
        // TV whose values the content report offers first (by name); any TV can be picked there.
        'tv' => '',
    ],

    'retention' => [
        // Raw rows (aa_hits, aa_events, aa_vitals); rollups are kept indefinitely.
        'raw_days' => 60,
        // Security rows that hold raw IPs (aa_signals): legitimate interest, kept short.
        'security_days' => 14,
    ],

    'privacy' => [
        // dnt / gpc: 'aggregate' counts without a visitor hash, 'drop' does not count at all,
        // 'ignore' treats the request like any other.
        'dnt' => 'aggregate',
        'gpc' => 'aggregate',
        // Query parameters whose values are replaced before a query string is stored.
        'redact' => ['token', 'key', 'password', 'pass', 'pwd', 'secret', 'code', 'auth', 'session', 'sid', 'signature', 'sig', 'email'],
        // Cookie mode (identity stitching through aa_identities) is opt-in.
        'cookies' => false,
    ],

    // Client IP when aCloudflare is not installed (with it, request()->ip() is already normalised).
    'ip' => [
        // Trust CF-Connecting-IP when the socket peer is inside the bundled Cloudflare ranges.
        'cloudflare' => true,
        // Reverse proxies (IPs or CIDRs) whose X-Forwarded-For is believed; empty means none.
        'trusted_proxies' => [],
    ],

    'security' => [
        // observe: record signals and scores only; suggest: propose actions; respond: act (with expiry).
        'mode' => 'observe',
    ],

    'queue' => [
        // auto: sTask when installed, else the CMS task queue; system / stask force one.
        'driver' => 'auto',
    ],
];

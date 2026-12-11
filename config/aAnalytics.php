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
        // Print a one-line inline stub before the tag, so aa('event', ...) calls made before e.js
        // has loaded are queued, not lost. Off for a strict CSP without 'unsafe-inline' (then call
        // aa() only after the script has loaded, or add the stub yourself with a nonce).
        'stub' => true,
    ],

    // Web vitals (LCP, INP, CLS, FCP, TTFB with LCP and INP attribution): e.js loads v.js when
    // the page is idle, on a sample of page loads (0..1; 0 turns collection off).
    'vitals' => [
        'enable' => true,
        'sample' => 0.25,
        'script_path' => '/assets/v.js',
        // Pages and LCP resources with fewer samples in the period are left out of the rankings.
        'min_samples' => 5,
    ],

    // Events: aa('event', name, {props}, value) from page scripts, plus automatic ones from e.js.
    'events' => [
        // Link clicks on these extensions become `download` events (also for files nginx serves
        // directly); an empty list turns them off.
        'downloads' => ['pdf', 'zip', 'rar', '7z', 'gz', 'tgz', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv', 'txt', 'epub', 'mp3', 'mp4', 'dmg', 'exe', 'msi', 'apk', 'iso'],
        // `outbound` link clicks, `mailto` and `tel` clicks (never the address), `form` submits of
        // forms with a data-aa-form attribute (only its value is sent).
        'auto' => true,
        // Repeated downloads of the same file by the same visitor within this many seconds count
        // once; download_signal downloads inside the window raise a `download_repeat` signal (0 = off).
        'download_window' => 1800,
        'download_signal' => 5,
    ],

    // Goals: conversions counted in the daily rollups. Keys are goal names ([a-z0-9_.-]); goals
    // added on the manager's Goals tab live in aa_goals, and a config goal wins over one of the same key.
    //   'signup'  => ['label' => 'Sign-up', 'type' => 'pageview', 'path' => '/thanks/*'],
    //   'contact' => ['type' => 'pageview', 'doc_id' => [12, 14]],   // or 'template' => 5
    //   'lead'    => ['type' => 'event', 'event' => 'form', 'props' => ['form' => 'contact'], 'value' => 10],
    //   'order'   => ['type' => 'server', 'event' => 'scommerce.order'],   // value from the event
    'goals' => [],

    // Funnels: ordered steps (goal keys or inline goal rules) within one session, or within a
    // number of seconds per visitor (cookieless: never across midnight). Computed from raw data
    // (so at most retention.raw_days back) and cached for funnel_cache seconds.
    //   'checkout' => ['label' => 'Checkout', 'window' => 'session', 'steps' => ['cart', 'order']],
    'funnels' => [],
    'funnel_cache' => 600,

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

    // Bot classification (Classify\Bots). Human reports never include bots; the Bots tab shows them.
    'bots' => [
        // Known-bot list: a PHP file returning [name, class, regex, verify domains] entries; empty
        // means the bundled resources/bots.php. `extra` entries are checked first.
        'list' => '',
        'extra' => [],
        // Check claimed crawlers (Googlebot, Bingbot, Applebot, ...) by reverse DNS plus forward
        // confirmation in aa:verify-bots; results are reused per IP for verify_days.
        'verify' => true,
        'verify_days' => 7,
        'verify_limit' => 100,
        // A visitor with a browser UA whose server hits get no beacon within this many seconds is `no-js`.
        'nojs_window' => 1800,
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
        // observe: record signals and scores only, never act; suggest: the Security tab proposes
        // actions and enforces the ones a manager takes; auto: act within the hourly limits below,
        // every action with an expiry.
        'mode' => 'observe',
        // Score thresholds of the states (allow comes from the allowlist, verified bots, the
        // server's own and managers' IPs) and how long each state lasts, in seconds.
        'states' => ['challenge' => 50, 'block' => 100],
        'ttl' => ['challenge' => 3600, 'block' => 86400],
        // Auto mode: most actions per hour; the rest stay suggestions.
        'auto' => ['challenge' => 50, 'block' => 20, 'edge' => 10],
        // A /24 or /64 is scored only when this many of its IPs reach min_score each.
        'subnet' => ['min_ips' => 3, 'min_score' => 50],
        // IPs and CIDRs that are never challenged or blocked.
        'allowlist' => [],
        // Responder chain, each one can be turned off: local (compiled PHP array), challenge
        // (logins), edge (aCloudflare), notify (dashboard, digest).
        'responders' => ['local' => true, 'challenge' => true, 'edge' => true, 'notify' => true],
        // Local responder: HTTP status of a block (403 or 429) and the compiled file ('' = under the core storage).
        'local' => ['status' => 403, 'path' => ''],
        // Login challenge: auto (aCloudflare Turnstile, else core captcha, else proof of work), turnstile, captcha, pow.
        'challenge' => ['method' => 'auto', 'pow_bits' => 16],
        // Daily security digest to this address; '' sends none.
        'digest' => '',
        // Cheap checks on server hits after the response (404 probes, payload patterns, header
        // anomalies, spam referrers, request rate); their signals are scored by aa:score.
        'sensors' => true,
        // Wrap the CMS login pipeline (cms.auth.pipeline '*') to see failed logins. Only a hash
        // of the username is kept, never the password.
        'login_pipe' => true,
        // Pattern file (see resources/security.php); empty means the bundled one. The extra
        // lists are added to it: probe_paths as name => regex, referrer_spam as hosts.
        'patterns' => '',
        'probe_paths' => [],
        'referrer_spam' => [],
        // Per client IP and minute: requests, distinct paths, distinct sequential ids (?page=1..N).
        'rate' => ['hits' => 120, 'paths' => 60, 'sequential' => 20],
        // Detector windows (seconds) and thresholds; each key falls back to its default alone.
        'thresholds' => [
            'not_found_window' => 600,
            'not_found_count' => 20,
            'not_found_ratio' => 0.5,
            'login_window' => 900,
            'login_ip' => 10,
            'login_users_per_ip' => 5,
            'login_ips_per_user' => 5,
            'login_success_after' => 5,
            'code_window' => 900,
            'code_count' => 5,
        ],
        // Per detector overrides: 'probe_paths' => ['weight' => 40, 'half_life' => 86400, 'enable' => false].
        'detectors' => [],
        // FormGuard helpers: minimum seconds between render and submit, most links in the fields.
        'form' => ['min_seconds' => 3, 'max_links' => 3],
        // Signals scored per aa:score pass.
        'score_batch' => 5000,
    ],

    'queue' => [
        // auto: sTask when installed, else the CMS task queue; system / stask force one.
        'driver' => 'auto',
    ],

    // eMCP tools (only when evolution-cms/emcp is installed): the eMCP server they join.
    'mcp' => [
        'enable' => true,
        'server' => 'content',
    ],

    // sApi endpoints (only when seiger/sapi is installed): the JWT scope each group needs.
    'api' => [
        'scopes' => [
            'read' => 'analytics:read',
            'security' => 'security:read',
            'ingest' => 'analytics:ingest',
        ],
    ],

    // CSV / JSONL exports: most rows in one raw-range export.
    'export' => [
        'max_rows' => 1000000,
    ],
];

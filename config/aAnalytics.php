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

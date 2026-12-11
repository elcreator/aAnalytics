<?php

/**
 * Bundled security patterns (own work, MIT), read by Security\Patterns. Override the file with
 * `security.patterns`, or add entries with `security.probe_paths` / `security.referrer_spam`.
 *
 * - probe_paths: name => regex (without delimiters, case-insensitive) on the path of a real 404.
 *   Only 404s are matched, so a site that really serves one of these paths is never flagged.
 * - payloads: category => regexes on the decoded path and query (never a body).
 * - referrer_spam: hosts; a host matches itself and its subdomains.
 */
return [
    'probe_paths' => [
        'wordpress' => '^/(wp-(admin|login|content|includes|json|config|cron)|wordpress/)|/wp-login\.php|/wp-config',
        'xmlrpc' => 'xmlrpc\.php',
        'env' => '/\.env(\.|$)',
        'vcs' => '/\.(git|svn|hg|bzr)(/|$)',
        'dotfiles' => '/\.(ds_store|htpasswd|aws/|ssh/|npmrc|docker)',
        'phpmyadmin' => '/(phpmyadmin|pma|myadmin|mysqladmin|dbadmin|adminer)(/|\.php|$)',
        'backup' => '\.(bak|old|orig|save|swp|sql|sql\.gz|dump|tar|tar\.gz|tgz|zip|rar|7z)$|~$',
        'cms_admin' => '^/(administrator|bitrix|typo3|user/register|admin\.php|umbraco|ghost/|craft/|magento)',
        'vendor' => '^/(vendor|core|node_modules)/',
        'config' => '/(config|configuration|settings|database)\.(php|json|ya?ml|inc|ini)(\.|$)',
        'diagnostics' => '/(phpinfo|info|test)\.php$|/server-status|/actuator(/|$)|/_profiler|/telescope',
        'shells' => '/(shell|cmd|c99|r57|wso|alfa|up|uploader)\.php$',
        'devices' => '^/(boaform|hnap1|cgi-bin|goform|setup\.cgi)',
    ],

    'payloads' => [
        'sqli' => [
            'union(\s|/\*.*?\*/)+(all(\s|/\*.*?\*/)+)?select',
            '\b(or|and)\b\s*[\'"]?\d+[\'"]?\s*=\s*[\'"]?\d+',
            '\b(sleep|benchmark|pg_sleep)\s*\(',
            'waitfor\s+delay',
            'information_schema',
            '[\'"]\s*(--|#|/\*)',
        ],
        'xss' => [
            '<\s*script',
            'javascript\s*:',
            '\bon(error|load|mouseover|focus|click)\s*=',
            '<\s*(svg|img|iframe|body)[^>]*\bon\w+',
            'document\.(cookie|domain)',
        ],
        'lfi' => [
            '(\.\./|\.\.\\\\){2,}',
            '/etc/(passwd|shadow|hosts)',
            '(php|file|expect|data|zip|phar)://',
            'proc/self/environ',
            'win\.ini',
        ],
        'rce' => [
            '[;|`]\s*(cat|wget|curl|id|uname|whoami|nc|bash|sh)\b',
            '\$\(\s*\w',
            '\b(system|exec|passthru|shell_exec|popen|proc_open|eval|assert)\s*\(',
            '\$\{jndi:',
            '<\?php',
        ],
    ],

    'referrer_spam' => [
        'semalt.com', 'semalt.semalt.com', 'buttons-for-website.com', 'buttons-for-your-website.com', 'darodar.com',
        'ilovevitaly.com', 'priceg.com', 'hulfingtonpost.com', 'best-seo-offer.com', 'best-seo-solution.com',
        '7makemoneyonline.com', 'free-share-buttons.com', 'social-buttons.com', 'get-free-traffic-now.com',
        'trafficmonetize.com', 'o-o-6-o-o.com', 'rank-checker.online', 'free-social-buttons.com', 'blackhatworth.com',
        'econom.co', 'iskalko.ru', 'cenoval.ru', 'floating-share-buttons.com', 'success-seo.com', 'videos-for-your-business.com',
    ],
];

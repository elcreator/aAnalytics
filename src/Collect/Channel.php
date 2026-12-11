<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;

/**
 * Traffic channel of a hit: direct, organic, paid, social, email, referral or internal.
 *
 * Order of the rules (first match wins):
 * 1. a click id in the page URL, or a paid `utm_medium` -> paid
 * 2. `utm_medium` naming email, social, organic or referral -> that channel
 * 3. the referrer is this site (or a host in `channels.internal` / `collector.hosts`) -> internal
 * 4. the referrer host is a webmail, search engine or social host -> email, organic, social
 * 5. any other referrer -> referral
 * 6. no referrer: a `utm_source` is classified by the same host lists (`facebook` -> social), else
 *    referral; nothing at all -> direct
 *
 * Every list is editable under `channels.<list>` in the config; a list the site does not override
 * keeps its default (the config merge is shallow, so each list falls back on its own).
 */
final class Channel
{
    public const DIRECT = 'direct';
    public const ORGANIC = 'organic';
    public const PAID = 'paid';
    public const SOCIAL = 'social';
    public const EMAIL = 'email';
    public const REFERRAL = 'referral';
    public const INTERNAL = 'internal';

    public const ALL = [self::DIRECT, self::ORGANIC, self::PAID, self::SOCIAL, self::EMAIL, self::REFERRAL, self::INTERNAL];

    /**
     * Click ids are ad-only parameters; `fbclid` is not one (Facebook adds it to organic links too).
     * Host lists: a trailing dot matches any TLD (`google.` = google.com, google.co.uk), otherwise
     * the host itself and its subdomains match. Medium lists compare lower-cased `utm_medium`.
     */
    public const DEFAULTS = [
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
    ];

    /**
     * @param string $refHost lower-cased referrer host, empty when none
     * @param string $ownHost the request's host
     * @param array<string, string> $query the page's query parameters, names lower-cased
     */
    public static function classify(string $refHost, string $ownHost, array $query): string
    {
        $refHost = strtolower(trim($refHost));
        $medium = strtolower(trim((string) ($query['utm_medium'] ?? '')));
        $source = strtolower(trim((string) ($query['utm_source'] ?? '')));

        foreach (self::list('click_ids') as $id) {
            if (isset($query[$id]) && $query[$id] !== '') {
                return self::PAID;
            }
        }

        if ($medium !== '') {
            foreach (['paid_mediums' => self::PAID, 'email_mediums' => self::EMAIL, 'social_mediums' => self::SOCIAL, 'organic_mediums' => self::ORGANIC, 'referral_mediums' => self::REFERRAL] as $list => $channel) {
                if (in_array($medium, self::list($list), true)) {
                    return $channel;
                }
            }
        }

        if ($refHost !== '') {
            if (self::isInternal($refHost, $ownHost)) {
                return self::INTERNAL;
            }

            return self::byHost($refHost) ?? self::REFERRAL;
        }

        if ($source !== '') {
            return self::byHost($source) ?? self::REFERRAL;
        }

        return self::DIRECT;
    }

    /**
     * Email, organic or social by the host lists, null when none matches. Email is checked first:
     * `mail.google.com` must not count as a Google search.
     */
    public static function byHost(string $host): ?string
    {
        $host = (string) preg_replace('/^www\./', '', strtolower($host));

        foreach (['email' => self::EMAIL, 'search' => self::ORGANIC, 'social' => self::SOCIAL] as $list => $channel) {
            if (self::matchesAny($host, self::list($list))) {
                return $channel;
            }
        }

        // A bare utm_source such as "facebook" or "google": compare it with the host names' first label.
        if (!str_contains($host, '.')) {
            foreach (['search' => self::ORGANIC, 'social' => self::SOCIAL] as $list => $channel) {
                foreach (self::list($list) as $needle) {
                    if (explode('.', $needle)[0] === $host) {
                        return $channel;
                    }
                }
            }
        }

        return null;
    }

    /** The translated name of a channel; an unknown stored value is shown as it is. */
    public static function label(string $channel): string
    {
        $channel = $channel === '' ? self::DIRECT : $channel;

        return in_array($channel, self::ALL, true) ? Lang::get('channel_' . $channel) : $channel;
    }

    public static function isInternal(string $refHost, string $ownHost): bool
    {
        $hosts = array_merge([$ownHost], self::list('internal'), Config::collectorHosts());

        foreach ($hosts as $host) {
            if ($host !== '' && Enricher::sameSite($refHost, $host)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> a config list, lower-cased, or its default when the site does not set it */
    public static function list(string $name): array
    {
        $value = Config::get('channels.' . $name);

        if (!is_array($value)) {
            $value = self::DEFAULTS[$name] ?? [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_scalar($item) && ($item = strtolower(trim((string) $item))) !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @param list<string> $needles a trailing dot matches any TLD (`google.`) */
    private static function matchesAny(string $host, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_ends_with($needle, '.')) {
                if (str_starts_with($host, $needle) || str_contains($host, '.' . $needle)) {
                    return true;
                }
            } elseif ($host === $needle || str_ends_with($host, '.' . $needle)) {
                return true;
            }
        }

        return false;
    }
}

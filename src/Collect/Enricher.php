<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Classify\Bots;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Redactor;
use Illuminate\Http\Request;

/**
 * What the collector adds to a beacon: country, a coarse UA class (device, browser, OS), the bot
 * class and name ({@see Bots}) and a traffic channel ({@see Channel}). Deliberately cheap.
 */
final class Enricher
{
    private const GEOIP_READER = 'GeoIp2\Database\Reader';

    private static mixed $geoip = null;

    /**
     * Per-request facts shared by every item of the beacon.
     *
     * @param array{mobile?: bool|null, platform?: string, headless?: int} $hints client hints and headless bits from the beacon
     * @param bool $forwarded the request was relayed by another server (sApi ingest): its edge country is not the visitor's
     * @return array{country: string, device: string, browser: string, os: string, is_bot: bool, bot_kind: string, bot_name: string, bot_verify: list<string>}
     */
    public static function context(Request $request, ?string $ip, array $hints = [], bool $forwarded = false): array
    {
        $ua = (string) $request->headers->get('User-Agent', '');
        $bot = Bots::classify($ua);
        $headless = (int) ($hints['headless'] ?? 0);

        if ($bot === null && Bots::headless($headless)) {
            $bot = ['class' => Bots::HEADLESS, 'name' => Bots::hintName($headless), 'verify' => []];
        }

        $botKind = $bot['class'] ?? '';

        return [
            'country' => $forwarded ? ($ip !== null ? self::geoip($ip) : '') : self::country($request, $ip),
            'device' => $botKind !== '' ? 'bot' : self::device($ua, $hints['mobile'] ?? null),
            'browser' => self::browser($ua),
            'os' => self::os($ua, (string) ($hints['platform'] ?? '')),
            'is_bot' => $botKind !== '',
            'bot_kind' => $botKind,
            'bot_name' => $bot['name'] ?? '',
            'bot_verify' => $bot['verify'] ?? [],
        ];
    }

    /**
     * Country from aCloudflare's `visitorCountry()` (contract version 1+), else `CF-IPCountry` when the peer is a
     * Cloudflare edge, else a local GeoIP database when one is configured. Empty when unknown.
     */
    public static function country(Request $request, ?string $ip): string
    {
        $edgeCountry = Edge::call('visitorCountry');

        if (is_string($edgeCountry) && $edgeCountry !== '') {
            return self::iso($edgeCountry);
        }

        $header = $request->headers->get('CF-IPCountry');

        if ($header !== null && Ip::isCloudflare((string) $request->server('REMOTE_ADDR', ''))) {
            return self::iso($header);
        }

        return $ip !== null ? self::geoip($ip) : '';
    }

    /** Two upper-case letters; Cloudflare's `XX` (unknown) and `T1` (Tor) are not countries. */
    public static function iso(string $code): string
    {
        $code = strtoupper(trim($code));

        return preg_match('/^[A-Z]{2}$/', $code) === 1 && $code !== 'XX' ? $code : '';
    }

    /** The bot class the UA admits to ({@see Bots::classify()}), or empty. An empty UA is a library. */
    public static function botKind(string $ua): string
    {
        return Bots::classify($ua)['class'] ?? '';
    }

    public static function device(string $ua, ?bool $mobileHint = null): string
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk|Kindle|Android(?!.*Mobile)/i', $ua) === 1) {
            return 'tablet';
        }

        if ($mobileHint === true || preg_match('/Mobi|iPhone|iPod|Android|Windows Phone|Opera Mini/i', $ua) === 1) {
            return 'mobile';
        }

        return $ua === '' ? '' : 'desktop';
    }

    public static function browser(string $ua): string
    {
        foreach ([
            'Edge' => '/Edg(e|A|iOS)?\//',
            'Opera' => '/OPR\/|Opera/',
            'Samsung' => '/SamsungBrowser/',
            'Yandex' => '/YaBrowser/',
            'Firefox' => '/Firefox|FxiOS/',
            'Chrome' => '/Chrome|CriOS|Chromium/',
            'Safari' => '/Safari/',
        ] as $name => $pattern) {
            if (preg_match($pattern, $ua) === 1) {
                return $name;
            }
        }

        return $ua === '' ? '' : 'Other';
    }

    public static function os(string $ua, string $platformHint = ''): string
    {
        $hint = strtolower(trim($platformHint, " \"'"));
        $hinted = ['windows' => 'Windows', 'macos' => 'macOS', 'android' => 'Android', 'ios' => 'iOS', 'linux' => 'Linux', 'chrome os' => 'ChromeOS', 'chromeos' => 'ChromeOS'];

        if (isset($hinted[$hint])) {
            return $hinted[$hint];
        }

        foreach ([
            'Windows' => '/Windows/',
            'iOS' => '/iPhone|iPad|iPod/',
            'macOS' => '/Mac OS X|Macintosh/',
            'Android' => '/Android/',
            'ChromeOS' => '/CrOS/',
            'Linux' => '/Linux/',
        ] as $name => $pattern) {
            if (preg_match($pattern, $ua) === 1) {
                return $name;
            }
        }

        return $ua === '' ? '' : 'Other';
    }

    /**
     * @param array<string, string> $query the page's decoded query parameters
     * @see Channel::classify()
     */
    public static function channel(string $refHost, string $ownHost, array $query): string
    {
        return Channel::classify($refHost, $ownHost, $query);
    }

    /**
     * Path, redacted query and UTM values of a page URL (absolute or site-relative); the
     * fragment is dropped.
     *
     * @return array{path: string, query: string, params: array<string, string>}
     */
    public static function page(string $url): array
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return ['path' => '/', 'query' => '', 'params' => []];
        }

        $query = (string) ($parts['query'] ?? '');
        $params = [];

        if ($query !== '') {
            parse_str($query, $parsed);

            foreach ($parsed as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $params[strtolower($name)] = $value;
                }
            }
        }

        $path = (string) ($parts['path'] ?? '/');

        return [
            'path' => $path === '' ? '/' : $path,
            'query' => Redactor::query($query),
            'params' => $params,
        ];
    }

    /** @return array{host: string, path: string} the referrer without its query or fragment */
    public static function referrer(string $url): array
    {
        $parts = $url === '' ? false : parse_url($url);

        if ($parts === false || empty($parts['host'])) {
            return ['host' => '', 'path' => ''];
        }

        return ['host' => strtolower((string) $parts['host']), 'path' => (string) ($parts['path'] ?? '')];
    }

    /** Hosts equal or one is a subdomain of the other, ignoring a leading `www.`. */
    public static function sameSite(string $a, string $b): bool
    {
        $a = preg_replace('/^www\./', '', strtolower($a));
        $b = preg_replace('/^www\./', '', strtolower($b));

        return $a === $b || str_ends_with($a, '.' . $b) || str_ends_with($b, '.' . $a);
    }

    private static function geoip(string $ip): string
    {
        $database = Config::geoipDatabase();

        if ($database === '' || !class_exists(self::GEOIP_READER) || !is_file($database)) {
            return '';
        }

        try {
            $class = self::GEOIP_READER;
            self::$geoip ??= new $class($database);

            return self::iso((string) self::$geoip->country($ip)->country->isoCode);
        } catch (\Throwable) {
            return '';
        }
    }
}

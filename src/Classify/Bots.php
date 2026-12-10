<?php

namespace Elcreator\aAnalytics\Classify;

use Elcreator\aAnalytics\Support\Config;

/**
 * Bot classification by user agent and beacon hints.
 *
 * The known-bot list is `resources/bots.php` (or the file in `bots.list`), plus `bots.extra`
 * entries placed in front of it. A UA that matches no entry but still says "bot", "crawler" or
 * "spider" is class `other`; an empty UA is `library`. Classes: {@see self::CLASSES}; `no-js` is
 * never set on a hit, the rollup derives it ({@see \Elcreator\aAnalytics\Rollup\Day}).
 *
 * The list is compiled once per process into one alternation, so a human UA costs a single
 * regex test.
 */
final class Bots
{
    public const SEARCH = 'search';

    public const SEO = 'seo';

    public const AI = 'ai';

    public const SOCIAL = 'social';

    public const MONITOR = 'monitor';

    public const FEED = 'feed';

    public const LIBRARY = 'library';

    public const HEADLESS = 'headless';

    public const OTHER = 'other';

    /** Browser UA, server hits, no beacon: set only by the rollup. */
    public const NO_JS = 'no-js';

    public const CLASSES = [self::SEARCH, self::SEO, self::AI, self::SOCIAL, self::MONITOR, self::FEED, self::LIBRARY, self::HEADLESS, self::OTHER, self::NO_JS];

    /** Beacon hint bits (`h` in a pageview): navigator.webdriver, no navigator.languages, a 0-wide screen. */
    public const HINT_WEBDRIVER = 1;

    public const HINT_NO_LANGUAGES = 2;

    public const HINT_ZERO_SCREEN = 4;

    // Not a bare `bot` suffix: phone models such as "CUBOT X30" end in it too.
    private const GENERIC = '~bot/|bot;|\bbot\b|crawl|spider|scraper|archiver|\+https?://~i';

    /** @var list<array{name: string, class: string, pattern: string, verify: list<string>}>|null */
    private static ?array $list = null;

    private static ?string $any = null;

    /**
     * @return array{class: string, name: string, verify: list<string>}|null null for a UA that does not admit to being a bot
     */
    public static function classify(string $ua): ?array
    {
        if (trim($ua) === '') {
            return ['class' => self::LIBRARY, 'name' => '', 'verify' => []];
        }

        $list = self::list();

        if (self::$any !== null && preg_match(self::$any, $ua) === 1) {
            foreach ($list as $entry) {
                if (preg_match('~' . $entry['pattern'] . '~i', $ua) === 1) {
                    return ['class' => $entry['class'], 'name' => $entry['name'], 'verify' => $entry['verify']];
                }
            }
        }

        return preg_match(self::GENERIC, $ua) === 1 ? ['class' => self::OTHER, 'name' => '', 'verify' => []] : null;
    }

    /**
     * Headless hints: `navigator.webdriver` alone is enough (automation says so); the weak ones
     * (no languages, a zero-sized screen) only count together, so one odd browser is not a bot.
     */
    public static function headless(int $hints): bool
    {
        if (($hints & self::HINT_WEBDRIVER) !== 0) {
            return true;
        }

        return ($hints & self::HINT_NO_LANGUAGES) !== 0 && ($hints & self::HINT_ZERO_SCREEN) !== 0;
    }

    /** The bot name a beacon's hints give, for reports. */
    public static function hintName(int $hints): string
    {
        return ($hints & self::HINT_WEBDRIVER) !== 0 ? 'webdriver' : 'headless hints';
    }

    /** Reverse-DNS suffixes that verify the named bot, or none. */
    public static function verifyDomains(string $name): array
    {
        foreach (self::list() as $entry) {
            if ($entry['name'] === $name) {
                return $entry['verify'];
            }
        }

        return [];
    }

    /** @return list<string> names of the AI crawlers in the list */
    public static function aiNames(): array
    {
        return array_values(array_unique(array_map(static fn (array $e) => $e['name'], array_filter(self::list(), static fn (array $e) => $e['class'] === self::AI))));
    }

    /** Forget the compiled list (tests, a changed setting in a long-lived worker). */
    public static function reset(): void
    {
        self::$list = null;
        self::$any = null;
    }

    /** @return list<array{name: string, class: string, pattern: string, verify: list<string>}> */
    public static function list(): array
    {
        if (self::$list !== null) {
            return self::$list;
        }

        $entries = [];

        foreach (array_merge(self::configured('bots.extra'), self::file()) as $raw) {
            $entry = self::entry($raw);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        // A broken pattern in a site's list must not break collection: only then is each entry tested on its own.
        if ($entries !== [] && !self::compiles(self::alternation($entries))) {
            $entries = array_values(array_filter($entries, static fn (array $e) => self::compiles('~' . $e['pattern'] . '~i')));
        }

        self::$list = $entries;
        self::$any = $entries === [] ? null : self::alternation($entries);

        return self::$list;
    }

    /** @return list<mixed> */
    private static function file(): array
    {
        $path = (string) Config::get('bots.list', '');
        $path = $path !== '' && is_file($path) ? $path : dirname(__DIR__, 2) . '/resources/bots.php';

        try {
            $list = require $path;
        } catch (\Throwable) {
            return [];
        }

        return is_array($list) ? array_values($list) : [];
    }

    /** @return list<mixed> */
    private static function configured(string $key): array
    {
        $value = Config::get($key, []);

        return is_array($value) ? array_values($value) : [];
    }

    /** @param list<array{pattern: string}> $entries */
    private static function alternation(array $entries): string
    {
        return '~' . implode('|', array_map(static fn (array $e) => '(?:' . $e['pattern'] . ')', $entries)) . '~i';
    }

    private static function compiles(string $regex): bool
    {
        set_error_handler(static fn () => true);

        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    /** @return array{name: string, class: string, pattern: string, verify: list<string>}|null */
    private static function entry(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $raw = array_values($raw);
        [$name, $class, $pattern] = [$raw[0] ?? null, $raw[1] ?? null, $raw[2] ?? null];
        $verify = is_array($raw[3] ?? null) ? $raw[3] : [];

        if (!is_string($name) || !is_string($pattern) || $pattern === '' || str_contains($pattern, '~') || !in_array($class, self::CLASSES, true) || $class === self::NO_JS) {
            return null;
        }

        return [
            'name' => substr($name, 0, 64),
            'class' => $class,
            'pattern' => $pattern,
            'verify' => array_values(array_filter(array_map(static fn ($d) => is_string($d) ? strtolower(trim($d, " .")) : '', $verify), static fn ($d) => $d !== '')),
        ];
    }
}

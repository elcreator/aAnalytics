<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Config;

/**
 * The pattern lists of the inline sensors: probe paths, payload signatures and spam referrers,
 * from `resources/security.php` (or `security.patterns`) plus the configured extras. Compiled
 * once per process; a regex that does not compile is dropped, never thrown.
 */
final class Patterns
{
    /** @var array{probe_paths: array<string, string>, payloads: array<string, list<string>>, referrer_spam: list<string>}|null */
    private static ?array $lists = null;

    /** The name of the first probe pattern the path matches, else null. */
    public static function probe(string $path): ?string
    {
        $path = strtolower(self::decode($path));

        foreach (self::lists()['probe_paths'] as $name => $regex) {
            if (preg_match(self::rx($regex), $path) === 1) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Payload categories (sqli, xss, lfi, rce) found in the path and the raw query. Only the
     * category names leave this method, never the matched text.
     *
     * @return list<string>
     */
    public static function payloads(string $path, string $query): array
    {
        $subject = strtolower(self::decode($path . ($query !== '' ? '?' . $query : '')));
        $found = [];

        foreach (self::lists()['payloads'] as $category => $regexes) {
            foreach ($regexes as $regex) {
                if (preg_match(self::rx($regex), $subject) === 1) {
                    $found[] = $category;

                    break;
                }
            }
        }

        return $found;
    }

    /** The listed spam host the referrer host is (or is a subdomain of), else null. */
    public static function referrerSpam(string $host): ?string
    {
        $host = strtolower(trim($host));

        if ($host === '') {
            return null;
        }

        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        foreach (self::lists()['referrer_spam'] as $spam) {
            if ($host === $spam || str_ends_with($host, '.' . $spam)) {
                return $spam;
            }
        }

        return null;
    }

    public static function reset(): void
    {
        self::$lists = null;
    }

    /** @return array{probe_paths: array<string, string>, payloads: array<string, list<string>>, referrer_spam: list<string>} */
    private static function lists(): array
    {
        if (self::$lists !== null) {
            return self::$lists;
        }

        $file = self::file();
        $probes = [];

        foreach ((array) Config::get('security.probe_paths', []) + (array) ($file['probe_paths'] ?? []) as $name => $regex) {
            if (is_string($name) && is_string($regex) && $regex !== '' && self::compiles($regex)) {
                $probes[$name] = $regex;
            }
        }

        $payloads = [];

        foreach ((array) ($file['payloads'] ?? []) as $category => $regexes) {
            if (!is_string($category)) {
                continue;
            }

            foreach ((array) $regexes as $regex) {
                if (is_string($regex) && $regex !== '' && self::compiles($regex)) {
                    $payloads[$category][] = $regex;
                }
            }
        }

        $spam = [];

        foreach (array_merge((array) Config::get('security.referrer_spam', []), (array) ($file['referrer_spam'] ?? [])) as $host) {
            $host = strtolower(trim((string) $host));

            if ($host !== '') {
                $spam[$host] = true;
            }
        }

        return self::$lists = ['probe_paths' => $probes, 'payloads' => $payloads, 'referrer_spam' => array_keys($spam)];
    }

    /** @return array<string, mixed> */
    private static function file(): array
    {
        $path = trim((string) Config::get('security.patterns', ''));
        $path = $path !== '' && is_file($path) ? $path : dirname(__DIR__, 2) . '/resources/security.php';

        try {
            $data = require $path;
        } catch (\Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /** URL-decoded twice: one layer of double encoding (`%252e%252e`) is a common evasion. */
    private static function decode(string $value): string
    {
        return rawurldecode(rawurldecode(str_replace('+', ' ', $value)));
    }

    private static function rx(string $regex): string
    {
        return '~' . str_replace('~', '\\~', $regex) . '~i';
    }

    private static function compiles(string $regex): bool
    {
        set_error_handler(static fn () => true);

        try {
            return preg_match(self::rx($regex), '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}

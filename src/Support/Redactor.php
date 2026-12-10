<?php

namespace Elcreator\aAnalytics\Support;

/**
 * Replaces the values of sensitive query parameters before a query string is stored.
 *
 * Names are matched by segment, not by substring: the name is split into lower-case words
 * (on `[`, `]`, `_`, `-`, `.` and camelCase), and a parameter is sensitive when a listed name
 * appears as a run of whole words. So `access_token`, `apiKey` and `user[password]` are
 * redacted, while `postcode` (list entry `code`) is not.
 *
 * The raw string is edited pair by pair instead of going through `parse_str()`, which renames
 * keys and drops duplicates.
 */
final class Redactor
{
    public const MASK = 'REDACTED';

    /** @param list<string>|null $names defaults to {@see Config::redactList()} */
    public static function query(string $query, ?array $names = null): string
    {
        $query = ltrim($query, '?');

        if ($query === '') {
            return '';
        }

        $needles = self::needles($names ?? Config::redactList());

        if ($needles === []) {
            return $query;
        }

        $pairs = explode('&', $query);

        foreach ($pairs as $i => $pair) {
            $eq = strpos($pair, '=');

            if ($eq === false || $eq === strlen($pair) - 1) {
                continue;
            }

            $name = substr($pair, 0, $eq);

            if (self::matches(rawurldecode(str_replace('+', ' ', $name)), $needles)) {
                $pairs[$i] = $name . '=' . self::MASK;
            }
        }

        return implode('&', $pairs);
    }

    /** The query and, when it looks like one (`#access_token=…`), the fragment of a URL or path. */
    public static function url(string $url, ?array $names = null): string
    {
        $fragment = null;
        $hash = strpos($url, '#');

        if ($hash !== false) {
            $fragment = substr($url, $hash + 1);
            $url = substr($url, 0, $hash);
        }

        $mark = strpos($url, '?');

        if ($mark !== false) {
            $url = substr($url, 0, $mark) . '?' . self::query(substr($url, $mark + 1), $names);
        }

        if ($fragment !== null) {
            $url .= '#' . (str_contains($fragment, '=') ? self::query($fragment, $names) : $fragment);
        }

        return $url;
    }

    /** @param list<string> $names */
    public static function isSensitive(string $name, ?array $names = null): bool
    {
        return self::matches($name, self::needles($names ?? Config::redactList()));
    }

    /** @param list<string> $needles each `_word_word_` */
    private static function matches(string $name, array $needles): bool
    {
        $haystack = '_' . implode('_', self::words($name)) . '_';

        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function needles(array $names): array
    {
        $needles = [];

        foreach ($names as $name) {
            $words = self::words((string) $name);

            if ($words !== []) {
                $needles[] = '_' . implode('_', $words) . '_';
            }
        }

        return array_values(array_unique($needles));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $name = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name);

        return array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($name)) ?: [], static fn (string $w) => $w !== ''));
    }
}

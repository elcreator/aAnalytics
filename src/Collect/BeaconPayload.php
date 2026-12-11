<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Support\Redactor;

/**
 * The beacon wire format, validated and clamped. Unknown keys are ignored, so nothing the client
 * sends reaches a table unless it is listed here. The raw body is never kept.
 *
 * The body (text/plain, from `navigator.sendBeacon`) is one JSON object or a JSON array of them.
 * Every item has:
 *
 * - `id`  beacon id, 8-40 characters of `[A-Za-z0-9_-]`, random per item (retries reuse it)
 * - `k`   kind: `pv` pageview, `en` engagement, `ev` event, `vi` web vital
 * - `dnt`, `gpc` optional booleans read client-side (`navigator.doNotTrack`, `globalPrivacyControl`)
 * - `h`   optional headless hint bits, sent only when non-zero: 1 navigator.webdriver, 2 no
 *         navigator.languages, 4 zero-wide screen (see Classify\Bots); OR-ed over the items
 *
 * and, by kind:
 *
 * - `pv`: `d` doc id, `u` page URL or path (e.js sends click-id values such as `gclid` as `1`), `r` referrer URL, `s` screen class (xs|sm|md|lg|xl),
 *         `l` language, `ch` client hints `{m: mobile bool, p: platform}`
 * - `en`: `pid` id of the pageview beacon, `e` visible milliseconds, `p` max scroll percent
 * - `ev`: `d`, `u`, `n` name (`[A-Za-z0-9_.:-]`, up to 64), `pr` flat props object, `v` numeric value
 * - `vi`: `d`, `u`, `m` metric (LCP|INP|CLS|FCP|TTFB), `v` value (ms; CLS unitless), `rt` rating
 *         (good|needs-improvement|poor; the collector rates by the thresholds instead), `at` flat
 *         attribution object (kept keys: Support\WebVitals::attribution()). v.js sends its items
 *         as one array, each with its own `id`, `dnt` and `gpc`
 *
 * An item that fails validation is dropped; the others are kept.
 */
final class BeaconPayload
{
    public const PAGEVIEW = 'pv';

    public const ENGAGEMENT = 'en';

    public const EVENT = 'ev';

    public const VITAL = 'vi';

    public const METRICS = ['LCP', 'INP', 'CLS', 'FCP', 'TTFB'];

    public const RATINGS = ['good', 'needs-improvement', 'poor'];

    public const SCREENS = ['xs', 'sm', 'md', 'lg', 'xl'];

    private const ID = '/^[A-Za-z0-9_-]{8,40}$/';

    private const URL_LENGTH = 2048;

    private const PROPS_MAX = 20;

    private const PROP_VALUE_LENGTH = 200;

    private const PROPS_JSON_LENGTH = 2048;

    /**
     * @param list<array<string, mixed>> $items normalised items, each with `id` and `kind`
     */
    private function __construct(
        public readonly array $items,
        public readonly bool $dnt,
        public readonly bool $gpc,
        public readonly int $headless = 0,
    ) {
    }

    /** Null when the body is too large, not JSON, or holds no valid item. */
    public static function parse(string $body, int $maxBytes, int $maxItems): ?self
    {
        if ($body === '' || strlen($body) > $maxBytes) {
            return null;
        }

        try {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $list = array_is_list($data) ? $data : [$data];

        if ($list === [] || count($list) > $maxItems) {
            return null;
        }

        $items = [];
        $ids = [];
        $dnt = false;
        $gpc = false;
        $headless = 0;

        foreach ($list as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $dnt = $dnt || ($raw['dnt'] ?? false) === true;
            $gpc = $gpc || ($raw['gpc'] ?? false) === true;
            $headless |= self::int($raw['h'] ?? 0, 0, 7);

            $item = self::item($raw);

            if ($item !== null && !isset($ids[$item['id']])) {
                $ids[$item['id']] = true;
                $items[] = $item;
            }
        }

        return $items === [] ? null : new self($items, $dnt, $gpc, $headless);
    }

    /** @return array<string, mixed>|null */
    private static function item(array $raw): ?array
    {
        $id = $raw['id'] ?? null;
        $kind = $raw['k'] ?? null;

        if (!is_string($id) || preg_match(self::ID, $id) !== 1) {
            return null;
        }

        return match ($kind) {
            self::PAGEVIEW => ['id' => $id, 'kind' => $kind] + self::page($raw) + [
                'referrer' => self::string($raw['r'] ?? '', self::URL_LENGTH),
                'screen' => in_array($raw['s'] ?? null, self::SCREENS, true) ? $raw['s'] : '',
                'lang' => self::lang($raw['l'] ?? ''),
                'hints' => self::hints($raw['ch'] ?? null),
            ],
            self::ENGAGEMENT => self::engagement($id, $raw),
            self::EVENT => self::event($id, $raw),
            self::VITAL => self::vital($id, $raw),
            default => null,
        };
    }

    /** @return array{doc_id: int, url: string} */
    private static function page(array $raw): array
    {
        return [
            'doc_id' => self::int($raw['d'] ?? 0, 0, 4294967295),
            'url' => self::string($raw['u'] ?? '', self::URL_LENGTH),
        ];
    }

    private static function engagement(string $id, array $raw): ?array
    {
        $pid = $raw['pid'] ?? null;

        if (!is_string($pid) || preg_match(self::ID, $pid) !== 1) {
            return null;
        }

        return [
            'id' => $id,
            'kind' => self::ENGAGEMENT,
            'pid' => $pid,
            'engaged_ms' => self::int($raw['e'] ?? 0, 0, 86400000),
            'scroll_pct' => self::int($raw['p'] ?? 0, 0, 100),
        ];
    }

    private static function event(string $id, array $raw): ?array
    {
        $name = self::eventName($raw['n'] ?? null);

        if ($name === null) {
            return null;
        }

        return ['id' => $id, 'kind' => self::EVENT] + self::page($raw) + [
            'name' => $name,
            'props' => self::props($raw['pr'] ?? null),
            'value' => self::eventValue($raw['v'] ?? null),
        ];
    }

    /** An event name (`[A-Za-z0-9_.:-]`, up to 64), or null; shared with server-side `aAnalytics.Track`. */
    public static function eventName(mixed $raw): ?string
    {
        return is_string($raw) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $raw) === 1 ? $raw : null;
    }

    /** A finite number below 1e11 in magnitude, else null. */
    public static function eventValue(mixed $raw): ?float
    {
        $value = is_int($raw) || is_float($raw) ? (float) $raw : null;

        return $value !== null && is_finite($value) && abs($value) < 1e11 ? $value : null;
    }

    private static function vital(string $id, array $raw): ?array
    {
        $metric = is_string($raw['m'] ?? null) ? strtoupper($raw['m']) : '';
        $value = $raw['v'] ?? null;

        if (!in_array($metric, self::METRICS, true) || !(is_int($value) || is_float($value))) {
            return null;
        }

        $value = (float) $value;

        if (!is_finite($value) || $value < 0 || $value > 1e7) {
            return null;
        }

        return ['id' => $id, 'kind' => self::VITAL] + self::page($raw) + [
            'metric' => $metric,
            'value' => $value,
            'rating' => in_array($raw['rt'] ?? null, self::RATINGS, true) ? $raw['rt'] : '',
            'attribution' => self::props($raw['at'] ?? null),
        ];
    }

    /**
     * A flat map of scalars: at most 20 keys, values cut to 200 characters, 2 KB encoded. Keys
     * that look sensitive (per the redaction list) keep the key and lose the value.
     *
     * @return array<string, scalar|null>|null
     */
    public static function props(mixed $raw): ?array
    {
        if (!is_array($raw) || $raw === [] || array_is_list($raw)) {
            return null;
        }

        $props = [];

        foreach ($raw as $key => $value) {
            if (count($props) >= self::PROPS_MAX) {
                break;
            }

            if (!is_string($key) || preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $key) !== 1) {
                continue;
            }

            if (is_string($value)) {
                $value = self::string($value, self::PROP_VALUE_LENGTH);
            } elseif (is_float($value) && !is_finite($value)) {
                continue;
            } elseif (!is_int($value) && !is_float($value) && !is_bool($value) && $value !== null) {
                continue;
            }

            $props[$key] = Redactor::isSensitive($key) ? Redactor::MASK : $value;
        }

        if ($props === [] || strlen((string) json_encode($props)) > self::PROPS_JSON_LENGTH) {
            return null;
        }

        return $props;
    }

    /** @return array{mobile: bool|null, platform: string} */
    private static function hints(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];

        return [
            'mobile' => is_bool($raw['m'] ?? null) ? $raw['m'] : null,
            'platform' => self::string($raw['p'] ?? '', 32),
        ];
    }

    private static function lang(mixed $raw): string
    {
        $raw = is_string($raw) ? trim($raw) : '';

        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $raw) === 1 ? $raw : '';
    }

    private static function int(mixed $raw, int $min, int $max): int
    {
        if (is_float($raw) && is_finite($raw)) {
            $raw = (int) round($raw);
        }

        if (is_string($raw) && ctype_digit($raw)) {
            $raw = (int) $raw;
        }

        return is_int($raw) ? max($min, min($max, $raw)) : $min;
    }

    /** Valid UTF-8, cut to `$max` characters; anything that is not a string is empty. */
    public static function string(mixed $raw, int $max): string
    {
        if (!is_string($raw)) {
            return '';
        }

        return mb_substr(mb_scrub(trim($raw), 'UTF-8'), 0, $max, 'UTF-8');
    }
}

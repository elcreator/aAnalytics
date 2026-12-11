<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\SiteKey;

/**
 * Form spam helpers for any form (FormLister, sCommerce checkout, aSocial, hand-made):
 * {@see fields()} prints a honeypot input and a signed render-time token, {@see check()} judges
 * a submission and records a `form_spam` signal when it fails. Only the form name, the reasons
 * and the link count are recorded; no field value ever leaves `check()`.
 *
 * The token is signed with a key derived from `security.form.key`, else the CMS `app.key`, else
 * the install path, so it cannot be backdated by hand. A missing or broken token is not spam by
 * itself (a cached page, an old tab, a changed key): it only disables the time check.
 */
final class FormGuard
{
    public const SIGNAL = 'form_spam';

    public const ORIGIN = 'form';

    public const HONEYPOT_FIELD = 'aa_hp';

    public const TOKEN_FIELD = 'aa_ts';

    public const HONEYPOT = 'honeypot';

    public const TOO_FAST = 'too_fast';

    public const LINKS = 'links';

    /** @var \Closure(): int|null test seam for the clock */
    public static ?\Closure $clock = null;

    /** The two hidden inputs; place them inside the form. */
    public static function fields(string $form = ''): string
    {
        $token = htmlspecialchars(self::token($form), ENT_QUOTES);

        return '<input type="text" name="' . self::HONEYPOT_FIELD . '" value="" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">'
            . '<input type="hidden" name="' . self::TOKEN_FIELD . '" value="' . $token . '">';
    }

    /** `time.signature` for this form. */
    public static function token(string $form = ''): string
    {
        $now = self::now();

        return $now . '.' . self::sign($now, $form);
    }

    /**
     * Judge one submission. Reasons: `honeypot` (the hidden field has a value), `too_fast`
     * (a valid token younger than `security.form.min_seconds`), `links` (more than
     * `security.form.max_links` URLs across the string fields). A failure is recorded as a
     * signal unless `$record` is false.
     *
     * @param array<string, mixed> $input the submitted fields
     * @return array{ok: bool, reasons: list<string>, links: int, seconds: int|null}
     */
    public static function check(array $input, string $form = '', bool $record = true): array
    {
        $reasons = [];

        if (trim((string) (is_scalar($input[self::HONEYPOT_FIELD] ?? null) ? $input[self::HONEYPOT_FIELD] : '')) !== '') {
            $reasons[] = self::HONEYPOT;
        }

        $seconds = self::age(is_string($input[self::TOKEN_FIELD] ?? null) ? $input[self::TOKEN_FIELD] : '', $form);

        if ($seconds !== null && $seconds < Config::securityFormMinSeconds()) {
            $reasons[] = self::TOO_FAST;
        }

        $links = self::links($input);
        $max = Config::securityFormMaxLinks();

        if ($max > 0 && $links > $max) {
            $reasons[] = self::LINKS;
        }

        if ($reasons !== [] && $record) {
            self::record($form, $reasons, $links, $seconds);
        }

        return ['ok' => $reasons === [], 'reasons' => $reasons, 'links' => $links, 'seconds' => $seconds];
    }

    /** URLs (http, https, www., bbcode [url]) across every string field but ours. */
    public static function links(array $input): int
    {
        $count = 0;

        array_walk_recursive($input, static function ($value, $key) use (&$count): void {
            if (is_string($value) && !in_array($key, [self::HONEYPOT_FIELD, self::TOKEN_FIELD], true)) {
                $count += preg_match_all('~(https?://|\bwww\.|\[url)~i', $value);
            }
        });

        return $count;
    }

    /** Seconds since a valid token was made; null for a missing, forged or future token. */
    private static function age(string $token, string $form): ?int
    {
        if (preg_match('/^(\d{9,12})\.([0-9a-f]{32})$/', $token, $m) !== 1 || !hash_equals(self::sign((int) $m[1], $form), $m[2])) {
            return null;
        }

        $age = self::now() - (int) $m[1];

        return $age >= 0 ? $age : null;
    }

    private static function sign(int $time, string $form): string
    {
        return substr(hash_hmac('sha256', $time . '|' . $form, self::key()), 0, 32);
    }

    private static function key(): string
    {
        $key = (string) Config::get('security.form.key', '');

        if ($key === '') {
            try {
                $key = (string) config('app.key', '');
            } catch (\Throwable) {
                $key = '';
            }
        }

        return hash('sha256', 'aa-form|' . ($key !== '' ? $key : dirname(__DIR__, 2)));
    }

    private static function now(): int
    {
        return self::$clock !== null ? (self::$clock)() : time();
    }

    /** @param list<string> $reasons */
    private static function record(string $form, array $reasons, int $links, ?int $seconds): void
    {
        try {
            $request = function_exists('app') && app()->bound('request') ? app('request') : null;
            $request = $request instanceof \Illuminate\Http\Request ? $request : null;
            $signal = Signals::signalRecord(self::SIGNAL, [
                'severity' => in_array(self::HONEYPOT, $reasons, true) ? 2 : 1,
                'method' => $request?->getRealMethod() ?? '',
                'path' => $request?->getPathInfo() ?? '',
                'ua' => $request !== null ? (string) $request->headers->get('User-Agent', '') : '',
                'detail' => array_filter([
                    'form' => substr($form, 0, 64),
                    'reasons' => implode(',', $reasons),
                    'links' => $links,
                    'seconds' => $seconds,
                ], static fn ($v) => $v !== '' && $v !== null),
            ], SiteKey::current(), self::ORIGIN);

            if ($signal !== null) {
                Buffer::add($signal);
                Events::flushInConsole();
            }
        } catch (\Throwable) {
            // The form is answered whatever happens here.
        }
    }
}

<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Classify\Bots;
use Elcreator\aAnalytics\Collect\Record;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Support\Config;

/**
 * The cheap, inline half of the security layer, run in the deferred flush on server hits (the
 * only records that know the IP, the method and the raw query). Each check is a regex or an
 * in-memory counter, never a query; a match becomes an `aa_signals` row (with the IP and the
 * visitor hash in hex), and {@see Scorer} turns signals into scores later.
 *
 * Kinds: `probe_path` (a real 404 on a probe pattern), `not_found` (any other real 404),
 * `payload` (attack pattern in the path or query: categories only), `header_anomaly`,
 * `referrer_spam` (a listed referrer) and `rate` (a per-minute threshold crossed).
 * Signals keep the path without its query; nothing of a body is ever seen here.
 */
final class Sensors
{
    public const ORIGIN = 'sensor';

    public const PROBE = 'probe_path';

    public const NOT_FOUND = 'not_found';

    public const PAYLOAD = 'payload';

    public const HEADERS = 'header_anomaly';

    public const REFERRER = 'referrer_spam';

    public const RATE = 'rate';

    /** Methods a page request never needs; WebDAV and debugging verbs are scanner traffic. */
    public const ODD_METHODS = ['TRACE', 'TRACK', 'DEBUG', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK', 'SEARCH'];

    /**
     * @param list<Record> $records hashed, IPs still present
     * @return list<Record> signal records to write with the batch
     */
    public static function inspect(array $records): array
    {
        if (!Config::securitySensors()) {
            return [];
        }

        $signals = [];

        foreach ($records as $record) {
            if ($record->kind !== Record::SERVER || !is_array($record->security) || !is_string($record->security['ip'] ?? null)) {
                continue;
            }

            foreach (self::check($record) as [$kind, $severity, $detail]) {
                $signal = Signals::signalRecord($kind, [
                    'ip' => $record->security['ip'],
                    'ua' => (string) ($record->security['ua'] ?? ''),
                    'method' => (string) ($record->security['method'] ?? ''),
                    'path' => (string) ($record->row['path'] ?? ''),
                    'severity' => $severity,
                    'detail' => $detail + ($record->visitor !== null ? ['visitor' => bin2hex($record->visitor)] : []),
                ], $record->siteKey, self::ORIGIN);

                if ($signal !== null) {
                    $signals[] = $signal;
                }
            }
        }

        return $signals;
    }

    /** @return list<array{string, int, array<string, scalar>}> kind, severity, detail */
    public static function check(Record $record): array
    {
        $s = $record->security;
        $path = (string) ($record->row['path'] ?? '');
        $query = (string) ($s['query'] ?? '');
        $ua = (string) ($s['ua'] ?? '');
        $out = [];

        if ((int) ($record->row['status'] ?? 0) === 404) {
            $probe = Patterns::probe($path);
            $out[] = $probe !== null ? [self::PROBE, 2, ['pattern' => $probe]] : [self::NOT_FOUND, 0, ['status' => 404]];
        }

        $payloads = Patterns::payloads($path, $query);

        if ($payloads !== []) {
            $out[] = [self::PAYLOAD, 1, ['cats' => implode(',', $payloads)]];
        }

        $anomalies = self::headerAnomalies($s);

        if ($anomalies !== []) {
            $out[] = [self::HEADERS, 0, ['reasons' => implode(',', $anomalies)]];
        }

        $spam = Patterns::referrerSpam((string) ($record->row['ref_host'] ?? ''));

        if ($spam !== null) {
            $out[] = [self::REFERRER, 1, ['host' => $spam]];
        }

        // A named crawler is judged by aa:verify-bots, not by its request rate; scripts and
        // unnamed bots are not.
        $bot = Bots::classify($ua);

        if ($bot === null || in_array($bot['class'], [Bots::LIBRARY, Bots::OTHER], true)) {
            $rate = RateCounter::hit((string) $s['ip'], $path, $query);

            if ($rate['flags'] !== []) {
                $out[] = [self::RATE, 1, [
                    'flags' => implode(',', $rate['flags']),
                    'hits' => $rate['hits'],
                    'paths' => $rate['paths'],
                    'sequence' => $rate['sequence'],
                    'family' => $rate['family'],
                ]];
            }
        }

        return $out;
    }

    /**
     * Header and method oddities of a client that claims to be a browser: no `Accept`, no
     * `Accept-Language`, a Chromium UA on HTTPS without client hints (Chromium sends `Sec-CH-UA`
     * there), client hints from a UA that is not Chromium. Odd methods count for everyone.
     *
     * @param array<string, mixed> $s
     * @return list<string>
     */
    public static function headerAnomalies(array $s): array
    {
        $out = [];
        $ua = (string) ($s['ua'] ?? '');

        if (in_array((string) ($s['method'] ?? ''), self::ODD_METHODS, true)) {
            $out[] = 'method';
        }

        // Bots and tools are honest about what they are; these checks are for browser claims.
        if (!str_starts_with($ua, 'Mozilla/') || Bots::classify($ua) !== null) {
            return $out;
        }

        if (empty($s['accept'])) {
            $out[] = 'no_accept';
        }

        if (empty($s['accept_language'])) {
            $out[] = 'no_language';
        }

        $chromium = preg_match('~Chrome/(\d+)~', $ua, $m) === 1 && (int) $m[1] >= 90 && !str_contains($ua, 'Firefox/');

        if ($chromium && !empty($s['secure']) && empty($s['client_hints'])) {
            $out[] = 'no_client_hints';
        }

        if (!$chromium && !empty($s['client_hints'])) {
            $out[] = 'hints_mismatch';
        }

        return $out;
    }
}

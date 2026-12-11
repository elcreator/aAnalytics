<?php

namespace Elcreator\aAnalytics\Classify;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Collect\Record;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Support\Facades\DB;

/**
 * Run in the deferred flush, after hashing and before the IPs are dropped. A hit whose UA
 * claims a verifiable crawler either gets the cached result for its IP (`bot_check` ok|fail) or
 * leaves a `bot_claim` signal in `aa_signals` (the only table with IPs): `aa:verify-bots` checks
 * the IP later and back-fills `bot_check` on that visitor's hits of the day by the visitor hash
 * the claim carries. One claim per IP, visitor and day.
 */
final class BotClaims
{
    public const SIGNAL = 'bot_claim';

    public const ORIGIN = 'collect';

    /**
     * @param list<Record> $records hashed, IPs still present
     * @return list<Record> the records (claimed hits with a cached result replaced) plus new claim signals
     */
    public static function process(array $records): array
    {
        if (!Config::botVerify()) {
            return $records;
        }

        $out = [];
        $claims = [];
        $cache = [];

        foreach ($records as $record) {
            $name = (string) ($record->row['bot_name'] ?? '');

            if (!in_array($record->kind, [BeaconPayload::PAGEVIEW, Record::SERVER], true) || $name === '' || $record->ip === null || $record->visitor === null || Bots::verifyDomains($name) === []) {
                $out[] = $record;

                continue;
            }

            $key = Ip::actorKey($record->ip)['key'] ?? null;

            if ($key === null) {
                $out[] = $record;

                continue;
            }

            $cache[$key . "\0" . $name] ??= self::cached($key, $name, $record->ts);
            $result = $cache[$key . "\0" . $name];

            if ($result !== null) {
                $out[] = self::withCheck($record, $result);

                continue;
            }

            $out[] = $record;
            $claimKey = $record->siteKey . "\0" . $record->ip . "\0" . $record->visitor . "\0" . $name;

            if (!isset($claims[$claimKey]) && !self::claimed($record, $name)) {
                $claims[$claimKey] = Signals::signalRecord(self::SIGNAL, [
                    'ip' => $record->ip,
                    'ua' => (string) $record->userAgent,
                    'path' => (string) ($record->row['path'] ?? ''),
                    'bot' => $name,
                    'visitor' => bin2hex($record->visitor),
                ], $record->siteKey, self::ORIGIN);
            }
        }

        return array_merge($out, array_values(array_filter($claims)));
    }

    /** A still-valid result for this IP and bot: ok or fail; null when unknown or stale. */
    public static function cached(string $key, string $name, string $ts): ?string
    {
        $since = (new \DateTimeImmutable($ts))->modify('-' . Config::botVerifyDays() . ' days')->format('Y-m-d H:i:s');
        $row = DB::table(Verification::CACHE)->where('actor_key', $key)->where('bot', $name)->where('ts', '>=', $since)->first();
        $result = $row !== null ? (string) $row->result : '';

        return in_array($result, [Verification::OK, Verification::FAIL], true) ? $result : null;
    }

    private static function claimed(Record $record, string $name): bool
    {
        $day = substr($record->ts, 0, 10) . ' 00:00:00';
        $visitor = bin2hex((string) $record->visitor);

        foreach (DB::table('aa_signals')->where('kind', self::SIGNAL)->where('ip', inet_pton((string) Ip::normalise((string) $record->ip)))->where('ts', '>=', $day)->pluck('detail') as $detail) {
            $detail = is_string($detail) ? json_decode($detail, true) : null;

            if (is_array($detail) && ($detail['visitor'] ?? null) === $visitor && ($detail['bot'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }

    private static function withCheck(Record $record, string $result): Record
    {
        return new Record(
            kind: $record->kind,
            beacon: $record->beacon,
            siteKey: $record->siteKey,
            ts: $record->ts,
            row: array_merge($record->row, ['bot_check' => $result]),
            target: $record->target,
            ip: $record->ip,
            userAgent: $record->userAgent,
            visitor: $record->visitor,
        );
    }
}

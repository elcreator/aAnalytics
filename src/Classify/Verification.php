<?php

namespace Elcreator\aAnalytics\Classify;

use Carbon\Carbon;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Support\Facades\DB;

/**
 * `aa:verify-bots`: checks the IPs of recent `bot_claim` signals ({@see BotClaims}) by reverse DNS
 * plus forward confirmation, caches the result per IP in `aa_bot_checks`, and back-fills
 * `aa_hits.bot_check` on the claiming visitor's hits of that day.
 *
 * - ok: the PTR host is (a subdomain of) one of the bot's documented domains and resolves back
 *   to the same IP.
 * - fail: no PTR, a foreign host, or a host that does not resolve back. A fresh failure adds a
 *   `bot_impersonation` signal (a strong signal for the security layer).
 * - a lookup error is neither: nothing is cached and the claim is retried on the next run.
 */
final class Verification
{
    public const CACHE = 'aa_bot_checks';

    public const OK = 'ok';

    public const FAIL = 'fail';

    public const IMPERSONATION = 'bot_impersonation';

    /** Claims older than this are not looked at any more. */
    public const LOOKBACK_DAYS = 2;

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{ips: int, looked_up: int, ok: int, fail: int, unknown: int, hits: int} */
    public function run(?int $limit = null, ?\DateTimeInterface $now = null): array
    {
        $now = Carbon::instance($now ?? Carbon::now())->setTimezone(date_default_timezone_get());
        $limit ??= Config::botVerifyLimit();
        $stats = ['ips' => 0, 'looked_up' => 0, 'ok' => 0, 'fail' => 0, 'unknown' => 0, 'hits' => 0];
        $resolver = $this->resolver ?? self::resolver();

        foreach ($this->claims($now) as $ip => $claims) {
            $stats['ips']++;
            $name = $claims[0]['bot'];
            $key = Ip::actorKey($ip)['key'] ?? null;

            if ($key === null) {
                continue;
            }

            $result = BotClaims::cached($key, $name, $now->format('Y-m-d H:i:s'));

            if ($result === null) {
                if ($stats['looked_up'] >= $limit) {
                    $stats['unknown']++;

                    continue;
                }

                $stats['looked_up']++;
                $check = self::check($ip, Bots::verifyDomains($name), $resolver);

                if ($check === null) {
                    $stats['unknown']++;

                    continue;
                }

                $result = $check['result'];
                $this->store($key, $name, $check, $now);

                if ($result === self::FAIL) {
                    $this->impersonation($ip, $name, $check['host'], $claims[0]['site_key']);
                }
            }

            $stats[$result]++;

            foreach ($claims as $claim) {
                $stats['hits'] += $this->backfill($claim, $name, $result);
            }
        }

        return $stats;
    }

    /**
     * Reverse DNS, domain suffix on a label boundary, forward confirmation over A and AAAA.
     *
     * @param list<string> $domains
     * @return array{result: string, host: string}|null null when a lookup failed
     */
    public static function check(string $ip, array $domains, Resolver $resolver): ?array
    {
        $packed = @inet_pton($ip);

        if ($packed === false || $domains === []) {
            return null;
        }

        $host = $resolver->reverse($ip);

        if ($host === null) {
            return null;
        }

        $host = strtolower(rtrim($host, '.'));

        if ($host === '' || !self::inDomains($host, $domains)) {
            return ['result' => self::FAIL, 'host' => $host];
        }

        $addresses = $resolver->forward($host);

        if ($addresses === null) {
            return null;
        }

        foreach ($addresses as $address) {
            if (@inet_pton((string) $address) === $packed) {
                return ['result' => self::OK, 'host' => $host];
            }
        }

        return ['result' => self::FAIL, 'host' => $host];
    }

    /** @param list<string> $domains */
    public static function inDomains(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            $domain = strtolower(trim($domain, ' .'));

            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain))) {
                return true;
            }
        }

        return false;
    }

    /** The bound `aanalytics.resolver` when it is a {@see Resolver}, else the system resolver. */
    public static function resolver(): Resolver
    {
        try {
            if (function_exists('app') && app()->bound(Resolver::BINDING)) {
                $bound = app(Resolver::BINDING);

                if ($bound instanceof Resolver) {
                    return $bound;
                }
            }
        } catch (\Throwable) {
            // Fall back to the system resolver.
        }

        return new DnsResolver();
    }

    /**
     * Recent claims grouped by IP, newest claim first per IP.
     *
     * @return array<string, list<array{bot: string, visitor: string, site_key: string, day: string}>>
     */
    private function claims(\DateTimeInterface $now): array
    {
        $since = Carbon::instance($now)->subDays(self::LOOKBACK_DAYS)->format('Y-m-d H:i:s');
        $out = [];

        $rows = DB::table('aa_signals')
            ->select(['ts', 'site_key', 'ip', 'detail'])
            ->where('kind', BotClaims::SIGNAL)
            ->where('ts', '>=', $since)
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
            $packed = is_resource($row->ip) ? stream_get_contents($row->ip) : $row->ip;
            $ip = is_string($packed) && $packed !== '' ? @inet_ntop($packed) : false;
            $detail = is_string($row->detail) ? json_decode($row->detail, true) : null;

            if ($ip === false || !is_array($detail) || !is_string($detail['bot'] ?? null) || !is_string($detail['visitor'] ?? null)) {
                continue;
            }

            $out[$ip][] = ['bot' => $detail['bot'], 'visitor' => $detail['visitor'], 'site_key' => (string) $row->site_key, 'day' => substr((string) $row->ts, 0, 10)];
        }

        return $out;
    }

    /** @param array{result: string, host: string} $check */
    private function store(string $key, string $name, array $check, \DateTimeInterface $now): void
    {
        DB::table(self::CACHE)->updateOrInsert(['actor_key' => $key], [
            'bot' => substr($name, 0, 64),
            'result' => $check['result'],
            'host' => substr($check['host'], 0, 255),
            'ts' => $now->format('Y-m-d H:i:s'),
        ]);

        // The security layer's actor, when there is one already, learns the verified name.
        DB::table('aa_actors')->where('key', $key)->update(['verified_bot' => $check['result'] === self::OK ? substr($name, 0, 32) : '']);
    }

    private function impersonation(string $ip, string $name, string $host, string $siteKey): void
    {
        $signal = Signals::signalRecord(self::IMPERSONATION, ['ip' => $ip, 'severity' => 3, 'bot' => $name, 'host' => $host], $siteKey, BotClaims::ORIGIN);

        if ($signal !== null) {
            Buffer::writer()->write([$signal]);
        }
    }

    /** @param array{bot: string, visitor: string, site_key: string, day: string} $claim */
    private function backfill(array $claim, string $name, string $result): int
    {
        if ($claim['bot'] !== $name || preg_match('/^[0-9a-f]{16}$/', $claim['visitor']) !== 1) {
            return 0;
        }

        $next = (new \DateTimeImmutable($claim['day']))->modify('+1 day')->format('Y-m-d');

        return DB::table('aa_hits')
            ->where('site_key', $claim['site_key'])
            ->where('visitor', hex2bin($claim['visitor']))
            ->where('bot_name', $name)
            ->where('bot_check', '')
            ->where('ts', '>=', $claim['day'] . ' 00:00:00')
            ->where('ts', '<', $next . ' 00:00:00')
            ->update(['bot_check' => $result]);
    }
}

<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * States and who may never be challenged or blocked.
 *
 * - `observe` is the default; `challenge` from {@see Config::securityStateThreshold()} 50,
 *   `block` from 100; both always carry `status_until`.
 * - `allow` is a manager's choice (no expiry) or implied: the allowlist, loopback and the
 *   server's own addresses, Cloudflare and trusted proxies, verified good bots and the IPs of
 *   managers with a live session (`active_user_sessions`).
 */
final class Policy
{
    public const OBSERVE = 'observe';

    public const CHALLENGE = 'challenge';

    public const BLOCK = 'block';

    public const ALLOW = 'allow';

    public const STATES = [self::OBSERVE, self::CHALLENGE, self::BLOCK, self::ALLOW];

    /** Managers' sessions younger than this count as "recent". */
    public const MANAGER_WINDOW = 7 * 86400;

    /** @var array<string, true>|null hex keys of managers' IPs, per pass */
    private static ?array $managers = null;

    public static function recommend(int $score): string
    {
        return match (true) {
            $score >= Config::securityStateThreshold(self::BLOCK) => self::BLOCK,
            $score >= Config::securityStateThreshold(self::CHALLENGE) => self::CHALLENGE,
            default => self::OBSERVE,
        };
    }

    /**
     * Never challenged or blocked, whatever the score; checked without the database (the
     * request path uses it).
     */
    public static function trusted(string $ipOrRange): bool
    {
        $ip = Ip::normalise(explode('/', $ipOrRange)[0]);

        if ($ip === null) {
            return false;
        }

        if (self::isLocal($ip) || Ip::inCloudflareRanges($ip)) {
            return true;
        }

        foreach ([...Config::securityAllowlist(), ...Config::trustedProxies(), ...self::serverIps()] as $range) {
            if (Ip::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /** {@see trusted()} plus what needs the database: a verified bot, a manager's recent IP. */
    public static function allowed(string $key, ?object $actor = null): ?string
    {
        if ($actor !== null && (string) ($actor->status ?? '') === self::ALLOW) {
            return 'manual';
        }

        if ($actor !== null && (string) ($actor->verified_bot ?? '') !== '') {
            return 'verified_bot';
        }

        $ip = self::ipOfKey($key);

        if ($ip === null) {
            return null;
        }

        if (self::trusted($ip)) {
            return 'trusted';
        }

        return isset(self::managerIps()[$key]) ? 'manager' : null;
    }

    /** The text IP of an `ip` actor key (hex), or the network of a subnet key. */
    public static function ipOfKey(string $key): ?string
    {
        if (str_contains($key, '/')) {
            return Ip::normalise(explode('/', $key)[0]);
        }

        $packed = ctype_xdigit($key) && in_array(strlen($key), [8, 32], true) ? hex2bin($key) : false;

        return $packed !== false ? (inet_ntop($packed) ?: null) : null;
    }

    /** @return array<string, true> hex keys of IPs with a manager session in the last week */
    public static function managerIps(): array
    {
        if (self::$managers !== null) {
            return self::$managers;
        }

        self::$managers = [];

        try {
            if (Schema::hasTable('active_user_sessions')) {
                $since = time() - self::MANAGER_WINDOW;

                foreach (DB::table('active_user_sessions')->where('lasthit', '>=', $since)->pluck('ip') as $ip) {
                    $key = is_string($ip) && $ip !== '' ? Ip::actorKey($ip) : null;

                    if ($key !== null && $key['kind'] === 'ip') {
                        self::$managers[$key['key']] = true;
                    }
                }
            }
        } catch (\Throwable) {
            // No core table: nobody is allowed on that ground.
        }

        return self::$managers;
    }

    public static function reset(): void
    {
        self::$managers = null;
    }

    private static function isLocal(string $ip): bool
    {
        return $ip === '::1' || str_starts_with($ip, '127.');
    }

    /** @return list<string> */
    private static function serverIps(): array
    {
        $out = [];

        foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $name) {
            $ip = isset($_SERVER[$name]) && is_string($_SERVER[$name]) ? Ip::normalise($_SERVER[$name]) : null;

            if ($ip !== null) {
                $out[] = $ip;
            }
        }

        return $out;
    }
}

<?php

namespace Elcreator\aAnalytics\Support;

use Illuminate\Http\Request;

/**
 * The visitor address, without trusting what a visitor can forge.
 *
 * With aCloudflare installed (`acloudflare.edge` bound), the address is normalised before the CMS
 * boots, so `request()->ip()` is the answer. Without it this is a minimal fallback: the socket
 * peer (REMOTE_ADDR) is the truth, `CF-Connecting-IP` counts only when that peer is a Cloudflare
 * edge, and `X-Forwarded-For` only when the peer is a configured proxy. Core
 * `ClientIp::fromServer()` is never used: it believes forwarding headers from anyone.
 */
final class Ip
{
    public const EDGE_BINDING = 'acloudflare.edge';

    /** @var list<array{string, int}>|null packed network, prefix length */
    private static ?array $cloudflare = null;

    /** The visitor address of the current (or given) request; null when there is none, as in CLI. */
    public static function client(?Request $request = null): ?string
    {
        $request ??= self::currentRequest();

        if ($request === null) {
            return null;
        }

        if (self::edgeNormalised()) {
            return self::normalise((string) $request->ip());
        }

        $peer = self::normalise((string) $request->server('REMOTE_ADDR', ''));

        if ($peer === null) {
            return null;
        }

        return self::resolve($peer, $request->headers->get('CF-Connecting-IP'), $request->headers->get('X-Forwarded-For'));
    }

    /**
     * Walk from the socket peer towards the visitor, one trusted hop at a time: a Cloudflare edge
     * hands over to CF-Connecting-IP, a configured proxy to the next X-Forwarded-For entry from
     * the right. The first hop that is neither is the visitor.
     */
    public static function resolve(string $peer, ?string $cfConnectingIp, ?string $forwardedFor): string
    {
        $hop = self::normalise($peer) ?? $peer;
        $proxies = Config::trustedProxies();
        $chain = [];

        if ($forwardedFor !== null && $proxies !== [] && self::inAny($hop, $proxies)) {
            $chain = array_reverse(array_map('trim', explode(',', $forwardedFor)));
        }

        $cf = $cfConnectingIp !== null ? self::normalise(trim($cfConnectingIp)) : null;

        while (true) {
            if ($cf !== null && self::isCloudflare($hop)) {
                return $cf;
            }

            if ($chain === [] || !self::inAny($hop, $proxies)) {
                return $hop;
            }

            $next = self::normalise((string) array_shift($chain));

            // A trusted proxy that forwarded garbage: the proxy itself is the last address we can vouch for.
            if ($next === null) {
                return $hop;
            }

            $hop = $next;
        }
    }

    /** True when aCloudflare has normalised the request; any failure means it has not. */
    public static function edgeNormalised(): bool
    {
        try {
            return function_exists('app') && app()->bound(self::EDGE_BINDING);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Canonical text form (IPv4-mapped IPv6 becomes IPv4), or null for anything that is not an IP. */
    public static function normalise(?string $ip): ?string
    {
        $ip = trim((string) $ip);

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($ip);

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed) ?: null;
    }

    /** The visitor's network: `a.b.c.0/24` for IPv4, the /64 for IPv6; null for an invalid address. */
    public static function subnet(string $ip): ?string
    {
        $ip = self::normalise($ip);

        if ($ip === null) {
            return null;
        }

        $packed = inet_pton($ip);
        $prefix = strlen($packed) === 4 ? 24 : 64;

        return inet_ntop(self::mask($packed, $prefix)) . '/' . $prefix;
    }

    /** `$range` is an IP or a CIDR. */
    public static function inRange(string $ip, string $range): bool
    {
        $ip = self::normalise($ip);
        $parsed = self::parseRange($range);

        if ($ip === null || $parsed === null) {
            return false;
        }

        $packed = inet_pton($ip);

        return strlen($packed) === strlen($parsed[0]) && self::mask($packed, $parsed[1]) === $parsed[0];
    }

    /**
     * The `aa_actors` key of an IP (hex of the packed, normalised address, kind `ip`) or of a
     * CIDR range (`network/prefix`, kind `subnet`; a full-length prefix is the IP itself).
     *
     * @return array{key: string, kind: string}|null
     */
    public static function actorKey(string $ipOrRange): ?array
    {
        $parsed = self::parseRange($ipOrRange);

        if ($parsed === null) {
            return null;
        }

        [$network, $prefix] = $parsed;

        if ($prefix === strlen($network) * 8) {
            return ['key' => bin2hex($network), 'kind' => 'ip'];
        }

        return ['key' => inet_ntop($network) . '/' . $prefix, 'kind' => 'subnet'];
    }

    public static function isValidRange(string $range): bool
    {
        return self::parseRange($range) !== null;
    }

    public static function isCloudflare(string $ip): bool
    {
        return Config::trustCloudflareRanges() && self::inCloudflareRanges($ip);
    }

    /** Membership in the bundled ranges whatever `ip.cloudflare` says (the doctor needs that). */
    public static function inCloudflareRanges(string $ip): bool
    {
        $ip = self::normalise($ip);

        if ($ip === null) {
            return false;
        }

        $packed = inet_pton($ip);

        foreach (self::cloudflareRanges() as [$network, $prefix]) {
            if (strlen($packed) === strlen($network) && self::mask($packed, $prefix) === $network) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $ranges */
    private static function inAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{string, int}> */
    private static function cloudflareRanges(): array
    {
        if (self::$cloudflare === null) {
            self::$cloudflare = [];

            foreach ((array) require dirname(__DIR__, 2) . '/resources/cloudflare-ips.php' as $range) {
                $parsed = self::parseRange((string) $range);

                if ($parsed !== null) {
                    self::$cloudflare[] = $parsed;
                }
            }
        }

        return self::$cloudflare;
    }

    /** @return array{string, int}|null the masked packed network and the prefix length */
    private static function parseRange(string $range): ?array
    {
        $parts = explode('/', trim($range), 2);
        $ip = self::normalise($parts[0]);

        if ($ip === null) {
            return null;
        }

        $packed = inet_pton($ip);
        $bits = strlen($packed) * 8;

        if (!isset($parts[1])) {
            return [$packed, $bits];
        }

        if (!ctype_digit($parts[1]) || (int) $parts[1] > $bits) {
            return null;
        }

        return [self::mask($packed, (int) $parts[1]), (int) $parts[1]];
    }

    private static function mask(string $packed, int $prefix): string
    {
        $out = '';

        foreach (str_split($packed) as $i => $byte) {
            $keep = max(0, min(8, $prefix - $i * 8));
            $out .= chr(ord($byte) & (0xff << (8 - $keep)) & 0xff);
        }

        return $out;
    }

    private static function currentRequest(): ?Request
    {
        try {
            if (function_exists('app') && app()->bound('request')) {
                $request = app('request');

                if ($request instanceof Request) {
                    return $request;
                }
            }

            // Core binds the request in processRoutes(); before that, a web request still has globals.
            return in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? null : Request::createFromGlobals();
        } catch (\Throwable) {
            return null;
        }
    }
}

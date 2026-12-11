<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\SiteKey;

/**
 * A stateless proof of work for challenged logins when no captcha is available. The server
 * issues `expires.bits.mac` (an HMAC over the client IP, so a token is useless elsewhere); the
 * client finds a nonce such that sha256(token ":" nonce) starts with `bits` zero bits and posts
 * `token:nonce` as {@see FIELD}. No storage: a solved token may be reused until it expires.
 */
final class ProofOfWork
{
    public const FIELD = 'aa_pow';

    public const TTL = 600;

    public static function issue(string $ip, ?int $now = null): string
    {
        $expires = ($now ?? time()) + self::TTL;
        $bits = Config::securityPowBits();

        return $expires . '.' . $bits . '.' . self::mac($expires . '.' . $bits, $ip);
    }

    public static function verify(string $answer, string $ip, ?int $now = null): bool
    {
        $parts = explode(':', $answer, 2);

        if (count($parts) !== 2 || strlen($parts[1]) > 32) {
            return false;
        }

        [$token, $nonce] = $parts;
        $fields = explode('.', $token);

        if (count($fields) !== 3 || !ctype_digit($fields[0]) || !ctype_digit($fields[1])) {
            return false;
        }

        [$expires, $bits, $mac] = $fields;

        if ((int) $expires < ($now ?? time()) || (int) $bits < Config::securityPowBits() || !hash_equals(self::mac($expires . '.' . $bits, $ip), $mac)) {
            return false;
        }

        return self::leadingZeroBits(hash('sha256', $token . ':' . $nonce, true)) >= (int) $bits;
    }

    /** A solver for tests and the doctor; the browser does the same in JavaScript. */
    public static function solve(string $token, int $max = 50_000_000): ?string
    {
        $bits = (int) (explode('.', $token)[1] ?? 0);

        for ($nonce = 0; $nonce < $max; $nonce++) {
            if (self::leadingZeroBits(hash('sha256', $token . ':' . $nonce, true)) >= $bits) {
                return $token . ':' . $nonce;
            }
        }

        return null;
    }

    public static function leadingZeroBits(string $binary): int
    {
        $bits = 0;

        foreach (str_split($binary) as $byte) {
            $value = ord($byte);

            if ($value === 0) {
                $bits += 8;

                continue;
            }

            for ($i = 7; ($value >> $i) === 0; $i--) {
                $bits++;
            }

            return $bits;
        }

        return $bits;
    }

    private static function mac(string $data, string $ip): string
    {
        return substr(hash_hmac('sha256', $data . '|' . $ip, self::secret()), 0, 32);
    }

    /** The core's hash key when there is one, else a per-install fallback; never stored with the token. */
    private static function secret(): string
    {
        try {
            $key = (string) (config('app.key') ?? '');
        } catch (\Throwable) {
            $key = '';
        }

        return 'aa-pow|' . ($key !== '' ? $key : (defined('EVO_CORE_PATH') ? (string) EVO_CORE_PATH : __DIR__) . '|' . SiteKey::current());
    }
}

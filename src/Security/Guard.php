<?php

namespace Elcreator\aAnalytics\Security;

use Carbon\Carbon;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;

/**
 * The local responder at request time: {@see decide()} reads only the compiled
 * {@see Blocklist} and the config, never the database. Nothing is enforced in `observe` mode
 * or with the `local` responder off.
 *
 * - Front pages (`OnWebPageInit`, `OnPageNotFound`) and the collector refuse a `block` with
 *   403 (or 429, `security.local.status`) and `Retry-After`; a `challenge` leaves them alone.
 * - The {@see LoginPipe} refuses a `block` and asks a `challenge` for {@see Challenge}.
 */
final class Guard
{
    /** @var (callable(int, array<string, string>, string): void)|null test seam for {@see terminate()} */
    public static $terminate = null;

    /** @return array{state: string, retry: int}|null */
    public static function decide(?string $ip, ?int $now = null): ?array
    {
        try {
            if ($ip === null || Config::securityMode() === Policy::OBSERVE || !Config::securityResponder('local')) {
                return null;
            }

            $key = Ip::actorKey($ip);

            if ($key === null || $key['kind'] !== 'ip') {
                return null;
            }

            $list = Blocklist::load();

            if (isset($list['allow'][$key['key']])) {
                return null;
            }

            $entry = $list['ip'][$key['key']] ?? null;

            if ($entry === null && $list['net'] !== []) {
                $entry = $list['net'][(string) Ip::subnet($ip)] ?? null;
            }

            $now ??= Carbon::now()->getTimestamp();

            if (!is_array($entry) || (int) ($entry[1] ?? 0) <= $now || Policy::trusted($ip)) {
                return null;
            }

            return ['state' => (string) $entry[0], 'retry' => (int) $entry[1] - $now];
        } catch (\Throwable) {
            return null;
        }
    }

    /** The decision when it is a block, else null. */
    public static function blocked(?string $ip): ?array
    {
        $decision = self::decide($ip);

        return $decision !== null && $decision['state'] === Policy::BLOCK ? $decision : null;
    }

    /** @return array<string, string> */
    public static function headers(int $retry): array
    {
        return ['Retry-After' => (string) max(1, $retry), 'Cache-Control' => 'no-store'];
    }

    /** End a front-end request with the block status; never returns outside tests. */
    public static function terminate(array $decision): void
    {
        $status = Config::securityBlockStatus();
        $headers = self::headers($decision['retry']);
        $body = $status === 429 ? 'Too Many Requests' : 'Forbidden';

        if (self::$terminate !== null) {
            (self::$terminate)($status, $headers, $body);

            return;
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');

            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if (function_exists('evo_exit')) {
            evo_exit($body);
        }

        exit($body);
    }
}

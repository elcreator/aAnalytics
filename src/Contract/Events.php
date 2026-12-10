<?php

namespace Elcreator\aAnalytics\Contract;

use Carbon\Carbon;
use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Collect\Record;
use Elcreator\aAnalytics\Reports\Annotations;
use Elcreator\aAnalytics\Security\Blocklist;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Privacy;
use Elcreator\aAnalytics\Support\SiteKey;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * String-named events of the soft contract with aCloudflare and other packages. No class of a
 * sibling is referenced: the payloads are plain arrays.
 *
 * Laravel's dispatcher spreads an array payload into positional arguments, so the convention is
 * `dispatch('aCloudflare.Purged', [$payload])` (one argument, the payload). A bare associative
 * payload arrives as positional values; {@see payload()} maps those back by the documented key
 * order. Handlers return nothing (a `false` would stop the dispatcher), except
 * `aCloudflare.CollectBypass`, whose answer is the point.
 */
final class Events
{
    public const COLLECT_BYPASS = 'aCloudflare.CollectBypass';

    public const PURGED = 'aCloudflare.Purged';

    public const IP_ACTIONED = 'aCloudflare.IpActioned';

    public const TRACK = 'aAnalytics.Track';

    public const PAGE_STATS = 'aAnalytics.PageStats';

    public const NOT_FOUND_REPORT = 'aAnalytics.NotFoundReport';

    /** `aa_annotations.kind` of a Cloudflare purge. */
    public const ANNOTATION_PURGE = 'purge';

    /** URLs of one purge kept in the annotation's meta. */
    public const PURGE_URLS = 50;

    /** Edge modes that mark an actor; the lifting ones return it to `observe`. */
    public const EDGE_MODES = ['block', 'challenge'];

    public const LIFT_MODES = ['unblock', 'allow', 'lift', 'clear', 'none'];

    /** `aa_actor_evidence.detector` of an edge action. */
    public const DETECTOR_EDGE = 'edge';

    /** @var \WeakMap<Dispatcher, true>|null dispatchers already wired: a second boot must not double-write */
    private static ?\WeakMap $registered = null;

    public static function register(Dispatcher $events): void
    {
        self::$registered ??= new \WeakMap();

        if (isset(self::$registered[$events])) {
            return;
        }

        self::$registered[$events] = true;

        $events->listen(self::COLLECT_BYPASS, [self::class, 'collectBypass']);
        $events->listen(self::PURGED, [self::class, 'purged']);
        $events->listen(self::IP_ACTIONED, [self::class, 'ipActioned']);
        $events->listen(self::TRACK, [self::class, 'track']);
    }

    /**
     * The collector and the scripts must skip the edge cache and the WAF.
     *
     * @return array{paths: list<string>, cookies: list<string>, query_params: list<string>}
     */
    public static function collectBypass(mixed ...$args): array
    {
        return ['paths' => array_values(array_unique([Config::collectorPath(), Config::scriptPath(), Config::vitalsScriptPath()])), 'cookies' => [], 'query_params' => []];
    }

    /** `{host, urls|all, reason, at}` -> an `aa_annotations` row of kind `purge`. */
    public static function purged(mixed ...$args): void
    {
        try {
            $p = self::payload($args, ['host', 'urls', 'reason', 'at']);
            $urls = is_array($p['urls'] ?? null) ? array_values(array_filter($p['urls'], 'is_string')) : [];
            $all = !empty($p['all']) || ($p['urls'] ?? null) === true || ($p['urls'] ?? null) === 'all' || $urls === [];
            $reason = BeaconPayload::string($p['reason'] ?? '', 120);
            $host = is_string($p['host'] ?? null) ? BeaconPayload::string($p['host'], 191) : '';
            $siteKey = ($host !== '' ? (new Signals())->siteForHost($host) : null) ?? SiteKey::current();

            $text = $all
                ? Lang::get('annotation_purged_all', ['reason' => $reason])
                : Lang::get('annotation_purged_urls', ['count' => count($urls), 'reason' => $reason]);

            DB::table(Annotations::TABLE)->insert([
                'ts' => self::time($p['at'] ?? null),
                'site_key' => $siteKey,
                'kind' => self::ANNOTATION_PURGE,
                'text' => mb_substr(rtrim($text, ' :'), 0, Annotations::MAX_TEXT),
                'meta' => json_encode([
                    'source' => 'acloudflare',
                    'host' => $host,
                    'all' => $all,
                    'url_count' => count($urls),
                    'urls' => array_slice($urls, 0, self::PURGE_URLS),
                    'reason' => $reason,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (\Throwable) {
            // A lost annotation is not worth an error in the purge.
        }
    }

    /**
     * `{ip, mode, ttl, note, source}` -> the actor is marked as handled at the edge (`status` =
     * the mode, `status_until` from the ttl, `edge_ref`), with an evidence row. A lifting mode
     * returns it to `observe`; an unknown mode or an invalid IP changes nothing.
     */
    public static function ipActioned(mixed ...$args): void
    {
        try {
            $p = self::payload($args, ['ip', 'mode', 'ttl', 'note', 'source']);
            $key = is_string($p['ip'] ?? null) ? Ip::actorKey($p['ip']) : null;
            $mode = strtolower(trim((string) ($p['mode'] ?? '')));
            $lift = in_array($mode, self::LIFT_MODES, true);

            if ($key === null || (!$lift && !in_array($mode, self::EDGE_MODES, true))) {
                return;
            }

            $now = Carbon::now();
            $ttl = is_numeric($p['ttl'] ?? null) ? (int) $p['ttl'] : 0;
            $source = BeaconPayload::string($p['source'] ?? '', 40);
            $note = BeaconPayload::string($p['note'] ?? '', 255);
            $state = [
                'status' => $lift ? 'observe' : $mode,
                'status_until' => !$lift && $ttl > 0 ? $now->copy()->addSeconds($ttl)->format('Y-m-d H:i:s') : null,
                'edge_ref' => $lift ? '' : BeaconPayload::string('acloudflare:' . $mode . ($source !== '' ? ':' . $source : ''), 191),
                'note' => $note,
            ];

            DB::transaction(static function () use ($key, $state, $now, $mode, $ttl, $source, $note): void {
                $updated = DB::table('aa_actors')->where('key', $key['key'])->update($state);

                if ($updated === 0) {
                    DB::table('aa_actors')->insert(['key' => $key['key'], 'kind' => $key['kind'], 'first_seen' => $now->format('Y-m-d H:i:s'), 'last_seen' => $now->format('Y-m-d H:i:s')] + $state);
                }

                DB::table('aa_actor_evidence')->insert([
                    'actor_key' => $key['key'],
                    'ts' => $now->format('Y-m-d H:i:s'),
                    'detector' => self::DETECTOR_EDGE,
                    'delta' => 0,
                    'evidence' => json_encode(['mode' => $mode, 'ttl' => $ttl, 'source' => $source, 'note' => $note], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            });

            // The local list follows; the edge is never told again (this may echo our own push).
            if (Config::securityResponder('local')) {
                Blocklist::compile($now);
            }
        } catch (\Throwable) {
            // The edge acted anyway; only our record of it is missing.
        }
    }

    /**
     * `{name, props, value, user_id?}` -> a server-side `aa_events` row, buffered and written
     * after the response like beacon events (names, props and values follow the beacon rules).
     * On a front-end request the visitor hash is computed per the privacy policy; in a console
     * the event has no visitor. `user_id` is not stored: the default is cookieless and identity
     * stitching belongs to cookie mode.
     */
    public static function track(mixed ...$args): void
    {
        try {
            $p = self::payload($args, ['name', 'props', 'value', 'user_id']);
            $name = BeaconPayload::eventName($p['name'] ?? null);

            if ($name !== null) {
                self::emit($name, is_array($p['props'] ?? null) ? $p['props'] : null, $p['value'] ?? null);
            }
        } catch (\Throwable) {
            // The caller's action goes on without its event.
        }
    }

    /**
     * Buffer one server-side `aa_events` row (no beacon id, so no claim). The visitor hash is
     * made only on a front-end request whose privacy outcome allows it; `$client` may name the
     * `ip` and `ua` the caller saw (aSocial passes them), else the request's are used. In a
     * console the row is written at once and has no visitor.
     *
     * @param array<string, mixed>|null $props passed through the beacon props rules
     * @param array{ip?: mixed, ua?: mixed} $client
     */
    public static function emit(string $name, ?array $props, mixed $value = null, array $client = []): void
    {
        try {
            $name = BeaconPayload::eventName($name);

            if (!Config::isEnabled() || $name === null) {
                return;
            }

            $request = self::frontendRequest();
            $privacy = $request !== null ? Privacy::fromRequest($request) : null;

            if ($privacy !== null && !Privacy::allowsCounting($privacy)) {
                return;
            }

            $ip = null;
            $ua = null;

            if ($request !== null && Privacy::allowsVisitorHash($privacy)) {
                $ip = is_string($client['ip'] ?? null) ? Ip::normalise($client['ip']) : null;
                $ip ??= Ip::client($request);
                $ua = is_string($client['ua'] ?? null) ? $client['ua'] : (string) $request->headers->get('User-Agent', '');
            }

            $props = BeaconPayload::props($props);
            $siteKey = SiteKey::current();
            $ts = Carbon::now()->format('Y-m-d H:i:s');

            Buffer::add(new Record(
                kind: BeaconPayload::EVENT,
                beacon: '',
                siteKey: $siteKey,
                ts: $ts,
                row: [
                    'ts' => $ts,
                    'site_key' => $siteKey,
                    'doc_id' => $request !== null ? (int) (evo()->documentIdentifier ?? 0) : 0,
                    'name' => $name,
                    'props' => $props !== null ? json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'value' => BeaconPayload::eventValue(is_string($value) && is_numeric($value) ? (float) $value : $value),
                ],
                ip: $ip,
                userAgent: $ip !== null ? $ua : null,
            ));
            self::flushInConsole();
        } catch (\Throwable) {
            // The caller's action goes on without its event.
        }
    }

    /**
     * One argument that is an array is the payload; otherwise positional values are mapped to
     * the documented keys.
     *
     * @param list<mixed> $args
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public static function payload(array $args, array $keys): array
    {
        if (count($args) === 1 && is_array($args[0]) && !array_is_list($args[0])) {
            return $args[0];
        }

        $out = [];

        foreach (array_values($args) as $i => $value) {
            if (isset($keys[$i])) {
                $out[$keys[$i]] = $value;
            }
        }

        return $out;
    }

    /** `at` as a DateTimeInterface, a Unix time or a date string; now when absent or unreadable. */
    private static function time(mixed $at): string
    {
        $tz = date_default_timezone_get();

        try {
            $time = match (true) {
                $at instanceof \DateTimeInterface => Carbon::instance($at),
                is_int($at), is_string($at) && ctype_digit($at) => Carbon::createFromTimestamp((int) $at),
                is_string($at) && trim($at) !== '' => Carbon::parse($at),
                default => Carbon::now(),
            };
        } catch (\Throwable) {
            $time = Carbon::now();
        }

        return $time->setTimezone($tz)->format('Y-m-d H:i:s');
    }

    /**
     * A console has no response to protect, and the deferred flush of a long-running worker
     * would wait for the process to exit: write at once.
     */
    public static function flushInConsole(): void
    {
        try {
            $app = Container::getInstance();

            if (method_exists($app, 'runningInConsole') && $app->runningInConsole()) {
                Buffer::flush();
            }
        } catch (\Throwable) {
            // The deferred flush still runs at shutdown.
        }
    }

    /** The request of a front-end page, else null (console, manager). */
    private static function frontendRequest(): ?Request
    {
        try {
            // The container itself: `app()` is `evo()` in the CMS helpers, a stub in tests.
            $app = Container::getInstance();

            if ((method_exists($app, 'runningInConsole') && $app->runningInConsole()) || (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true)) {
                return null;
            }

            $request = $app->bound('request') ? $app->make('request') : null;

            return $request instanceof Request ? $request : null;
        } catch (\Throwable) {
            return null;
        }
    }
}

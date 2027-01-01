<?php

namespace Elcreator\aAnalytics\Doctor;

use Carbon\Carbon;
use Elcreator\aAnalytics\Collect\RateLimiter;
use Elcreator\aAnalytics\Queue\Dispatcher;
use Elcreator\aAnalytics\Retention\Partitions;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Security\RateCounter;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Salt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only diagnostics, shared by `aa:doctor` and the manager page. Each check answers
 * `{id, status, message}` with status ok | info | warn | fail; nothing here writes (the salt
 * check reads `aa_salts` directly, because {@see Salt::current()} would create the row).
 * Checks that only make sense in one place say so instead of guessing: the client IP needs a
 * browser request, the CLI site URL needs the CLI, and APCu is the web server's PHP's, so the
 * rate limit checks cannot be told from the console.
 */
final class Doctor
{
    public const OK = 'ok';
    public const INFO = 'info';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    private const RANK = [self::OK => 0, self::INFO => 1, self::WARN => 2, self::FAIL => 3];

    /** The core's scheduler heartbeat thresholds (`SchedulerHealthService`), in seconds. */
    public const SCHEDULER_HEALTHY = 90;
    public const SCHEDULER_DEGRADED = 180;

    /** `aa:rollup` runs every 5 minutes; older than this means it is not running. */
    public const ROLLUP_STALE_MINUTES = 30;

    public const TABLES = [
        'aa_hits', 'aa_events', 'aa_vitals', 'aa_signals',
        'aa_actors', 'aa_actor_evidence', 'aa_annotations', 'aa_salts', 'aa_sessions_live', 'aa_identities', 'aa_rollup_state', 'aa_beacons', 'aa_goals',
    ];

    /** Test seam: stands in for {@see RateLimiter::apcu()}. */
    public static ?bool $apcu = null;

    /**
     * @param Request|null $request the manager's own request (page), null in the CLI
     * @param bool $probe ask the site over HTTP (collector, script)
     * @return list<array{id: string, status: string, message: string}>
     */
    public static function run(?Request $request = null, bool $cli = false, bool $probe = true, ?\DateTimeInterface $now = null): array
    {
        $now = Carbon::instance($now ?? Carbon::now());
        $checks = [];

        foreach ([
            'tables' => fn () => self::tables(),
            'partitions' => fn () => self::partitions(),
            'scheduler' => fn () => self::scheduler($now),
            'rollup' => fn () => self::rollup($now),
            'salt' => fn () => self::salt($now),
            'queue' => fn () => self::queue(),
            'collector' => fn () => $probe ? self::collector() : [self::INFO, Lang::get('doctor_probe_skipped')],
            'script' => fn () => $probe ? self::script() : [self::INFO, Lang::get('doctor_probe_skipped')],
            'client_ip' => fn () => self::clientIp($request, $cli),
            'site_url' => fn () => self::siteUrl($cli),
            'track_visitors' => fn () => self::trackVisitors(),
            'rate_limit' => fn () => self::rateLimit($cli),
            'rate_counter' => fn () => self::rateCounter($cli),
        ] as $id => $check) {
            try {
                [$status, $message] = $check();
            } catch (\Throwable $e) {
                [$status, $message] = [self::FAIL, Lang::get('doctor_error', ['error' => $e->getMessage()])];
            }

            $checks[] = ['id' => $id, 'status' => $status, 'message' => $message];
        }

        return $checks;
    }

    /** @param list<array{status: string}> $checks */
    public static function worst(array $checks): string
    {
        $worst = self::OK;

        foreach ($checks as $check) {
            if (self::RANK[$check['status']] > self::RANK[$worst]) {
                $worst = $check['status'];
            }
        }

        return $worst;
    }

    /** @return list<string> every table the migrations create */
    public static function requiredTables(): array
    {
        return array_merge(self::TABLES, array_map([Day::class, 'table'], array_keys(Day::DIMENSIONS)));
    }

    private static function tables(): array
    {
        $missing = array_values(array_filter(self::requiredTables(), static fn (string $table) => !Schema::hasTable($table)));

        return $missing === []
            ? [self::OK, Lang::get('doctor_tables_ok', ['count' => count(self::requiredTables())])]
            : [self::FAIL, Lang::get('doctor_tables_missing', ['tables' => implode(', ', $missing)])];
    }

    private static function partitions(): array
    {
        if (!Partitions::supported()) {
            return [self::INFO, Lang::get('partitions_unsupported')];
        }

        $plain = array_values(array_filter(Partitions::TABLES, static fn (string $table) => Partitions::names($table) === []));

        return $plain === []
            ? [self::OK, Lang::get('doctor_partitions_ok')]
            : [self::WARN, Lang::get('doctor_partitions_missing', ['tables' => implode(', ', $plain)])];
    }

    private static function scheduler(Carbon $now): array
    {
        if (!Schema::hasTable('system_scheduler_health')) {
            return [self::WARN, Lang::get('doctor_scheduler_unknown')];
        }

        $row = DB::table('system_scheduler_health')->where('id', 1)->first();
        $at = $row !== null && !empty($row->last_heartbeat_at) ? Carbon::parse((string) $row->last_heartbeat_at) : null;

        if ($at === null) {
            return [self::FAIL, Lang::get('doctor_scheduler_never')];
        }

        $age = max(0, $now->getTimestamp() - $at->getTimestamp());
        $replace = ['seconds' => $age, 'at' => $at->format('Y-m-d H:i:s')];

        if ($age <= self::SCHEDULER_HEALTHY) {
            return [self::OK, Lang::get('doctor_scheduler_ok', $replace)];
        }

        return $age <= self::SCHEDULER_DEGRADED
            ? [self::WARN, Lang::get('doctor_scheduler_late', $replace)]
            : [self::FAIL, Lang::get('doctor_scheduler_stopped', $replace)];
    }

    private static function rollup(Carbon $now): array
    {
        $row = DB::table('aa_rollup_state')->where('name', 'hits')->first();
        $at = $row !== null && !empty($row->last_ts) ? Carbon::parse((string) $row->last_ts) : null;

        if ($at === null) {
            return [self::WARN, Lang::get('doctor_rollup_never')];
        }

        $minutes = intdiv(max(0, $now->getTimestamp() - $at->getTimestamp()), 60);
        $replace = ['minutes' => $minutes, 'at' => $at->format('Y-m-d H:i:s')];

        return $minutes <= self::ROLLUP_STALE_MINUTES
            ? [self::OK, Lang::get('doctor_rollup_ok', $replace)]
            : [self::WARN, Lang::get('doctor_rollup_stale', $replace)];
    }

    private static function salt(Carbon $now): array
    {
        $day = Salt::day($now);

        return DB::table(Salt::TABLE)->where('day', $day)->exists()
            ? [self::OK, Lang::get('doctor_salt_ok', ['day' => $day])]
            : [self::FAIL, Lang::get('doctor_salt_missing', ['day' => $day])];
    }

    private static function queue(): array
    {
        $status = Dispatcher::status();

        if ($status['driver'] === null) {
            return [self::FAIL, Lang::get('doctor_queue_down', ['error' => (string) $status['error']])];
        }

        $queue = $status['queues'][$status['driver']] ?? [];
        $replace = ['driver' => $status['driver'], 'configured' => $status['configured'], 'error' => (string) ($queue['message'] ?? '')];

        if (empty($queue['available'])) {
            return [self::FAIL, Lang::get('doctor_queue_down', $replace)];
        }

        return empty($queue['ok'])
            ? [self::WARN, Lang::get('doctor_queue_worker', $replace)]
            : [self::OK, Lang::get('doctor_queue_ok', $replace + ['message' => (string) ($queue['message'] ?? '')])];
    }

    private static function collector(): array
    {
        $result = Probe::collector();

        return self::noteCertificate($result, self::judgeCollector($result));
    }

    private static function judgeCollector(?array $result): array
    {
        if ($result === null) {
            return [self::WARN, Lang::get('doctor_site_url_unknown')];
        }

        if (isset($result['error'])) {
            return [self::WARN, Lang::get('doctor_probe_failed', ['url' => $result['url'], 'error' => $result['error']])];
        }

        $replace = ['url' => $result['url'], 'status' => $result['status']];

        if (isset($result['headers']['set-cookie'])) {
            return [self::FAIL, Lang::get('doctor_collector_cookie', $replace)];
        }

        if ($result['status'] === 403) {
            return [self::WARN, Lang::get('doctor_collector_origin', $replace)];
        }

        if (!in_array($result['status'], [204, 400], true)) {
            return [self::FAIL, Lang::get('doctor_collector_unreachable', $replace)];
        }

        if (self::edgeCached($result['headers']) || !str_contains(strtolower($result['headers']['cache-control'] ?? ''), 'no-store')) {
            return [self::FAIL, Lang::get('doctor_collector_cached', $replace)];
        }

        return [self::OK, Lang::get('doctor_collector_ok', $replace)];
    }

    private static function script(): array
    {
        $result = Probe::script();

        return self::noteCertificate($result, self::judgeScript($result));
    }

    /** The verdict stands; an unverified certificate only adds a note, and turns ok into info. */
    private static function noteCertificate(?array $result, array $verdict): array
    {
        if (!isset($result['unverified'])) {
            return $verdict;
        }

        [$status, $message] = $verdict;

        return [$status === self::OK ? self::INFO : $status, $message . ' ' . Lang::get('doctor_certificate', ['error' => $result['unverified']])];
    }

    private static function judgeScript(?array $result): array
    {
        if ($result === null) {
            return [self::WARN, Lang::get('doctor_site_url_unknown')];
        }

        if (isset($result['error'])) {
            return [self::WARN, Lang::get('doctor_probe_failed', ['url' => $result['url'], 'error' => $result['error']])];
        }

        $replace = ['url' => $result['url'], 'status' => $result['status']];

        if (isset($result['headers']['set-cookie'])) {
            return [self::FAIL, Lang::get('doctor_script_cookie', $replace)];
        }

        // Browsers follow it, so the beacon still loads, with one more uncached request per page.
        if ($result['status'] >= 300 && $result['status'] < 400 && ($result['headers']['location'] ?? '') !== '') {
            return [self::WARN, Lang::get('doctor_script_redirected', $replace + ['location' => $result['headers']['location']])];
        }

        if ($result['status'] !== 200 || !str_contains(strtolower($result['headers']['content-type'] ?? ''), 'javascript')) {
            return [self::FAIL, Lang::get('doctor_script_unreachable', $replace)];
        }

        return [self::OK, Lang::get('doctor_script_ok', $replace)];
    }

    /** @param array<string, string> $headers lower-cased names */
    private static function edgeCached(array $headers): bool
    {
        return in_array(strtoupper(trim($headers['cf-cache-status'] ?? '')), ['HIT', 'STALE', 'REVALIDATED', 'UPDATING'], true)
            || (int) ($headers['age'] ?? 0) > 0;
    }

    /**
     * Judges the manager's own request: if the address the collector would record is still a
     * Cloudflare or proxy address, every visitor collapses onto a few edge IPs.
     */
    private static function clientIp(?Request $request, bool $cli): array
    {
        if ($cli || $request === null) {
            return [self::INFO, Lang::get('doctor_ip_page_only')];
        }

        $ip = Ip::client($request);

        if ($ip === null) {
            return [self::WARN, Lang::get('doctor_ip_none')];
        }

        if (Ip::inCloudflareRanges($ip)) {
            return [self::FAIL, Lang::get('doctor_ip_cloudflare', ['ip' => $ip])];
        }

        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        $forwarded = $request->headers->has('X-Forwarded-For') || $request->headers->has('X-Real-IP') || $request->headers->has('CF-Connecting-IP');

        if (!$public && $forwarded) {
            return [self::WARN, Lang::get('doctor_ip_proxy', ['ip' => $ip])];
        }

        return $public
            ? [self::OK, Lang::get('doctor_ip_ok', ['ip' => $ip])]
            : [self::INFO, Lang::get('doctor_ip_private', ['ip' => $ip])];
    }

    /**
     * Core #11: the CLI has no Host header, so the core falls back to `http://localhost/` unless
     * the site defines `EVO_SITE_URL`; anything that builds a URL in a worker would then be wrong.
     */
    private static function siteUrl(bool $cli): array
    {
        if (!$cli) {
            return [self::INFO, Lang::get('doctor_site_url_cli_only')];
        }

        return self::cliSiteUrl(defined('EVO_SITE_URL') ? (string) EVO_SITE_URL : null);
    }

    /** @return array{0: string, 1: string} status and message for the CLI's `EVO_SITE_URL` */
    public static function cliSiteUrl(?string $url): array
    {
        $url = (string) $url;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($url === '' || $host === '') {
            return [self::FAIL, Lang::get('doctor_site_url_missing')];
        }

        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            ? [self::WARN, Lang::get('doctor_site_url_localhost', ['url' => $url])]
            : [self::OK, Lang::get('doctor_site_url_ok', ['url' => $url])];
    }

    private static function rateLimit(bool $cli): array
    {
        $limit = Config::collectorRateLimit();

        if ($limit <= 0) {
            return [self::OK, Lang::get('doctor_rate_limit_off')];
        }

        if ($cli) {
            return [self::INFO, Lang::get('doctor_rate_limit_cli')];
        }

        return self::apcu()
            ? [self::OK, Lang::get('doctor_rate_limit_ok', ['limit' => $limit])]
            : [self::WARN, Lang::get('doctor_rate_limit_no_apcu', ['limit' => $limit])];
    }

    /** The request-rate sensor's counter; a shared cache is configuration, so the console sees it too. */
    private static function rateCounter(bool $cli): array
    {
        // The sensor sees server hits only.
        if (!Config::securitySensors() || (!Config::serverHitsEnabled() && !Config::notFoundEnabled())
            || Config::securityRate('hits') + Config::securityRate('paths') + Config::securityRate('sequential') === 0) {
            return [self::OK, Lang::get('doctor_rate_counter_off')];
        }

        if (RateCounter::sharedCache()) {
            return [self::OK, Lang::get('doctor_rate_counter_ok')];
        }

        if ($cli) {
            return [self::INFO, Lang::get('doctor_rate_counter_cli')];
        }

        return self::apcu()
            ? [self::OK, Lang::get('doctor_rate_counter_ok')]
            : [self::WARN, Lang::get('doctor_rate_counter_memory')];
    }

    private static function apcu(): bool
    {
        return self::$apcu ?? RateLimiter::apcu();
    }

    /** aAnalytics uses neither the core's `track_visitors` nor `OnLogPageHit`: report who does. */
    private static function trackVisitors(): array
    {
        $tracking = (bool) evo()->getConfig('track_visitors', false);
        $plugins = [];

        try {
            if (Schema::hasTable('site_plugin_events') && Schema::hasTable('system_eventnames') && Schema::hasTable('site_plugins')) {
                $plugins = DB::table('site_plugin_events')
                    ->join('system_eventnames', 'system_eventnames.id', '=', 'site_plugin_events.evtid')
                    ->join('site_plugins', 'site_plugins.id', '=', 'site_plugin_events.pluginid')
                    ->where('system_eventnames.name', 'OnLogPageHit')
                    ->where('site_plugins.disabled', 0)
                    ->orderBy('site_plugins.name')
                    ->pluck('site_plugins.name')
                    ->map(static fn ($name) => (string) $name)
                    ->all();
            }
        } catch (\Throwable) {
            $plugins = [];
        }

        if (!$tracking && $plugins === []) {
            return [self::OK, Lang::get('doctor_track_off')];
        }

        return [self::INFO, Lang::get('doctor_track_on', [
            'setting' => Lang::get($tracking ? 'doctor_on' : 'doctor_off'),
            'plugins' => $plugins === [] ? '-' : implode(', ', $plugins),
        ])];
    }
}

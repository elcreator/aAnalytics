<?php

namespace Elcreator\aAnalytics\Contract;

use Carbon\Carbon;
use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Collect\Enricher;
use Elcreator\aAnalytics\Collect\Record;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\SiteKey;
use Illuminate\Support\Facades\DB;

/**
 * What aAnalytics offers other packages (aCloudflare first) under the `aanalytics.signals`
 * binding. Callers find it with `app()->bound()` and check {@see contractVersion()}; the method
 * signatures are the contract and must not change without a version bump.
 *
 * Every method swallows its errors: a missing table or a broken database answers null (or an
 * empty list), never an exception into the caller. Date ranges are read in the PHP default
 * timezone, the one `ts` and the rollup days use. `humanPageviews()` and `pageStats()` come
 * from the daily rollups, so they count whole days (inclusive) and lag by up to one rollup pass.
 */
class Signals
{
    public const BINDING = 'aanalytics.signals';

    public const VERSION = 1;

    /** `aa_signals.origin` of rows written through {@see record()}. */
    public const ORIGIN = 'contract';

    /** Raw-vitals window of {@see vitalsSummary()}, like the CrUX 28-day period. */
    public const VITALS_DAYS = 28;

    /** Referrers listed per path in {@see notFoundReport()}. */
    public const NOT_FOUND_REFERRERS = 5;

    /** Evidence rows returned by {@see actorScore()}. */
    public const ACTOR_EVIDENCE = 10;

    private readonly ?string $siteKey;

    /** @param string|null $siteKey fixed site (daily reports); null reads the current one per call */
    public function __construct(?string $siteKey = null)
    {
        $this->siteKey = $siteKey !== null ? SiteKey::normalise($siteKey) : null;
    }

    public function contractVersion(): int
    {
        return self::VERSION;
    }

    /**
     * Buffer one security signal for `aa_signals`; written after the response with the request's
     * other records, never here. Context keys: `ip` (default: the client), `severity` (0-255),
     * `method`, `path` (the query is dropped), `ua` (stored only as a hash), `detail` (a flat
     * map); any other scalar key joins `detail`. Detail follows the beacon props rules: at most
     * 20 keys, values cut, sensitive keys masked. A kind outside `[A-Za-z0-9_.:-]{1,48}` is
     * ignored.
     */
    public function record(string $kind, array $context): void
    {
        try {
            $record = Config::isEnabled() ? self::signalRecord($kind, $context, $this->site()) : null;

            if ($record !== null) {
                Buffer::add($record);
                Events::flushInConsole();
            }
        } catch (\Throwable) {
            // A signal that cannot be built is lost; the caller's request goes on.
        }
    }

    /**
     * The `aa_signals` record behind {@see record()}, also built by the collector's own
     * detectors (origin `collect`). Null for an invalid kind.
     */
    public static function signalRecord(string $kind, array $context, string $siteKey, string $origin = self::ORIGIN): ?Record
    {
        if (preg_match('/^[A-Za-z0-9_.:-]{1,48}$/', $kind) !== 1) {
            return null;
        }

        $ip = Ip::normalise(is_string($context['ip'] ?? null) ? $context['ip'] : Ip::client());
        $ua = is_string($context['ua'] ?? null) ? $context['ua'] : '';
        $detail = is_array($context['detail'] ?? null) ? $context['detail'] : [];

        foreach ($context as $key => $value) {
            if (!in_array($key, ['ip', 'severity', 'method', 'path', 'ua', 'detail'], true) && (is_scalar($value) || $value === null)) {
                $detail[$key] = $value;
            }
        }

        $detail = BeaconPayload::props($detail);
        $ts = Carbon::now()->format('Y-m-d H:i:s');
        $method = strtoupper(BeaconPayload::string($context['method'] ?? '', 10));

        return new Record(
            kind: Record::SIGNAL,
            beacon: '',
            siteKey: $siteKey,
            ts: $ts,
            row: [
                'ts' => $ts,
                'site_key' => $siteKey,
                'ip' => $ip !== null ? inet_pton($ip) : null,
                'subnet' => $ip !== null ? (string) Ip::subnet($ip) : '',
                'kind' => $kind,
                'severity' => max(0, min(255, (int) ($context['severity'] ?? 0))),
                'method' => preg_match('/^[A-Z]{1,10}$/', $method) === 1 ? $method : '',
                'path' => is_string($context['path'] ?? null) ? BeaconPayload::string(Enricher::page($context['path'])['path'], 1024) : '',
                'ua_hash' => $ua !== '' ? substr(hash('sha256', $ua, true), 0, 8) : null,
                'detail' => $detail !== null ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'origin' => substr($origin, 0, 8),
            ],
        );
    }

    /**
     * Human pageviews (beacon, no bots) over whole days: every local day from `$from`'s to `$to`'s,
     * both included (so `now - 24 h .. now` is two days; ask `today 00:00 .. now` for one; the
     * same holds for pageStats()). `$host` null sums every site; a host
     * of this site (its request host, `site_url` or `collector.hosts`) gives the current site;
     * any other host is unknown: null.
     */
    public function humanPageviews(\DateTimeInterface $from, \DateTimeInterface $to, ?string $host): ?int
    {
        try {
            $query = DB::table(Day::table('totals'))
                ->where('day', '>=', self::day($from))
                ->where('day', '<=', self::day($to));

            if ($host !== null) {
                $siteKey = $this->siteForHost($host);

                if ($siteKey === null) {
                    return null;
                }

                $query->where('site_key', $siteKey);
            }

            return (int) $query->sum('views');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Per-page numbers of the current site, keyed by the given values: an int or a digit-only
     * string is a document id (keyed by the int), any other string a URL or path (matched on its
     * path). Unknown pages get zeros.
     *
     * @param list<int|string> $docIdsOrUrls
     * @return array<int|string, array{views: int, visitors: int, entries: int, bounces: int, engaged_ms: int}>
     */
    public function pageStats(array $docIdsOrUrls, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        // Pinned by contract v1: new rollup columns (exits, scroll) are not added here.
        $metrics = ['views', 'visitors', 'entries', 'bounces', 'engaged_ms'];
        $zero = array_fill_keys($metrics, 0);
        $ids = [];
        $paths = [];

        foreach ($docIdsOrUrls as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                $ids[(int) $item] = true;
            } elseif (is_string($item) && $item !== '') {
                $paths[$item] = Enricher::page($item)['path'];
            }
        }

        if ($ids === [] && $paths === []) {
            return [];
        }

        $out = [];

        try {
            $sums = implode(', ', array_map(static fn (string $m) => "coalesce(sum({$m}), 0) as {$m}", $metrics));
            $range = fn () => DB::table(Day::table('pages'))
                ->where('site_key', $this->site())
                ->where('day', '>=', self::day($from))
                ->where('day', '<=', self::day($to));
            $byId = $ids === [] ? collect() : $range()->whereIn('doc_id', array_keys($ids))->groupBy('doc_id')->selectRaw('doc_id, ' . $sums)->get()->keyBy('doc_id');
            $byPath = $paths === [] ? collect() : $range()->whereIn('path', array_values(array_unique($paths)))->groupBy('path')->selectRaw('path, ' . $sums)->get()->keyBy('path');
        } catch (\Throwable) {
            return [];
        }

        $row = static fn ($found) => $found === null ? $zero : array_map('intval', array_intersect_key((array) $found, $zero));

        foreach (array_keys($ids) as $id) {
            $out[$id] = $row($byId->get($id));
        }

        foreach ($paths as $item => $path) {
            $out[$item] = $row($byPath->get($path));
        }

        return $out;
    }

    /**
     * Real 404s of the current site (server hits with status 404), most hit first, each with
     * its top referrers. Read from raw `aa_hits`, so only within `retention.raw_days`.
     *
     * @return list<array{path: string, hits: int, bots: int, referrers: list<array{url: string, hits: int}>}>
     */
    public function notFoundReport(\DateTimeInterface $from, \DateTimeInterface $to, int $limit = 100): array
    {
        try {
            $base = fn () => DB::table('aa_hits')
                ->where('site_key', $this->site())
                ->where('status', 404)
                ->where('source', '<>', 'beacon')
                ->where('ts', '>=', self::ts($from))
                ->where('ts', '<=', self::ts($to));

            $rows = $base()
                ->selectRaw('path, count(*) as hits, coalesce(sum(case when is_bot then 1 else 0 end), 0) as bots')
                ->groupBy('path')
                ->orderByDesc('hits')
                ->orderBy('path')
                ->limit(max(1, min(1000, $limit)))
                ->get();

            $out = [];

            foreach ($rows as $row) {
                $referrers = $base()
                    ->where('path', $row->path)
                    ->where('ref_host', '<>', '')
                    ->selectRaw('ref_host, ref_path, count(*) as hits')
                    ->groupBy('ref_host', 'ref_path')
                    ->orderByDesc('hits')
                    ->orderBy('ref_host')
                    ->limit(self::NOT_FOUND_REFERRERS)
                    ->get()
                    ->map(static fn ($ref) => ['url' => $ref->ref_host . $ref->ref_path, 'hits' => (int) $ref->hits])
                    ->all();

                $out[] = ['path' => (string) $row->path, 'hits' => (int) $row->hits, 'bots' => (int) $row->bots, 'referrers' => $referrers];
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The 75th percentile (nearest rank) per metric over the last {@see VITALS_DAYS} days of raw
     * vitals of the current site, for one document or all; null when there is no sample.
     *
     * @return array<string, float>|null metric (LCP, INP, CLS, FCP, TTFB) => p75
     */
    public function vitalsSummary(?int $docId = null): ?array
    {
        try {
            $since = Carbon::now()->subDays(self::VITALS_DAYS)->format('Y-m-d H:i:s');
            $out = [];

            foreach (BeaconPayload::METRICS as $metric) {
                $base = fn () => DB::table('aa_vitals')
                    ->where('site_key', $this->site())
                    ->where('metric', $metric)
                    ->where('ts', '>=', $since)
                    ->when($docId !== null, static fn ($q) => $q->where('doc_id', $docId));

                $samples = (int) $base()->count();

                if ($samples === 0) {
                    continue;
                }

                $out[$metric] = (float) $base()->orderBy('value')->offset((int) ceil(0.75 * $samples) - 1)->limit(1)->value('value');
            }

            return $out === [] ? null : $out;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The actor state of an IP (or a CIDR subnet) with its latest evidence; null when unknown.
     *
     * @return array{key: string, kind: string, score: int, status: string, status_until: ?string, first_seen: string, last_seen: string, verified_bot: string, edge_ref: string, note: string, evidence: list<array{ts: string, detector: string, delta: int, evidence: mixed}>}|null
     */
    public function actorScore(string $ip): ?array
    {
        try {
            $key = Ip::actorKey($ip);

            if ($key === null) {
                return null;
            }

            $actor = DB::table('aa_actors')->where('key', $key['key'])->first();

            if ($actor === null) {
                return null;
            }

            $evidence = DB::table('aa_actor_evidence')
                ->where('actor_key', $key['key'])
                ->orderByDesc('ts')
                ->orderByDesc('id')
                ->limit(self::ACTOR_EVIDENCE)
                ->get()
                ->map(static fn ($row) => [
                    'ts' => (string) $row->ts,
                    'detector' => (string) $row->detector,
                    'delta' => (int) $row->delta,
                    'evidence' => $row->evidence !== null ? json_decode((string) $row->evidence, true) : null,
                ])
                ->all();

            return [
                'key' => (string) $actor->key,
                'kind' => (string) $actor->kind,
                'score' => (int) $actor->score,
                'status' => (string) $actor->status,
                'status_until' => $actor->status_until !== null ? (string) $actor->status_until : null,
                'first_seen' => (string) $actor->first_seen,
                'last_seen' => (string) $actor->last_seen,
                'verified_bot' => (string) $actor->verified_bot,
                'edge_ref' => (string) $actor->edge_ref,
                'note' => (string) $actor->note,
                'evidence' => $evidence,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /** The site key for a host of this installation, else null. */
    public function siteForHost(string $host): ?string
    {
        $host = self::host($host);

        if ($host === '') {
            return null;
        }

        $own = Config::collectorHosts();

        try {
            if (app()->bound('request') && method_exists(app('request'), 'getHost')) {
                $own[] = (string) app('request')->getHost();
            }
        } catch (\Throwable) {
            // No request: the configured hosts only.
        }

        try {
            $own[] = (string) parse_url((string) evo()->getConfig('site_url', ''), PHP_URL_HOST);
        } catch (\Throwable) {
            // No CMS config.
        }

        foreach ($own as $candidate) {
            if (self::host((string) $candidate) === $host) {
                return $this->site();
            }
        }

        return null;
    }

    private function site(): string
    {
        return $this->siteKey ?? SiteKey::current();
    }

    private static function host(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) (parse_url(str_contains($host, '//') ? $host : '//' . $host, PHP_URL_HOST) ?? '');

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function local(\DateTimeInterface $at): Carbon
    {
        return Carbon::instance($at)->setTimezone(date_default_timezone_get());
    }

    private static function day(\DateTimeInterface $at): string
    {
        return self::local($at)->format('Y-m-d');
    }

    private static function ts(\DateTimeInterface $at): string
    {
        return self::local($at)->format('Y-m-d H:i:s');
    }
}

<?php

namespace Elcreator\aAnalytics\Security;

use Carbon\Carbon;
use Elcreator\aAnalytics\Security\Detectors\CodeGuessing;
use Elcreator\aAnalytics\Security\Detectors\FormSpam;
use Elcreator\aAnalytics\Security\Detectors\HeaderAnomalies;
use Elcreator\aAnalytics\Security\Detectors\Impersonation;
use Elcreator\aAnalytics\Security\Detectors\LoginFailures;
use Elcreator\aAnalytics\Security\Detectors\NoJsClient;
use Elcreator\aAnalytics\Security\Detectors\NotFoundBurst;
use Elcreator\aAnalytics\Security\Detectors\PayloadSignatures;
use Elcreator\aAnalytics\Security\Detectors\ProbePaths;
use Elcreator\aAnalytics\Security\Detectors\RateAndBreadth;
use Elcreator\aAnalytics\Security\Detectors\ReferrerSpam;
use Elcreator\aAnalytics\Security\Detectors\SoftSignals;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Support\Facades\DB;

/**
 * One `aa:score` pass: new `aa_signals` rows above the `score` watermark (in `aa_rollup_state`)
 * go through every detector, and each resulting {@see ScoreDelta} becomes one
 * `aa_actor_evidence` row in the same transaction that recomputes the actor's score and moves
 * the watermark, so a pass is all or nothing and a second run finds nothing new.
 *
 * The score is never incremented: it is {@see score()}, the sum of the actor's evidence deltas,
 * each halved every half-life of its detector. Every change of the stored score is therefore
 * explained by evidence rows (plus the passing of time, which only {@see refresh()} writes back).
 *
 * A subnet (/24, /64) gets its own `subnet` evidence only when {@see Config::securitySubnet()}
 * `min_ips` of its IPs each reach `min_score`, and then only the score those IPs all reach: one
 * busy address behind CGNAT never blames its neighbours. Status is never touched here: {@see Responder} runs after the pass.
 */
final class Scorer
{
    public const STATE = 'aa_rollup_state';

    public const WATERMARK = 'score';

    /** Rows younger than this may still have lower ids committing: left for the next pass. */
    public const SETTLE_SECONDS = 5;

    /** Half-life of evidence from writers that are not detectors (the `edge` rows, delta 0). */
    public const DEFAULT_HALF_LIFE = 7 * 86400;

    /** Stored scores older than this are brought up to date by {@see refresh()}. */
    public const REFRESH_AFTER = 3600;

    public const REFRESH_LIMIT = 500;

    public const SUBNET = 'subnet';

    public const SUBNET_HALF_LIFE = 86400;

    /** Member keys kept in one subnet evidence row. */
    public const SUBNET_MEMBERS = 20;

    /** @var list<Detector> */
    private readonly array $detectors;

    /** @param list<Detector>|null $detectors */
    public function __construct(?array $detectors = null)
    {
        $this->detectors = $detectors ?? self::defaultDetectors();
    }

    /** @return list<Detector> in run order; NoJsClient last, it reads the others' deltas */
    public static function defaultDetectors(): array
    {
        return [
            new ProbePaths(), new NotFoundBurst(), new LoginFailures(), new PayloadSignatures(), new RateAndBreadth(),
            new Impersonation(), new HeaderAnomalies(), new FormSpam(), new ReferrerSpam(), new CodeGuessing(),
            new SoftSignals(), new NoJsClient(),
        ];
    }

    /** @return array{signals: int, deltas: int, actors: int, refreshed: int} */
    public function run(?\DateTimeInterface $now = null, ?int $limit = null): array
    {
        $now = Carbon::instance($now ?? Carbon::now())->setTimezone(date_default_timezone_get());
        $limit ??= Config::securityScoreBatch();
        $last = (int) DB::table(self::STATE)->where('name', self::WATERMARK)->value('last_id');
        $settled = $now->copy()->subSeconds(self::SETTLE_SECONDS)->format('Y-m-d H:i:s');

        // Stop below the first unsettled row, so the watermark never jumps over a row that commits late.
        $unsettled = DB::table('aa_signals')->where('id', '>', $last)->where('ts', '>', $settled)->min('id');
        $rows = DB::table('aa_signals')
            ->where('id', '>', $last)
            ->when($unsettled !== null, static fn ($q) => $q->where('id', '<', (int) $unsettled))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $signals = $rows->map(static fn ($row) => Signal::fromRow($row))->all();
        $deltas = [];
        $actors = 0;

        if ($signals !== []) {
            $batch = new Batch($signals, $signals[array_key_last($signals)]->id);

            foreach ($this->detectors as $detector) {
                if ($detector->enabled()) {
                    $batch->add($detector->observe($batch));
                }
            }

            $deltas = $batch->deltas();
            $maxId = $batch->maxId;

            DB::transaction(function () use ($deltas, $now, $maxId, &$actors): void {
                $actors = $this->apply($deltas, $now);
                $actors += $this->escalateSubnets($deltas, $now);
                DB::table(self::STATE)->updateOrInsert(['name' => self::WATERMARK], ['last_id' => $maxId, 'last_ts' => $now->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s')]);
            });
        }

        return ['signals' => count($signals), 'deltas' => count($deltas), 'actors' => $actors, 'refreshed' => $this->refresh($now)];
    }

    /**
     * Write each delta as an evidence row, create or touch its actor, and recompute the scores
     * of the actors involved. The caller owns the transaction.
     *
     * @param list<ScoreDelta> $deltas
     * @return int actors updated
     */
    public function apply(array $deltas, \DateTimeInterface $now): int
    {
        $byActor = [];

        foreach ($deltas as $delta) {
            $byActor[$delta->actorKey][] = $delta;
        }

        $stamp = Carbon::instance($now)->format('Y-m-d H:i:s');

        foreach ($byActor as $key => $list) {
            $seen = max(array_map(static fn (ScoreDelta $d) => $d->ts, $list));
            $actor = DB::table('aa_actors')->where('key', $key)->first();
            $counters = $actor !== null && is_string($actor->counters) ? (json_decode($actor->counters, true) ?: []) : [];

            foreach ($list as $delta) {
                DB::table('aa_actor_evidence')->insert([
                    'actor_key' => $key,
                    'ts' => $delta->ts,
                    'detector' => substr($delta->detector, 0, 48),
                    'delta' => $delta->delta,
                    'evidence' => json_encode($delta->evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                $counters[$delta->detector] = (int) ($counters[$delta->detector] ?? 0) + 1;
            }

            if ($actor === null) {
                DB::table('aa_actors')->insert([
                    'key' => $key,
                    'kind' => $list[0]->actorKind,
                    'first_seen' => min(array_map(static fn (ScoreDelta $d) => $d->ts, $list)),
                    'last_seen' => $seen,
                ]);
            }

            DB::table('aa_actors')->where('key', $key)->update([
                'last_seen' => $actor !== null && (string) $actor->last_seen > $seen ? (string) $actor->last_seen : $seen,
                'score' => $this->score($key, $now),
                'score_at' => $stamp,
                'counters' => json_encode($counters, JSON_UNESCAPED_SLASHES),
            ]);
        }

        return count($byActor);
    }

    /**
     * Subnets of the IPs in `$deltas` whose strong members (score >= `min_score`) number at
     * least `min_ips` get one `subnet` evidence row raising their score to the level that
     * `min_ips` members reach (the `min_ips`-th highest score): never harsher than its members.
     * Nothing is written when the subnet already stands there, so a rerun adds nothing.
     *
     * @param list<ScoreDelta> $deltas
     * @return int subnet actors updated
     */
    public function escalateSubnets(array $deltas, \DateTimeInterface $now): int
    {
        $rule = Config::securitySubnet();
        $stamp = Carbon::instance($now)->format('Y-m-d H:i:s');
        $subnets = [];

        foreach ($deltas as $delta) {
            if ($delta->actorKind === 'ip' && ($cidr = Ip::subnet($delta->ip)) !== null) {
                $subnets[$cidr] = true;
            }
        }

        $updated = 0;

        foreach (array_keys($subnets) as $cidr) {
            $members = self::strongMembers($cidr, $rule['min_score']);

            if (count($members) < $rule['min_ips']) {
                continue;
            }

            arsort($members);
            $level = array_values($members)[$rule['min_ips'] - 1];
            $current = $this->score($cidr, $now);

            if ($level - $current < 1) {
                continue;
            }

            $actor = DB::table('aa_actors')->where('key', $cidr)->first();

            DB::table('aa_actor_evidence')->insert([
                'actor_key' => $cidr,
                'ts' => $stamp,
                'detector' => self::SUBNET,
                'delta' => $level - $current,
                'evidence' => json_encode([
                    'reason' => 'subnet_ips',
                    'ips' => count($members),
                    'level' => $level,
                    'members' => array_slice(array_keys($members), 0, self::SUBNET_MEMBERS),
                ], JSON_UNESCAPED_SLASHES),
            ]);

            if ($actor === null) {
                DB::table('aa_actors')->insert(['key' => $cidr, 'kind' => 'subnet', 'first_seen' => $stamp, 'last_seen' => $stamp]);
            }

            DB::table('aa_actors')->where('key', $cidr)->update(['last_seen' => $stamp, 'score' => $this->score($cidr, $now), 'score_at' => $stamp]);
            $updated++;
        }

        return $updated;
    }

    /**
     * IP actors inside a /24 or /64 with at least `$minScore`: the hex key starts with the
     * network's first 3 (IPv4) or 8 (IPv6) bytes.
     *
     * @return array<string, int> key => score
     */
    public static function strongMembers(string $cidr, int $minScore): array
    {
        [$network, $prefix] = explode('/', $cidr) + [1 => ''];
        $packed = @inet_pton($network);

        if ($packed === false || !in_array((int) $prefix, [24, 64], true)) {
            return [];
        }

        $hex = substr(bin2hex($packed), 0, intdiv((int) $prefix, 4));
        $length = strlen($packed) * 2;
        $out = [];

        foreach (DB::table('aa_actors')->where('kind', 'ip')->where('key', 'like', $hex . '%')->where('score', '>=', $minScore)->get(['key', 'score']) as $row) {
            if (strlen((string) $row->key) === $length) {
                $out[(string) $row->key] = (int) $row->score;
            }
        }

        return $out;
    }

    /** Σ evidence delta × 0.5^(age / half-life of its detector), rounded. */
    public function score(string $actorKey, \DateTimeInterface $now): int
    {
        $halfLives = [self::SUBNET => self::SUBNET_HALF_LIFE];

        foreach ($this->detectors as $detector) {
            $halfLives[$detector->name()] = max(1, $detector->halfLife());
        }

        $at = $now->getTimestamp();
        $score = 0.0;

        foreach (DB::table('aa_actor_evidence')->where('actor_key', $actorKey)->where('delta', '<>', 0)->get(['ts', 'detector', 'delta']) as $row) {
            $age = max(0, $at - (int) strtotime((string) $row->ts));
            $score += (int) $row->delta * 0.5 ** ($age / ($halfLives[(string) $row->detector] ?? self::DEFAULT_HALF_LIFE));
        }

        return (int) round($score);
    }

    /** Bring decayed scores up to date (no new evidence, only time); the oldest first. */
    public function refresh(\DateTimeInterface $now): int
    {
        $before = Carbon::instance($now)->subSeconds(self::REFRESH_AFTER)->format('Y-m-d H:i:s');
        $stamp = Carbon::instance($now)->format('Y-m-d H:i:s');
        $refreshed = 0;

        $keys = DB::table('aa_actors')->where('score', '<>', 0)->where('score_at', '<', $before)->orderBy('score_at')->limit(self::REFRESH_LIMIT)->pluck('key');

        foreach ($keys as $key) {
            DB::table('aa_actors')->where('key', $key)->update(['score' => $this->score((string) $key, $now), 'score_at' => $stamp]);
            $refreshed++;
        }

        return $refreshed;
    }

    /** The console / job message. */
    public static function message(array $result): string
    {
        return Lang::get('score_done', $result);
    }
}

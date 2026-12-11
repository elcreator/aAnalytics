<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Classify\Verification;
use Illuminate\Support\Facades\DB;

/**
 * One scoring pass: the new signals (ids up to {@see $maxId}), read access to older signals for
 * windows that reach back before this pass, and the deltas the detectors that ran before have
 * produced (NoJsClient only adds to actors something else already flagged).
 */
final class Batch
{
    /** Rows read per window lookup: windows are minutes long, this only bounds a flood. */
    public const HISTORY_LIMIT = 20000;

    /** @var list<ScoreDelta> */
    private array $deltas = [];

    /** @var array<string, bool> */
    private array $verified = [];

    /** @param list<Signal> $signals ordered by id */
    public function __construct(
        public readonly array $signals,
        public readonly int $maxId,
    ) {
    }

    /** @return list<Signal> */
    public function ofKinds(array $kinds): array
    {
        return array_values(array_filter($this->signals, static fn (Signal $s) => in_array($s->kind, $kinds, true)));
    }

    /**
     * New signals of these kinds with a usable IP, grouped by actor key.
     *
     * @return array<string, list<Signal>>
     */
    public function byActor(array $kinds): array
    {
        $out = [];

        foreach ($this->ofKinds($kinds) as $signal) {
            $actor = $signal->actor();

            if ($actor !== null) {
                $out[$actor['key']][] = $signal;
            }
        }

        return $out;
    }

    /**
     * Signals of one IP since a time, this pass included (never past {@see $maxId}), by id.
     *
     * @return list<Signal>
     */
    public function history(array $kinds, string $ip, string $since): array
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return [];
        }

        return $this->rows(DB::table('aa_signals')->where('ip', $packed)->whereIn('kind', $kinds)->where('ts', '>=', $since));
    }

    /**
     * Signals of every IP since a time, this pass included, by id.
     *
     * @return list<Signal>
     */
    public function recent(array $kinds, string $since): array
    {
        return $this->rows(DB::table('aa_signals')->whereIn('kind', $kinds)->where('ts', '>=', $since));
    }

    /** @param list<ScoreDelta> $deltas */
    public function add(array $deltas): void
    {
        foreach ($deltas as $delta) {
            $this->deltas[] = $delta;
        }
    }

    /** @return list<ScoreDelta> */
    public function deltas(): array
    {
        return $this->deltas;
    }

    /** True when aa:verify-bots confirmed this IP as the crawler it claims (`aa_bot_checks`). */
    public function verifiedBot(string $actorKey): bool
    {
        if (!isset($this->verified[$actorKey])) {
            try {
                $this->verified[$actorKey] = DB::table(Verification::CACHE)->where('actor_key', $actorKey)->where('result', Verification::OK)->exists();
            } catch (\Throwable) {
                $this->verified[$actorKey] = false;
            }
        }

        return $this->verified[$actorKey];
    }

    /** @return list<Signal> */
    private function rows($query): array
    {
        return $query->where('id', '<=', $this->maxId)
            ->orderBy('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(static fn ($row) => Signal::fromRow($row))
            ->all();
    }
}

<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Config;

/**
 * Shared plumbing: name, weight and half-life with `security.detectors.<name>` overrides, and
 * the default pass, which hands each actor's new signals of {@see KINDS} to {@see judge()}.
 * Detectors that need more than one actor's rows override {@see observe()}.
 */
abstract class AbstractDetector implements Detector
{
    public const NAME = '';

    public const WEIGHT = 1;

    public const HALF_LIFE = 86400;

    /** @var list<string> signal kinds the default pass reads */
    public const KINDS = [];

    /** Signal ids kept in one evidence row. */
    public const EVIDENCE_IDS = 20;

    public function name(): string
    {
        return static::NAME;
    }

    public function weight(): int
    {
        return Config::securityDetector(static::NAME)['weight'] ?? static::WEIGHT;
    }

    public function halfLife(): int
    {
        return Config::securityDetector(static::NAME)['half_life'] ?? static::HALF_LIFE;
    }

    public function enabled(): bool
    {
        return Config::securityDetector(static::NAME)['enable'] ?? true;
    }

    public function observe(Batch $batch): array
    {
        $out = [];

        foreach ($batch->byActor(static::KINDS) as $signals) {
            $delta = $this->judge($signals, $batch);

            if ($delta !== null) {
                $out[] = $delta;
            }
        }

        return $out;
    }

    /** @param non-empty-list<Signal> $signals one actor's new signals, by id */
    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        return null;
    }

    /**
     * A delta for the actor of the given signals (the last one's IP and time), with the common
     * evidence: reason, count, signal ids and up to five distinct paths. Null for a zero delta
     * or a signal without an IP.
     *
     * @param non-empty-list<Signal> $signals
     * @param array<string, mixed> $extra
     */
    protected function delta(array $signals, int $points, string $reason, array $extra = []): ?ScoreDelta
    {
        $last = $signals[array_key_last($signals)];
        $actor = $last->actor();

        if ($points === 0 || $actor === null) {
            return null;
        }

        $paths = array_values(array_unique(array_filter(array_map(static fn (Signal $s) => $s->path, $signals), static fn ($p) => $p !== '')));

        return new ScoreDelta(
            actorKey: $actor['key'],
            actorKind: $actor['kind'],
            ip: (string) $last->ip,
            detector: $this->name(),
            delta: $points,
            evidence: ['reason' => $reason, 'count' => count($signals)]
                + $extra
                + ['signals' => array_slice(array_map(static fn (Signal $s) => $s->id, $signals), 0, self::EVIDENCE_IDS), 'paths' => array_slice($paths, 0, 5)],
            ts: $last->ts,
        );
    }

    /** Distinct non-empty values of a detail key, comma lists split. @param list<Signal> $signals */
    protected static function values(array $signals, string $key): array
    {
        $out = [];

        foreach ($signals as $signal) {
            foreach (explode(',', $signal->text($key)) as $value) {
                if ($value !== '') {
                    $out[$value] = true;
                }
            }
        }

        return array_keys($out);
    }

    /**
     * Window count of one actor's signals of `$kinds`, ending at its newest new signal. Answers
     * the rows of the window when this pass took the count across a multiple of the threshold
     * (20, 40, ...), else null: a sustained burst is reported again as it grows, a pass that
     * adds nothing new is not.
     *
     * @param non-empty-list<Signal> $signals
     * @return list<Signal>|null
     */
    protected static function crossed(array $signals, Batch $batch, array $kinds, int $window, int $threshold): ?array
    {
        $last = $signals[array_key_last($signals)];

        if ($last->ip === null || $threshold <= 0) {
            return null;
        }

        $rows = $batch->history($kinds, $last->ip, self::since($last, $window));
        $total = count($rows);
        $before = count(array_filter($rows, static fn (Signal $s) => $s->id < $signals[0]->id));

        return intdiv($total, $threshold) > intdiv($before, $threshold) ? $rows : null;
    }

    /** `Y-m-d H:i:s` of a signal's time minus a window. */
    protected static function since(Signal $signal, int $seconds): string
    {
        return date('Y-m-d H:i:s', $signal->timestamp() - $seconds);
    }
}

<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Sensors;

/**
 * Scraping: the per-minute rate, breadth (distinct paths) and sequential-id thresholds the
 * sensors' counter crossed. A crawler that aa:verify-bots confirmed is left alone.
 */
final class RateAndBreadth extends AbstractDetector
{
    public const NAME = 'rate_and_breadth';

    public const WEIGHT = 10;

    public const HALF_LIFE = 6 * 3600;

    public const KINDS = [Sensors::RATE];

    /** Sequential ids weigh one and a half times the weight. */
    private const SEQUENTIAL = 1.5;

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        $actor = $signals[0]->actor();

        if ($actor === null || $batch->verifiedBot($actor['key'])) {
            return null;
        }

        $flags = self::values($signals, 'flags');
        $points = 0;

        foreach ($flags as $flag) {
            $points += (int) round($this->weight() * ($flag === 'sequential' ? self::SEQUENTIAL : 1));
        }

        $peak = array_reduce($signals, static fn (array $max, $s) => [
            'hits' => max($max['hits'], (int) $s->text('hits')),
            'paths' => max($max['paths'], (int) $s->text('paths')),
            'sequence' => max($max['sequence'], (int) $s->text('sequence')),
        ], ['hits' => 0, 'paths' => 0, 'sequence' => 0]);

        return $this->delta($signals, $points, 'scraping', ['flags' => implode(',', $flags)] + $peak);
    }
}

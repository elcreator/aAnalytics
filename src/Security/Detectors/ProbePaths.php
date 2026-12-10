<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Sensors;

/**
 * Real 404s on probe patterns (`wp-*`, `.env`, `.git/`, phpMyAdmin, backups, other CMS admin
 * paths, `/vendor/`, `/core/`): a scanner, not a visitor with a stale link. High weight, up to
 * three findings per pass.
 */
final class ProbePaths extends AbstractDetector
{
    public const NAME = 'probe_paths';

    public const WEIGHT = 25;

    public const HALF_LIFE = 7 * 86400;

    public const KINDS = [Sensors::PROBE];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        return $this->delta($signals, $this->weight() * min(3, count($signals)), 'probe', [
            'patterns' => implode(',', self::values($signals, 'pattern')),
        ]);
    }
}

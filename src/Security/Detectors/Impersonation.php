<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Classify\Verification;
use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;

/** A claimed crawler that failed reverse-DNS verification (aa:verify-bots). High weight. */
final class Impersonation extends AbstractDetector
{
    public const NAME = 'impersonation';

    public const WEIGHT = 50;

    public const HALF_LIFE = 7 * 86400;

    public const KINDS = [Verification::IMPERSONATION];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        return $this->delta($signals, $this->weight(), 'impersonation', ['bots' => implode(',', self::values($signals, 'bot'))]);
    }
}

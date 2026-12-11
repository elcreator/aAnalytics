<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Sensors;

/**
 * A browser UA without the headers browsers send (Accept, Accept-Language, client hints), or
 * WebDAV/debug methods. Low weight: privacy tools and old proxies strip headers too.
 */
final class HeaderAnomalies extends AbstractDetector
{
    public const NAME = 'header_anomalies';

    public const WEIGHT = 3;

    public const KINDS = [Sensors::HEADERS];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        $reasons = self::values($signals, 'reasons');

        return $this->delta($signals, $this->weight() * min(3, count($reasons)), 'headers', ['reasons' => implode(',', $reasons)]);
    }
}

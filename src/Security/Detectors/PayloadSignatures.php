<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Sensors;
use Elcreator\aAnalytics\Support\Config;

/**
 * SQLi / XSS / LFI / RCE patterns in the path and query (bodies are never inspected). Low
 * weight alone, since search boxes and marketing links trip such patterns; four times as much
 * per category in combination: two categories, or probes and 404s from the same IP in the
 * window.
 */
final class PayloadSignatures extends AbstractDetector
{
    public const NAME = 'payload_signatures';

    public const WEIGHT = 5;

    public const KINDS = [Sensors::PAYLOAD];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        $categories = self::values($signals, 'cats');
        $last = $signals[array_key_last($signals)];
        $probes = $last->ip !== null
            ? count($batch->history([Sensors::PROBE, Sensors::NOT_FOUND], $last->ip, self::since($last, (int) Config::securityThreshold('not_found_window'))))
            : 0;
        $combined = count($categories) >= 2 || $probes > 0;
        $points = $this->weight() * max(1, count($categories)) * ($combined ? 4 : 1);

        return $this->delta($signals, $points, $combined ? 'combined' : 'single', [
            'cats' => implode(',', $categories),
            'probes' => $probes,
        ]);
    }
}

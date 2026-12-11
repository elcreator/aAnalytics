<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\FormGuard;
use Elcreator\aAnalytics\Security\ScoreDelta;

/**
 * Form submissions {@see FormGuard} refused: a filled honeypot counts double, a too-fast submit
 * or too many links once. At most three per pass.
 */
final class FormSpam extends AbstractDetector
{
    public const NAME = 'form_spam';

    public const WEIGHT = 10;

    public const KINDS = [FormGuard::SIGNAL];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        $points = 0;

        foreach (array_slice($signals, 0, 3) as $signal) {
            $points += str_contains($signal->text('reasons'), FormGuard::HONEYPOT) ? 2 * $this->weight() : $this->weight();
        }

        return $this->delta($signals, $points, 'form', [
            'reasons' => implode(',', self::values($signals, 'reasons')),
            'forms' => implode(',', self::values($signals, 'form')),
        ]);
    }
}

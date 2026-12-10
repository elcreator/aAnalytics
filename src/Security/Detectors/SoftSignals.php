<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Collect\DownloadGuard;
use Elcreator\aAnalytics\Integrations\AFina;
use Elcreator\aAnalytics\Integrations\Conversions;
use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;

/**
 * Signals other packages and the collector raise that mean little alone: rejected payment
 * webhooks, refused payment attempts, failed payments (card testing), repeated downloads. A few
 * points each, at most {@see CAP} per pass.
 */
final class SoftSignals extends AbstractDetector
{
    public const NAME = 'soft_signals';

    public const WEIGHT = 2;

    public const CAP = 10;

    public const KINDS = [Conversions::AFINA_SIGNALS['afina.WebhookRejected'], Conversions::AFINA_SIGNALS['afina.PaymentAttemptRefused'], AFina::SIGNAL_FAILED, DownloadGuard::SIGNAL];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        return $this->delta($signals, min(self::CAP, $this->weight() * count($signals)), 'soft', [
            'kinds' => implode(',', array_values(array_unique(array_map(static fn ($s) => $s->kind, $signals)))),
        ]);
    }
}

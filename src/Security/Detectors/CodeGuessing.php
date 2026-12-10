<?php

namespace Elcreator\aAnalytics\Security\Detectors;

use Elcreator\aAnalytics\Integrations\Conversions;
use Elcreator\aAnalytics\Security\AbstractDetector;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Support\Config;

/** Many rejected voucher codes from one IP inside a window (aVoucher `CodeRejected`). */
final class CodeGuessing extends AbstractDetector
{
    public const NAME = 'code_guessing';

    public const WEIGHT = 20;

    public const KINDS = [Conversions::VOUCHER_SIGNAL];

    protected function judge(array $signals, Batch $batch): ?ScoreDelta
    {
        $window = (int) Config::securityThreshold('code_window');
        $rows = self::crossed($signals, $batch, self::KINDS, $window, (int) Config::securityThreshold('code_count'));

        return $rows === null ? null : $this->delta($signals, $this->weight(), 'guessing', ['window_count' => count($rows), 'window' => $window]);
    }
}

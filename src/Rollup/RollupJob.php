<?php

namespace Elcreator\aAnalytics\Rollup;

use Elcreator\aAnalytics\Queue\Job;
use Elcreator\aAnalytics\Support\Lang;

/** Queue job `rollup`: the same pass as `aa:rollup`, for a manager-side "refresh now". */
final class RollupJob implements Job
{
    public const NAME = 'rollup';

    public function handle(array $payload, callable $report): array
    {
        $result = (new Runner())->run();

        return ['message' => Lang::get('rollup_done', $result), 'result' => $result];
    }
}

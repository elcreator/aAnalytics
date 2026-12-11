<?php

namespace Elcreator\aAnalytics\Retention;

use Elcreator\aAnalytics\Queue\Job;
use Elcreator\aAnalytics\Rollup\Runner;

/** Queue job `prune`: a rollup pass, then {@see Pruner}, as `aa:prune` does. */
final class PruneJob implements Job
{
    public const NAME = 'prune';

    public function handle(array $payload, callable $report): array
    {
        (new Runner())->run();

        return ['result' => (new Pruner())->run()];
    }
}

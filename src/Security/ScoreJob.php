<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Queue\Job;

/** Queue job `score`: the same pass as `aa:score`. */
final class ScoreJob implements Job
{
    public const NAME = 'score';

    public function handle(array $payload, callable $report): array
    {
        $result = (new Scorer())->run();

        return ['message' => Scorer::message($result), 'result' => $result];
    }
}

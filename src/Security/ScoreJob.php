<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Queue\Job;

/** Queue job `score`: the same pass as `aa:score` (scores, then the responders). */
final class ScoreJob implements Job
{
    public const NAME = 'score';

    public function handle(array $payload, callable $report): array
    {
        $result = (new Scorer())->run();
        $responded = (new Responder())->run();

        return ['message' => Scorer::message($result) . ' ' . Responder::message($responded), 'result' => $result, 'responder' => $responded];
    }
}

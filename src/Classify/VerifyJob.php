<?php

namespace Elcreator\aAnalytics\Classify;

use Elcreator\aAnalytics\Queue\Job;
use Elcreator\aAnalytics\Support\Lang;

/** Queue job `verify-bots`: the same run as `aa:verify-bots`. */
final class VerifyJob implements Job
{
    public const NAME = 'verify-bots';

    public function handle(array $payload, callable $report): array
    {
        $limit = $payload['limit'] ?? null;
        $result = (new Verification())->run(is_int($limit) && $limit > 0 ? $limit : null);

        return ['message' => Lang::get('verify_bots_done', $result), 'result' => $result];
    }
}

<?php

namespace Elcreator\aAnalytics\Queue;

use EvolutionCMS\Interfaces\SystemTaskHandlerInterface;
use EvolutionCMS\Models\SystemCliTask;

/**
 * Runs an `aanalytics.job` row: the job name and payload come from `payload_json`, the class
 * from {@see Jobs}. The worker marks the task succeeded or failed from what this returns or throws.
 */
class SystemTaskHandler implements SystemTaskHandlerInterface
{
    public function execute(SystemCliTask $task, ?callable $report = null)
    {
        $data = is_array($task->payload_json) ? $task->payload_json : [];
        $job = (string) ($data['job'] ?? '');
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];

        $result = Jobs::run($job, $payload, static function (string $step, int $progress, string $message) use ($report): void {
            if ($report !== null) {
                $report($step, $progress, $message);
            }
        });

        return [
            'message' => mb_substr((string) ($result['message'] ?? 'Done.'), 0, 255),
            'result' => (array) ($result['result'] ?? []),
        ];
    }
}

<?php

namespace Elcreator\aAnalytics\Queue;

use Elcreator\aAnalytics\Support\Lang;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Workers\BaseWorker;

// Keep the package loadable on installations without the optional sTask.
if (!class_exists(BaseWorker::class)) {
    return;
}

/**
 * Runs one aAnalytics {@see Job} as one sTask task; the job name and payload are the task's meta.
 */
class STaskWorker extends BaseWorker
{
    public function identifier(): string
    {
        return STaskQueue::IDENTIFIER;
    }

    public function scope(): string
    {
        return 'aAnalytics';
    }

    public function icon(): string
    {
        return '<i class="fas fa-chart-line"></i>';
    }

    public function title(): string
    {
        return Lang::get('queue_worker_title');
    }

    public function description(): string
    {
        return Lang::get('queue_worker_description');
    }

    /** Jobs are queued by the scheduler and the collector; there is nothing to configure here. */
    public function renderWidget(): string
    {
        return '';
    }

    public function taskMake(sTaskModel $task, array $opt = []): void
    {
        $meta = (array) $task->meta;
        $job = (string) ($opt['job'] ?? $meta['job'] ?? '');
        $payload = (array) ($opt['payload'] ?? $meta['payload'] ?? []);

        $task->update(['status' => sTaskModel::TASK_STATUS_RUNNING]);

        $result = Jobs::run($job, $payload, function (string $step, int $progress, string $message) use ($task): void {
            $this->pushProgress($task, ['status' => 'running', 'progress' => $progress, 'message' => $message]);
        });

        $this->markFinished($task, null, (string) ($result['message'] ?? 'Done.'));
    }
}

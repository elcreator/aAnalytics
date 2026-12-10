<?php

namespace Elcreator\aAnalytics\Queue;

use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Models\sWorker;
use Seiger\sTask\Services\WorkerDiscovery;
use Seiger\sTask\Workers\BaseWorker;
use Throwable;

/**
 * sTask, when it is installed. Soft dependency: nothing here touches sTask unless its classes
 * exist, and {@see STaskWorker} is file-guarded the same way. One job is one sTask task.
 */
final class STaskQueue implements Queue
{
    public const IDENTIFIER = 'aAnalyticsJobs';

    public function name(): string
    {
        return 'stask';
    }

    public function available(): bool
    {
        try {
            return class_exists(BaseWorker::class)
                && class_exists(STaskWorker::class)
                && class_exists(sTaskModel::class)
                && Schema::hasTable('s_tasks')
                && Schema::hasTable('s_workers');
        } catch (Throwable) {
            return false;
        }
    }

    public function health(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'message' => 'sTask is not installed.'];
        }

        try {
            $worker = sWorker::query()->where('identifier', self::IDENTIFIER)->first();
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'The sTask worker list is unavailable.'];
        }

        return $worker !== null && $worker->active
            ? ['ok' => true, 'message' => 'sTask worker registered.']
            : ['ok' => true, 'message' => 'sTask is installed; the aAnalytics worker is registered on first use.'];
    }

    public function push(string $job, array $payload = []): ?int
    {
        if (!$this->available()) {
            throw new RuntimeException('sTask is not installed.');
        }

        static::ensureRegistered();

        $meta = ['job' => $job, 'payload' => $payload];
        $waiting = sTaskModel::findActiveDuplicate(self::IDENTIFIER, 'make', $meta);

        if ($waiting !== null && (int) $waiting->status === sTaskModel::TASK_STATUS_QUEUED) {
            return (int) $waiting->getKey();
        }

        $task = app(STaskWorker::class)->createTask('make', $meta);

        return (int) $task->getKey();
    }

    /** Make sure sTask knows the worker and has it switched on. Idempotent. */
    public static function ensureRegistered(): bool
    {
        if (!class_exists(BaseWorker::class) || !class_exists(STaskWorker::class)) {
            return false;
        }

        try {
            $worker = sWorker::query()->where('identifier', self::IDENTIFIER)->first();

            if ($worker === null) {
                $worker = app(WorkerDiscovery::class)->registerWorker(STaskWorker::class);
            }

            if ($worker !== null && !$worker->active) {
                $worker->active = true;
                $worker->save();
            }

            return $worker !== null;
        } catch (Throwable) {
            return false;
        }
    }
}

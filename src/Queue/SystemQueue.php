<?php

namespace Elcreator\aAnalytics\Queue;

use Carbon\Carbon;
use EvolutionCMS\Models\SystemCliTask;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The CMS's own task queue (`system:task-worker`): a row in `system_cli_tasks` of the type
 * {@see TYPE}, run by {@see SystemTaskHandler}. `SystemTaskService` keeps its queueing method
 * protected, so the row is written here, the way aMount and aIMage do it.
 */
final class SystemQueue implements Queue
{
    public const TYPE = 'aanalytics.job';

    public function name(): string
    {
        return 'system';
    }

    public function available(): bool
    {
        try {
            return class_exists(SystemCliTask::class) && Schema::hasTable('system_cli_tasks');
        } catch (Throwable) {
            return false;
        }
    }

    public function health(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'message' => 'The CMS task queue is not available.'];
        }

        try {
            $payload = (new \EvolutionCMS\Services\SystemTasks\WorkerHealthService())->getStatusPayload();
            $status = (string) ($payload['status'] ?? 'unknown');
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'The worker status is unknown.'];
        }

        return ['ok' => in_array($status, ['healthy', 'degraded'], true), 'message' => 'Task worker: ' . $status . '.'];
    }

    public function push(string $job, array $payload = []): ?int
    {
        if (!$this->available()) {
            throw new RuntimeException('The CMS task queue is not available.');
        }

        $target = static::target($job, $payload);

        // Only a row nobody picked yet is a duplicate: a running pass may have read its input
        // before the data that prompted this push arrived.
        $waiting = SystemCliTask::query()
            ->where('type', self::TYPE)
            ->where('target', $target)
            ->where('status', 'queued')
            ->orderByDesc('id')
            ->value('id');

        if ($waiting !== null) {
            return (int) $waiting;
        }

        $now = Carbon::now();

        $task = SystemCliTask::query()->create([
            'uuid' => (string) Str::uuid(),
            'type' => self::TYPE,
            'target' => $target,
            'requested_version' => '',
            'status' => 'queued',
            'step' => 'queued',
            'progress' => 0,
            'message' => 'Queued',
            'payload_json' => ['job' => $job, 'payload' => $payload, 'display_title' => 'aAnalytics: ' . $job, 'task_type' => self::TYPE],
            'result_json' => [],
            'created_by' => null,
            'locked_by' => '',
            'attempt_count' => 0,
            'worker_host' => '',
            'worker_pid' => null,
            'error_code' => '',
            'catalog_snapshot_hash' => '',
            'requested_by_snapshot' => [],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $task->getKey();
    }

    /** `job:hash-of-payload`, short enough for the indexed 191-character column. */
    public static function target(string $job, array $payload): string
    {
        return $job . ':' . substr(sha1((string) json_encode($payload)), 0, 16);
    }
}

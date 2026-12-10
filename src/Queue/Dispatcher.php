<?php

namespace Elcreator\aAnalytics\Queue;

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use RuntimeException;

/**
 * Chooses the queue that carries a job.
 *
 * `auto` prefers sTask when it is installed and usable (its own manager page and scheduling),
 * otherwise the CMS's system task queue, which a 3.5 core always has. `system` and `stask`
 * force one. Never called in the response path: the collector writes through its buffer.
 */
final class Dispatcher
{
    /** @throws RuntimeException when the forced queue is not usable */
    public static function driver(): Queue
    {
        $system = new SystemQueue();
        $stask = new STaskQueue();

        switch (Config::queueDriver()) {
            case 'system':
                return $system;
            case 'stask':
                if (!$stask->available()) {
                    throw new RuntimeException(Lang::get('queue_stask_missing'));
                }

                return $stask;
            default:
                return $stask->available() ? $stask : $system;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @throws RuntimeException for an unregistered job or no usable queue
     */
    public static function dispatch(string $job, array $payload = []): ?int
    {
        if (!Jobs::has($job)) {
            throw new RuntimeException(Lang::get('queue_unknown_job', ['job' => $job]));
        }

        $queue = static::driver();

        if (!$queue->available()) {
            throw new RuntimeException(Lang::get('queue_system_missing'));
        }

        return $queue->push($job, $payload);
    }

    /** @return array{driver: ?string, configured: string, error: ?string, queues: array<string, array<string, mixed>>} */
    public static function status(): array
    {
        $system = new SystemQueue();
        $stask = new STaskQueue();

        try {
            $active = static::driver()->name();
            $error = null;
        } catch (RuntimeException $e) {
            $active = null;
            $error = $e->getMessage();
        }

        return [
            'driver' => $active,
            'configured' => Config::queueDriver(),
            'error' => $error,
            'queues' => [
                'system' => ['available' => $system->available()] + $system->health(),
                'stask' => ['available' => $stask->available()] + $stask->health(),
            ],
        ];
    }
}

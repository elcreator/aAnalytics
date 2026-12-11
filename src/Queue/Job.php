<?php

namespace Elcreator\aAnalytics\Queue;

/**
 * One kind of background work (a rollup pass, a prune, a scoring run), registered in
 * {@see Jobs} under a short name. Whichever queue carried it, the job sees only its payload.
 */
interface Job
{
    /**
     * @param array<string, mixed> $payload scalars and arrays only: it travels as JSON
     * @param callable $report `function (string $step, int $progress, string $message): void`
     * @return array{message?: string, result?: array<string, mixed>}
     *
     * @throws \Throwable on failure; the carrying queue records the task as failed
     */
    public function handle(array $payload, callable $report): array;
}

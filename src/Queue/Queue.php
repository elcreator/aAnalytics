<?php

namespace Elcreator\aAnalytics\Queue;

/**
 * Something that carries a named {@see Job} to a worker.
 */
interface Queue
{
    /** Short stable name: system | stask. */
    public function name(): string;

    /** Whether this queue can be used on this installation at all. */
    public function available(): bool;

    /** @return array{ok: bool, message: string} */
    public function health(): array;

    /**
     * Queue a job. A job with the same name and payload that is still waiting is not queued
     * twice: its task id is returned instead.
     *
     * @param array<string, mixed> $payload
     * @return int|null the carrying task's id
     */
    public function push(string $job, array $payload = []): ?int;
}

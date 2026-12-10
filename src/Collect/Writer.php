<?php

namespace Elcreator\aAnalytics\Collect;

/**
 * Persists the records of one request, after the response has been sent. {@see DbWriter} writes
 * to the database; a Redis writer (pushing to a list for an `aa:flush` worker) binds itself as
 * `aanalytics.writer`. Records arrive with the visitor hash computed and no IP or user agent.
 */
interface Writer
{
    public const BINDING = 'aanalytics.writer';

    /**
     * Must be idempotent per beacon id: a record whose id was already written is skipped.
     *
     * @param list<Record> $records
     * @return int records written
     */
    public function write(array $records): int;
}

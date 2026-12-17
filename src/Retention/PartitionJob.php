<?php

namespace Elcreator\aAnalytics\Retention;

use Elcreator\aAnalytics\Queue\Job;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Salt;

/**
 * Queue job `partitions`: `aa:partitions --init` for the doctor's button, in a worker because
 * converting a table copies its rows. One table at a time; a table that is done is only
 * extended, so a pass that was interrupted can simply be queued again.
 */
final class PartitionJob implements Job
{
    public const NAME = 'partitions';

    public function handle(array $payload, callable $report): array
    {
        if (!Partitions::supported()) {
            return ['message' => Lang::get('partitions_unsupported')];
        }

        $today = Salt::day();
        $result = [];

        foreach (Partitions::TABLES as $i => $table) {
            $tell = static fn (int $percent) => $report($table, intdiv(100 * $i + $percent, count(Partitions::TABLES)), Lang::get('partitions_converting', ['table' => $table, 'percent' => $percent]));
            $tell(0);
            $result[$table] = Partitions::ensure($table, $today, true, $tell);
        }

        $busy = array_keys($result, 'busy', true);

        return [
            'message' => $busy === [] ? Lang::get('doctor_partitions_ok') : Lang::get('partitions_busy', ['table' => implode(', ', $busy)]),
            'result' => $result,
        ];
    }
}

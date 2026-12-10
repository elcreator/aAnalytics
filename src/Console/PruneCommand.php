<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Retention\Pruner;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Deletes raw rows past their retention; a rollup pass runs first so nothing is lost unrolled. */
final class PruneCommand extends Command
{
    public const NAME = 'aa:prune';

    public const CRON = '30 3 * * *';

    protected $signature = 'aa:prune {--no-rollup : Skip the rollup pass that runs first}';

    protected $description = 'Delete aAnalytics raw data past its retention';

    public function handle(): int
    {
        if (!Schema::hasTable(Runner::STATE)) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        if (!$this->option('no-rollup')) {
            (new Runner())->run();
        }

        foreach ((new Pruner())->run() as $table => $row) {
            $this->line($row['cutoff'] === null
                ? Lang::get('prune_skipped', ['table' => $table])
                : Lang::get('prune_table', ['table' => $table, 'cutoff' => $row['cutoff'], 'rows' => $row['rows'], 'partitions' => $row['partitions']]));
        }

        return self::SUCCESS;
    }
}

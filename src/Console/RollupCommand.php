<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Folds new raw rows into the daily rollups; idempotent, scheduled every 5 minutes. */
final class RollupCommand extends Command
{
    public const NAME = 'aa:rollup';

    public const CRON = '*/5 * * * *';

    protected $signature = 'aa:rollup';

    protected $description = 'Build the aAnalytics daily rollups from new raw data';

    public function handle(): int
    {
        if (!Schema::hasTable(Runner::STATE)) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        $result = (new Runner())->run();
        $this->line(Lang::get('rollup_done', $result));

        return self::SUCCESS;
    }
}

<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Retention\Partitions;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Salt;
use Illuminate\Console\Command;

/**
 * Keeps daily partitions of the raw tables ready on MySQL/MariaDB. Scheduled daily; converts
 * only empty tables unless `--init` is given (converting copies every row, see Converter).
 */
final class PartitionsCommand extends Command
{
    public const NAME = 'aa:partitions';

    public const CRON = '15 3 * * *';

    protected $signature = 'aa:partitions {--init : Also partition tables that already hold rows (copies them)}';

    protected $description = 'Maintain daily partitions of the aAnalytics raw tables (MySQL/MariaDB)';

    public function handle(): int
    {
        if (!Partitions::supported()) {
            $this->line(Lang::get('partitions_unsupported'));

            return self::SUCCESS;
        }

        $today = Salt::day();

        foreach (Partitions::TABLES as $table) {
            $key = match (Partitions::ensure($table, $today, (bool) $this->option('init'))) {
                'created' => 'partitions_created',
                'extended' => 'partitions_extended',
                'skipped' => 'partitions_skipped',
                'busy' => 'partitions_busy',
                default => 'partitions_current',
            };

            $this->line(Lang::get($key, ['table' => $table]));
        }

        return self::SUCCESS;
    }
}

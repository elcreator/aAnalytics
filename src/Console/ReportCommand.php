<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Contract\DailyReports;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Dispatches yesterday's `aAnalytics.PageStats` and `aAnalytics.NotFoundReport` once a day. */
final class ReportCommand extends Command
{
    public const NAME = 'aa:report';

    public const CRON = '50 3 * * *';

    protected $signature = 'aa:report {--day= : The day to report, Y-m-d (default: yesterday)} {--force : Send again a day already sent}';

    protected $description = 'Dispatch the daily aAnalytics aggregate events for other packages';

    public function handle(): int
    {
        if (!Schema::hasTable(Runner::STATE)) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        $day = $this->option('day');

        if ($day !== null && Period::valid((string) $day) === null) {
            $this->error(Lang::get('report_invalid_day'));

            return self::FAILURE;
        }

        $result = (new DailyReports())->run($day !== null ? (string) $day : null, (bool) $this->option('force'));
        $this->line(Lang::get($result['sent'] ? 'report_done' : 'report_skipped', $result));

        return self::SUCCESS;
    }
}

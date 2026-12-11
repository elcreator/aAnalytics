<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Demo\Seeder;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Security\Scorer;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Seeds demo data (see {@see Seeder}) for a demo or a screenshot. Writes nothing without
 * `--run`, and refuses a database that already holds analytics data unless `--fresh` empties
 * the aAnalytics tables first. Never scheduled.
 */
final class DemoCommand extends Command
{
    public const NAME = 'aa:demo';

    protected $signature = 'aa:demo
        {--run : write the demo data (without it nothing is written)}
        {--fresh : empty the aAnalytics data tables first}
        {--days=30 : days of traffic, ending today}
        {--seed=20261210 : random seed; the same seed and day give the same data}';

    protected $description = 'Seed aAnalytics demo data: hits, events, vitals, security signals, annotations, then score and roll up';

    public function handle(): int
    {
        if (!Schema::hasTable(Runner::STATE) || !Schema::hasTable('aa_hits')) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        $days = max(1, min(Config::rawRetentionDays(), (int) $this->option('days')));

        if (!$this->option('run')) {
            $this->line(Lang::get('demo_dry', ['days' => $days]));

            return self::SUCCESS;
        }

        if ($this->option('fresh')) {
            Seeder::wipe();
        } elseif (Seeder::hasData()) {
            $this->error(Lang::get('demo_has_data'));

            return self::FAILURE;
        }

        $result = (new Seeder($days, (int) $this->option('seed')))->run();

        $this->line(Lang::get('demo_done', [
            'days' => $days,
            'hits' => $result['hits'],
            'events' => $result['events'],
            'vitals' => $result['vitals'],
            'signals' => $result['signals'],
            'annotations' => $result['annotations'],
            'goals' => $result['goals'],
            'documents' => $result['documents'],
        ]));
        $this->line(Scorer::message($result['score']));
        $this->line(Responder::message($result['responder']));
        $this->line(Lang::get('rollup_done', $result['rollup']));

        return self::SUCCESS;
    }
}

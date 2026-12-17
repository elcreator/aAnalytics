<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Retention\Converter;
use Elcreator\aAnalytics\Retention\Eraser;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;

/** Erases one visitor's raw data in cookie mode and recomputes the rollup days it touched. */
final class EraseCommand extends Command
{
    public const NAME = 'aa:erase';

    protected $signature = 'aa:erase {--visitor= : The visitor id (16 hex characters)}';

    protected $description = 'Erase one visitor\'s aAnalytics data (cookie mode)';

    public function handle(): int
    {
        if (!Config::cookiesEnabled()) {
            $this->line(Lang::get('erase_cookieless'));

            return self::FAILURE;
        }

        $visitor = (string) $this->option('visitor');

        if (Eraser::parse($visitor) === null) {
            $this->error(Lang::get('erase_invalid'));

            return self::FAILURE;
        }

        // Mid-conversion the rows exist twice, and the other copy would bring the visitor back.
        if (Converter::pending('aa_hits') || Converter::pending('aa_events')) {
            $this->error(Lang::get('erase_partitioning'));

            return self::FAILURE;
        }

        $this->line(Lang::get('erase_done', (new Eraser())->erase($visitor)));

        return self::SUCCESS;
    }
}

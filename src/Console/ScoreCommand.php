<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Security\Scorer;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Runs the detectors over new signals, updates actor scores with evidence, then the responders; every 5 minutes. */
final class ScoreCommand extends Command
{
    public const NAME = 'aa:score';

    public const CRON = '*/5 * * * *';

    protected $signature = 'aa:score {--limit= : signals to score in this pass}';

    protected $description = 'Score new aAnalytics security signals into actors with evidence';

    public function handle(): int
    {
        if (!Schema::hasTable(Scorer::STATE) || !Schema::hasTable('aa_actor_evidence')) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        $limit = $this->option('limit');
        $result = (new Scorer())->run(null, is_numeric($limit) ? max(1, (int) $limit) : null);
        $this->line(Scorer::message($result));
        $this->line(Responder::message((new Responder())->run()));

        return self::SUCCESS;
    }
}

<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Classify\Verification;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Checks claimed crawlers by reverse DNS plus forward confirmation, off the request path. */
final class VerifyBotsCommand extends Command
{
    public const NAME = 'aa:verify-bots';

    public const CRON = '*/10 * * * *';

    protected $signature = 'aa:verify-bots {--limit= : IPs to look up in this run}';

    protected $description = 'Verify claimed search engine crawlers by reverse and forward DNS';

    public function handle(): int
    {
        if (!Schema::hasTable(Verification::CACHE)) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        if (!Config::botVerify()) {
            $this->line(Lang::get('verify_bots_off'));

            return self::SUCCESS;
        }

        $limit = $this->option('limit');
        $result = (new Verification())->run(is_numeric($limit) ? max(1, (int) $limit) : null);
        $this->line(Lang::get('verify_bots_done', $result));

        return self::SUCCESS;
    }
}

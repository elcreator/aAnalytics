<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Security\Digest;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** The daily security digest e-mail (`security.digest`); prints it with --print. */
final class DigestCommand extends Command
{
    public const NAME = 'aa:digest';

    public const CRON = '15 7 * * *';

    protected $signature = 'aa:digest {--print : print the digest instead of sending it}';

    protected $description = 'Send the daily aAnalytics security digest';

    public function handle(): int
    {
        if (!Schema::hasTable('aa_actors')) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        if ($this->option('print')) {
            $this->line(Digest::build()['body']);

            return self::SUCCESS;
        }

        $this->line(Lang::get(Digest::send() ? 'digest_sent' : 'digest_skipped'));

        return self::SUCCESS;
    }
}

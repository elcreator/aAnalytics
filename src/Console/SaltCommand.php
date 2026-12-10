<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Salt;
use Elcreator\aAnalytics\Support\Sessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Rotates the visitor-hash salt: creates today's, deletes every older one. Scheduled hourly
 * (idempotent), so the day switch never waits for a single midnight run. Idle live sessions are
 * purged in the same pass.
 */
final class SaltCommand extends Command
{
    public const NAME = 'aa:salt';

    /** Hourly on the hour. */
    public const CRON = '0 * * * *';

    protected $signature = 'aa:salt';

    protected $description = 'Rotate the aAnalytics visitor-hash salt and delete older salts';

    public function handle(): int
    {
        if (!Schema::hasTable(Salt::TABLE)) {
            $this->error(Lang::get('salt_tables_missing'));

            return self::FAILURE;
        }

        $result = Salt::rotate();
        $sessions = Sessions::purge();

        $this->line(Lang::get($result['created'] ? 'salt_created' : 'salt_kept', [
            'day' => $result['day'],
            'deleted' => $result['deleted'],
            'sessions' => $sessions,
        ]));

        return self::SUCCESS;
    }
}

<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Doctor\Doctor;
use Illuminate\Console\Command;

/**
 * `aa:doctor`: the manager page's diagnostics from a shell. Exits non-zero only when a check
 * fails; warnings and notes are printed but do not break a deploy script.
 */
final class DoctorCommand extends Command
{
    public const NAME = 'aa:doctor';

    protected $signature = 'aa:doctor {--no-http : Skip the HTTP requests to the collector and the script}';

    protected $description = 'Check the aAnalytics installation: tables, scheduler, salt, queue, collector and client IPs';

    public function handle(): int
    {
        $checks = Doctor::run(null, true, !$this->option('no-http'));

        foreach ($checks as $check) {
            $this->line(sprintf('[%-4s] %-14s %s', strtoupper($check['status']), $check['id'], $check['message']));
        }

        return Doctor::worst($checks) === Doctor::FAIL ? self::FAILURE : self::SUCCESS;
    }
}

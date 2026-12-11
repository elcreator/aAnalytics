<?php

namespace Elcreator\aAnalytics\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;

/**
 * Adds aAnalytics commands to the CMS scheduler, so the site's `schedule:run` cron line runs them.
 * Idempotent per Schedule: a second boot or a re-resolution never adds a second entry.
 */
final class Schedules
{
    public static function cron(Container $app, string $command, string $expression): void
    {
        $add = static function (Schedule $schedule) use ($command, $expression): void {
            foreach ($schedule->events() as $event) {
                if ((string) ($event->description ?? '') === $command) {
                    return;
                }
            }

            $schedule->command($command)->cron($expression)->withoutOverlapping()->name($command);
        };

        $app->afterResolving(Schedule::class, $add);

        // As ServiceProvider::callAfterResolving(): also when the Schedule was resolved before this boot.
        if ($app->resolved(Schedule::class)) {
            $add($app->make(Schedule::class));
        }
    }
}

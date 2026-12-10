<?php

use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Console\SaltCommand;
use Elcreator\aAnalytics\Queue\SystemQueue;
use Elcreator\aAnalytics\Support\Salt;
use EvolutionCMS\Services\SystemTasks\SystemTaskRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Capsule\Manager as Capsule;

beforeEach(function () {
    SystemTaskRegistry::forget(SystemQueue::TYPE);
    Salt::forget();
});

afterEach(function () {
    SystemTaskRegistry::forget(SystemQueue::TYPE);
    Salt::forget();
});

/** @return list<string> names of the scheduled aAnalytics events */
function aanalyticsScheduled(Schedule $schedule): array
{
    return array_values(array_map(
        static fn ($event) => (string) $event->description,
        array_filter($schedule->events(), static fn ($event) => str_starts_with((string) $event->description, 'aa:')),
    ));
}

it('schedules aa:salt hourly and the rollup, partition and prune passes exactly once, whenever the scheduler is resolved', function () {
    $app = aanalyticsBoot(false);
    $app->singleton(Schedule::class, fn () => aanalyticsSchedule());

    foreach ([1, 2] as $_) {
        $provider = new aAnalyticsServiceProvider($app);
        $provider->register();
        $provider->boot();
    }

    $schedule = $app->make(Schedule::class);
    $app->make(Schedule::class);

    expect(aanalyticsScheduled($schedule))->toBe([SaltCommand::NAME, 'aa:rollup', 'aa:partitions', 'aa:prune', 'aa:report', 'aa:verify-bots', 'aa:score', 'aa:digest'])
        ->and($schedule->events()[0]->expression)->toBe(SaltCommand::CRON);
});

it('schedules aa:salt when the scheduler was resolved before the provider booted', function () {
    $app = aanalyticsBoot(false);
    $app->singleton(Schedule::class, fn () => aanalyticsSchedule());
    $schedule = $app->make(Schedule::class);

    $provider = new aAnalyticsServiceProvider($app);
    $provider->register();
    $provider->boot();
    $app->make(Schedule::class);

    expect(aanalyticsScheduled($schedule))->toBe([SaltCommand::NAME, 'aa:rollup', 'aa:partitions', 'aa:prune', 'aa:report', 'aa:verify-bots', 'aa:score', 'aa:digest']);
});

it('rotates the salt, deletes older ones and purges idle sessions', function () {
    aanalyticsBoot();
    Capsule::table('aa_salts')->insert(['day' => '2020-01-01', 'salt' => random_bytes(32)]);
    Capsule::table('aa_sessions_live')->insert([
        'session' => random_bytes(8), 'started_at' => '2020-01-01 10:00:00', 'last_seen' => '2020-01-01 10:00:00',
    ]);

    [$code, $output] = aanalyticsRunCommand('aa:salt');
    [$again, $second] = aanalyticsRunCommand('aa:salt');

    expect($code)->toBe(0)
        ->and($output)->toContain('created')->toContain('1 older salt')
        ->and($again)->toBe(0)
        ->and($second)->toContain('already exists')
        ->and(Capsule::table('aa_salts')->pluck('day')->all())->toBe([Salt::day()])
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(0);
});

it('fails cleanly without the tables', function () {
    aanalyticsBoot(false);

    [$code, $output] = aanalyticsRunCommand('aa:salt');

    expect($code)->toBe(1)->and($output)->toContain('migrations');
});

it('registers the rollup and prune jobs in register(), before any boot', function () {
    $app = aanalyticsBoot(false);
    Elcreator\aAnalytics\Queue\Jobs::forget('rollup');
    Elcreator\aAnalytics\Queue\Jobs::forget('prune');

    (new aAnalyticsServiceProvider($app))->register();

    expect(Elcreator\aAnalytics\Queue\Jobs::has('rollup'))->toBeTrue()
        ->and(Elcreator\aAnalytics\Queue\Jobs::has('prune'))->toBeTrue();
});

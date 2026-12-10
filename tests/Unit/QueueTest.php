<?php

use Elcreator\aAnalytics\Queue\Dispatcher;
use Elcreator\aAnalytics\Queue\Job;
use Elcreator\aAnalytics\Queue\Jobs;
use Elcreator\aAnalytics\Queue\STaskQueue;
use Elcreator\aAnalytics\Queue\SystemQueue;
use Elcreator\aAnalytics\Queue\SystemTaskHandler;
use Elcreator\aAnalytics\Support\Config;
use EvolutionCMS\Models\SystemCliTask;

final class AanalyticsProbeJob implements Job
{
    /** @var list<array<string, mixed>> */
    public static array $seen = [];

    public function handle(array $payload, callable $report): array
    {
        self::$seen[] = $payload;
        $report('probe', 50, 'Half way');

        return ['message' => 'Probed', 'result' => ['n' => count(self::$seen)]];
    }
}

beforeEach(function () {
    $this->app = aanalyticsBoot();
    AanalyticsProbeJob::$seen = [];
    Jobs::register('probe', AanalyticsProbeJob::class);
});

afterEach(function () {
    Jobs::forget('probe');
});

function aanalyticsQueueDriver(string $driver): void
{
    Illuminate\Container\Container::getInstance()['config']->set(Config::KEY . '.queue.driver', $driver);
}

it('rejects malformed job names', function () {
    expect(fn () => Jobs::register('Bad Name', AanalyticsProbeJob::class))->toThrow(InvalidArgumentException::class);
});

it('runs a registered job and refuses an unknown one', function () {
    $steps = [];
    $result = Jobs::run('probe', ['day' => '2026-12-10'], function (string $step, int $progress) use (&$steps) {
        $steps[] = [$step, $progress];
    });

    expect($result['message'])->toBe('Probed')
        ->and(AanalyticsProbeJob::$seen)->toBe([['day' => '2026-12-10']])
        ->and($steps)->toBe([['probe', 50]])
        ->and(fn () => Jobs::run('nope'))->toThrow(RuntimeException::class, 'Unknown aAnalytics job "nope".');
});

it('falls back to the system queue when sTask is absent', function () {
    expect((new STaskQueue())->available())->toBeFalse()
        ->and(Dispatcher::driver())->toBeInstanceOf(SystemQueue::class);

    aanalyticsQueueDriver('system');

    expect(Dispatcher::driver())->toBeInstanceOf(SystemQueue::class);
});

it('refuses a forced sTask queue that is not installed', function () {
    aanalyticsQueueDriver('stask');

    expect(fn () => Dispatcher::driver())->toThrow(RuntimeException::class, 'sTask is not installed');

    $status = Dispatcher::status();

    expect($status['driver'])->toBeNull()
        ->and($status['configured'])->toBe('stask')
        ->and($status['error'])->toContain('sTask')
        ->and($status['queues']['stask']['available'])->toBeFalse();
});

it('refuses to dispatch without a task table or for an unknown job', function () {
    expect(fn () => Dispatcher::dispatch('probe'))->toThrow(RuntimeException::class, 'not available')
        ->and(fn () => Dispatcher::dispatch('nope'))->toThrow(RuntimeException::class, 'Unknown');
});

it('queues one system task per waiting job and payload', function () {
    aanalyticsCreateSystemTasksTable();

    $first = Dispatcher::dispatch('probe', ['day' => '2026-12-10']);
    $again = Dispatcher::dispatch('probe', ['day' => '2026-12-10']);
    $other = Dispatcher::dispatch('probe', ['day' => '2026-12-11']);

    $task = SystemCliTask::query()->find($first);

    expect($again)->toBe($first)
        ->and($other)->not->toBe($first)
        ->and(SystemCliTask::query()->count())->toBe(2)
        ->and($task->type)->toBe(SystemQueue::TYPE)
        ->and($task->status)->toBe('queued')
        ->and($task->target)->toBe(SystemQueue::target('probe', ['day' => '2026-12-10']))
        ->and($task->payload_json['job'])->toBe('probe')
        ->and($task->payload_json['payload'])->toBe(['day' => '2026-12-10']);

    // Once picked, the same job may be queued again: the running pass may have missed new data.
    SystemCliTask::query()->whereKey($first)->update(['status' => 'running']);

    expect(Dispatcher::dispatch('probe', ['day' => '2026-12-10']))->not->toBe($first);
});

it('runs a queued system task through the handler', function () {
    aanalyticsCreateSystemTasksTable();

    $task = SystemCliTask::query()->find(Dispatcher::dispatch('probe', ['day' => '2026-12-10']));
    $reports = [];

    $result = (new SystemTaskHandler())->execute($task, function (string $step, int $progress, string $message) use (&$reports) {
        $reports[] = $message;
    });

    expect($result)->toBe(['message' => 'Probed', 'result' => ['n' => 1]])
        ->and($reports)->toBe(['Half way'])
        ->and(AanalyticsProbeJob::$seen)->toBe([['day' => '2026-12-10']]);
});

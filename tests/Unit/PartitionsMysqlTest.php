<?php

use Elcreator\aAnalytics\Retention\Converter;
use Elcreator\aAnalytics\Retention\PartitionJob;
use Elcreator\aAnalytics\Retention\Partitions;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connectors\ConnectionFactory;

/*
 * The DDL runs only on a real server: AANALYTICS_TEST_MYSQL=host;database;user;password, with a
 * database of its own (its aa_* tables are dropped).
 */
beforeEach(function () {
    $server = explode(';', (string) getenv('AANALYTICS_TEST_MYSQL'));

    if (count($server) !== 4) {
        $this->markTestSkipped('AANALYTICS_TEST_MYSQL is not set.');
    }

    $app = aanalyticsBoot(false);
    $connection = (new ConnectionFactory(new Container()))->make([
        'driver' => 'mysql', 'host' => $server[0], 'database' => $server[1], 'username' => $server[2], 'password' => $server[3],
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => 'evo_', 'strict' => true,
    ], 'default');
    $app['db']->extend('default', static fn () => $connection);
    $app['db']->purge('default');
    $app->instance('db.schema', $connection->getSchemaBuilder());
    Illuminate\Support\Facades\Facade::clearResolvedInstances();

    foreach (Partitions::TABLES as $table) {
        foreach (['', '_new', '_old'] as $suffix) {
            Capsule::schema()->dropIfExists($table . $suffix);
        }
    }

    (require aanalyticsMigrations()[0])->up();
});

/** One hit every 20 seconds up to now: 12000 of them span the days in which a hit may still change. */
function aanalyticsManyHits(int $count): void
{
    $start = new DateTimeImmutable('-' . 20 * $count . ' seconds');

    foreach (array_chunk(range(1, $count), 1000) as $chunk) {
        Capsule::table('aa_hits')->insert(array_map(static fn (int $i) => [
            'ts' => $start->modify('+' . 20 * $i . ' seconds')->format('Y-m-d H:i:s'), 'path' => '/p' . $i, 'visitor' => random_bytes(8),
        ], $chunk));
    }
}

it('converts a table with rows while they change, and loses nothing', function () {
    aanalyticsManyHits(12000);
    $calls = 0;

    $result = Partitions::ensure('aa_hits', date('Y-m-d'), true, function (int $percent) use (&$calls): void {
        // After the first batch: an engagement on a copied row, a bot check and a new hit.
        if ($calls++ === 0) {
            Capsule::table('aa_hits')->where('id', 4999)->update(['engaged_ms' => 7000, 'scroll_pct' => 80]);
            Capsule::table('aa_hits')->where('id', 12000)->update(['bot_check' => 'ok']);
            Capsule::table('aa_hits')->insert(['ts' => date('Y-m-d H:i:s'), 'path' => '/late']);
        }
    });
    $next = Capsule::table('aa_hits')->insertGetId(['ts' => date('Y-m-d H:i:s'), 'path' => '/after']);

    expect($result)->toBe('created')
        ->and($calls)->toBeGreaterThan(1)
        ->and(Partitions::names('aa_hits'))->toContain('pmax')
        ->and(Capsule::table('aa_hits')->count())->toBe(12002)
        ->and((int) Capsule::table('aa_hits')->where('path', '/p4999')->value('engaged_ms'))->toBe(7000)
        ->and((int) Capsule::table('aa_hits')->where('path', '/p4999')->value('scroll_pct'))->toBe(80)
        ->and(Capsule::table('aa_hits')->where('path', '/p12000')->value('bot_check'))->toBe('ok')
        ->and(Capsule::table('aa_hits')->where('path', '/late')->count())->toBe(1)
        ->and($next)->toBeGreaterThan(12001 + 1000)
        ->and(Converter::pending('aa_hits'))->toBeFalse()
        ->and(Partitions::ensure('aa_hits', date('Y-m-d'), true))->toBe('current');
});

it('finishes a pass that died after the swap and drops a copy that died before it', function () {
    aanalyticsManyHits(50);
    Capsule::statement('CREATE TABLE evo_aa_events_new LIKE evo_aa_events');
    // As RENAME leaves it: the live table is partitioned and misses the last rows and changes.
    Capsule::statement('CREATE TABLE evo_aa_hits_old LIKE evo_aa_hits');
    Capsule::statement('INSERT INTO evo_aa_hits_old SELECT * FROM evo_aa_hits');
    Capsule::table('aa_hits_old')->where('id', 10)->update(['engaged_ms' => 900]);
    Capsule::table('aa_hits')->where('id', '>', 45)->delete();
    Capsule::statement(Partitions::createSql('evo_aa_hits', date('Y-m-d'), date('Y-m-d')));

    expect(Converter::pending('aa_hits'))->toBeTrue()->and(Converter::pending('aa_events'))->toBeTrue();

    Partitions::ensure('aa_hits', date('Y-m-d'));
    Partitions::ensure('aa_events', date('Y-m-d'));

    expect(Capsule::table('aa_hits')->count())->toBe(50)
        ->and((int) Capsule::table('aa_hits')->where('id', 10)->value('engaged_ms'))->toBe(900)
        ->and(Converter::pending('aa_hits'))->toBeFalse()
        ->and(Converter::pending('aa_events'))->toBeFalse();
});

it('keeps the table and drops the copy when a conversion fails', function () {
    aanalyticsManyHits(20);

    expect(fn () => Partitions::ensure('aa_hits', date('Y-m-d'), true, static fn () => throw new RuntimeException('stop')))->toThrow(RuntimeException::class, 'stop');

    expect(Capsule::table('aa_hits')->count())->toBe(20)
        ->and(Partitions::names('aa_hits'))->toBe([])
        ->and(Converter::pending('aa_hits'))->toBeFalse();
});

it('converts every raw table as the queue job and skips rows on the scheduled run', function () {
    aanalyticsManyHits(20);

    expect(Partitions::ensure('aa_hits', date('Y-m-d')))->toBe('skipped');

    $steps = [];
    $result = (new PartitionJob())->handle([], function (string $step, int $progress) use (&$steps): void {
        $steps[] = $progress;
    });

    expect($result['result'])->toBe(array_fill_keys(Partitions::TABLES, 'created'))
        ->and(max($steps))->toBeLessThan(100)
        ->and($steps[0])->toBe(0);
});

<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\Queue\Jobs;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Retention\Partitions;
use Elcreator\aAnalytics\Retention\PruneJob;
use Elcreator\aAnalytics\Retention\Pruner;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Database\Capsule\Manager as Capsule;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function aanalyticsRawRow(string $table, string $ts, array $row = []): void
{
    $defaults = [
        'aa_hits' => ['site_key' => 'default', 'source' => 'beacon', 'doc_id' => 1, 'path' => '/'],
        'aa_events' => ['site_key' => 'default', 'name' => 'signup'],
        'aa_vitals' => ['site_key' => 'default', 'metric' => 'LCP', 'value' => 1200],
        'aa_signals' => ['site_key' => 'default', 'ip' => inet_pton('203.0.113.7'), 'kind' => 'probe'],
        'aa_actor_evidence' => ['actor_key' => 'cb007107', 'detector' => 'probe'],
    ];

    Capsule::table($table)->insert(['ts' => $ts] + $row + ($defaults[$table] ?? []));
}

/** Rows around every cutoff: raw 60 days (2026-10-11), security 14 days (2026-11-26), claims 2 days (2026-12-08). */
function aanalyticsAgedRows(): void
{
    foreach (['aa_hits', 'aa_events', 'aa_vitals'] as $table) {
        aanalyticsRawRow($table, '2026-10-10 23:59:59');
        aanalyticsRawRow($table, '2026-10-11 00:00:00');
        aanalyticsRawRow($table, '2026-12-09 10:00:00');
    }

    foreach (['aa_signals', 'aa_actor_evidence'] as $table) {
        aanalyticsRawRow($table, '2026-11-25 23:00:00');
        aanalyticsRawRow($table, '2026-11-26 01:00:00');
    }

    Capsule::table('aa_beacons')->insert([['beacon' => 'old', 'ts' => '2026-12-07 23:00:00'], ['beacon' => 'new', 'ts' => '2026-12-08 00:00:00']]);
}

it('prunes each table by its own retention at a whole-day boundary', function () {
    aanalyticsAgedRows();
    (new Runner())->run();

    $result = (new Pruner())->run();

    expect(Capsule::table('aa_hits')->pluck('ts')->all())->toBe(['2026-10-11 00:00:00', '2026-12-09 10:00:00'])
        ->and(Capsule::table('aa_events')->count())->toBe(2)
        ->and(Capsule::table('aa_vitals')->count())->toBe(2)
        ->and(Capsule::table('aa_signals')->pluck('ts')->all())->toBe(['2026-11-26 01:00:00'])
        ->and(Capsule::table('aa_actor_evidence')->count())->toBe(1)
        ->and(Capsule::table('aa_beacons')->pluck('beacon')->all())->toBe(['new'])
        ->and($result['aa_hits'])->toBe(['cutoff' => '2026-10-11', 'rows' => 1, 'partitions' => 0])
        ->and($result['aa_signals']['cutoff'])->toBe('2026-11-26');
});

it('honours configured retention days', function () {
    $this->app['config']->set(Config::KEY . '.retention', ['raw_days' => 1, 'security_days' => 30]);
    aanalyticsAgedRows();
    (new Runner())->run();

    (new Pruner())->run();

    expect(Capsule::table('aa_hits')->pluck('ts')->all())->toBe(['2026-12-09 10:00:00'])
        ->and(Capsule::table('aa_signals')->count())->toBe(2);
});

it('never prunes hits, events and vitals that no rollup pass has seen, and keeps the rollups', function () {
    aanalyticsAgedRows();

    $before = (new Pruner())->run();

    expect($before['aa_hits']['cutoff'])->toBeNull()
        ->and(Capsule::table('aa_hits')->count())->toBe(3)
        ->and(Capsule::table('aa_events')->count())->toBe(3)
        ->and(Capsule::table('aa_vitals')->count())->toBe(3);

    // The last pass ran days ago: nothing from that day on goes.
    Carbon::setTestNow(Carbon::parse('2026-10-10 08:00:00'));
    (new Runner())->run();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    (new Pruner())->run();

    expect(Capsule::table('aa_hits')->count())->toBe(3)
        ->and(Capsule::table('aa_vitals')->count())->toBe(3);

    (new Runner())->run();
    $views = (new Query('default'))->totals('2026-10-11', '2026-12-10')['views'];
    (new Pruner())->run();
    Carbon::setTestNow(Carbon::parse('2027-03-01 12:00:00'));
    (new Runner())->run();
    (new Pruner())->run();

    expect(Capsule::table('aa_hits')->count())->toBe(0)
        ->and((new Query('default'))->totals('2026-10-11', '2026-12-10')['views'])->toBe($views)->toBe(2);
});

it('deletes in batches until nothing older is left', function () {
    $rows = [];

    for ($i = 0; $i < Pruner::BATCH + 7; $i++) {
        $rows[] = ['beacon' => 'b' . $i, 'ts' => '2026-01-01 00:00:00'];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        Capsule::table('aa_beacons')->insert($chunk);
    }

    Capsule::table('aa_beacons')->insert(['beacon' => 'keep', 'ts' => '2026-12-10 00:00:00']);

    expect((new Pruner())->deleteBefore('aa_beacons', 'beacon', '2026-12-01 00:00:00'))->toBe(Pruner::BATCH + 7)
        ->and(Capsule::table('aa_beacons')->pluck('beacon')->all())->toBe(['keep']);
});

it('runs from the console and the queue, rolling up first', function () {
    aanalyticsAgedRows();
    Jobs::register(PruneJob::NAME, PruneJob::class);

    [$code, $output] = aanalyticsRunCommand('aa:prune');
    $job = Jobs::run('prune');

    expect($code)->toBe(0)
        ->and($output)->toContain('aa_hits: rows before 2026-10-11 removed (1 row(s), 0 partition(s))')
        ->and(Capsule::table('aa_totals_daily')->where('day', '2026-12-09')->value('views'))->toBe(1)
        ->and($job['result']['aa_hits']['rows'])->toBe(0);

    [$skip, $skipped] = aanalyticsRunCommand('aa:prune', ['--no-rollup' => true]);
    expect($skip)->toBe(0)->and($skipped)->toContain('aa_signals');
});

it('has no partitions on SQLite: aa:partitions explains, pruning deletes', function () {
    aanalyticsAgedRows();

    [$code, $output] = aanalyticsRunCommand('aa:partitions');

    expect(Partitions::supported())->toBeFalse()
        ->and(Partitions::names('aa_hits'))->toBe([])
        ->and(Partitions::ensure('aa_hits', '2026-12-10', true))->toBe('unsupported')
        ->and(Partitions::dropBefore('aa_hits', '2026-12-01'))->toBe(0)
        ->and($code)->toBe(0)
        ->and($output)->toContain('MySQL or MariaDB');
});

it('builds the MySQL partition DDL: daily ranges, a pmax tail, and drops that keep the newest', function () {
    expect(Partitions::createSql('evo_aa_hits', '2026-12-09', '2026-12-11'))->toBe(
        "ALTER TABLE `evo_aa_hits` PARTITION BY RANGE (TO_DAYS(`ts`)) ("
        . "PARTITION p20261209 VALUES LESS THAN (TO_DAYS('2026-12-10')), "
        . "PARTITION p20261210 VALUES LESS THAN (TO_DAYS('2026-12-11')), "
        . "PARTITION p20261211 VALUES LESS THAN (TO_DAYS('2026-12-12')), "
        . 'PARTITION pmax VALUES LESS THAN MAXVALUE)'
    )
        ->and(Partitions::extendSql('evo_aa_hits', ['p20261209', 'p20261210', 'pmax'], '2026-12-12'))->toBe(
            'ALTER TABLE `evo_aa_hits` REORGANIZE PARTITION pmax INTO ('
            . "PARTITION p20261211 VALUES LESS THAN (TO_DAYS('2026-12-12')), "
            . "PARTITION p20261212 VALUES LESS THAN (TO_DAYS('2026-12-13')), "
            . 'PARTITION pmax VALUES LESS THAN MAXVALUE)'
        )
        ->and(Partitions::extendSql('evo_aa_hits', ['p20261212', 'pmax'], '2026-12-12'))->toBeNull()
        ->and(Partitions::droppable(['p20261201', 'p20261202', 'p20261203', 'pmax'], '2026-12-03'))->toBe(['p20261201', 'p20261202'])
        ->and(Partitions::droppable(['p20261201', 'p20261202', 'pmax'], '2026-12-10'))->toBe(['p20261201'])
        ->and(Partitions::dropSql('evo_aa_hits', ['p20261201', 'p20261202']))->toBe('ALTER TABLE `evo_aa_hits` DROP PARTITION p20261201, p20261202')
        ->and(Partitions::dayOf('pmax'))->toBeNull()
        ->and(Partitions::dayOf('p20261231'))->toBe('2026-12-31');
});

it('erases a visitor in cookie mode and recomputes the days it touched', function () {
    $this->app['config']->set(Config::KEY . '.privacy.cookies', true);
    $gone = "\x01\x23\x45\x67\x89\xab\xcd\xef";
    $kept = "\x11\x11\x11\x11\x11\x11\x11\x11";
    aanalyticsRawRow('aa_hits', '2026-12-09 10:00:00', ['visitor' => $gone, 'session' => 'sG000001']);
    aanalyticsRawRow('aa_hits', '2026-12-09 10:01:00', ['visitor' => $gone, 'session' => 'sG000001']);
    aanalyticsRawRow('aa_hits', '2026-12-09 11:00:00', ['visitor' => $kept, 'session' => 'sK000001']);
    aanalyticsRawRow('aa_events', '2026-12-09 10:02:00', ['visitor' => $gone]);
    Capsule::table('aa_sessions_live')->insert(['session' => 'sG000001', 'visitor' => $gone, 'started_at' => '2026-12-09 10:00:00', 'last_seen' => '2026-12-09 10:01:00']);
    Capsule::table('aa_identities')->insert(['visitor_cookie' => '0123456789abcdef', 'user_id' => 7, 'linked_at' => '2026-12-09 10:00:00']);
    (new Runner())->run();

    [$code, $output] = aanalyticsRunCommand('aa:erase', ['--visitor' => '0123456789ABCDEF']);

    expect($code)->toBe(0)
        ->and($output)->toContain('Erased 2 hit(s), 1 event(s), 1 session(s), 1 identity link(s); 1 rollup day(s) recomputed.')
        ->and(Capsule::table('aa_hits')->count())->toBe(1)
        ->and(Capsule::table('aa_events')->count())->toBe(0)
        ->and(Capsule::table('aa_identities')->count())->toBe(0)
        ->and((new Query('default'))->totals('2026-12-09', '2026-12-09'))->toMatchArray(['views' => 1, 'visitors' => 1, 'sessions' => 1])
        ->and(Capsule::table('aa_events_daily')->count())->toBe(0);
});

it('refuses to erase in cookieless mode or without a valid id', function () {
    [$off, $why] = aanalyticsRunCommand('aa:erase', ['--visitor' => '0123456789abcdef']);

    $this->app['config']->set(Config::KEY . '.privacy.cookies', true);
    [$bad, $invalid] = aanalyticsRunCommand('aa:erase', ['--visitor' => 'someone@example.com']);

    expect($off)->toBe(1)->and($why)->toContain('cannot be traced back')
        ->and($bad)->toBe(1)->and($invalid)->toContain('16 hexadecimal');
});

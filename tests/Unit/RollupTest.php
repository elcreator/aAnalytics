<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\Queue\Jobs;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\RollupJob;
use Elcreator\aAnalytics\Rollup\Runner;
use Illuminate\Database\Capsule\Manager as Capsule;

const AA_NOW = '2026-12-10 12:00:00';

beforeEach(function () {
    aanalyticsBoot();
    Carbon::setTestNow(Carbon::parse(AA_NOW));
    AanalyticsTestCore::$config['error_page'] = 99;
});

afterEach(function () {
    Carbon::setTestNow();
});

/** One raw pageview row with neutral defaults. */
function aanalyticsHit(array $row): int
{
    return (int) Capsule::table('aa_hits')->insertGetId($row + [
        'site_key' => 'default', 'source' => 'beacon', 'doc_id' => 1, 'path' => '/', 'status' => 200,
        'channel' => 'direct', 'device' => 'desktop', 'browser' => 'Chrome', 'os' => 'Windows', 'screen_class' => 'lg',
        'country' => 'DE', 'lang' => 'de',
    ]);
}

/**
 * Three days of traffic with every row the rollups must skip. Hand-counted expectations are in
 * the tests below; visitor hashes differ per day as they do in production.
 *
 * @return array<string, int> ids of rows tests change later
 */
function aanalyticsFixture(): array
{
    $a = "\x0a\x0a\x0a\x0a\x0a\x0a\x0a\x0a";
    $b = "\x0b\x0b\x0b\x0b\x0b\x0b\x0b\x0b";
    $c = "\x0c\x0c\x0c\x0c\x0c\x0c\x0c\x0c";
    $d = "\x0d\x0d\x0d\x0d\x0d\x0d\x0d\x0d";

    // 2026-12-07: one bounce, the last second of the day.
    aanalyticsHit(['ts' => '2026-12-07 23:59:59', 'doc_id' => 3, 'path' => '/blog', 'visitor' => $c, 'session' => "sC000001", 'engaged_ms' => 100]);

    // 2026-12-08: A reads two pages from search, B bounces, one DNT/GPC hit without a hash.
    aanalyticsHit(['ts' => '2026-12-08 10:00:00', 'visitor' => $a, 'session' => "sA000001", 'channel' => 'organic', 'ref_host' => 'google.com', 'engaged_ms' => 1000]);
    aanalyticsHit(['ts' => '2026-12-08 10:05:00', 'doc_id' => 2, 'path' => '/about', 'visitor' => $a, 'session' => "sA000001", 'channel' => 'internal', 'ref_host' => 'example.com', 'engaged_ms' => 2000]);
    aanalyticsHit(['ts' => '2026-12-08 11:00:00', 'visitor' => $b, 'session' => "sB000001", 'device' => 'mobile', 'browser' => 'Safari', 'os' => 'iOS', 'screen_class' => 'sm', 'country' => 'US', 'lang' => 'en', 'engaged_ms' => 500]);
    aanalyticsHit(['ts' => '2026-12-08 12:00:00', 'doc_id' => 2, 'path' => '/about', 'country' => 'FR', 'lang' => 'fr']);

    // Rows that are not human pageviews.
    aanalyticsHit(['ts' => '2026-12-08 12:01:00', 'source' => 'server', 'visitor' => $a]);
    aanalyticsHit(['ts' => '2026-12-08 12:02:00', 'source' => 'security', 'visitor' => $a]);
    aanalyticsHit(['ts' => '2026-12-08 12:03:00', 'is_bot' => true, 'bot_kind' => 'headless', 'visitor' => $b]);
    aanalyticsHit(['ts' => '2026-12-08 12:04:00', 'doc_id' => 99, 'path' => '/404', 'visitor' => $b, 'session' => "sB000001"]);
    aanalyticsHit(['ts' => '2026-12-08 12:05:00', 'site_key' => 'shop', 'doc_id' => 5, 'path' => '/cart', 'visitor' => $a, 'session' => "sS000001"]);

    // 2026-12-09: D lands from Facebook and reloads the page.
    $d1 = aanalyticsHit(['ts' => '2026-12-09 09:00:00', 'visitor' => $d, 'session' => "sD000001", 'channel' => 'social', 'ref_host' => 'facebook.com', 'engaged_ms' => 300]);
    aanalyticsHit(['ts' => '2026-12-09 09:01:00', 'visitor' => $d, 'session' => "sD000001", 'engaged_ms' => 700]);

    Capsule::table('aa_events')->insert([
        ['ts' => '2026-12-08 10:06:00', 'site_key' => 'default', 'visitor' => $a, 'doc_id' => 2, 'name' => 'signup', 'value' => 10],
        ['ts' => '2026-12-08 11:01:00', 'site_key' => 'default', 'visitor' => $b, 'doc_id' => 2, 'name' => 'signup', 'value' => 5.5],
        ['ts' => '2026-12-08 11:02:00', 'site_key' => 'default', 'visitor' => $b, 'doc_id' => 2, 'name' => 'signup', 'value' => null],
        ['ts' => '2026-12-08 12:00:00', 'site_key' => 'default', 'visitor' => null, 'doc_id' => 1, 'name' => 'download', 'value' => null],
    ]);

    return ['d1' => $d1];
}

/** @return array<string, list<array<string, mixed>>> every rollup table's rows, comparable */
function aanalyticsRollupSnapshot(): array
{
    $snapshot = [];

    foreach (Day::TABLES as $name) {
        $snapshot[$name] = Capsule::table(Day::table($name))->orderBy('day')->orderBy('site_key')->orderBy('dim_hash')->get()
            ->map(static function ($row) {
                $row = (array) $row;
                unset($row['id']);

                return $row;
            })->all();
    }

    return $snapshot;
}

it('rolls the fixture up into totals that match the raw rows, day by day', function () {
    aanalyticsFixture();

    (new Runner())->run();
    $query = new Query('default');

    expect($query->series('2026-12-01', '2026-12-10'))->toBe([
        ['day' => '2026-12-07', 'views' => 1, 'visitors' => 1, 'sessions' => 1],
        ['day' => '2026-12-08', 'views' => 4, 'visitors' => 2, 'sessions' => 2],
        ['day' => '2026-12-09', 'views' => 2, 'visitors' => 1, 'sessions' => 1],
    ])
        ->and($query->totals('2026-12-08', '2026-12-08'))->toBe(['views' => 4, 'visitors' => 2, 'sessions' => 2, 'bounces' => 1, 'engaged_ms' => 3500])
        ->and($query->totals('2026-12-07', '2026-12-09'))->toBe(['views' => 7, 'visitors' => 4, 'sessions' => 4, 'bounces' => 2, 'engaged_ms' => 4600])
        ->and($query->totals('2027-01-01', '2027-01-31'))->toBe(['views' => 0, 'visitors' => 0, 'sessions' => 0, 'bounces' => 0, 'engaged_ms' => 0])
        ->and((new Query('shop'))->totals('2026-12-08', '2026-12-08'))->toMatchArray(['views' => 1, 'visitors' => 1, 'sessions' => 1]);
});

it('reports pages, sources, devices, countries and events from the rollups', function () {
    aanalyticsFixture();

    (new Runner())->run();
    $query = new Query('default');

    expect($query->pages('2026-12-08', '2026-12-08'))->toBe([
        ['doc_id' => 1, 'path' => '/', 'views' => 2, 'visitors' => 2, 'entries' => 2, 'bounces' => 1, 'engaged_ms' => 1500],
        ['doc_id' => 2, 'path' => '/about', 'views' => 2, 'visitors' => 1, 'entries' => 0, 'bounces' => 0, 'engaged_ms' => 2000],
    ])
        ->and($query->pages('2026-12-07', '2026-12-09', 1))->toBe([
            ['doc_id' => 1, 'path' => '/', 'views' => 4, 'visitors' => 3, 'entries' => 3, 'bounces' => 1, 'engaged_ms' => 2500],
        ])
        // A session belongs to the source of its first pageview: A's internal second page stays "search".
        ->and($query->sources('2026-12-08', '2026-12-08'))->toBe([
            ['channel' => 'direct', 'ref_host' => '', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'views' => 2, 'visitors' => 1, 'sessions' => 1],
            ['channel' => 'organic', 'ref_host' => 'google.com', 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'views' => 2, 'visitors' => 1, 'sessions' => 1],
        ])
        ->and($query->devices('2026-12-08', '2026-12-08', ['device']))->toBe([
            ['device' => 'desktop', 'views' => 3, 'visitors' => 1],
            ['device' => 'mobile', 'views' => 1, 'visitors' => 1],
        ])
        ->and($query->countries('2026-12-08', '2026-12-08'))->toBe([
            ['country' => 'DE', 'views' => 2, 'visitors' => 1],
            ['country' => 'FR', 'views' => 1, 'visitors' => 0],
            ['country' => 'US', 'views' => 1, 'visitors' => 1],
        ])
        ->and($query->events('2026-12-08', '2026-12-08'))->toBe([
            ['name' => 'signup', 'doc_id' => 2, 'count' => 3, 'visitors' => 2, 'value_sum' => 15.5],
            ['name' => 'download', 'doc_id' => 1, 'count' => 1, 'visitors' => 0, 'value_sum' => 0.0],
        ]);
});

it('is idempotent: a second pass changes no rollup row', function () {
    aanalyticsFixture();
    $runner = new Runner();

    $runner->run();
    $first = aanalyticsRollupSnapshot();
    $runner->run();
    $runner->run(Carbon::parse('2026-12-10 12:05:00'));

    expect(aanalyticsRollupSnapshot())->toBe($first)
        ->and(Capsule::table('aa_rollup_state')->pluck('last_id', 'name')->map(fn ($id) => (int) $id)->all())
        ->toEqual(['hits' => (int) Capsule::table('aa_hits')->max('id'), 'events' => (int) Capsule::table('aa_events')->max('id'), 'vitals' => 0]);
});

it('folds new rows in incrementally and picks up engagement on rows already rolled up', function () {
    $ids = aanalyticsFixture();
    $runner = new Runner();
    $runner->run();

    // An engagement beacon raises an old hit without a new id; a new pageview arrives on the same day.
    Capsule::table('aa_hits')->where('id', $ids['d1'])->update(['engaged_ms' => 5300]);
    aanalyticsHit(['ts' => '2026-12-09 18:00:00', 'doc_id' => 2, 'path' => '/about', 'visitor' => "\x0e\x0e\x0e\x0e\x0e\x0e\x0e\x0e", 'session' => 'sE000001']);
    $result = $runner->run();

    expect((new Query('default'))->totals('2026-12-09', '2026-12-09'))->toBe(['views' => 3, 'visitors' => 2, 'sessions' => 2, 'bounces' => 1, 'engaged_ms' => 6000])
        // Only 2026-12-09 had rows in the dirty range (yesterday through today).
        ->and($result['days'])->toBe(1)
        ->and((new Query('default'))->totals('2026-12-08', '2026-12-08')['views'])->toBe(4);
});

it('recomputes a day again when a late row arrives for it', function () {
    aanalyticsFixture();
    $runner = new Runner();
    $runner->run();

    aanalyticsHit(['ts' => '2026-12-07 08:00:00', 'doc_id' => 3, 'path' => '/blog']);
    $runner->run();

    expect((new Query('default'))->totals('2026-12-07', '2026-12-07')['views'])->toBe(2);
});

it('never recomputes days older than the raw retention', function () {
    AanalyticsTestCore::$config = ['error_page' => 99];
    aanalyticsHit(['ts' => '2026-12-09 10:00:00']);
    $runner = new Runner();
    $runner->run();

    // A rollup row for a day whose raw rows were pruned long ago stays as it is.
    Capsule::table('aa_totals_daily')->insert(['day' => '2026-01-05', 'site_key' => 'default', 'dim_hash' => Day::dimHash([]), 'views' => 42]);
    aanalyticsHit(['ts' => '2026-01-05 10:00:00']);
    $runner->run();

    expect(Capsule::table('aa_totals_daily')->where('day', '2026-01-05')->value('views'))->toBe(42)
        ->and(Runner::floor())->toBe('2026-10-11');
});

it('serves the last 30 minutes from raw hits, matching what the next rollup reports', function () {
    $v = "\x0f\x0f\x0f\x0f\x0f\x0f\x0f\x0f";
    aanalyticsHit(['ts' => '2026-12-10 11:00:00', 'visitor' => $v, 'session' => 'sF000001']);
    aanalyticsHit(['ts' => '2026-12-10 11:40:00', 'visitor' => $v, 'session' => 'sF000002']);
    aanalyticsHit(['ts' => '2026-12-10 11:50:00', 'doc_id' => 2, 'path' => '/about', 'visitor' => $v, 'session' => 'sF000002']);
    aanalyticsHit(['ts' => '2026-12-10 11:55:00', 'doc_id' => 2, 'path' => '/about']);
    aanalyticsHit(['ts' => '2026-12-10 11:56:00', 'source' => 'server']);
    $query = new Query('default');

    $live = $query->live(30);

    expect($live)->toBe([
        'views' => 3,
        'visitors' => 1,
        'pages' => [['doc_id' => 2, 'path' => '/about', 'views' => 2], ['doc_id' => 1, 'path' => '/', 'views' => 1]],
    ])
        ->and($query->live(120)['views'])->toBe(4);

    (new Runner())->run();

    expect($query->totals('2026-12-10', '2026-12-10'))->toMatchArray(['views' => 4, 'visitors' => 1, 'sessions' => 2]);
});

it('runs from the console and the queue', function () {
    aanalyticsFixture();
    Jobs::register(RollupJob::NAME, RollupJob::class);

    [$code, $output] = aanalyticsRunCommand('aa:rollup');
    $job = Jobs::run('rollup');

    expect($code)->toBe(0)
        ->and($output)->toContain('recomputed')
        ->and($job['result']['rows'])->toBeGreaterThan(0)
        ->and((new Query('default'))->totals('2026-12-08', '2026-12-08')['views'])->toBe(4);
});

it('keeps start page views when error_page is the start page, as on a stock install', function () {
    AanalyticsTestCore::$config = ['error_page' => 1, 'site_start' => 1];
    aanalyticsHit(['ts' => '2026-12-10 10:00:00']);
    aanalyticsHit(['ts' => '2026-12-10 10:01:00', 'doc_id' => 2, 'path' => '/about']);

    (new Runner())->run();
    $withStart = (new Query('default'))->totals('2026-12-10', '2026-12-10')['views'];

    AanalyticsTestCore::$config = ['error_page' => 2, 'site_start' => 1];
    (new Runner())->run();

    expect($withStart)->toBe(2)
        ->and((new Query('default'))->totals('2026-12-10', '2026-12-10')['views'])->toBe(1);
});

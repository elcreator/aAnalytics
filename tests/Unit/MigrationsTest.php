<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;

const AANALYTICS_TABLES = [
    'aa_hits', 'aa_events', 'aa_vitals', 'aa_signals',
    'aa_actors', 'aa_actor_evidence', 'aa_annotations', 'aa_salts', 'aa_sessions_live', 'aa_identities', 'aa_rollup_state', 'aa_beacons', 'aa_goals', 'aa_bot_checks',
    'aa_totals_daily', 'aa_pages_daily', 'aa_sources_daily', 'aa_devices_daily', 'aa_geo_daily', 'aa_events_daily',
    'aa_goals_daily', 'aa_vitals_daily', 'aa_bots_daily', 'aa_bot_pages_daily', 'aa_security_daily',
];

it('boots the provider and builds every table of the data model on SQLite', function () {
    $app = aanalyticsBoot();
    $provider = new aAnalyticsServiceProvider($app);
    $provider->register();
    $provider->boot();

    foreach (AANALYTICS_TABLES as $table) {
        expect(Capsule::schema()->hasTable($table))->toBeTrue($table);
    }
});

it('has the key columns the data model names', function () {
    aanalyticsBoot();

    expect(Capsule::schema()->hasColumns('aa_hits', [
        'id', 'ts', 'site_key', 'source', 'doc_id', 'path', 'query_redacted', 'status', 'visitor', 'session',
        'ref_host', 'ref_path', 'channel', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
        'device', 'browser', 'os', 'country', 'lang', 'screen_class', 'is_bot', 'bot_kind', 'bot_name', 'bot_check', 'engaged_ms', 'scroll_pct', 'beacon',
    ]))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_events', ['ts', 'site_key', 'visitor', 'session', 'doc_id', 'name', 'props', 'value']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_vitals', ['ts', 'site_key', 'doc_id', 'path', 'metric', 'value', 'rating', 'device', 'attribution']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_signals', ['ts', 'site_key', 'ip', 'subnet', 'kind', 'severity', 'method', 'path', 'ua_hash', 'detail', 'origin']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_actors', ['key', 'kind', 'first_seen', 'last_seen', 'score', 'score_at', 'counters', 'status', 'status_until', 'verified_bot', 'edge_ref', 'note']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_actor_evidence', ['actor_key', 'ts', 'detector', 'delta', 'evidence']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_annotations', ['ts', 'site_key', 'kind', 'text', 'meta']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_salts', ['day', 'salt']))->toBeTrue()
        ->and(Capsule::schema()->hasColumns('aa_identities', ['visitor_cookie', 'user_id', 'linked_at']))->toBeTrue();
});

it('stores and finds binary hashes and packed IPs byte for byte', function () {
    aanalyticsBoot();

    $visitor = "\x00\xff\x10\x00\x7f\x80\x00\x01";
    $ip = inet_pton('2001:db8::ff00:42:8329');
    $now = Carbon::now()->format('Y-m-d H:i:s');

    Capsule::table('aa_hits')->insert(['ts' => $now, 'path' => '/a', 'visitor' => $visitor, 'session' => $visitor]);
    Capsule::table('aa_hits')->insert(['ts' => $now, 'path' => '/b', 'visitor' => "\x00\xff\x10\x00\x7f\x80\x00\x02"]);
    Capsule::table('aa_signals')->insert(['ts' => $now, 'ip' => $ip, 'kind' => 'probe']);
    Capsule::table('aa_salts')->insert(['day' => '2026-12-10', 'salt' => random_bytes(32)]);

    $hit = Capsule::table('aa_hits')->where('visitor', $visitor)->first();
    $signal = Capsule::table('aa_signals')->where('ip', $ip)->first();

    expect($hit->path)->toBe('/a')
        ->and($hit->visitor)->toBe($visitor)
        ->and(strlen($hit->visitor))->toBe(8)
        ->and(inet_ntop($signal->ip))->toBe('2001:db8::ff00:42:8329')
        ->and(Capsule::table('aa_hits')->where('visitor', $visitor)->count())->toBe(1)
        ->and(strlen(Capsule::table('aa_salts')->value('salt')))->toBe(32);
});

it('defaults site_key to default and keeps no raw IP column outside aa_signals', function () {
    aanalyticsBoot();

    Capsule::table('aa_hits')->insert(['ts' => '2026-12-10 10:00:00']);

    expect(Capsule::table('aa_hits')->value('site_key'))->toBe('default');

    foreach (AANALYTICS_TABLES as $table) {
        if ($table !== 'aa_signals') {
            expect(Capsule::schema()->hasColumn($table, 'ip'))->toBeFalse($table);
        }
    }
});

it('keeps one rollup row per day, site and dimension hash', function () {
    aanalyticsBoot();

    $row = ['day' => '2026-12-10', 'site_key' => 'default', 'dim_hash' => "\x01\x02\x03\x04\x05\x06\x07\x08", 'doc_id' => 1, 'path' => '/'];
    Capsule::table('aa_pages_daily')->insert($row + ['views' => 1]);

    expect(fn () => Capsule::table('aa_pages_daily')->insert($row + ['views' => 2]))->toThrow(QueryException::class);

    Capsule::table('aa_pages_daily')->insert(['site_key' => 'shop'] + $row);

    expect(Capsule::table('aa_pages_daily')->count())->toBe(2);
});

it('names every index within the MySQL limit, with room for a table prefix', function () {
    aanalyticsBoot();

    foreach (AANALYTICS_TABLES as $table) {
        foreach (Capsule::schema()->getIndexes($table) as $index) {
            // 64 characters is the MySQL limit; 16 leaves room for an Evo prefix such as `evo_`.
            expect(strlen($index['name']))->toBeLessThanOrEqual(64 - 16, $table . ': ' . $index['name']);
        }
    }
});

it('rolls back completely and migrates again', function () {
    aanalyticsBoot();

    aanalyticsMigrate('down');

    foreach (AANALYTICS_TABLES as $table) {
        expect(Capsule::schema()->hasTable($table))->toBeFalse($table);
    }

    aanalyticsMigrate();
    aanalyticsMigrate();

    expect(Capsule::schema()->hasTable('aa_hits'))->toBeTrue();
});

it('skips permissions where the core ACL tables are absent', function () {
    aanalyticsBoot();

    expect(Capsule::schema()->hasTable('permissions'))->toBeFalse();
});

it('registers its permissions and grants them to the Administrator role, idempotently', function () {
    aanalyticsBoot(false);
    aanalyticsCreateAclTables();

    aanalyticsMigrate();
    aanalyticsMigrate();

    $keys = ['aanalytics', 'aanalytics_security', 'aanalytics_manage'];
    $group = Capsule::table('permissions_groups')->where('name', Permissions::GROUP)->first();

    expect(Capsule::table('permissions')->whereIn('key', $keys)->count())->toBe(3)
        ->and(Capsule::table('permissions')->where('group_id', $group->id)->count())->toBe(3)
        ->and(Capsule::table('role_permissions')->where('role_id', 1)->whereIn('permission', $keys)->count())->toBe(3)
        ->and(Capsule::table('permissions_groups')->count())->toBe(1);

    aanalyticsMigrate('down');

    expect(Capsule::table('permissions')->count())->toBe(0)
        ->and(Capsule::table('role_permissions')->count())->toBe(0)
        ->and(Capsule::table('permissions_groups')->count())->toBe(0);
});

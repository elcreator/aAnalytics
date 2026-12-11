<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Capture\ServerCapture;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Collect\Enricher;
use Elcreator\aAnalytics\Contract\DailyReports;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->events = new Dispatcher($this->app);
    $this->app->instance('events', $this->events);
    Carbon::setTestNow(Carbon::parse('2026-03-10 14:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function aanalyticsContractProvider(object $app): aAnalyticsServiceProvider
{
    $provider = new aAnalyticsServiceProvider($app);
    $provider->register();
    $provider->boot();

    return $provider;
}

function aanalyticsContractRequest(array $server = []): Request
{
    $request = Request::create('http://example.com/shop/', 'GET', [], [], [], $server + [
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/133.0',
    ]);
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    return $request;
}

/** A fake aCloudflare edge binding of the given contract version. */
function aanalyticsContractEdge(int $version, bool $cached = true, ?string $country = 'pl'): object
{
    return new class ($version, $cached, $country) {
        public function __construct(private int $version, private bool $cached, private ?string $country)
        {
        }

        public function contractVersion(): int
        {
            return $this->version;
        }

        public function htmlEdgeCached(?string $host = null): bool
        {
            return $this->cached;
        }

        public function visitorCountry(): ?string
        {
            return $this->country;
        }
    };
}

function aanalyticsContractDaily(string $table, array $row): void
{
    $dims = array_map(static fn (string $c) => $row[$c] ?? '', Day::DIMENSIONS[$table]);
    Capsule::table(Day::table($table))->insert($row + ['site_key' => 'default', 'dim_hash' => Day::dimHash($dims)]);
}

function aanalyticsContractHit(array $row): void
{
    Capsule::table('aa_hits')->insert($row + ['ts' => '2026-03-09 10:00:00', 'site_key' => 'default', 'source' => 'server', 'status' => 404, 'path' => '/old/']);
}

// --- the binding ---

it('binds aanalytics.signals at contract version 1 with the contract signatures', function () {
    aanalyticsContractProvider($this->app);

    $signals = $this->app->make(Signals::BINDING);
    $signature = static function (string $method): string {
        $m = new ReflectionMethod(Signals::class, $method);

        return implode(', ', array_map(static fn (ReflectionParameter $p) => $p->getType() . ' $' . $p->getName() . ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : ''), $m->getParameters())) . ': ' . $m->getReturnType();
    };

    expect($signals)->toBeInstanceOf(Signals::class)
        ->and($signals->contractVersion())->toBe(1)
        ->and($this->app->make(Signals::BINDING))->toBe($signals)
        ->and($signature('record'))->toBe('string $kind, array $context: void')
        ->and($signature('humanPageviews'))->toBe('DateTimeInterface $from, DateTimeInterface $to, ?string $host: ?int')
        ->and($signature('pageStats'))->toBe('array $docIdsOrUrls, DateTimeInterface $from, DateTimeInterface $to: array')
        ->and($signature('notFoundReport'))->toBe('DateTimeInterface $from, DateTimeInterface $to, int $limit = 100: array')
        ->and($signature('vitalsSummary'))->toBe('?int $docId = NULL: ?array')
        ->and($signature('actorScore'))->toBe('string $ip: ?array');
});

it('binds nothing and listens to nothing when disabled', function () {
    $this->app['config']->set(Config::KEY . '.enable', false);
    aanalyticsContractProvider($this->app);

    expect($this->app->bound(Signals::BINDING))->toBeFalse()
        ->and($this->events->hasListeners(Events::PURGED))->toBeFalse();
});

it('wires its listeners once even when booted twice', function () {
    aanalyticsContractProvider($this->app);
    aanalyticsContractProvider($this->app);

    $this->events->dispatch(Events::PURGED, [['host' => '', 'all' => true, 'reason' => 'deploy']]);

    expect(Capsule::table('aa_annotations')->count())->toBe(1);
});

// --- record() ---

it('buffers a recorded signal and writes it only after the response', function () {
    aanalyticsContractRequest();
    Capsule::connection()->enableQueryLog();

    (new Signals())->record('waf.block', [
        'severity' => 300,
        'method' => 'post',
        'path' => '/login/?token=s3cret',
        'ua' => 'curl/8',
        'detail' => ['rule' => 'x1', 'password' => 'hunter2'],
        'country' => 'DE',
    ]);
    (new Signals())->record('bad kind!', []);

    expect(Capsule::connection()->getQueryLog())->toBe([])
        ->and(Buffer::pending())->toHaveCount(1);

    aanalyticsRunDeferred();
    $row = Capsule::table('aa_signals')->first();

    expect(Capsule::table('aa_signals')->count())->toBe(1)
        ->and(inet_ntop($row->ip))->toBe('203.0.113.9')
        ->and($row->subnet)->toBe('203.0.113.0/24')
        ->and($row->kind)->toBe('waf.block')
        ->and((int) $row->severity)->toBe(255)
        ->and($row->method)->toBe('POST')
        ->and($row->path)->toBe('/login/')
        ->and($row->ua_hash)->toBe(substr(hash('sha256', 'curl/8', true), 0, 8))
        ->and(json_decode($row->detail, true))->toBe(['rule' => 'x1', 'password' => 'REDACTED', 'country' => 'DE'])
        ->and($row->origin)->toBe(Signals::ORIGIN);
});

it('takes the IP from the context and stores no address for an invalid one', function () {
    (new Signals())->record('probe', ['ip' => '2001:db8::1']);
    (new Signals())->record('probe', ['ip' => 'nope']);
    aanalyticsRunDeferred();

    $rows = Capsule::table('aa_signals')->orderBy('id')->get();

    expect(inet_ntop($rows[0]->ip))->toBe('2001:db8::1')
        ->and($rows[0]->subnet)->toBe('2001:db8::/64')
        ->and($rows[1]->ip)->toBeNull()
        ->and($rows[1]->subnet)->toBe('');
});

// --- read methods ---

it('sums human pageviews over whole days, by host or for every site', function () {
    AanalyticsTestCore::$config['site_url'] = 'https://www.example.com/';
    aanalyticsContractDaily('totals', ['day' => '2026-03-01', 'views' => 10]);
    aanalyticsContractDaily('totals', ['day' => '2026-03-02', 'views' => 5]);
    aanalyticsContractDaily('totals', ['day' => '2026-03-03', 'views' => 100]);
    aanalyticsContractDaily('totals', ['day' => '2026-03-02', 'views' => 7, 'site_key' => 'other']);
    $signals = new Signals();
    $from = new DateTimeImmutable('2026-03-01 18:00:00');
    $to = new DateTimeImmutable('2026-03-02 01:00:00');

    expect($signals->humanPageviews($from, $to, null))->toBe(22)
        ->and($signals->humanPageviews($from, $to, 'example.com'))->toBe(15)
        ->and($signals->humanPageviews($from, $to, 'https://WWW.example.com:443/'))->toBe(15)
        ->and($signals->humanPageviews($from, $to, 'elsewhere.test'))->toBeNull();
});

it('reads page stats keyed by the ids and URLs it was given', function () {
    aanalyticsContractDaily('pages', ['day' => '2026-03-01', 'doc_id' => 5, 'path' => '/shoes/', 'views' => 3, 'visitors' => 2, 'entries' => 1]);
    aanalyticsContractDaily('pages', ['day' => '2026-03-02', 'doc_id' => 5, 'path' => '/shoes/', 'views' => 4, 'visitors' => 4]);
    aanalyticsContractDaily('pages', ['day' => '2026-03-02', 'doc_id' => 9, 'path' => '/hats/', 'views' => 1, 'engaged_ms' => 900]);

    $stats = (new Signals())->pageStats(['5', 'https://example.com/hats/?x=1', 77], new DateTimeImmutable('2026-03-01'), new DateTimeImmutable('2026-03-02'));

    expect($stats[5])->toBe(['views' => 7, 'visitors' => 6, 'entries' => 1, 'bounces' => 0, 'engaged_ms' => 0])
        ->and($stats['https://example.com/hats/?x=1']['views'])->toBe(1)
        ->and($stats['https://example.com/hats/?x=1']['engaged_ms'])->toBe(900)
        ->and($stats[77]['views'])->toBe(0)
        ->and((new Signals())->pageStats([], new DateTimeImmutable(), new DateTimeImmutable()))->toBe([]);
});

it('reports real 404s with their top referrers', function () {
    aanalyticsContractHit(['ref_host' => 'news.test', 'ref_path' => '/a']);
    aanalyticsContractHit(['ref_host' => 'news.test', 'ref_path' => '/a']);
    aanalyticsContractHit(['ref_host' => '', 'is_bot' => true]);
    aanalyticsContractHit(['path' => '/gone/', 'ref_host' => 'blog.test', 'ref_path' => '/']);
    aanalyticsContractHit(['path' => '/ok/', 'status' => 200]);
    aanalyticsContractHit(['path' => '/beacon/', 'source' => 'beacon']);
    aanalyticsContractHit(['path' => '/late/', 'ts' => '2026-03-11 10:00:00']);

    $report = (new Signals())->notFoundReport(new DateTimeImmutable('2026-03-09 00:00:00'), new DateTimeImmutable('2026-03-09 23:59:59'));

    expect($report)->toBe([
        ['path' => '/old/', 'hits' => 3, 'bots' => 1, 'referrers' => [['url' => 'news.test/a', 'hits' => 2]]],
        ['path' => '/gone/', 'hits' => 1, 'bots' => 0, 'referrers' => [['url' => 'blog.test/', 'hits' => 1]]],
    ])->and((new Signals())->notFoundReport(new DateTimeImmutable('2026-03-09'), new DateTimeImmutable('2026-03-10'), 1))->toHaveCount(1);
});

it('summarises vitals as the nearest-rank p75 per metric', function () {
    foreach ([800, 100, 400, 200, 700, 300, 600, 500] as $value) {
        Capsule::table('aa_vitals')->insert(['ts' => '2026-03-09 10:00:00', 'site_key' => 'default', 'doc_id' => 3, 'metric' => 'LCP', 'value' => $value]);
    }
    Capsule::table('aa_vitals')->insert(['ts' => '2026-03-09 10:00:00', 'site_key' => 'default', 'doc_id' => 4, 'metric' => 'CLS', 'value' => 0.2]);
    Capsule::table('aa_vitals')->insert(['ts' => '2026-01-01 10:00:00', 'site_key' => 'default', 'doc_id' => 3, 'metric' => 'INP', 'value' => 50]);

    $signals = new Signals();

    expect($signals->vitalsSummary())->toBe(['LCP' => 600.0, 'CLS' => 0.2])
        ->and($signals->vitalsSummary(3))->toBe(['LCP' => 600.0])
        ->and($signals->vitalsSummary(99))->toBeNull();
});

it('degrades to null and empty lists without its tables', function () {
    aanalyticsBoot(false);
    $signals = new Signals();
    $day = new DateTimeImmutable('2026-03-01');

    expect($signals->humanPageviews($day, $day, null))->toBeNull()
        ->and($signals->pageStats([1], $day, $day))->toBe([])
        ->and($signals->notFoundReport($day, $day))->toBe([])
        ->and($signals->vitalsSummary())->toBeNull()
        ->and($signals->actorScore('203.0.113.9'))->toBeNull();

    $signals->record('probe', ['ip' => '203.0.113.9']);
    aanalyticsRunDeferred();
});

// --- aCloudflare events ---

it('answers CollectBypass with the collector and script paths', function () {
    aanalyticsContractProvider($this->app);
    $this->app['config']->set(Config::KEY . '.collector_path', '/_x');

    $answers = $this->events->dispatch(Events::COLLECT_BYPASS, [['paths' => []]]);

    expect($answers)->toContain(['paths' => ['/_x', '/assets/e.js', '/assets/v.js'], 'cookies' => [], 'query_params' => []]);
});

it('stores a Cloudflare purge as an annotation, whatever the payload shape', function () {
    aanalyticsContractProvider($this->app);
    AanalyticsTestCore::$config['site_url'] = 'https://example.com/';

    $this->events->dispatch(Events::PURGED, [['host' => 'example.com', 'urls' => ['https://example.com/a', 'https://example.com/b'], 'reason' => 'doc 5 saved', 'at' => '2026-03-08T09:30:00+00:00']]);
    // A bare associative payload: Laravel spreads it into positional arguments.
    $this->events->dispatch(Events::PURGED, ['host' => 'example.com', 'urls' => 'all', 'reason' => '', 'at' => 1772870400]);

    $rows = Capsule::table('aa_annotations')->orderBy('id')->get();
    $meta = json_decode($rows[0]->meta, true);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->kind)->toBe('purge')
        ->and($rows[0]->text)->toBe('Cloudflare: 2 URL(s) purged. doc 5 saved')
        ->and($rows[0]->ts)->toBe(Carbon::parse('2026-03-08T09:30:00+00:00')->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s'))
        ->and($meta['urls'])->toBe(['https://example.com/a', 'https://example.com/b'])
        ->and($meta['all'])->toBeFalse()
        ->and($rows[1]->text)->toBe('Cloudflare: whole cache purged.')
        ->and(json_decode($rows[1]->meta, true)['all'])->toBeTrue();
});

it('marks an actor as handled at the edge and lifts it again', function () {
    aanalyticsContractProvider($this->app);

    $this->events->dispatch(Events::IP_ACTIONED, [['ip' => '198.51.100.7', 'mode' => 'block', 'ttl' => 3600, 'note' => 'credential stuffing', 'source' => 'auto']]);
    $actor = (new Signals())->actorScore('198.51.100.7');

    expect($actor['key'])->toBe(bin2hex(inet_pton('198.51.100.7')))
        ->and($actor['kind'])->toBe('ip')
        ->and($actor['status'])->toBe('block')
        ->and($actor['status_until'])->toBe('2026-03-10 15:00:00')
        ->and($actor['edge_ref'])->toBe('acloudflare:block:auto')
        ->and($actor['note'])->toBe('credential stuffing')
        ->and($actor['first_seen'])->toBe('2026-03-10 14:00:00')
        ->and($actor['evidence'][0]['detector'])->toBe('edge')
        ->and($actor['evidence'][0]['evidence']['mode'])->toBe('block');

    Carbon::setTestNow(Carbon::parse('2026-03-10 14:30:00'));
    $this->events->dispatch(Events::IP_ACTIONED, [['ip' => '198.51.100.7', 'mode' => 'unblock', 'ttl' => null, 'note' => '', 'source' => 'manual']]);
    $actor = (new Signals())->actorScore('198.51.100.7');

    expect($actor['status'])->toBe('observe')
        ->and($actor['status_until'])->toBeNull()
        ->and($actor['edge_ref'])->toBe('')
        ->and($actor['first_seen'])->toBe('2026-03-10 14:00:00')
        ->and($actor['evidence'])->toHaveCount(2);
});

it('keys subnets by CIDR and ignores unknown modes and invalid IPs', function () {
    aanalyticsContractProvider($this->app);

    $this->events->dispatch(Events::IP_ACTIONED, [['ip' => '198.51.100.99/24', 'mode' => 'challenge', 'ttl' => 0, 'note' => '', 'source' => '']]);
    $this->events->dispatch(Events::IP_ACTIONED, [['ip' => '198.51.100.8', 'mode' => 'explode', 'ttl' => 60]]);
    $this->events->dispatch(Events::IP_ACTIONED, [['ip' => 'not-an-ip', 'mode' => 'block', 'ttl' => 60]]);

    $actor = (new Signals())->actorScore('198.51.100.0/24');

    expect(Capsule::table('aa_actors')->count())->toBe(1)
        ->and($actor['key'])->toBe('198.51.100.0/24')
        ->and($actor['kind'])->toBe('subnet')
        ->and($actor['status'])->toBe('challenge')
        ->and($actor['status_until'])->toBeNull()
        ->and((new Signals())->actorScore('198.51.100.8'))->toBeNull()
        ->and((new Signals())->actorScore('bogus'))->toBeNull();
});

// --- aAnalytics.Track ---

it('turns aAnalytics.Track into a server-side event written after the response', function () {
    aanalyticsContractProvider($this->app);
    aanalyticsContractRequest();
    evo()->documentIdentifier = 12;
    Capsule::connection()->enableQueryLog();

    $this->events->dispatch(Events::TRACK, [['name' => 'order.paid', 'props' => ['plan' => 'pro', 'token' => 'x'], 'value' => 49.5, 'user_id' => 7]]);
    $this->events->dispatch(Events::TRACK, [['name' => 'bad name', 'props' => [], 'value' => 1]]);

    expect(Capsule::connection()->getQueryLog())->toBe([]);

    aanalyticsRunDeferred();
    $row = Capsule::table('aa_events')->first();

    expect(Capsule::table('aa_events')->count())->toBe(1)
        ->and($row->name)->toBe('order.paid')
        ->and((int) $row->doc_id)->toBe(12)
        ->and((float) $row->value)->toBe(49.5)
        ->and(json_decode($row->props, true))->toBe(['plan' => 'pro', 'token' => 'REDACTED'])
        ->and(strlen((string) $row->visitor))->toBe(8)
        ->and(Capsule::table('aa_beacons')->count())->toBe(0);
});

it('tracks console events without a visitor and honours a drop policy on requests', function () {
    aanalyticsContractProvider($this->app);
    $this->app->console = true;
    aanalyticsContractRequest();
    $this->events->dispatch(Events::TRACK, ['import.done', null, 3]);
    // A console writes at once: a long-running worker would hold the row until it exits.
    expect(Capsule::table('aa_events')->count())->toBe(1);

    $this->app->console = false;
    $this->app['config']->set(Config::KEY . '.privacy.dnt', 'drop');
    aanalyticsContractRequest(['HTTP_DNT' => '1']);
    $this->events->dispatch(Events::TRACK, [['name' => 'signup']]);
    aanalyticsRunDeferred();

    $row = Capsule::table('aa_events')->first();

    expect(Capsule::table('aa_events')->count())->toBe(1)
        ->and($row->name)->toBe('import.done')
        ->and((int) $row->doc_id)->toBe(0)
        ->and((float) $row->value)->toBe(3.0)
        ->and($row->visitor)->toBeNull();
});

// --- daily aggregate events ---

it('dispatches yesterday\'s page stats and 404 report once per day', function () {
    aanalyticsContractDaily('totals', ['day' => '2026-03-09', 'views' => 12, 'visitors' => 4]);
    aanalyticsContractDaily('pages', ['day' => '2026-03-09', 'doc_id' => 5, 'path' => '/shoes/', 'views' => 12]);
    aanalyticsContractHit([]);
    $seen = [];
    $this->events->listen(Events::PAGE_STATS, function (array $payload) use (&$seen) { $seen[] = [Events::PAGE_STATS, $payload]; });
    $this->events->listen(Events::NOT_FOUND_REPORT, function (array $payload) use (&$seen) { $seen[] = [Events::NOT_FOUND_REPORT, $payload]; });
    // A consumer that throws must not stop the next event or the watermark.
    $this->events->listen(Events::PAGE_STATS, function () { throw new RuntimeException('consumer bug'); });

    [$code, $output] = aanalyticsRunCommand('aa:report');

    expect($code)->toBe(0)
        ->and($output)->toContain('2026-03-09')
        ->and($seen)->toHaveCount(2)
        ->and($seen[0][1]['site_key'])->toBe('default')
        ->and($seen[0][1]['day'])->toBe('2026-03-09')
        ->and($seen[1][1]['items'][0]['path'])->toBe('/old/');

    // The rollup pass inside rebuilt the day from raw data, which holds no beacon pageviews.
    expect($seen[0][1]['totals']['views'])->toBe(0);

    // Its own row in aa_rollup_state leaves the rollup watermark alone.
    expect(Elcreator\aAnalytics\Rollup\Runner::watermarkDay())->toBe('2026-03-10');

    [, $again] = aanalyticsRunCommand('aa:report');
    expect($seen)->toHaveCount(2)->and($again)->toContain('already');

    aanalyticsRunCommand('aa:report', ['--force' => true]);
    expect($seen)->toHaveCount(4);

    [$bad] = aanalyticsRunCommand('aa:report', ['--day' => '2026-13-01']);
    expect($bad)->toBe(1);
});

it('schedules aa:report daily', function () {
    $schedule = aanalyticsSchedule();
    $this->app->instance(Illuminate\Console\Scheduling\Schedule::class, $schedule);
    aanalyticsContractProvider($this->app);

    $events = array_values(array_filter($schedule->events(), static fn ($e) => $e->description === 'aa:report'));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('50 3 * * *');
});

// --- contract test: the acloudflare.edge side ---

it('works without aCloudflare: no edge binding, fallbacks everywhere', function () {
    aanalyticsContractProvider($this->app);
    $request = aanalyticsContractRequest(['HTTP_CF_IPCOUNTRY' => 'DE']);

    ServerCapture::$status = static fn () => 200;
    ServerCapture::pageInit($request, 3);
    aanalyticsRunDeferred();

    expect(Edge::get())->toBeNull()
        ->and(Enricher::country($request, '203.0.113.9'))->toBe('')
        ->and(Capsule::table('aa_hits')->value('source'))->toBe('server')
        ->and($this->app->make(Signals::BINDING)->contractVersion())->toBe(1);
});

it('uses a current acloudflare.edge binding', function () {
    $this->app->instance(Edge::BINDING, aanalyticsContractEdge(1));
    $request = aanalyticsContractRequest();

    ServerCapture::$status = static fn () => 200;
    ServerCapture::pageInit($request, 3);
    aanalyticsRunDeferred();

    expect(Edge::get())->not->toBeNull()
        ->and(Enricher::country($request, '203.0.113.9'))->toBe('PL')
        ->and(Capsule::table('aa_hits')->value('source'))->toBe('security');
});

it('treats an old or broken acloudflare.edge binding as absent, but keeps the edge-normalised IP', function (object $edge) {
    $this->app->instance(Edge::BINDING, $edge);
    $request = aanalyticsContractRequest();

    ServerCapture::$status = static fn () => 200;
    ServerCapture::pageInit($request, 3);
    aanalyticsRunDeferred();

    expect(Edge::get())->toBeNull()
        ->and(Edge::call('htmlEdgeCached'))->toBeNull()
        ->and(Enricher::country($request, '203.0.113.9'))->toBe('')
        ->and(Capsule::table('aa_hits')->value('source'))->toBe('server')
        ->and(Ip::edgeNormalised())->toBeTrue();
})->with([
    'version 0' => fn () => aanalyticsContractEdge(0),
    'no contractVersion' => fn () => new class {
        public function htmlEdgeCached(): bool
        {
            return true;
        }
    },
    'throwing' => fn () => new class {
        public function contractVersion(): int
        {
            throw new RuntimeException('broken');
        }
    },
]);

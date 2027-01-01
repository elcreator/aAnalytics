<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\Collect\RateLimiter;
use Elcreator\aAnalytics\Doctor\Doctor;
use Elcreator\aAnalytics\Doctor\Probe;
use Elcreator\aAnalytics\Http\CollectController;
use Elcreator\aAnalytics\Security\RateCounter;
use Elcreator\aAnalytics\Support\Salt;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    Salt::forget();
    AanalyticsTestCore::$config = ['site_url' => 'https://example.test/'];
});

afterEach(function () {
    Carbon::setTestNow();
    Probe::$client = null;
});

/** @return array<string, array{id: string, status: string, message: string}> */
function aanalyticsDoctor(?Request $request = null, bool $cli = false, bool $probe = false): array
{
    $out = [];

    foreach (Doctor::run($request, $cli, $probe) as $check) {
        $out[$check['id']] = $check;
    }

    return $out;
}

/** Answers the collector probe first, then the script probe; records what was sent. */
function aanalyticsProbeAnswers(array $responses, array &$history = []): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);
    Probe::$client = static fn () => $client;
}

function aanalyticsSchedulerHeartbeat(?string $at): void
{
    Capsule::schema()->create('system_scheduler_health', function (Blueprint $table) {
        $table->unsignedTinyInteger('id')->primary();
        $table->dateTime('last_heartbeat_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    });
    Capsule::table('system_scheduler_health')->insert(['id' => 1, 'last_heartbeat_at' => $at]);
}

it('finds every table, and names the missing ones', function () {
    expect(aanalyticsDoctor()['tables']['status'])->toBe('ok');

    Capsule::schema()->drop('aa_beacons');

    expect(aanalyticsDoctor()['tables'])->status->toBe('fail')->message->toContain('aa_beacons');
});

it('reports partitions as unsupported on SQLite', function () {
    expect(aanalyticsDoctor()['partitions']['status'])->toBe('info');
});

it('checks today\'s salt without creating it', function () {
    expect(aanalyticsDoctor()['salt']['status'])->toBe('fail')
        ->and(Capsule::table('aa_salts')->count())->toBe(0);

    Salt::rotate();

    expect(aanalyticsDoctor()['salt']['status'])->toBe('ok');
});

it('reads the core scheduler heartbeat', function (?string $at, string $status) {
    aanalyticsSchedulerHeartbeat($at);

    expect(aanalyticsDoctor()['scheduler']['status'])->toBe($status);
})->with([
    'fresh' => ['2026-12-10 11:59:30', 'ok'],
    'late' => ['2026-12-10 11:57:30', 'warn'],
    'stopped' => ['2026-12-10 10:00:00', 'fail'],
    'never' => [null, 'fail'],
]);

it('warns when the scheduler health table is missing', function () {
    expect(aanalyticsDoctor()['scheduler']['status'])->toBe('warn');
});

it('reports the age of the last rollup pass', function () {
    expect(aanalyticsDoctor()['rollup']['status'])->toBe('warn');

    Capsule::table('aa_rollup_state')->insert(['name' => 'hits', 'last_id' => 1, 'last_ts' => '2026-12-10 11:55:00']);
    expect(aanalyticsDoctor()['rollup']['status'])->toBe('ok');

    Capsule::table('aa_rollup_state')->where('name', 'hits')->update(['last_ts' => '2026-12-10 09:00:00']);
    expect(aanalyticsDoctor()['rollup']['status'])->toBe('warn');
});

it('counts an idle rollup pass on an empty site as fresh', function () {
    aanalyticsRunCommand('aa:rollup');

    expect(aanalyticsDoctor()['rollup']['status'])->toBe('ok');
});

it('fails the queue when the CMS task queue is missing', function () {
    expect(aanalyticsDoctor()['queue']['status'])->toBe('fail');

    aanalyticsCreateSystemTasksTable();

    expect(aanalyticsDoctor()['queue']['status'])->toBeIn(['ok', 'warn']);
});

it('judges the client IP of the manager\'s own request', function (array $server, string $status) {
    $request = Request::create('https://example.test/manager/', 'GET', [], [], [], $server);

    expect(aanalyticsDoctor($request)['client_ip']['status'])->toBe($status);
})->with([
    'public' => [['REMOTE_ADDR' => '203.0.113.9'], 'ok'],
    'cloudflare peer without CF-Connecting-IP' => [['REMOTE_ADDR' => '173.245.48.1'], 'fail'],
    'cloudflare peer with CF-Connecting-IP' => [['REMOTE_ADDR' => '173.245.48.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], 'ok'],
    'private, direct' => [['REMOTE_ADDR' => '192.168.1.10'], 'info'],
    'private behind an untrusted proxy' => [['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], 'warn'],
]);

it('fails the client IP check when a Cloudflare address is taken for the client, trusted or not', function () {
    $this->app['config']->set('cms.settings.aAnalytics.ip.cloudflare', false);
    $request = Request::create('https://example.test/manager/', 'GET', [], [], [], ['REMOTE_ADDR' => '173.245.48.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9']);

    expect(aanalyticsDoctor($request)['client_ip']['status'])->toBe('fail');

    $this->app['config']->set('cms.settings.aAnalytics.ip.cloudflare', true);
    $this->app['config']->set('cms.settings.aAnalytics.ip.trusted_proxies', ['10.0.0.0/8']);
    $proxied = Request::create('https://example.test/manager/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '173.245.48.1']);

    expect(aanalyticsDoctor($proxied)['client_ip']['status'])->toBe('fail');
});

it('leaves the client IP to the page and the CLI site URL to the shell', function () {
    expect(aanalyticsDoctor(null, true)['client_ip']['status'])->toBe('info')
        ->and(aanalyticsDoctor(Request::create('/'))['site_url']['status'])->toBe('info')
        ->and(Doctor::cliSiteUrl(null)[0])->toBe('fail')
        ->and(Doctor::cliSiteUrl('http://localhost/')[0])->toBe('warn')
        ->and(Doctor::cliSiteUrl('https://example.test/')[0])->toBe('ok');
});

it('reports the core visitor log and OnLogPageHit plugins, which it never uses', function () {
    expect(aanalyticsDoctor()['track_visitors']['status'])->toBe('ok');

    AanalyticsTestCore::$config['track_visitors'] = '1';
    $schema = Capsule::schema();
    $schema->create('system_eventnames', fn (Blueprint $t) => [$t->increments('id'), $t->string('name')]);
    $schema->create('site_plugins', fn (Blueprint $t) => [$t->increments('id'), $t->string('name'), $t->integer('disabled')->default(0)]);
    $schema->create('site_plugin_events', fn (Blueprint $t) => [$t->integer('pluginid'), $t->integer('evtid')]);
    Capsule::table('system_eventnames')->insert(['id' => 5, 'name' => 'OnLogPageHit']);
    Capsule::table('site_plugins')->insert([['id' => 1, 'name' => 'OldCounter', 'disabled' => 0], ['id' => 2, 'name' => 'Off', 'disabled' => 1]]);
    Capsule::table('site_plugin_events')->insert([['pluginid' => 1, 'evtid' => 5], ['pluginid' => 2, 'evtid' => 5]]);

    expect(aanalyticsDoctor()['track_visitors'])->status->toBe('info')
        ->message->toContain('OldCounter')->not->toContain('Off,');
});

it('probes the collector with an invalid body and the site\'s own origin', function () {
    $history = [];
    aanalyticsProbeAnswers([
        new PsrResponse(400, ['Cache-Control' => 'no-store']),
        new PsrResponse(200, ['Content-Type' => 'application/javascript; charset=utf-8']),
    ], $history);

    $checks = aanalyticsDoctor(null, false, true);
    /** @var PsrRequest $sent */
    $sent = $history[0]['request'];

    expect($checks['collector']['status'])->toBe('ok')
        ->and($checks['script']['status'])->toBe('ok')
        ->and($sent->getMethod())->toBe('POST')
        ->and((string) $sent->getUri())->toBe('https://example.test/_e')
        ->and($sent->getHeaderLine('Origin'))->toBe('https://example.test')
        ->and((string) $history[1]['request']->getUri())->toBe('https://example.test/assets/e.js')
        ->and($history[0]['options']['allow_redirects'])->toBeFalse();
});

it('fails the collector when it sets a cookie, is cached or never reached', function (PsrResponse $answer, string $status) {
    aanalyticsProbeAnswers([$answer, new PsrResponse(404)]);

    $checks = aanalyticsDoctor(null, false, true);

    expect($checks['collector']['status'])->toBe($status)
        ->and($checks['script']['status'])->toBe('fail');
})->with([
    'cookie' => [new PsrResponse(400, ['Cache-Control' => 'no-store', 'Set-Cookie' => 'evo=1']), 'fail'],
    'edge hit' => [new PsrResponse(400, ['Cache-Control' => 'no-store', 'CF-Cache-Status' => 'HIT']), 'fail'],
    'no no-store' => [new PsrResponse(204, ['Cache-Control' => 'public, max-age=60']), 'fail'],
    'not routed' => [new PsrResponse(404, ['Cache-Control' => 'no-store']), 'fail'],
    'origin refused' => [new PsrResponse(403, ['Cache-Control' => 'no-store']), 'warn'],
]);

it('warns when the site cannot be reached or its URL is unknown', function () {
    aanalyticsProbeAnswers([
        new ConnectException('refused', new PsrRequest('POST', 'https://example.test/_e')),
        new ConnectException('refused', new PsrRequest('GET', 'https://example.test/assets/e.js')),
    ]);

    expect(aanalyticsDoctor(null, false, true)['collector']['status'])->toBe('warn');

    AanalyticsTestCore::$config = [];

    expect(aanalyticsDoctor(null, false, true)['script']['status'])->toBe('warn');
});

/** What Guzzle throws when cURL refuses the certificate. */
function aanalyticsCertificateError(string $method, string $path): RequestException
{
    return new RequestException('cURL error 60: SSL certificate problem', new PsrRequest($method, 'https://example.test' . $path), null, null, [
        'errno' => 60, 'error' => 'SSL certificate problem: unable to get local issuer certificate',
    ]);
}

it('asks again without verification when only the certificate is refused, and says so', function () {
    $history = [];
    aanalyticsProbeAnswers([
        aanalyticsCertificateError('POST', '/_e'),
        new PsrResponse(400, ['Cache-Control' => 'no-store']),
        aanalyticsCertificateError('GET', '/assets/e.js'),
        new PsrResponse(404),
    ], $history);

    $checks = aanalyticsDoctor(null, false, true);

    expect($checks['collector']['status'])->toBe('info')
        ->and($checks['collector']['message'])->toContain('answers 400')->toContain('unable to get local issuer certificate')->toContain('curl.cainfo')
        // A failed answer stays failed.
        ->and($checks['script']['status'])->toBe('fail')
        ->and(array_map(static fn ($sent) => $sent['options']['verify'] ?? true, $history))->toBe([true, false, true, false])
        ->and($history[1]['options']['allow_redirects'])->toBeFalse()
        ->and($history[1]['request']->getHeaderLine('Origin'))->toBe('https://example.test');
});

it('never drops verification for another error, and reports a retry that fails too', function () {
    $history = [];
    aanalyticsProbeAnswers([
        new RequestException('cURL error 35', new PsrRequest('POST', 'https://example.test/_e'), null, null, ['errno' => 35, 'error' => 'handshake failure']),
        aanalyticsCertificateError('GET', '/assets/e.js'),
        new ConnectException('refused', new PsrRequest('GET', 'https://example.test/assets/e.js')),
    ], $history);

    $checks = aanalyticsDoctor(null, false, true);

    expect($history)->toHaveCount(3)
        ->and($checks['collector']['status'])->toBe('warn')
        ->and($checks['script']['status'])->toBe('warn')
        ->and($checks['script']['message'])->toContain('refused');
});

it('names the target when something redirects the script', function () {
    aanalyticsProbeAnswers([
        new PsrResponse(400, ['Cache-Control' => 'no-store']),
        new PsrResponse(301, ['Location' => 'https://example.test/assets/e.js/', 'Content-Type' => 'text/html']),
    ]);

    expect(aanalyticsDoctor(null, false, true)['script'])->status->toBe('warn')
        ->message->toContain('https://example.test/assets/e.js/')->not->toContain('Apache');
});

it('makes the collector answer the probe body with 400 and no cookie', function () {
    $request = Request::create('https://example.test/_e', 'POST', [], [], [], ['HTTP_ORIGIN' => 'https://example.test', 'REMOTE_ADDR' => '203.0.113.9'], 'doctor');

    $response = (new CollectController())->handle($request);

    expect($response->getStatusCode())->toBe(400)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([]);
});

it('fails aa:doctor only on a failed check', function () {
    [$code, $output] = aanalyticsRunCommand('aa:doctor', ['--no-http' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('[FAIL] salt')
        ->and($output)->toContain('collector')
        ->and(Doctor::worst([['status' => 'ok'], ['status' => 'warn'], ['status' => 'info']]))->toBe('warn');
});

/** A bound cache like Illuminate's CacheManager, which forwards get and put through `__call`. */
function aanalyticsCacheStore(string $driver, bool $down = false): object
{
    return new class($driver, $down) {
        public function __construct(private string $driver, private bool $down)
        {
        }

        public function getDefaultDriver(): string
        {
            return $this->driver;
        }

        /** @var array<string, mixed> */
        public array $items = [];

        /** Every call in order, with the lock's own. */
        public array $calls = [];

        /** Memcached does not throw when it is down. */
        public bool $silent = false;

        public function __call(string $method, array $arguments): mixed
        {
            if ($this->silent) {
                $this->calls[] = $method;

                return match ($method) {
                    'put' => false,
                    'lock' => new class($this) {
                        public function __construct(private object $cache)
                        {
                        }

                        public function get(): bool
                        {
                            $this->cache->calls[] = 'locked?';

                            return false;
                        }
                    },
                    default => null,
                };
            }

            if ($this->down) {
                throw new RuntimeException('down');
            }

            $this->calls[] = $method;

            if ($method === 'lock') {
                return new class($this) {
                    public function __construct(private object $cache)
                    {
                    }

                    public function get(): bool
                    {
                        // Another worker holds it at first.
                        return count(array_keys($this->cache->calls, 'locked?', true)) > 0 && ($this->cache->calls[] = 'locked') || ($this->cache->calls[] = 'locked?') === '';
                    }

                    public function release(): bool
                    {
                        $this->cache->calls[] = 'released';

                        return true;
                    }
                };
            }

            if ($method === 'put') {
                $this->items[$arguments[0]] = $arguments[1];

                return true;
            }

            return $this->items[$arguments[0]] ?? null;
        }
    };
}

it('keeps the request counts in a cache that forwards its calls, as the CMS one does', function () {
    if (RateLimiter::apcu()) {
        $this->markTestSkipped('APCu takes the counts before any cache.');
    }

    $cache = aanalyticsCacheStore('redis');
    $this->app->instance('cache', $cache);

    RateCounter::hit('192.0.2.1', '/a', '', 1000);
    RateCounter::reset();

    expect(RateCounter::hit('192.0.2.1', '/b', '', 1000)['hits'])->toBe(2)
        ->and(array_filter(array_keys($cache->items), static fn (string $key) => !str_starts_with($key, 'aa:rc:probe:')))->toHaveCount(1);
});

it('counts in a shared cache under a lock, waiting for the worker that holds it', function () {
    if (RateLimiter::apcu()) {
        $this->markTestSkipped('APCu takes the counts before any cache.');
    }

    $cache = aanalyticsCacheStore('redis');
    $this->app->instance('cache', $cache);
    RateCounter::hit('192.0.2.1', '/a', '', 1000);

    expect($cache->calls)->toBe(['lock', 'locked?', 'put', 'get', 'locked', 'get', 'put', 'released']);
});

it('keeps counting in the worker and warns when Memcached is down without an error', function () {
    if (RateLimiter::apcu()) {
        $this->markTestSkipped('APCu takes the counts before any cache.');
    }

    $cache = aanalyticsCacheStore('memcached');
    $cache->silent = true;
    $this->app->instance('cache', $cache);
    RateCounter::hit('192.0.2.1', '/a', '', 1000);

    // One try for the lock, no waiting.
    expect(array_count_values($cache->calls)['locked?'])->toBe(1)
        ->and(RateCounter::hit('192.0.2.1', '/b', '', 1000)['hits'])->toBe(2);

    Doctor::$apcu = false;

    expect(aanalyticsDoctor()['rate_counter']['status'])->toBe('warn');
});

it('warns when the beacon rate limit is on and APCu is not', function () {
    Doctor::$apcu = false;

    expect(aanalyticsDoctor()['rate_limit'])->status->toBe('warn')->message->toContain('120')->toContain('apc.enabled');

    Doctor::$apcu = true;

    expect(aanalyticsDoctor()['rate_limit']['status'])->toBe('ok');
});

it('does not warn about a rate limit of 0', function () {
    Doctor::$apcu = false;
    $this->app['config']->set('cms.settings.aAnalytics.collector.rate_limit', 0);

    expect(aanalyticsDoctor()['rate_limit']['status'])->toBe('ok')
        ->and(aanalyticsDoctor(null, true)['rate_limit']['status'])->toBe('ok');
});

it('does not judge APCu from the console', function (bool $apcu) {
    Doctor::$apcu = $apcu;
    $checks = aanalyticsDoctor(null, true);

    expect($checks['rate_limit'])->status->toBe('info')->message->toContain('console')
        ->and($checks['rate_counter'])->status->toBe('info')->message->toContain('console');
})->with([true, false]);

it('warns when the request counter has neither APCu nor a shared cache', function (?string $driver, bool $down, string $status) {
    Doctor::$apcu = false;

    if ($driver !== null) {
        $this->app->instance('cache', aanalyticsCacheStore($driver, $down));
    }

    expect(aanalyticsDoctor()['rate_counter']['status'])->toBe($status);
})->with([
    'no cache' => [null, false, 'warn'],
    'file' => ['file', false, 'warn'],
    'database' => ['database', false, 'warn'],
    'apc is APCu itself' => ['apc', false, 'warn'],
    'redis down' => ['redis', true, 'warn'],
    'redis' => ['redis', false, 'ok'],
    'memcached' => ['memcached', false, 'ok'],
]);

it('counts APCu and a shared cache for the request counter', function () {
    Doctor::$apcu = true;

    expect(aanalyticsDoctor()['rate_counter']['status'])->toBe('ok');

    Doctor::$apcu = false;
    $this->app->instance('cache', aanalyticsCacheStore('redis'));

    expect(aanalyticsDoctor(null, true)['rate_counter']['status'])->toBe('ok');
});

it('does not warn about a request counter that is off', function (string $key, mixed $value) {
    Doctor::$apcu = false;
    $this->app['config']->set('cms.settings.aAnalytics.security.' . $key, $value);

    expect(aanalyticsDoctor()['rate_counter'])->status->toBe('ok')->message->toContain('off');
})->with([
    'sensors off' => ['sensors', false],
    'all thresholds 0' => ['rate', ['hits' => 0, 'paths' => 0, 'sequential' => 0]],
]);

it('does not warn about a request counter that gets no server hits', function () {
    Doctor::$apcu = false;
    $this->app['config']->set('cms.settings.aAnalytics.server_hits.enable', false);

    expect(aanalyticsDoctor()['rate_counter']['status'])->toBe('warn');

    $this->app['config']->set('cms.settings.aAnalytics.not_found', false);

    expect(aanalyticsDoctor()['rate_counter'])->status->toBe('ok')->message->toContain('off');
});

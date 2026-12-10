<?php

use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Collect\Record;
use Elcreator\aAnalytics\Collect\Writer;
use Elcreator\aAnalytics\Http\CollectController;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

const AANALYTICS_BEACON_IP = '203.0.113.77';
const AANALYTICS_BEACON_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->router = new Router(new Dispatcher($this->app), $this->app);
    $this->app->instance('router', $this->router);

    (new aAnalyticsServiceProvider($this->app))->boot();
});

/** @param array<string, string> $server */
function aanalyticsBeacon(string|array $body, array $server = []): Request
{
    $body = is_array($body) ? json_encode($body) : $body;

    return Request::create('http://example.com/_e', 'POST', [], [], [], $server + [
        'REMOTE_ADDR' => AANALYTICS_BEACON_IP,
        'HTTP_ORIGIN' => 'http://example.com',
        'HTTP_USER_AGENT' => AANALYTICS_BEACON_UA,
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
    ], $body);
}

/** Dispatch as the CMS does: the request is bound in the container first (Core::processRoutes). */
function aanalyticsDispatch(Router $router, Request $request): Symfony\Component\HttpFoundation\Response
{
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    return $router->dispatch($request);
}

function aanalyticsPageview(string $id = 'pv-0000000001', array $extra = []): array
{
    return $extra + [
        'id' => $id,
        'k' => 'pv',
        'd' => 12,
        'u' => 'http://example.com/shoes/?utm_source=news&utm_medium=email&token=s3cret#top',
        'r' => 'https://www.google.com/search?q=private+words',
        's' => 'lg',
        'l' => 'en-GB',
    ];
}

it('registers a bare POST route at the collector path', function () {
    $route = $this->router->getRoutes()->getByName(CollectController::ROUTE);

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('_e')
        ->and($route->methods())->toContain('POST')
        ->and($route->gatherMiddleware())->toBe([]);
});

it('answers 204 with no body and no cookie', function () {
    $response = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview()));

    expect($response->getStatusCode())->toBe(204)
        ->and($response->getContent())->toBe('')
        ->and($response->headers->has('Set-Cookie'))->toBeFalse()
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('sends the 204 before any query and writes one hit after the response', function () {
    $queries = [];
    Capsule::connection()->listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $response = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview()));

    expect($response->getStatusCode())->toBe(204)
        ->and($queries)->toBe([])
        ->and(Buffer::pending())->toHaveCount(1)
        ->and(AanalyticsTestCore::$deferred)->toHaveCount(1);

    aanalyticsRunDeferred();

    $hit = Capsule::table('aa_hits')->first();

    expect($queries)->not->toBe([])
        ->and(Capsule::table('aa_hits')->count())->toBe(1)
        ->and($hit->doc_id)->toBe(12)
        ->and($hit->path)->toBe('/shoes/')
        ->and($hit->query_redacted)->toBe('utm_source=news&utm_medium=email&token=REDACTED')
        ->and($hit->ref_host)->toBe('www.google.com')
        ->and($hit->ref_path)->toBe('/search')
        ->and($hit->channel)->toBe('email')
        ->and($hit->utm_source)->toBe('news')
        ->and($hit->device)->toBe('desktop')
        ->and($hit->browser)->toBe('Chrome')
        ->and($hit->os)->toBe('Windows')
        ->and($hit->lang)->toBe('en-GB')
        ->and($hit->screen_class)->toBe('lg')
        ->and((bool) $hit->is_bot)->toBeFalse()
        ->and(strlen($hit->visitor))->toBe(8)
        ->and(strlen($hit->session))->toBe(8)
        ->and(Buffer::pending())->toBe([]);
});

it('does not write a retried beacon twice', function () {
    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview()));
    aanalyticsRunDeferred();
    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview()));
    aanalyticsRunDeferred();
    aanalyticsDispatch($this->router, aanalyticsBeacon([aanalyticsPageview('pv-0000000002'), aanalyticsPageview('pv-0000000002')]));
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(2)
        ->and(Capsule::table('aa_beacons')->count())->toBe(2)
        ->and((int) Capsule::table('aa_sessions_live')->sum('hits'))->toBe(2)
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(1);
});

it('stores no raw IP in the hit, event, vital, session or claim tables', function () {
    aanalyticsDispatch($this->router, aanalyticsBeacon([
        aanalyticsPageview(),
        ['id' => 'ev-0000000001', 'k' => 'ev', 'd' => 12, 'n' => 'signup', 'pr' => ['plan' => 'pro', 'auth_token' => 'abc'], 'v' => 9.5],
        ['id' => 'vi-0000000001', 'k' => 'vi', 'd' => 12, 'u' => '/shoes/', 'm' => 'LCP', 'v' => 1834.2, 'rt' => 'good'],
    ]));
    aanalyticsRunDeferred();

    $needles = [AANALYTICS_BEACON_IP, inet_pton(AANALYTICS_BEACON_IP), bin2hex(inet_pton(AANALYTICS_BEACON_IP))];
    $scanned = 0;

    foreach (['aa_hits', 'aa_events', 'aa_vitals', 'aa_sessions_live', 'aa_beacons'] as $table) {
        foreach (Capsule::table($table)->get() as $row) {
            foreach ((array) $row as $column => $value) {
                foreach ($needles as $needle) {
                    expect(str_contains((string) $value, $needle))->toBeFalse("{$table}.{$column}");
                }
                $scanned++;
            }
        }
    }

    $event = Capsule::table('aa_events')->first();

    expect($scanned)->toBeGreaterThan(20)
        ->and(Capsule::table('aa_vitals')->value('metric'))->toBe('LCP')
        ->and($event->name)->toBe('signup')
        ->and(json_decode($event->props, true))->toBe(['plan' => 'pro', 'auth_token' => 'REDACTED'])
        ->and($event->visitor)->toBe(Capsule::table('aa_hits')->value('visitor'))
        ->and($event->session)->toBe(Capsule::table('aa_hits')->value('session'));
});

it('refuses a foreign origin, Origin null and a beacon without origin', function () {
    $foreign = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview(), ['HTTP_ORIGIN' => 'https://evil.test']));
    $null = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview(), ['HTTP_ORIGIN' => 'null']));
    $none = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview(), ['HTTP_ORIGIN' => '']));
    $refererForeign = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview(), ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => 'https://evil.test/x']));

    expect($foreign->getStatusCode())->toBe(403)
        ->and($null->getStatusCode())->toBe(403)
        ->and($none->getStatusCode())->toBe(403)
        ->and($refererForeign->getStatusCode())->toBe(403)
        ->and(Buffer::pending())->toBe([])
        ->and(AanalyticsTestCore::$deferred)->toBe([]);
});

it('accepts the site_url host, configured hosts and a same-site Referer', function () {
    AanalyticsTestCore::$config['site_url'] = 'https://www.example.org/';
    $this->app['config']->set(Config::KEY . '.collector.hosts', ['https://Shop.Example.net:8443', 'blog.example.com']);

    $codes = [];
    foreach (['https://www.example.org', 'https://shop.example.net', 'http://blog.example.com:8080'] as $i => $origin) {
        $codes[] = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-000000001' . $i), ['HTTP_ORIGIN' => $origin]))->getStatusCode();
    }
    $codes[] = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000009'), ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => 'http://example.com/page']))->getStatusCode();

    $this->app['config']->set(Config::KEY . '.collector.require_origin', false);
    $codes[] = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000008'), ['HTTP_ORIGIN' => '']))->getStatusCode();

    expect($codes)->toBe([204, 204, 204, 204, 204])
        ->and(Buffer::pending())->toHaveCount(5);
});

it('refuses an oversized body, a body that is not a beacon, and a flood', function () {
    $this->app['config']->set(Config::KEY . '.collector.max_bytes', 1024);
    $this->app['config']->set(Config::KEY . '.collector.rate_limit', 2);

    $large = aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000001', ['u' => '/' . str_repeat('a', 2000)])));
    $garbage = aanalyticsDispatch($this->router, aanalyticsBeacon('not json'));
    $noId = aanalyticsDispatch($this->router, aanalyticsBeacon(['k' => 'pv', 'd' => 1]));

    expect($large->getStatusCode())->toBe(413)
        ->and($garbage->getStatusCode())->toBe(400)
        ->and($noId->getStatusCode())->toBe(400)
        ->and(aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000004')))->getStatusCode())->toBe(429)
        ->and(aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000005'), ['REMOTE_ADDR' => '198.51.100.9']))->getStatusCode())->toBe(204)
        ->and(Buffer::pending())->toHaveCount(1);
});

it('counts DNT in aggregate without a visitor hash and drops it when configured', function () {
    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview(), ['HTTP_DNT' => '1']));
    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000002', ['gpc' => true])));
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(2)
        ->and(Capsule::table('aa_hits')->whereNotNull('visitor')->count())->toBe(0)
        ->and(Capsule::table('aa_hits')->whereNotNull('session')->count())->toBe(0)
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(0);

    $this->app['config']->set(Config::KEY . '.privacy.dnt', 'drop');

    expect(aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview('pv-0000000003'), ['HTTP_DNT' => '1']))->getStatusCode())->toBe(204)
        ->and(Buffer::pending())->toBe([]);
});

it('raises the engagement of the pageview it names and never lowers it', function () {
    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview()));
    aanalyticsRunDeferred();

    foreach ([['en-0000000001', 4200, 60], ['en-0000000002', 1000, 80], ['en-0000000001', 9999, 99]] as [$id, $ms, $pct]) {
        aanalyticsDispatch($this->router, aanalyticsBeacon(['id' => $id, 'k' => 'en', 'pid' => 'pv-0000000001', 'e' => $ms, 'p' => $pct]));
        aanalyticsRunDeferred();
    }

    $hit = Capsule::table('aa_hits')->first();

    expect($hit->engaged_ms)->toBe(4200)
        ->and($hit->scroll_pct)->toBe(80)
        ->and(Capsule::table('aa_hits')->count())->toBe(1);
});

it('applies an engagement sent in the same beacon as its pageview', function () {
    aanalyticsDispatch($this->router, aanalyticsBeacon([
        aanalyticsPageview(),
        ['id' => 'en-0000000001', 'k' => 'en', 'pid' => 'pv-0000000001', 'e' => 3100, 'p' => 45],
    ]));
    aanalyticsRunDeferred();

    $hit = Capsule::table('aa_hits')->first();

    expect($hit->engaged_ms)->toBe(3100)
        ->and($hit->scroll_pct)->toBe(45);
});

it('flags a declared bot on the hit and its session', function () {
    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview(), ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']));
    aanalyticsRunDeferred();

    $hit = Capsule::table('aa_hits')->first();

    expect((bool) $hit->is_bot)->toBeTrue()
        ->and($hit->bot_kind)->toBe('search')
        ->and($hit->bot_name)->toBe('Googlebot')
        ->and($hit->device)->toBe('bot')
        ->and((bool) Capsule::table('aa_sessions_live')->value('is_bot'))->toBeTrue();
});

it('hands anonymised records to a bound writer', function () {
    $writer = new class implements Writer {
        /** @var list<Record> */
        public array $records = [];

        public function write(array $records): int
        {
            $this->records = $records;

            return count($records);
        }
    };
    $this->app->instance(Writer::BINDING, $writer);

    aanalyticsDispatch($this->router, aanalyticsBeacon(aanalyticsPageview()));
    aanalyticsRunDeferred();

    expect($writer->records)->toHaveCount(1)
        ->and($writer->records[0]->ip)->toBeNull()
        ->and($writer->records[0]->userAgent)->toBeNull()
        ->and(strlen((string) $writer->records[0]->visitor))->toBe(8)
        ->and(Capsule::table('aa_hits')->count())->toBe(0);
});

it('registers no collector route in the manager or a console', function () {
    $app = aanalyticsBoot();
    $app->console = true;
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);

    (new aAnalyticsServiceProvider($app))->boot();

    expect($router->getRoutes()->getByName(CollectController::ROUTE))->toBeNull();
});

it('follows a custom collector path', function () {
    $app = aanalyticsBoot();
    $app['config']->set(Config::KEY . '.collector_path', 'x/beacon/');
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);

    (new aAnalyticsServiceProvider($app))->boot();

    expect($router->getRoutes()->getByName(CollectController::ROUTE)->uri())->toBe('x/beacon');
});

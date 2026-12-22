<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Api\AnalyticsRoutes;
use Elcreator\aAnalytics\Api\ApiException;
use Elcreator\aAnalytics\Api\Controller;
use Elcreator\aAnalytics\Api\Operations;
use Elcreator\aAnalytics\Api\SecurityRoutes;
use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Mcp\Registration;
use Elcreator\aAnalytics\Mcp\ToolProvider;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Validation\ValidationException;

/** Collects what the package registers, standing in for eMCP's ToolRegistry. */
final class AanalyticsFakeToolRegistry
{
    /** @var list<object> */
    public array $providers = [];

    public function register(object $provider): void
    {
        $this->providers[] = $provider;
    }
}

/** Stands in for eMCP's CallPermissions. */
final class AanalyticsFakeCallGate
{
    public static bool $destructive = false;

    public static function destructiveAllowed(): bool
    {
        return self::$destructive;
    }
}

function aanalyticsLoadMcpStubs(): void
{
    require_once aanalyticsPath('tests/stubs/Mcp.php');
}

function aanalyticsApiSeed(): void
{
    aanalyticsDaily('totals', '2026-12-09', ['views' => 30, 'visitors' => 10, 'sessions' => 12, 'bounces' => 6, 'engaged_ms' => 600000]);
    aanalyticsDaily('pages', '2026-12-09', ['views' => 20, 'visitors' => 7, 'entries' => 5], [3, '/=HYPERLINK("x")']);
    aanalyticsDaily('pages', '2026-12-09', ['views' => 10, 'visitors' => 3], [1, '/']);
    aanalyticsDaily('sources', '2026-12-09', ['views' => 12, 'visitors' => 5, 'sessions' => 5], ['organic', 'www.google.com', '', '', '']);
    aanalyticsDaily('events', '2026-12-09', ['count' => 4, 'visitors' => 2, 'value_sum' => -5.5], ['refund', 0]);
}

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->app->instance('events', new Dispatcher($this->app));
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    $this->registrySeams = [Registration::$registry, Registration::$contracts, Registration::$tool, Operations::$callGate];
    AanalyticsFakeCallGate::$destructive = false;
});

afterEach(function () {
    [Registration::$registry, Registration::$contracts, Registration::$tool, Operations::$callGate] = $this->registrySeams;
    Carbon::setTestNow();
});

it('boots without eMCP and without sApi and registers no tools', function () {
    Registration::$registry = 'Missing\\eMCP\\ToolRegistry';
    Registration::$contracts = ['Missing\\eMCP\\Contracts\\ToolProvider'];
    $this->app->console = true;

    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect(class_exists('EvolutionCMS\\eMCP\\Services\\ToolRegistry'))->toBeFalse()
        ->and(Registration::available())->toBeFalse()
        ->and(Registration::register($this->app))->toBeFalse()
        ->and($this->app->modules)->toHaveCount(1)
        // The sApi-free part of the API still works.
        ->and((new Controller())->stats(Request::create('/x', 'GET'))->getStatusCode())->toBe(200);
});

it('registers its tool provider with a fake eMCP registry on boot, on the configured server', function () {
    aanalyticsLoadMcpStubs();
    Registration::$registry = AanalyticsFakeToolRegistry::class;
    $registry = new AanalyticsFakeToolRegistry();
    $this->app->instance(AanalyticsFakeToolRegistry::class, $registry);
    $this->app['config']->set(Config::KEY . '.mcp.server', 'analytics');

    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($registry->providers)->toHaveCount(1)
        ->and($registry->providers[0])->toBeInstanceOf(ToolProvider::class)
        ->and($registry->providers[0]->server())->toBe('analytics')
        ->and($registry->providers[0]->tools())->toHaveCount(10);

    $this->app['config']->set(Config::KEY . '.mcp.enable', false);
    expect(Registration::register($this->app))->toBeFalse()
        ->and($registry->providers)->toHaveCount(1);
});

it('names every tool once, marks only the action as a write and asks the right permission', function () {
    aanalyticsLoadMcpStubs();
    $names = [];

    foreach (ToolProvider::TOOLS as $class) {
        $reflection = new ReflectionClass($class);
        $name = null;

        foreach ($reflection->getAttributes() as $attribute) {
            if (str_ends_with($attribute->getName(), '\\Name')) {
                $name = $attribute->getArguments()[0];
            }
        }

        expect($name)->toBe($class::TOOL)
            ->and(Operations::TOOLS)->toHaveKey($name)
            ->and($class::permission())->toBe(Operations::permission($name))
            ->and($reflection->implementsInterface('EvolutionCMS\\eMCP\\Contracts\\WritesSite'))->toBe($name === 'security.action')
            ->and(count($reflection->getAttributes('Laravel\\Mcp\\Server\\Tools\\Annotations\\IsReadOnly')))->toBe($name === 'security.action' ? 0 : 1)
            ->and($reflection->implementsInterface('EvolutionCMS\\eMCP\\Contracts\\DestructiveSite'))->toBeFalse();
        $names[] = $name;
    }

    expect($names)->toBe(array_keys(Operations::TOOLS))
        ->and(Operations::permission('analytics.pages'))->toBe(Permissions::VIEW)
        ->and(Operations::permission('security.threats'))->toBe(Permissions::SECURITY)
        ->and(Operations::permission('security.actor'))->toBe(Permissions::SECURITY)
        ->and(Operations::permission('security.action'))->toBe(Permissions::MANAGE);
});

it('answers a tool call with structured data and turns refusals into validation errors', function () {
    aanalyticsLoadMcpStubs();
    aanalyticsApiSeed();
    // ValidationException::withMessages() builds a validator, as it would inside eMCP.
    $this->app->instance('validator', new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'), $this->app));
    $tool = new Elcreator\aAnalytics\Mcp\Tools\PagesTool();

    AanalyticsTestCore::$permissions = [Permissions::VIEW];
    $answer = $tool->handle(new Laravel\Mcp\Request(['period' => '7d']));

    expect($answer->structured['pages'][0]['views'])->toBe(20)
        ->and($answer->structured['period'])->toBe(['from' => '2026-12-04', 'to' => '2026-12-10']);

    expect(fn () => $tool->handle(new Laravel\Mcp\Request(['from' => '10.12.2026'])))->toThrow(ValidationException::class);

    AanalyticsTestCore::$permissions = [];
    try {
        $tool->handle(new Laravel\Mcp\Request([]));
        $this->fail('expected a refusal');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('forbidden');
    }
});

it('checks the permission of every tool again and knows no other tools', function () {
    AanalyticsTestCore::$permissions = [Permissions::VIEW];

    expect(Operations::run('analytics.overview', [])['kpis']['views']['value'])->toBe(0);

    foreach (['security.threats', 'security.actor', 'security.action'] as $tool) {
        expect(fn () => Operations::run($tool, ['target' => '203.0.113.9']))->toThrow(ApiException::class);
    }

    expect(fn () => Operations::run('analytics.unknown', []))->toThrow(ApiException::class)
        ->and(Operations::permitted('analytics.unknown'))->toBeFalse();
});

it('validates ranges, sites, limits and dimensions instead of guessing', function () {
    aanalyticsApiSeed();
    $error = static function (callable $call): ?ApiException {
        try {
            $call();
        } catch (ApiException $e) {
            return $e;
        }

        return null;
    };

    expect($error(fn () => Operations::period(['to' => '2026-13-01']))->errors)->toHaveKey('to')
        ->and($error(fn () => Operations::period(['period' => '1y']))->errors)->toHaveKey('period')
        ->and($error(fn () => Operations::query(['site' => 'other']))->errors)->toHaveKey('site')
        ->and($error(fn () => Operations::limit(['limit' => 'x']))->errors)->toHaveKey('limit')
        ->and(Operations::limit(['limit' => 500]))->toBe(Operations::MAX_LIMIT)
        ->and(Operations::limit([]))->toBe(Operations::LIMIT)
        ->and($error(fn () => Operations::sources(['by' => 'channel,password']))->errors)->toHaveKey('by');

    $sources = Operations::sources(['by' => 'channel', 'period' => '7d']);
    $period = Operations::period(['from' => '2026-12-09', 'to' => '2026-12-09']);

    $mixed = Operations::period(['period' => '7d', 'from' => '2026-11-01', 'to' => '2026-11-10']);
    expect([$mixed->from, $mixed->to])->toBe(['2026-11-01', '2026-11-10']);

    expect($sources['by'])->toBe(['channel'])
        ->and($sources['sources'][0])->toBe(['channel' => 'organic', 'views' => 12, 'visitors' => 5, 'sessions' => 5])
        ->and([$period->from, $period->to])->toBe(['2026-12-09', '2026-12-09'])
        ->and(Operations::events(['period' => '7d'])['events'][0]['name'])->toBe('refund')
        ->and(Operations::bots([]))->not->toHaveKey('cloudflare')
        ->and(Operations::vitals([]))->not->toHaveKey('aimage');
});

it('shows threats and one actor with raw IPs to the security permission only', function () {
    Capsule::table('aa_actors')->insert(['key' => bin2hex(inet_pton('203.0.113.9')), 'kind' => 'ip', 'score' => 70, 'status' => 'observe', 'first_seen' => '2026-12-10 10:00:00', 'last_seen' => '2026-12-10 11:00:00']);
    AanalyticsTestCore::$permissions = [Permissions::SECURITY];

    $threats = Operations::run('security.threats', ['filter' => 'suggested']);
    $actor = Operations::run('security.actor', ['target' => '203.0.113.9']);

    expect($threats['mode'])->toBe('observe')
        ->and($threats['actors'][0]['ip'])->toBe('203.0.113.9')
        ->and($threats)->not->toHaveKey('actor')
        ->and($actor['actor']['score'])->toBe(70)
        ->and(fn () => Operations::run('security.actor', ['target' => '198.51.100.1']))->toThrow(ApiException::class)
        ->and(fn () => Operations::run('security.threats', ['filter' => 'evil']))->toThrow(ApiException::class);
});

it('acts on an actor as the impersonated manager and says when observe mode does not enforce it', function () {
    AanalyticsTestCore::$permissions = [Permissions::MANAGE, Permissions::SECURITY];
    AanalyticsTestCore::$manager = 7;

    $result = Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'block', 'reason' => 'probing', 'ttl' => 3600, 'user' => 1]);
    $evidence = Capsule::table('aa_actor_evidence')->where('detector', 'manual')->first();

    expect($result['done'])->toBeTrue()
        ->and($result['mode'])->toBe('observe')
        ->and($result['enforced'])->toBeFalse()
        ->and($result['actor']['status'])->toBe('block')
        ->and(json_decode($evidence->evidence, true)['user'])->toBe(7);

    expect(fn () => Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'block']))->toThrow(ApiException::class)
        ->and(fn () => Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'nuke', 'reason' => 'x']))->toThrow(ApiException::class)
        ->and(fn () => Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'block', 'reason' => 'x', 'ttl' => -1]))->toThrow(ApiException::class)
        ->and(fn () => Operations::run('security.action', ['target' => 'not-an-ip', 'action' => 'block', 'reason' => 'x']))->toThrow(ApiException::class);
});

it('lets only a role with both manage and security permissions act on an actor', function () {
    $args = ['target' => '203.0.113.9', 'action' => 'block', 'reason' => 'probing'];

    foreach ([[Permissions::MANAGE], [Permissions::SECURITY], [Permissions::VIEW, Permissions::MANAGE]] as $permissions) {
        AanalyticsTestCore::$permissions = $permissions;
        expect(Operations::permitted('security.action'))->toBeFalse()
            ->and(fn () => Operations::run('security.action', $args))->toThrow(ApiException::class);
    }

    AanalyticsTestCore::$permissions = [Permissions::MANAGE, Permissions::SECURITY];
    expect(Operations::permitted('security.action'))->toBeTrue()
        ->and(Operations::run('security.action', $args)['done'])->toBeTrue();
});

it('needs the destructive permission for a block in auto mode, never downgrading it', function () {
    $this->app['config']->set(Config::KEY . '.security.mode', 'auto');
    AanalyticsTestCore::$permissions = [Permissions::MANAGE, Permissions::SECURITY];
    Operations::$callGate = 'Missing\\CallPermissions';

    try {
        Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'block', 'reason' => 'probing']);
        $this->fail('expected a refusal');
    } catch (ApiException $e) {
        expect($e->error)->toBe('destructive_denied')->and($e->status)->toBe(403);
    }

    expect(Capsule::table('aa_actors')->count())->toBe(0)
        // Allow and challenge are not destructive.
        ->and(Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'challenge', 'reason' => 'odd'])['enforced'])->toBeTrue();

    Operations::$callGate = AanalyticsFakeCallGate::class;
    AanalyticsFakeCallGate::$destructive = true;

    expect(Operations::run('security.action', ['target' => '203.0.113.9', 'action' => 'block', 'reason' => 'probing'])['actor']['status'])->toBe('block');
});

it('serves stats, vitals and actors in sApi shape with problem details for bad input', function () {
    aanalyticsApiSeed();
    $controller = new Controller();

    $stats = $controller->stats(Request::create('/api/analytics/v1/stats', 'GET', ['period' => '7d']));
    $bad = $controller->vitals(Request::create('/api/analytics/v1/vitals', 'GET', ['from' => 'yesterday']));
    $actors = $controller->actors(Request::create('/api/security/v1/actors', 'GET', ['target' => '198.51.100.1']));

    expect($stats->getStatusCode())->toBe(200)
        ->and($stats->getData(true)['data']['kpis']['views']['value'])->toBe(30)
        ->and($bad->getStatusCode())->toBe(422)
        ->and($bad->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and($bad->getData(true)['errors'])->toHaveKey('from')
        ->and($actors->getStatusCode())->toBe(404)
        ->and($controller->actors(Request::create('/x', 'GET'))->getData(true)['data']['mode'])->toBe('observe');
});

it('ingests a forwarded beacon as the visitor, buffering it until after the response', function () {
    $body = json_encode(['id' => 'pv-0000000001', 'k' => 'pv', 'd' => 12, 'u' => 'https://shop.example.com/shoes/', 'r' => '', 's' => 'lg', 'l' => 'en-GB']);
    $request = Request::create('https://cms.example.com/api/analytics/v1/ingest', 'POST', [], [], [], [
        'REMOTE_ADDR' => '173.245.48.5',
        'HTTP_USER_AGENT' => 'GuzzleHttp/7',
        'HTTP_X_AA_CLIENT_IP' => '203.0.113.20',
        'HTTP_X_AA_CLIENT_UA' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'HTTP_X_AA_HOST' => 'shop.example.com',
        // The relaying server's own edge country must not become the visitor's.
        'HTTP_CF_IPCOUNTRY' => 'DE',
    ], $body);

    Capsule::enableQueryLog();
    $response = (new Controller())->ingest($request);
    $queries = Capsule::getQueryLog();
    Capsule::disableQueryLog();
    $pending = Buffer::pending();

    expect($response->getStatusCode())->toBe(202)
        ->and($response->getData(true))->toBe(['data' => ['accepted' => 1]])
        ->and($queries)->toBe([])
        ->and($pending)->toHaveCount(1)
        ->and($pending[0]->ip)->toBe('203.0.113.20')
        ->and($pending[0]->userAgent)->toContain('Chrome/131')
        ->and((bool) ($pending[0]->row['is_bot'] ?? false))->toBeFalse()
        ->and($pending[0]->row['channel'])->toBe('direct')
        ->and($pending[0]->row['country'])->toBe('')
        // The same request taken at face value would have given the relay's country.
        ->and(Elcreator\aAnalytics\Collect\Enricher::country($request, null))->toBe('DE');

    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(1)
        ->and((new Controller())->ingest(Request::create('/x', 'POST', [], [], [], [], 'not json'))->getStatusCode())->toBe(400)
        ->and(Controller::clientIp(Request::create('/x', 'POST', [], [], [], ['HTTP_X_AA_CLIENT_IP' => 'evil'])))->toBeNull();
});

it('registers the sApi routes with their JWT scopes when sApi is present', function () {
    require_once aanalyticsPath('tests/stubs/SApi.php');
    $router = new Router(new Dispatcher($this->app), $this->app);
    $this->app['config']->set(Config::KEY . '.api.scopes.security', 'ops:security');

    (new AnalyticsRoutes())->register($router);
    (new SecurityRoutes())->register($router);
    $routes = [];

    foreach ($router->getRoutes() as $route) {
        $routes[implode('|', $route->methods()) . ' ' . $route->uri()] = $route->gatherMiddleware();
    }

    expect($routes)->toBe([
        'GET|HEAD analytics/v1/stats' => ['sapi.jwt:analytics:read'],
        'GET|HEAD analytics/v1/vitals' => ['sapi.jwt:analytics:read'],
        'POST analytics/v1/ingest' => ['sapi.jwt:analytics:ingest'],
        'GET|HEAD security/v1/actors' => ['sapi.jwt:ops:security'],
    ]);

    $this->app['config']->set(Config::KEY . '.api.scopes.read', 'bad scope!');
    expect(Config::apiScope('read'))->toBe('analytics:read');
});

it('announces both route providers to sApi without requiring it', function () {
    $manifest = json_decode(file_get_contents(aanalyticsPath('composer.json')), true);

    expect($manifest['extra']['sapi']['route_providers'])->toBe([
        ['class' => AnalyticsRoutes::class, 'endpoint' => 'analytics', 'version' => ''],
        ['class' => SecurityRoutes::class, 'endpoint' => 'security', 'version' => ''],
    ])
        ->and($manifest['suggest'])->toHaveKey('seiger/sapi')
        ->and($manifest['require'])->not->toHaveKey('seiger/sapi');
});

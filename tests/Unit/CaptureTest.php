<?php

use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Capture\Beacon;
use Elcreator\aAnalytics\Capture\Injector;
use Elcreator\aAnalytics\Capture\ServerCapture;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

const AANALYTICS_PAGE = "<!DOCTYPE html>\n<html><head><title>t</title></head><body><p>x</p></body></html>";

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->events = new Dispatcher($this->app);
    $this->app->instance('events', $this->events);
    $this->router = new Router($this->events, $this->app);
    $this->app->instance('router', $this->router);

    (new aAnalyticsServiceProvider($this->app))->boot();
});

/** Bind a page request the way the core does before the parser runs. */
function aanalyticsPageRequest(string $uri = 'http://example.com/shoes/?utm_source=news&token=s3cret', array $server = []): Request
{
    $request = Request::create($uri, 'GET', [], [], [], $server + [
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/133.0',
        'HTTP_REFERER' => 'https://www.google.com/search?q=x',
        'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9',
    ]);
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    return $request;
}

function aanalyticsPrerender(Dispatcher $events, string $html, int $docId = 7): string
{
    evo()->documentIdentifier = $docId;
    evo()->documentOutput = $html;
    $events->dispatch('evolution.OnWebPagePrerender', [['documentOutput' => evo()->documentOutput]]);

    return evo()->documentOutput;
}

function aanalyticsResponds(int|false $status): void
{
    ServerCapture::$status = static fn () => $status;
}

// --- beacon tag and injection ---

it('renders one tag with the doc id, the collector path and a cache-busting version', function () {
    $dl = implode(' ', Config::DOWNLOAD_EXTENSIONS);

    expect(Beacon::tag(42))->toBe('<script defer src="/assets/e.js?v=' . Beacon::version() . '" data-e="/_e" data-d="42" data-dl="' . $dl . '" data-v="/assets/v.js?v=' . Beacon::version(Beacon::vitalsFile()) . '" data-vs="0.25"></script>');

    $this->app['config']->set(Config::KEY . '.events', ['downloads' => ['.PDF', 'bad ext', 'zip'], 'auto' => false]);

    expect(Beacon::tag(42))->toBe('<script defer src="/assets/e.js?v=' . Beacon::version() . '" data-e="/_e" data-d="42" data-dl="pdf zip" data-na="1" data-v="/assets/v.js?v=' . Beacon::version(Beacon::vitalsFile()) . '" data-vs="0.25"></script>');

    $this->app['config']->set(Config::KEY . '.events', ['downloads' => []]);

    expect(Beacon::tag(42))->not->toContain('data-dl')->not->toContain('data-na');

    $this->app['config']->set(Config::KEY . '.beacon.spa', true);
    AanalyticsTestCore::$config['base_url'] = '/sub/';

    expect(Beacon::tag(1))->toContain('src="/sub/assets/e.js?v=')
        ->and(Beacon::tag(1))->toContain('data-e="/sub/_e"')
        ->and(Beacon::tag(1))->toContain('data-spa="1"')
        ->and(Beacon::tag(1))->toContain('data-v="/sub/assets/v.js?v=');

    $this->app['config']->set(Config::KEY . '.vitals.sample', 0.1);
    expect(Beacon::tag(1))->toContain('data-vs="0.1"');

    $this->app['config']->set(Config::KEY . '.vitals.sample', 0);
    expect(Beacon::tag(1))->not->toContain('data-v');

    $this->app['config']->set(Config::KEY . '.vitals', ['enable' => false, 'sample' => 1]);
    expect(Beacon::tag(1))->not->toContain('data-v');
});

it('takes the install path from MODX_BASE_URL, not from a base_url a language plugin localized', function () {
    expect(Beacon::installPath('/', '/en/'))->toBe('')
        ->and(Beacon::installPath('/sub/', '/sub/en/'))->toBe('/sub')
        ->and(Beacon::installPath(null, '/sub/'))->toBe('/sub')
        ->and(Beacon::installPath(null, ''))->toBe('');
});

it('injects the tag once, before the last </body>', function () {
    $html = "<html><body><script>var s = '</body>';</script><p>x</p></body></html>";

    $once = Injector::inject($html, 5, 'text/html; charset=UTF-8');
    $twice = Injector::inject($once, 5, 'text/html');

    expect(substr_count($once, '/assets/e.js'))->toBe(1)
        ->and($once)->toEndWith(Beacon::tag(5) . '</body></html>')
        ->and($twice)->toBe($once);
});

it('leaves a page alone that already carries the tag from the snippet or a layout', function () {
    $html = '<html><body>' . Beacon::tag(3) . '</body></html>';

    expect(Injector::inject($html, 3, 'text/html'))->toBe($html);
});

it('never touches JSON, other types or a body without </body>', function () {
    $json = '{"html": "<body></body>"}';

    expect(Injector::inject($json, 1, 'application/json'))->toBe($json)
        ->and(Injector::inject($json, 1, 'text/html'))->toBe($json)
        ->and(Injector::inject('[1, "</body>"]', 1, 'text/html'))->toBe('[1, "</body>"]')
        ->and(Injector::inject('<rss></body></rss>', 1, 'application/rss+xml'))->toBe('<rss></body></rss>')
        ->and(Injector::inject('<p>fragment</p>', 1, 'text/html'))->toBe('<p>fragment</p>');
});

it('leaves the tag out for a manager, and takes a cached snippet tag out', function () {
    // Only the aa() stub is added, so page scripts calling aa() do not fail for managers.
    $withStub = str_replace('</head>', Beacon::STUB . '</head>', AANALYTICS_PAGE);

    expect(Injector::inject(AANALYTICS_PAGE, 1, 'text/html', true))->toBe($withStub);

    $cached = str_replace('</body>', Beacon::tag(1) . '</body>', AANALYTICS_PAGE);

    expect(Injector::inject($cached, 1, 'text/html', true))->toBe($withStub);
});

it('injects on OnWebPagePrerender with the current document id', function () {
    $out = aanalyticsPrerender($this->events, AANALYTICS_PAGE, 9);

    expect($out)->toContain(Beacon::tag(9) . '</body>');
});

it('skips JSON documents by their content type on OnWebPagePrerender', function () {
    evo()->contentTypes = [9 => 'application/json'];

    expect(aanalyticsPrerender($this->events, AANALYTICS_PAGE, 9))->toBe(AANALYTICS_PAGE);

    evo()->contentTypes = [];
    evo()->documentObject = ['contentType' => 'text/xml'];

    expect(aanalyticsPrerender($this->events, AANALYTICS_PAGE, 9))->toBe(AANALYTICS_PAGE);
});

it('skips signed-in managers unless configured otherwise, and honours inject off', function () {
    AanalyticsTestCore::$manager = 1;

    expect(aanalyticsPrerender($this->events, AANALYTICS_PAGE))->toBe(str_replace('</head>', Beacon::STUB . '</head>', AANALYTICS_PAGE));

    $this->app['config']->set(Config::KEY . '.beacon.skip_managers', false);

    expect(aanalyticsPrerender($this->events, AANALYTICS_PAGE))->toContain('/assets/e.js');

    $this->app['config']->set(Config::KEY . '.beacon.inject', false);

    expect(aanalyticsPrerender($this->events, AANALYTICS_PAGE))->toBe(AANALYTICS_PAGE);
});

it('registers the aaBeacon snippet', function () {
    evo()->documentIdentifier = 4;
    $snippet = $this->app->snippets['aaBeacon'];

    expect($snippet())->toBe(Beacon::tag(4))
        ->and($snippet(['id' => '11']))->toBe(Beacon::tag(11));
});

it('compiles the @aaBeacon Blade directive, whether Blade is built before or after boot', function () {
    $compiler = fn () => new Illuminate\View\Compilers\BladeCompiler(new Illuminate\Filesystem\Filesystem(), sys_get_temp_dir());

    $this->app->singleton('blade.compiler', $compiler);
    (new aAnalyticsServiceProvider($this->app))->boot();
    $late = $this->app->make('blade.compiler')->compileString('<body>@aaBeacon</body>');

    aanalyticsBoot();
    $this->app = Illuminate\Container\Container::getInstance();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->app->instance('blade.compiler', $compiler());
    (new aAnalyticsServiceProvider($this->app))->boot();
    $early = $this->app->make('blade.compiler')->compileString('@aaBeacon($id)');

    evo()->documentIdentifier = 6;
    $id = 8;

    expect($late)->toBe('<body><?php echo \\' . Beacon::class . '::tag(); ?></body>')
        ->and((function () use ($early, $id) {
            ob_start();
            eval('?>' . $early);

            return ob_get_clean();
        })())->toBe(Beacon::tag(8));
});

it('gives aLatteX the {aaBeacon} tag and function', function () {
    $latte = dirname(aanalyticsPath(), 1) . '/aLatteX/vendor/latte/latte/src/Latte';

    if (!class_exists('Latte\Engine')) {
        if (!is_dir($latte)) {
            $this->markTestSkipped('Latte is not installed next to this package.');
        }

        // Latte's composer map is a classmap (several classes share a file): build one.
        $map = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($latte, FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = file_get_contents((string) $file);
            $namespace = preg_match('/^namespace\s+([\w\\\\]+);/m', $code, $m) === 1 ? $m[1] . '\\' : '';

            preg_match_all('/^(?:\/\*\w+\*\/\s*)?(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $code, $found);

            foreach ($found[1] as $name) {
                $map[$namespace . $name] = (string) $file;
            }
        }

        spl_autoload_register(static function (string $class) use ($map): void {
            if (isset($map[$class])) {
                require_once $map[$class];
            }
        });
    }

    if (!class_exists('Elcreator\aLatteX\LattexEngine')) {
        eval('namespace Elcreator\aLatteX; class LattexEngine { public array $extensions = []; public function addExtension($e): void { $this->extensions[] = $e; } }');
    }

    $this->app->singleton(aAnalyticsServiceProvider::LATTE_ENGINE, fn () => new Elcreator\aLatteX\LattexEngine());
    (new aAnalyticsServiceProvider($this->app))->boot();
    $extensions = $this->app->make(aAnalyticsServiceProvider::LATTE_ENGINE)->extensions;

    expect($extensions)->toHaveCount(1)
        ->and($extensions[0])->toBeInstanceOf(Elcreator\aAnalytics\Capture\LatteExtension::class);

    $engine = new Latte\Engine();
    $engine->setLoader(new Latte\Loaders\StringLoader());
    $engine->addExtension($extensions[0]);
    evo()->documentIdentifier = 3;

    expect($engine->renderToString('<body>{aaBeacon}</body>'))->toBe('<body>' . Beacon::tag(3) . '</body>')
        ->and($engine->renderToString('{aaBeacon(5)}'))->toBe(Beacon::tag(5));
});

// --- the script ---

it('keeps e.js within 2 KB gzipped as served', function () {
    $source = Beacon::source(Beacon::file());

    expect(strlen(gzencode($source, 9)))->toBeLessThanOrEqual(2048);
});

it('puts the aa() stub before </head> once, for managers too, and never strips it', function () {
    $page = '<html><head><title>x</title></head><body><button onclick="aa(\'event\', \'b\')">b</button></body></html>';
    $visitor = Injector::inject($page, 3, 'text/html');
    $manager = Injector::inject(str_replace('</body>', Beacon::tag(3) . '</body>', $page), 3, 'text/html', true);

    expect($visitor)->toContain('<title>x</title>' . Beacon::STUB . '</head>')
        ->and(substr_count($visitor, Beacon::STUB))->toBe(1)
        ->and($visitor)->toContain(Beacon::tag(3) . '</body>')
        ->and(Injector::inject($visitor, 3, 'text/html'))->toBe($visitor)
        ->and($manager)->toContain(Beacon::STUB . '</head>')
        ->and(Beacon::present($manager))->toBeFalse()
        ->and(Injector::inject('<body>no head</body>', 3, 'text/html'))->not->toContain(Beacon::STUB);

    $this->app['config']->set(Config::KEY . '.beacon.stub', false);

    expect(Injector::inject($page, 3, 'text/html'))->not->toContain(Beacon::STUB);
});

it('offers the event API, automatic events and the stub queue in e.js', function () {
    $source = file_get_contents(Beacon::file());

    expect($source)->toContain("k: 'ev'")
        ->toContain("ev('download', { url:")
        ->toContain("ev('outbound', { url: a.host + a.pathname })")
        ->toContain("ev(p.slice(0, -1))")
        ->toContain("getAttribute('data-aa-form')")
        ->toContain('w.aa.q')
        ->toContain("data-dl")
        ->toContain("data-na")
        ->and(Beacon::STUB)->toContain('window.aa.q');
});

it('speaks the collector wire format and uses no blocklisted words', function () {
    $source = file_get_contents(Beacon::file());

    expect($source)->toContain("k: 'pv'")
        ->toContain("k: 'en', pid: pid, e: ms, p: top")
        ->toContain('sendBeacon')
        ->toContain('data-spa')
        ->toContain('o.dnt = true')
        ->toContain('o.gpc = true')
        ->not->toMatch('/analytics\(|track\(|collect\(|document\.cookie|localStorage/i');
});

it('serves e.js on a bare GET route with long caching for the current version and 304 on the ETag', function () {
    $route = $this->router->getRoutes()->getByName(Elcreator\aAnalytics\Http\ScriptController::ROUTE);

    expect($route->uri())->toBe('assets/e.js')
        ->and($route->gatherMiddleware())->toBe([]);

    $get = function (string $uri, array $server = []) {
        $request = Request::create($uri, 'GET', [], [], [], $server);
        $this->app->instance(Request::class, $request);
        $this->app->alias(Request::class, 'request');

        return $this->router->dispatch($request);
    };
    $current = $get('http://example.com/assets/e.js?v=' . Beacon::version());
    $plain = $get('http://example.com/assets/e.js');
    $etag = $current->headers->get('ETag');
    $cached = $get('http://example.com/assets/e.js', ['HTTP_IF_NONE_MATCH' => $etag]);

    expect($current->getStatusCode())->toBe(200)
        ->and($current->getContent())->toBe(Beacon::source(Beacon::file()))
        ->and($current->headers->get('Content-Type'))->toContain('application/javascript')
        ->and($current->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and($current->headers->get('Cache-Control'))->toContain('public')
        ->and($current->headers->getCookies())->toBe([])
        ->and($plain->headers->get('Cache-Control'))->toContain('max-age=3600')
        ->and($cached->getStatusCode())->toBe(304)
        ->and($cached->getContent())->toBe('');
});

// --- server hits and 404 ---

it('records no server hit for a signed-in manager, who gets no beacon either', function () {
    aanalyticsPageRequest();
    aanalyticsResponds(200);
    AanalyticsTestCore::$manager = 1;
    evo()->documentIdentifier = 12;

    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(0);
});

it('records one source=server hit after the response, with no query before it', function () {
    aanalyticsPageRequest();
    aanalyticsResponds(200);
    Capsule::connection()->enableQueryLog();

    evo()->documentIdentifier = 12;
    $this->events->dispatch('evolution.OnWebPageInit', [[]]);

    expect(Capsule::connection()->getQueryLog())->toBe([])
        ->and(Capsule::table('aa_hits')->count())->toBe(0);

    aanalyticsRunDeferred();
    $hit = Capsule::table('aa_hits')->first();

    expect(Capsule::table('aa_hits')->count())->toBe(1)
        ->and($hit->source)->toBe('server')
        ->and((int) $hit->status)->toBe(200)
        ->and((int) $hit->doc_id)->toBe(12)
        ->and($hit->path)->toBe('/shoes/')
        ->and($hit->query_redacted)->not->toContain('s3cret')
        ->and($hit->utm_source)->toBe('news')
        ->and($hit->ref_host)->toBe('www.google.com')
        ->and($hit->browser)->toBe('Firefox')
        ->and($hit->lang)->toBe('de-DE')
        ->and($hit->beacon)->toBeNull()
        ->and(strlen($hit->visitor))->toBe(8)
        ->and($hit->session)->toBeNull()
        ->and(Capsule::table('aa_beacons')->count())->toBe(0)
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(0);
});

it('writes every server hit: no beacon id means no claim to collide on', function () {
    aanalyticsResponds(200);

    foreach ([1, 2] as $id) {
        aanalyticsPageRequest();
        evo()->documentIdentifier = $id;
        $this->events->dispatch('evolution.OnWebPageInit', [[]]);
        aanalyticsRunDeferred();
    }

    expect(Capsule::table('aa_hits')->pluck('doc_id')->map(fn ($v) => (int) $v)->all())->toBe([1, 2]);
});

it('records a real 404 once, even when the document hit was noted first', function () {
    aanalyticsPageRequest('http://example.com/missing/page');
    aanalyticsResponds(404);

    evo()->documentIdentifier = 12;
    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    $this->events->dispatch('evolution.OnPageNotFound', [[]]);
    aanalyticsRunDeferred();

    $hit = Capsule::table('aa_hits')->first();

    expect(Capsule::table('aa_hits')->count())->toBe(1)
        ->and((int) $hit->status)->toBe(404)
        ->and((int) $hit->doc_id)->toBe(0)
        ->and($hit->path)->toBe('/missing/page')
        ->and($hit->source)->toBe('server');
});

it('does not count a 404 when a router on OnPageNotFound answered 301 or 200', function (int $status) {
    aanalyticsPageRequest('http://example.com/old-url');
    aanalyticsResponds($status);

    $listener = $this->events->dispatch('evolution.OnPageNotFound', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(0)
        ->and($listener)->not->toContain(false);
})->with([301, 200]);

it('never samples 404s away, and samples document hits', function () {
    $this->app['config']->set(Config::KEY . '.server_hits.sample', 0.25);
    ServerCapture::$random = static fn () => 0.5;
    aanalyticsResponds(200);
    aanalyticsPageRequest();

    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(0);

    ServerCapture::$random = static fn () => 0.1;
    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(1);

    $this->app['config']->set(Config::KEY . '.server_hits.sample', 0);
    aanalyticsResponds(404);
    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    $this->events->dispatch('evolution.OnPageNotFound', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->where('status', 404)->count())->toBe(1);
});

it('keeps server hits for security only when aCloudflare reports an edge-cached site', function () {
    $this->app->instance('acloudflare.edge', new class {
        public function contractVersion(): int
        {
            return 1;
        }

        public function htmlEdgeCached(): bool
        {
            return true;
        }
    });
    aanalyticsPageRequest();
    aanalyticsResponds(200);

    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    aanalyticsResponds(404);
    $this->events->dispatch('evolution.OnPageNotFound', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->orderBy('id')->pluck('source')->all())->toBe(['security', 'server']);
});

it('counts server hits normally when the edge does not cache HTML', function () {
    $this->app->instance('acloudflare.edge', new class {
        public function contractVersion(): int
        {
            return 1;
        }

        public function htmlEdgeCached(): bool
        {
            return false;
        }
    });
    aanalyticsPageRequest();
    aanalyticsResponds(200);

    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->value('source'))->toBe('server');
});

it('applies DNT and GPC to server hits', function () {
    aanalyticsResponds(200);
    aanalyticsPageRequest('http://example.com/', ['HTTP_DNT' => '1']);
    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->value('visitor'))->toBeNull();

    $this->app['config']->set(Config::KEY . '.privacy.gpc', 'drop');
    aanalyticsPageRequest('http://example.com/', ['HTTP_SEC_GPC' => '1']);
    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(1);
});

it('records nothing when server hits and 404 capture are off', function () {
    $this->app['config']->set(Config::KEY . '.server_hits.enable', false);
    $this->app['config']->set(Config::KEY . '.not_found', false);
    aanalyticsPageRequest();
    aanalyticsResponds(404);

    $this->events->dispatch('evolution.OnWebPageInit', [[]]);
    $this->events->dispatch('evolution.OnPageNotFound', [[]]);
    aanalyticsRunDeferred();

    expect(Capsule::table('aa_hits')->count())->toBe(0);
});

it('registers no capture in a console', function () {
    $app = aanalyticsBoot();
    $app->console = true;
    $app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $events = new Dispatcher($app);
    $app->instance('events', $events);
    $router = new Router($events, $app);
    $app->instance('router', $router);

    (new aAnalyticsServiceProvider($app))->boot();

    expect($events->hasListeners('evolution.OnWebPagePrerender'))->toBeFalse()
        ->and($router->getRoutes()->getByName(Elcreator\aAnalytics\Http\ScriptController::ROUTE))->toBeNull()
        ->and($app->snippets)->toBe([]);
});

it('clamps the server hit sample rate and falls back on garbage', function () {
    $rate = function ($value) {
        $this->app['config']->set(Config::KEY . '.server_hits.sample', $value);

        return Config::serverHitSample();
    };

    expect($rate(2))->toBe(1.0)
        ->and($rate(-1))->toBe(0.0)
        ->and($rate('0.5'))->toBe(0.5)
        ->and($rate('lots'))->toBe(1.0);
});

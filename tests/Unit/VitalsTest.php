<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Capture\Beacon;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Http\ScriptController;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Reports\Vitals;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Documents;
use Elcreator\aAnalytics\Support\WebVitals;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    Documents::reset();
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
});

/** One raw vitals sample with neutral defaults; the rating follows the thresholds unless given. */
function aanalyticsVital(array $row): void
{
    $row += ['ts' => '2026-12-09 10:00:00', 'site_key' => 'default', 'doc_id' => 5, 'path' => '/poster', 'metric' => 'LCP', 'value' => 1000.0, 'device' => 'desktop'];
    $row['rating'] ??= WebVitals::rating($row['metric'], (float) $row['value']);

    if (is_array($row['attribution'] ?? null)) {
        $row['attribution'] = json_encode($row['attribution'], JSON_UNESCAPED_SLASHES);
    }

    Capsule::table('aa_vitals')->insert($row);
}

/**
 * 2026-12-09 on the poster page (doc 5): desktop LCP 1000, 2000, 3000, 5000 (p75 = 3000, rank 3
 * of 4) and mobile LCP 4200, 4400, 6000, 2600, 4800 (p75 = 4800, rank 4 of 5); all nine pooled:
 * 1000 2000 2600 3000 4200 4400 4800 5000 6000, p75 = 4800 (rank 7 of 9). The poster PNG is the
 * LCP element of seven loads, a heading of two. Plus the home page (doc 1), a CLS sample, another
 * day and another site, which must stay out of the poster rows.
 */
function aanalyticsVitalsFixture(): void
{
    $png = ['el' => 'img', 'url' => '/assets/poster.png', 'bytes' => 2516582, 'w' => 300, 'h' => 420, 'nw' => 3000];

    foreach ([1000, 2000, 3000, 5000] as $i => $value) {
        aanalyticsVital(['value' => $value, 'attribution' => $i === 0 ? ['el' => 'text'] : $png]);
    }

    foreach ([4200, 4400, 6000, 2600, 4800] as $i => $value) {
        aanalyticsVital(['value' => $value, 'device' => 'mobile', 'attribution' => $i === 4 ? ['el' => 'text'] : ['w' => 280 + $i] + $png]);
    }

    aanalyticsVital(['doc_id' => 1, 'path' => '/', 'value' => 900, 'attribution' => ['el' => 'img', 'url' => '/assets/logo.png', 'bytes' => 5000, 'w' => 120]]);
    aanalyticsVital(['metric' => 'CLS', 'value' => 0.3]);
    aanalyticsVital(['ts' => '2026-12-08 23:59:59', 'value' => 9000]);
    aanalyticsVital(['site_key' => 'shop', 'value' => 9500]);
}

/** @return array<string, object> rollup rows of a day, keyed metric|device|doc|path */
function aanalyticsVitalRows(string $day, string $site = 'default'): array
{
    $rows = [];

    foreach (Capsule::table('aa_vitals_daily')->where('day', $day)->where('site_key', $site)->get() as $row) {
        $rows[$row->metric . '|' . $row->device . '|' . $row->doc_id . '|' . $row->path] = $row;
    }

    return $rows;
}

// --- p75 and ratings -----------------------------------------------------------------------

it('computes the nearest-rank p75 on fixed samples', function () {
    expect(WebVitals::p75([]))->toBeNull()
        ->and(WebVitals::p75([1234]))->toBe(1234.0)
        ->and(WebVitals::p75([4, 1, 3, 2]))->toBe(3.0)
        ->and(WebVitals::p75([10, 50, 20, 40, 30]))->toBe(40.0)
        ->and(WebVitals::p75([5, 5, 5, 9]))->toBe(5.0)
        ->and(WebVitals::p75(range(1, 100)))->toBe(75.0)
        ->and(WebVitals::p75([0.05, 0.31, 0.12, 0.2]))->toBe(0.2);
});

it('rates by the published thresholds, the boundary still in the better band', function () {
    expect(WebVitals::rating('LCP', 2500))->toBe('good')
        ->and(WebVitals::rating('LCP', 2501))->toBe('needs-improvement')
        ->and(WebVitals::rating('LCP', 4001))->toBe('poor')
        ->and(WebVitals::rating('INP', 200))->toBe('good')
        ->and(WebVitals::rating('INP', 500))->toBe('needs-improvement')
        ->and(WebVitals::rating('CLS', 0.1))->toBe('good')
        ->and(WebVitals::rating('CLS', 0.26))->toBe('poor')
        ->and(WebVitals::rating('FCP', 3000.5))->toBe('poor')
        ->and(WebVitals::rating('TTFB', 801))->toBe('needs-improvement');
});

it('keeps only the known attribution keys, without query strings', function () {
    expect(WebVitals::attribution('LCP', ['el' => 'IMG', 'url' => 'https://cdn.test/p.png?token=abc#x', 'bytes' => 2400000.4, 'w' => 300, 'h' => 0, 'nw' => 3000, 'evil' => 'x']))
        ->toBe(['el' => 'img', 'url' => 'https://cdn.test/p.png', 'bytes' => 2400000, 'w' => 300, 'nw' => 3000])
        ->and(WebVitals::attribution('LCP', ['el' => 'div', 'url' => '/bg.jpg']))->toBe(['el' => 'background', 'url' => '/bg.jpg'])
        ->and(WebVitals::attribution('LCP', ['el' => 'img', 'url' => 'data:image/png;base64,AAAA']))->toBe(['el' => 'img', 'url' => 'data:'])
        ->and(WebVitals::attribution('LCP', ['el' => 'h1', 'url' => '']))->toBe(['el' => 'text'])
        ->and(WebVitals::attribution('LCP', ['el' => 'img', 'url' => 'javascript:alert(1)']))->toBe(['el' => 'text'])
        ->and(WebVitals::attribution('INP', ['sel' => 'main>button#buy', 'ev' => 'pointerdown', 'url' => '/x']))->toBe(['sel' => 'main>button#buy', 'ev' => 'pointerdown'])
        ->and(WebVitals::attribution('INP', ['ev' => 'Bad Event']))->toBeNull()
        ->and(WebVitals::attribution('CLS', ['el' => 'img']))->toBeNull()
        ->and(WebVitals::attribution('LCP', null))->toBeNull();
});

// --- intake --------------------------------------------------------------------------------

function aanalyticsVitalsPost(Router $router, array $items, string $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'): Symfony\Component\HttpFoundation\Response
{
    $request = Request::create('http://example.com/_e', 'POST', [], [], [], [
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_ORIGIN' => 'http://example.com',
        'HTTP_USER_AGENT' => $ua,
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
    ], json_encode($items));
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    $response = $router->dispatch($request);
    aanalyticsRunDeferred();

    return $response;
}

function aanalyticsVitalsRouter($app): Router
{
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    (new aAnalyticsServiceProvider($app))->boot();

    return $router;
}

it('accepts the array v.js sends: one row per metric, rated on the server, attribution cleaned', function () {
    $router = aanalyticsVitalsRouter($this->app);

    $response = aanalyticsVitalsPost($router, [
        ['id' => 'lr2x0abcdefgh', 'k' => 'vi', 'd' => 5, 'u' => '/poster?ref=mail', 'm' => 'LCP', 'v' => 4321.5, 'rt' => 'good',
            'at' => ['el' => 'img', 'url' => '/assets/poster.png?sig=secret', 'bytes' => 2516582, 'w' => 300, 'h' => 420, 'nw' => 3000, 'x' => 1], 'dnt' => false, 'gpc' => false],
        ['id' => 'lr2x1abcdefgh', 'k' => 'vi', 'd' => 5, 'u' => '/poster', 'm' => 'INP', 'v' => 180, 'at' => ['sel' => 'div.buy>button', 'ev' => 'click']],
        ['id' => 'lr2x2abcdefgh', 'k' => 'vi', 'd' => 5, 'u' => '/poster', 'm' => 'CLS', 'v' => 0.31, 'at' => ['el' => 'img']],
        ['id' => 'lr2x3abcdefgh', 'k' => 'vi', 'd' => 5, 'u' => '/poster', 'm' => 'XYZ', 'v' => 1],
        ['id' => 'lr2x4abcdefgh', 'k' => 'vi', 'd' => 5, 'u' => '/poster', 'm' => 'TTFB', 'v' => -5],
    ]);

    $rows = Capsule::table('aa_vitals')->orderBy('id')->get()->keyBy('metric');

    expect($response->getStatusCode())->toBeLessThan(300)
        ->and($rows->keys()->all())->toBe(['LCP', 'INP', 'CLS'])
        ->and($rows['LCP']->rating)->toBe('poor')
        ->and($rows['LCP']->path)->toBe('/poster')
        ->and($rows['LCP']->device)->toBe('desktop')
        ->and((int) $rows['LCP']->doc_id)->toBe(5)
        ->and(json_decode($rows['LCP']->attribution, true))->toBe(['el' => 'img', 'url' => '/assets/poster.png', 'bytes' => 2516582, 'w' => 300, 'h' => 420, 'nw' => 3000])
        ->and(json_decode($rows['INP']->attribution, true))->toBe(['sel' => 'div.buy>button', 'ev' => 'click'])
        ->and($rows['INP']->rating)->toBe('good')
        ->and($rows['CLS']->attribution)->toBeNull()
        ->and($rows['CLS']->rating)->toBe('poor');
});

it('drops vitals of bots and when vitals are turned off', function () {
    $router = aanalyticsVitalsRouter($this->app);
    $item = ['id' => 'lr2x0abcdefgh', 'k' => 'vi', 'd' => 5, 'u' => '/poster', 'm' => 'LCP', 'v' => 1000];

    aanalyticsVitalsPost($router, [$item], 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
    $this->app['config']->set(Config::KEY . '.vitals.enable', false);
    aanalyticsVitalsPost($router, [['id' => 'lr2x9abcdefgh'] + $item]);

    expect(Capsule::table('aa_vitals')->count())->toBe(0);
});

// --- rollup --------------------------------------------------------------------------------

it('rolls up exact p75 per metric, device and page, per page, per device and for the site', function () {
    aanalyticsVitalsFixture();

    (new Runner())->run();
    $rows = aanalyticsVitalRows('2026-12-09');

    expect((float) $rows['LCP|desktop|5|/poster']->p75)->toBe(3000.0)
        ->and((int) $rows['LCP|desktop|5|/poster']->samples)->toBe(4)
        ->and((float) $rows['LCP|mobile|5|/poster']->p75)->toBe(4800.0)
        ->and((float) $rows['LCP|*|5|/poster']->p75)->toBe(4800.0)
        ->and((int) $rows['LCP|*|5|/poster']->samples)->toBe(9)
        ->and([(int) $rows['LCP|*|5|/poster']->good, (int) $rows['LCP|*|5|/poster']->needs_improvement, (int) $rows['LCP|*|5|/poster']->poor])->toBe([2, 2, 5])
        // Desktop over the site adds the home page's 900: 900 1000 2000 3000 5000 -> rank 4.
        ->and((float) $rows['LCP|desktop|0|*']->p75)->toBe(3000.0)
        ->and((int) $rows['LCP|*|0|*']->samples)->toBe(10)
        ->and((float) $rows['LCP|*|0|*']->p75)->toBe(4800.0)
        ->and((float) $rows['CLS|*|0|*']->p75)->toBe(0.3)
        ->and($rows['LCP|*|5|/poster']->resource)->toBe('/assets/poster.png')
        ->and($rows['LCP|*|5|/poster']->element)->toBe('img')
        ->and((int) $rows['LCP|*|5|/poster']->bytes)->toBe(2516582)
        // Median rendered width of the seven PNG loads: 280 281 282 283 300 300 300.
        ->and((int) $rows['LCP|*|5|/poster']->width)->toBe(283)
        ->and((int) $rows['LCP|*|5|/poster']->natural_width)->toBe(3000)
        ->and($rows['LCP|*|0|*']->resource)->toBe('')
        ->and((float) aanalyticsVitalRows('2026-12-08')['LCP|*|0|*']->p75)->toBe(9000.0)
        ->and((float) aanalyticsVitalRows('2026-12-09', 'shop')['LCP|*|0|*']->p75)->toBe(9500.0);
});

it('rolls up a day that has only vitals, and a second pass changes nothing', function () {
    aanalyticsVital(['ts' => '2026-12-05 08:00:00', 'value' => 1500]);

    $runner = new Runner();
    $runner->run();
    $first = Capsule::table('aa_vitals_daily')->orderBy('id')->get()->map(fn ($r) => array_diff_key((array) $r, ['id' => 1]))->all();
    $runner->run();
    $second = Capsule::table('aa_vitals_daily')->orderBy('id')->get()->map(fn ($r) => array_diff_key((array) $r, ['id' => 1]))->all();

    expect($first)->toHaveCount(4)
        ->and($second)->toEqual($first)
        ->and((int) Capsule::table('aa_rollup_state')->where('name', 'vitals')->value('last_id'))->toBe((int) Capsule::table('aa_vitals')->max('id'));
});

it('agrees with the contract summary on the same samples', function () {
    aanalyticsVitalsFixture();
    (new Runner())->run();

    $summary = (new Signals('default'))->vitalsSummary(5);
    $pooled = Vitals::pool('default', '2026-11-12', '2026-12-10', 'LCP');

    // The contract reads the last 28 days: the 9000 of 2026-12-08 is in, so 10 samples, rank 8.
    expect($summary['LCP'])->toBe(5000.0)
        ->and(WebVitals::p75($pooled['pages']["5\0/poster"]['values']))->toBe($summary['LCP'])
        ->and($summary['CLS'])->toBe(0.3);
});

// --- reports -------------------------------------------------------------------------------

function aanalyticsVitalsSite(): void
{
    $schema = Capsule::schema();
    $schema->create('site_content', function (Blueprint $t) {
        $t->increments('id');
        $t->string('pagetitle')->default('');
        $t->string('alias')->default('');
        $t->integer('parent')->default(0);
        $t->integer('template')->default(0);
    });
    $schema->create('site_templates', function (Blueprint $t) {
        $t->increments('id');
        $t->string('templatename');
    });
    Capsule::table('site_content')->insert([
        ['id' => 1, 'pagetitle' => 'Home', 'alias' => 'index', 'template' => 1],
        ['id' => 5, 'pagetitle' => 'Poster', 'alias' => 'poster', 'template' => 3],
    ]);
    Capsule::table('site_templates')->insert([['id' => 1, 'templatename' => 'Page'], ['id' => 3, 'templatename' => 'Product']]);
}

it('reports pooled p75 by document, template and device, worst pages and images slowing pages', function () {
    aanalyticsVitalsFixture();
    aanalyticsVitalsSite();
    (new Runner())->run();
    $this->app['config']->set(Config::KEY . '.vitals.min_samples', 2);

    $period = Period::make('7d');
    $report = Vitals::build(new Query('default'), $period);

    expect($report['metric'])->toBe('LCP')
        ->and($report['clamped'])->toBeFalse()
        // 2026-12-08 9000, nine poster loads, the home page 900: 11 samples, rank 9.
        ->and($report['summary']['LCP'])->toMatchArray(['p75' => 5000.0, 'samples' => 11, 'rating' => 'poor'])
        ->and($report['summary']['INP']['p75'])->toBeNull()
        ->and($report['groups'][0])->toMatchArray(['key' => '5', 'label' => 'Poster', 'p75' => 5000.0, 'samples' => 10])
        ->and(Vitals::build(new Query('default'), $period, 'LCP', null, 'template')['groups'][0])->toMatchArray(['label' => 'Product', 'p75' => 5000.0])
        ->and(array_column(Vitals::build(new Query('default'), $period, 'LCP', null, 'device')['groups'], 'p75', 'key'))->toBe(['desktop' => 5000.0, 'mobile' => 4800.0])
        ->and(Vitals::build(new Query('default'), $period, 'LCP', 'mobile')['summary']['LCP']['samples'])->toBe(5)
        ->and($report['worst'][0])->toMatchArray(['doc_id' => 5, 'path' => '/poster', 'p75' => 5000.0, 'rating' => 'poor'])
        ->and($report['worst'][0]['lcp'])->toMatchArray(['element' => 'img', 'resource' => '/assets/poster.png', 'bytes' => 2516582])
        ->and(count($report['worst']))->toBe(1)
        ->and($report['images'])->toHaveCount(1)
        ->and($report['images'][0])->toMatchArray(['url' => '/assets/poster.png', 'slow' => 6, 'samples' => 7, 'pages' => 1, 'width' => 283, 'natural_width' => 3000, 'actions' => []])
        ->and($report['trend']['days'])->toHaveCount(7)
        ->and($report['trend']['p75'][5])->toBe(4800.0)
        ->and($report['trend']['p75'][4])->toBe(9000.0)
        ->and($report['trend']['p75'][0])->toBeNull();
});

it('offers cfImage with aCloudflare and clamps pooled figures to the raw retention', function () {
    aanalyticsVitalsFixture();
    $this->app['config']->set(Config::KEY . '.vitals.min_samples', 2);
    $this->app->instance(Edge::BINDING, new class () {
        public function contractVersion(): int
        {
            return 1;
        }
    });

    $report = Vitals::build(new Query('default'), Period::make('90d'));

    expect($report['clamped'])->toBeTrue()
        ->and($report['from'])->toBe(Runner::floor())
        ->and($report['cloudflare'])->toContain('/modules/' . md5('aCloudflare'))
        ->and($report['aimage'])->toBeNull()
        ->and($report['images'][0]['actions'])->toBe([['kind' => 'cfimage', 'url' => $report['cloudflare'], 'width' => 566]]);
});

it('renders the Vitals tab and vitals.json', function () {
    aanalyticsViews();
    AanalyticsTestCore::$permissions = ['aanalytics'];
    aanalyticsVitalsFixture();
    aanalyticsVital(['path' => '/<b>x</b>', 'doc_id' => 0, 'value' => 7000]);
    (new Runner())->run();
    $this->app['config']->set(Config::KEY . '.vitals.min_samples', 1);

    $html = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'vitals', 'period' => '7d', 'metric' => 'LCP']))->getContent();
    $json = (new ManagerController())->vitals(aanalyticsManagerRequest('GET', '/vitals.json', ['period' => '7d', 'group' => 'device']))->getData(true);

    expect($html)->toContain('id="aa-vitals"')
        ->toContain('Images slowing pages')
        ->toContain('/assets/poster.png')
        ->toContain('2.4 MB')
        ->toContain('shown at 283 px')
        ->toContain('/&lt;b&gt;x&lt;/b&gt;')
        ->toContain('name="tab" value="vitals"')
        ->toContain('Install aCloudflare (cfImage) or aIMage')
        ->toContain('class="aa-chart"')
        ->and($json['ok'])->toBeTrue()
        ->and($json['group'])->toBe('device')
        ->and($json['summary']['LCP']['samples'])->toBe(12);

    AanalyticsTestCore::$permissions = [];
    expect((new ManagerController())->vitals(aanalyticsManagerRequest('GET', '/vitals.json'))->getStatusCode())->toBe(403);
});

// --- the module ----------------------------------------------------------------------------

it('keeps v.js within its budget as served and sends what the collector reads', function () {
    $served = Beacon::source(Beacon::vitalsFile());
    $raw = file_get_contents(Beacon::vitalsFile());

    expect(strlen(gzencode($served, 9)))->toBeLessThanOrEqual(1250)
        ->and($raw)->toContain("k: 'vi'")
        ->toContain('largest-contentful-paint')
        ->toContain("'layout-shift'")
        ->toContain("'event'")
        ->toContain("'paint'")
        ->toContain("getEntriesByType('navigation')")
        ->toContain("addEventListener('pagehide', send)")
        ->toContain('location.pathname')
        ->not->toMatch('/analytics\(|track\(|collect\(|document\.cookie|localStorage|textContent|innerText/i')
        ->and(file_get_contents(Beacon::file()))->toContain('requestIdleCallback')
        ->toContain("getAttribute('data-vs')");
});

it('serves v.js on its own route with its own version', function () {
    $router = aanalyticsVitalsRouter($this->app);
    $route = $router->getRoutes()->getByName(ScriptController::VITALS_ROUTE);
    $request = Request::create('http://example.com/assets/v.js?v=' . Beacon::version(Beacon::vitalsFile()), 'GET');
    $this->app->instance(Request::class, $request);
    $response = $router->dispatch($request);

    expect($route->uri())->toBe('assets/v.js')
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe(Beacon::source(Beacon::vitalsFile()))
        ->and($response->headers->get('ETag'))->toBe('"' . Beacon::version(Beacon::vitalsFile()) . '"')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and(Beacon::version(Beacon::vitalsFile()))->not->toBe(Beacon::version());
});

it('serves scripts without indentation or comment lines, line breaks kept', function () {
    $file = tempnam(sys_get_temp_dir(), 'aa');
    file_put_contents($file, "/* head */\n  // note\n  var a = 1;\r\n\n    if (a) b()\n// end\n");

    expect(Beacon::source($file))->toBe("/* head */\nvar a = 1;\nif (a) b()\n");

    unlink($file);
});

it('names the slowest interaction target per page and renders the INP and CLS views', function () {
    aanalyticsViews();
    AanalyticsTestCore::$permissions = ['aanalytics'];
    $this->app['config']->set(Config::KEY . '.vitals.min_samples', 1);

    foreach ([[120, 'div.buy>button'], [480, 'div.buy>button'], [90, 'nav>a#menu']] as [$value, $sel]) {
        aanalyticsVital(['metric' => 'INP', 'value' => $value, 'attribution' => ['sel' => $sel, 'ev' => 'click']]);
    }

    aanalyticsVital(['metric' => 'CLS', 'value' => 0.31]);
    aanalyticsVital(['metric' => 'CLS', 'value' => 0.05, 'ts' => '2026-12-08 10:00:00']);
    (new Runner())->run();

    $report = Vitals::build(new Query('default'), Period::make('7d'), 'INP');
    $inp = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'vitals', 'period' => '7d', 'metric' => 'INP']))->getContent();
    $cls = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'vitals', 'period' => '7d', 'metric' => 'CLS']))->getContent();

    expect($report['worst'][0])->toMatchArray(['p75' => 480.0, 'rating' => 'needs-improvement', 'inp' => 'div.buy>button'])
        ->and($inp)->toContain('Slowest interaction target')
        ->toContain('div.buy&gt;button')
        ->and($cls)->toContain('0.310')
        ->toContain('>0.5</text>')
        ->toContain('>0.25</text>');
});

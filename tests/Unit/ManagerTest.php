<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Http\DashboardWidget;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Reports\Annotations;
use Elcreator\aAnalytics\Reports\Chart;
use Elcreator\aAnalytics\Reports\Overview;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Retention\PartitionJob;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Support\Manager;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    aanalyticsViews();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    $_SESSION = ['_token' => 'tok-123'];
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
});

function aanalyticsSeedOverview(): void
{
    aanalyticsDaily('totals', '2026-12-09', ['views' => 30, 'visitors' => 10, 'sessions' => 12, 'bounces' => 6, 'engaged_ms' => 600000]);
    aanalyticsDaily('totals', '2026-12-10', ['views' => 20, 'visitors' => 8, 'sessions' => 8, 'bounces' => 2, 'engaged_ms' => 240000]);
    // The previous 7-day period: 2026-11-27 .. 2026-12-03.
    aanalyticsDaily('totals', '2026-12-01', ['views' => 25, 'visitors' => 9, 'sessions' => 10, 'bounces' => 5, 'engaged_ms' => 100000]);
    aanalyticsDaily('pages', '2026-12-10', ['views' => 15, 'visitors' => 6], [3, '/[[x]]<script>alert(1)</script>']);
    aanalyticsDaily('pages', '2026-12-10', ['views' => 5, 'visitors' => 2], [1, '/']);
    aanalyticsDaily('sources', '2026-12-10', ['views' => 12, 'visitors' => 5, 'sessions' => 5], ['organic', 'www.google.com', '', '', '']);
    aanalyticsDaily('sources', '2026-12-10', ['views' => 8, 'visitors' => 3, 'sessions' => 3], ['organic', 'www.google.com', 'news', 'email', 'dec']);
    aanalyticsDaily('devices', '2026-12-10', ['views' => 20, 'visitors' => 8], ['mobile', 'Chrome', 'Android', 'sm']);
    aanalyticsDaily('geo', '2026-12-10', ['views' => 20, 'visitors' => 8], ['DE', 'de']);
}

function aanalyticsRoutes(): Router
{
    $container = Illuminate\Container\Container::getInstance();
    $router = new Router(new Dispatcher($container), $container);
    $container->instance('router', $router);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('router');
    require aanalyticsPath('src/Http/routes.php');

    return $router;
}

// --- Period ---------------------------------------------------------------------------------

it('builds preset periods ending today and an equally long previous period', function () {
    $period = Period::make('7d');
    $previous = $period->previous();

    expect([$period->from, $period->to, $period->days()])->toBe(['2026-12-04', '2026-12-10', 7])
        ->and([$previous->from, $previous->to])->toBe(['2026-11-27', '2026-12-03'])
        ->and(Period::make('nonsense')->preset)->toBe(Period::DEFAULT)
        ->and(Period::make('today')->each())->toBe(['2026-12-10']);
});

it('validates custom ranges strictly, swaps reversed ends, stops at today and caps the length', function () {
    expect(Period::make('custom', '2026-12-08', '2026-12-01'))->from->toBe('2026-12-01')->to->toBe('2026-12-08')
        ->and(Period::make('custom', '2026-02-30', '2026-12-31'))->from->toBe('2026-12-10')->to->toBe('2026-12-10')
        ->and(Period::make('custom', '2020-01-01', '2026-12-10')->days())->toBe(Period::MAX_DAYS)
        ->and(Period::make('custom', '2027-01-01'))->from->toBe('2026-12-10')->to->toBe('2026-12-10')
        ->and(Period::make('custom', '2026-12-01', '2027-03-01'))->from->toBe('2026-12-01')->to->toBe('2026-12-10')
        ->and(Period::valid('2026-1-1'))->toBeNull()
        ->and(Period::valid("2026-12-01\n"))->toBeNull();
});

// --- Chart ----------------------------------------------------------------------------------

it('draws plain SVG for empty, single-day and annotated series and escapes every text', function () {
    $empty = Chart::lines(['2026-12-10'], ['aa-views' => [0]]);
    $marked = Chart::lines(['2026-12-09', '2026-12-10'], ['aa-views' => [3, 7], 'aa-visitors' => [1, 2]], ['2026-12-10' => ['[[x]] <b>launch</b>']], ['aa-views' => 'Views']);

    expect($empty)->toStartWith('<svg')->toContain('<circle class="aa-dot aa-views"')->not->toContain('NAN')
        ->and($marked)->toContain('<polyline class="aa-line aa-visitors"')->toContain('class="aa-mark"')
        ->toContain('&#91;&#91;x&#93;&#93; &lt;b&gt;launch&lt;/b&gt;')->not->toContain('<b>')->not->toContain('<script')
        ->and(Chart::niceMax(0))->toBe(0.0)
        ->and(Chart::niceMax(7))->toBe(10.0)
        ->and(Chart::niceMax(130))->toBe(200.0)
        ->and(Chart::sparkline([]))->toContain('<svg')
        ->and(Chart::sparkline([1, 5, 2]))->toContain('<polyline');
});

// --- Overview -------------------------------------------------------------------------------

it('yields a complete all-zero overview on a fresh install', function () {
    $overview = Overview::build(new Query(), Period::make('30d'));

    expect($overview['kpis']['views'])->toBe(['value' => 0, 'previous' => 0, 'change' => null])
        ->and($overview['kpis']['engagement_s']['value'])->toBe(0)
        ->and($overview['series']['views'])->toHaveCount(30)->each->toBe(0)
        ->and($overview['pages'])->toBe([]);
});

it('zero-fills the series, compares with the previous period and groups sources by channel and referrer', function () {
    aanalyticsSeedOverview();
    $overview = Overview::build(new Query(), Period::make('7d'));

    expect($overview['series']['views'])->toBe([0, 0, 0, 0, 0, 30, 20])
        ->and($overview['kpis']['views'])->toBe(['value' => 50, 'previous' => 25, 'change' => 100.0])
        ->and($overview['kpis']['sessions']['value'])->toBe(20)
        ->and($overview['kpis']['engagement_s']['value'])->toBe(42)
        ->and($overview['kpis']['bounce_rate']['value'])->toBe(40.0)
        ->and($overview['sources'])->toBe([['channel' => 'organic', 'ref_host' => 'www.google.com', 'views' => 20, 'visitors' => 8, 'sessions' => 8]])
        ->and($overview['devices'][0])->toBe(['device' => 'mobile', 'views' => 20, 'visitors' => 8])
        ->and($overview['countries'][0])->toBe(['country' => 'DE', 'views' => 20, 'visitors' => 8]);
});

it('measures engagement per pageview when there are no sessions and never divides by zero', function () {
    expect(Overview::kpis(['views' => 4, 'visitors' => 0, 'sessions' => 0, 'bounces' => 0, 'engaged_ms' => 8000])['engagement_s'])->toBe(2)
        ->and(Overview::change(5, 0))->toBeNull()
        ->and(Overview::change(5, 10))->toBe(-50.0);
});

// --- Annotations ----------------------------------------------------------------------------

it('stores manual annotations per site and lists them by day', function () {
    $id = Annotations::add('default', '2026-12-09', "  Newsletter\n sent ", 7);
    Annotations::add('other', '2026-12-09', 'Other site');

    expect(Annotations::between('default', '2026-12-01', '2026-12-10'))->toBe([['id' => $id, 'day' => '2026-12-09', 'kind' => 'note', 'text' => 'Newsletter sent']])
        ->and(Annotations::add('default', '2026-13-01', 'x'))->toBeNull()
        ->and(Annotations::add('default', '2026-12-01', '   '))->toBeNull()
        ->and(Annotations::delete('other', $id))->toBeFalse()
        ->and(Annotations::delete('default', $id))->toBeTrue();
});

// --- Controller -----------------------------------------------------------------------------

it('refuses the page and the JSON without the view permission', function () {
    $controller = new ManagerController();

    $page = $controller->index(aanalyticsManagerRequest());
    $json = $controller->overview(aanalyticsManagerRequest('GET', '/overview.json'));

    expect($page->getStatusCode())->toBe(403)
        ->and($page->getContent())->toContain('You do not have permission')
        ->and($json->getStatusCode())->toBe(403)
        ->and($json->getData(true)['error'])->toBe('forbidden');
});

it('renders the overview without evo-ui, with SVG, escaped visitor data and no management forms for a viewer', function () {
    aanalyticsSeedOverview();
    Annotations::add('default', '2026-12-09', 'Launch <day>');
    AanalyticsTestCore::$permissions = ['aanalytics'];

    $response = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['period' => '7d']));
    $html = (string) $response->getContent();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('<svg class="aa-chart"')
        ->toContain('/[[x]]&lt;script&gt;alert(1)&lt;/script&gt;')->not->toContain('<script>alert(1)')
        ->toContain('Launch &lt;day&gt;')
        ->toContain('href="/manager/modules/' . md5('aAnalytics') . '/?')
        ->toContain('search · www.google.com')
        ->not->toContain('name="_token"')
        ->not->toContain('tab=doctor')
        ->not->toContain('evo-ui-page');
});

it('shows annotation forms with the CSRF token and the doctor tab to a manager', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest())->getContent();
    $doctor = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'doctor']))->getContent();

    expect($html)->toContain('name="_token" value="tok-123"')
        ->toContain('action="/manager/modules/' . md5('aAnalytics') . '/annotations"')
        ->toContain('tab=doctor')
        ->and($doctor)->toContain('Installation check')->toContain('Daily salt');
});

it('keeps the doctor tab and JSON from a viewer without the manage permission', function () {
    AanalyticsTestCore::$permissions = ['aanalytics'];

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'doctor']))->getContent();

    expect($html)->not->toContain('Installation check')
        ->and((new ManagerController())->doctor(aanalyticsManagerRequest('GET', '/doctor'))->getStatusCode())->toBe(403);
});

it('answers the doctor as JSON to a manager', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    AanalyticsTestCore::$config = ['site_url' => 'http://example.test/'];
    $client = new GuzzleHttp\Client(['handler' => GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
        new GuzzleHttp\Psr7\Response(400, ['Cache-Control' => 'no-store']),
        new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/javascript']),
    ]))]);
    Elcreator\aAnalytics\Doctor\Probe::$client = static fn () => $client;

    try {
        $data = (new ManagerController())->doctor(aanalyticsManagerRequest('GET', '/doctor'))->getData(true);
    } finally {
        Elcreator\aAnalytics\Doctor\Probe::$client = null;
    }

    expect($data['ok'])->toBeTrue()
        ->and(array_column($data['checks'], 'status', 'id'))->toMatchArray(['tables' => 'ok', 'collector' => 'ok', 'script' => 'ok']);
});

it('answers the overview as JSON to a viewer and only for a site that has data', function () {
    aanalyticsSeedOverview();
    aanalyticsDaily('totals', '2026-12-10', ['views' => 99, 'visitors' => 1], [], 'shop');
    AanalyticsTestCore::$permissions = ['aanalytics'];
    $controller = new ManagerController();

    $shop = $controller->overview(aanalyticsManagerRequest('GET', '/overview.json', ['period' => 'today', 'site' => 'shop']))->getData(true);
    $invented = $controller->overview(aanalyticsManagerRequest('GET', '/overview.json', ['period' => 'today', 'site' => 'nope']))->getData(true);

    expect($shop['site'])->toBe('shop')
        ->and($shop['kpis']['views']['value'])->toBe(99)
        ->and($invented['site'])->toBe('default')
        ->and($invented['kpis']['views']['value'])->toBe(20);
});

it('needs the manage permission before it even looks at the CSRF token', function () {
    AanalyticsTestCore::$permissions = ['aanalytics'];

    $response = (new ManagerController())->storeAnnotation(aanalyticsManagerRequest('POST', '/annotations', ['_token' => 'tok-123', 'day' => '2026-12-10', 'text' => 'x']));

    expect($response->getStatusCode())->toBe(403)
        ->and(Capsule::table('aa_annotations')->count())->toBe(0);
});

it('refuses a missing, wrong or sessionless CSRF token', function (array $params, array $session) {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    $_SESSION = $session;

    $response = (new ManagerController())->storeAnnotation(aanalyticsManagerRequest('POST', '/annotations', $params + ['day' => '2026-12-10', 'text' => 'x']));

    expect($response->getStatusCode())->toBe(419)
        ->and($response->getData(true)['error'])->toBe('csrf')
        ->and(Capsule::table('aa_annotations')->count())->toBe(0);
})->with([
    'missing' => [[], ['_token' => 'tok-123']],
    'wrong' => [['_token' => 'tok-999'], ['_token' => 'tok-123']],
    'array' => [['_token' => ['tok-123']], ['_token' => 'tok-123']],
    'no session token' => [['_token' => ''], []],
]);

it('adds an annotation with a valid token and goes back to the same period with a 303', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    AanalyticsTestCore::$manager = 5;

    $response = (new ManagerController())->storeAnnotation(aanalyticsManagerRequest('POST', '/annotations', [
        '_token' => 'tok-123', 'day' => '2026-12-08', 'text' => 'Campaign', 'period' => '7d',
    ]));
    $row = Capsule::table('aa_annotations')->first();

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/manager/modules/' . md5('aAnalytics') . '/?period=7d&notice=annotation_added')
        ->and($row->text)->toBe('Campaign')
        ->and(substr($row->ts, 0, 10))->toBe('2026-12-08')
        ->and(json_decode($row->meta, true)['user'])->toBe(5);
});

it('accepts the token as a header for JSON clients and reports invalid input', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    $headers = ['X-CSRF-TOKEN' => 'tok-123', 'Accept' => 'application/json'];
    $controller = new ManagerController();

    $ok = $controller->storeAnnotation(aanalyticsManagerRequest('POST', '/annotations', ['day' => '2026-12-08', 'text' => 'Via JSON'], $headers));
    $bad = $controller->storeAnnotation(aanalyticsManagerRequest('POST', '/annotations', ['day' => 'yesterday', 'text' => 'x'], $headers));
    $form = $controller->storeAnnotation(aanalyticsManagerRequest('POST', '/annotations', ['_token' => 'tok-123', 'day' => '', 'text' => 'x']));

    expect($ok->getStatusCode())->toBe(200)
        ->and($ok->getData(true)['id'])->toBeInt()
        ->and($bad->getStatusCode())->toBe(422)
        ->and($form->getStatusCode())->toBe(303)
        ->and($form->headers->get('Location'))->toEndWith('notice=annotation_invalid');
});

it('deletes an annotation with a valid token only', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    $id = Annotations::add('default', '2026-12-08', 'Gone soon');
    $controller = new ManagerController();

    $refused = $controller->deleteAnnotation(aanalyticsManagerRequest('POST', "/annotations/{$id}/delete"), $id);
    $deleted = $controller->deleteAnnotation(aanalyticsManagerRequest('POST', "/annotations/{$id}/delete", ['_token' => 'tok-123']), $id);
    $missing = $controller->deleteAnnotation(aanalyticsManagerRequest('POST', "/annotations/{$id}/delete", ['_token' => 'tok-123'], ['Accept' => 'application/json']), $id);

    expect($refused->getStatusCode())->toBe(419)
        ->and($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/manager/modules/' . md5('aAnalytics') . '/?notice=annotation_deleted')
        ->and($missing->getStatusCode())->toBe(404)
        ->and(Capsule::table('aa_annotations')->count())->toBe(0);
});

it('shows the notice after a redirect', function () {
    AanalyticsTestCore::$permissions = ['aanalytics'];

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['notice' => 'annotation_added']))->getContent();
    $other = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['notice' => '<b>x</b>']))->getContent();

    expect($html)->toContain('Annotation added.')
        ->and($other)->not->toContain('aa-notice ');
});

it('routes every state change as POST only', function () {
    $routes = [];

    foreach (aanalyticsRoutes()->getRoutes() as $route) {
        $routes[$route->uri()] = $route->methods();
    }

    expect($routes['/'])->toContain('GET')
        ->and($routes['annotations'])->toBe(['POST'])
        ->and($routes['annotations/{id}/delete'])->toBe(['POST'])
        ->and($routes['doctor'])->not->toContain('POST');
});

// --- Dashboard widget -----------------------------------------------------------------------

it('returns nothing on the manager home without the view permission', function () {
    expect(DashboardWidget::handle(['widgets' => ['welcome' => ['id' => 'welcome']]]))->toBeNull();
});

it('adds its widget to the core widgets instead of replacing them', function () {
    aanalyticsSeedOverview();
    AanalyticsTestCore::$permissions = ['aanalytics'];
    $core = ['welcome' => ['menuindex' => '10', 'id' => 'welcome'], 'onlineinfo' => ['menuindex' => '20', 'id' => 'onlineinfo']];

    $result = DashboardWidget::handle(['widgets' => $core]);
    $widgets = unserialize($result, ['allowed_classes' => false]);

    expect(array_keys($widgets))->toBe(['welcome', 'onlineinfo', 'aanalytics'])
        ->and($widgets['welcome'])->toBe($core['welcome'])
        ->and($widgets['aanalytics'])->toHaveKeys(['menuindex', 'id', 'cols', 'icon', 'title', 'body', 'hide'])
        ->and($widgets['aanalytics']['body'])->toContain('/&#91;&#91;x&#93;&#93;&lt;script&gt;')
        ->not->toContain('[[')->not->toContain('<script')->not->toContain('{')
        ->toContain('href="/manager/modules/' . md5('aAnalytics') . '"');
});

it('keeps the manager home alive when its tables are gone', function () {
    AanalyticsTestCore::$permissions = ['aanalytics'];
    aanalyticsMigrate('down');

    expect(DashboardWidget::handle(['widgets' => ['welcome' => ['id' => 'welcome']]]))->toBeNull();
});

it('falls back to the same escaping as the core helper on cores before 3.5.8', function () {
    $sample = '[[Snippet]] [+ph+] {{chunk}} [(cfg)] [!x!] `y` <a href="z">\'q\' & é';

    expect(function_exists('escape_html_and_tags'))->toBeTrue()
        ->and(Manager::escapeFallback($sample))->toBe(escape_html_and_tags($sample));
});

it('shows the doctor instead of failing when the tables are missing', function () {
    aanalyticsMigrate('down');
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];

    $manager = (new ManagerController())->index(aanalyticsManagerRequest());
    $doctor = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'doctor']));
    AanalyticsTestCore::$permissions = ['aanalytics'];
    $viewer = (new ManagerController())->index(aanalyticsManagerRequest());

    expect($manager->getStatusCode())->toBe(200)
        ->and($manager->getContent())->toContain('Installation check')->toContain('Missing tables')
        ->and($doctor->getStatusCode())->toBe(200)
        ->and($doctor->getContent())->toContain('Missing tables')
        ->and($viewer->getStatusCode())->toBe(200)
        ->and($viewer->getContent())->toContain('not set up yet')->not->toContain('Installation check');
});

it('escapes like the core helper, brackets included', function () {
    expect(Manager::escape('[[Snippet]] {{chunk}} `x` <a href="y">'))->toBe('&#91;&#91;Snippet&#93;&#93; &#123;&#123;chunk&#125;&#125; &#96;x&#96; &lt;a href=&quot;y&quot;&gt;')
        ->and(Manager::escape(['x']))->toBe('');
});

it('listens to OnManagerWelcomeHome only in a manager request', function () {
    $events = new Dispatcher($this->app);
    $this->app->instance('events', $events);

    $front = new aAnalyticsServiceProvider($this->app);
    $front->register();
    $front->boot();
    $onFront = $events->hasListeners('evolution.OnManagerWelcomeHome');

    $manager = new class ($this->app) extends aAnalyticsServiceProvider {
        protected function inBackend(): bool
        {
            return true;
        }
    };
    $manager->boot();

    expect($onFront)->toBeFalse()
        ->and($events->hasListeners('evolution.OnManagerWelcomeHome'))->toBeTrue();
});

// --- Partitions button ----------------------------------------------------------------------

it('queues the partition job from the doctor and goes back to it', function () {
    aanalyticsCreateSystemTasksTable();
    Elcreator\aAnalytics\Queue\Jobs::register(PartitionJob::NAME, PartitionJob::class);
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];

    $response = (new ManagerController())->partition(aanalyticsManagerRequest('POST', '/partitions', ['_token' => 'tok-123', 'tab' => 'doctor']));
    $task = Capsule::table('system_cli_tasks')->first();

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/manager/modules/' . md5('aAnalytics') . '/?tab=doctor&notice=partitions_queued')
        ->and(json_decode($task->payload_json, true)['job'])->toBe('partitions');
});

it('points to the shell when no queue can take the partition job', function () {
    Elcreator\aAnalytics\Queue\Jobs::register(PartitionJob::NAME, PartitionJob::class);
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];

    $response = (new ManagerController())->partition(aanalyticsManagerRequest('POST', '/partitions', ['tab' => 'doctor'], ['X-CSRF-TOKEN' => 'tok-123', 'Accept' => 'application/json']));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->getData(true)['message'])->toContain('aa:partitions --init');
});

it('partitions only for a manager with a valid token', function () {
    aanalyticsCreateSystemTasksTable();
    AanalyticsTestCore::$permissions = ['aanalytics'];
    $viewer = (new ManagerController())->partition(aanalyticsManagerRequest('POST', '/partitions', ['_token' => 'tok-123']));
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    $forged = (new ManagerController())->partition(aanalyticsManagerRequest('POST', '/partitions'));

    expect($viewer->getStatusCode())->toBe(403)
        ->and($forged->getStatusCode())->toBe(419)
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(0);
});

it('shows the partition button only on the warning and while the worker runs', function () {
    $render = static fn (string $status, string $queue = 'ok'): string => Illuminate\Container\Container::getInstance()->make('view')->make('aAnalytics::page', [
        't' => static fn (string $key, array $replace = []): string => Elcreator\aAnalytics\Support\Lang::get($key, $replace),
        'baseUrl' => '/m', 'csrfToken' => 'tok-123', 'o' => null, 'sites' => [], 'canManage' => true, 'tab' => 'doctor', 'notice' => null, 'theme' => Manager::theme(),
        'checks' => [['id' => 'partitions', 'status' => $status, 'message' => 'x'], ['id' => 'queue', 'status' => $queue, 'message' => 'y']],
    ])->render();

    expect($render('warn'))->toContain('action="/m/partitions"')->toContain('value="tok-123"')
        ->and($render('warn', 'warn'))->not->toContain('/partitions"')->toContain('once the task worker runs')
        ->and($render('ok'))->not->toContain('/partitions"');
});

it('does nothing in the partition job on a database without partitions', function () {
    expect((new PartitionJob())->handle([], static function (): void {
    }))->toHaveKey('message')->not->toHaveKey('result');
});

// --- Security modes -------------------------------------------------------------------------

it('explains every security mode and marks the current one', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security'];

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'security']))->getContent();

    expect($html)->toContain('popovertarget="aa-modes"')->toContain('id="aa-modes"')
        ->toContain('\'observe\'</code> <span class="aa-status ok">')
        ->toContain('\'suggest\'</code></dt>')->toContain('\'auto\'</code></dt>')
        ->toContain('core/custom/config/cms/settings/aAnalytics.php')
        ->toContain('\'mode\' =&gt; \'suggest\'')
        ->not->toContain('security_mode');
});

// --- Theme ----------------------------------------------------------------------------------

it('takes the theme of the core manager without evo-ui: only darkness has dark pages', function (string $style, string $mode, string $class) {
    AanalyticsTestCore::$permissions = ['aanalytics'];
    $this->app->instance('ManagerTheme', new class($style) {
        public function __construct(private string $style)
        {
        }

        public function getThemeStyle(): string
        {
            return $this->style;
        }
    });

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest())->getContent();
    AanalyticsTestCore::$permissions = [];
    $denied = (string) (new ManagerController())->index(aanalyticsManagerRequest())->getContent();

    expect(Manager::theme())->toMatchArray(['evoUi' => false, 'mode' => $mode])
        ->and($html)->toContain('<html lang="en" class="' . $class . '">')->toContain('<body class="' . $class . '"')
        // Without evo-ui's script nothing would keep the attribute in step with the manager's switch.
        ->not->toMatch('/<(html|body)[^>]*data-theme/')
        ->and($denied)->toContain('color-scheme:' . $mode);
})->with([['lightness', 'light', ''], ['light', 'light', ''], ['dark', 'light', ''], ['darkness', 'dark', 'darkness']]);

it('is light when the manager theme is unknown', function () {
    expect(Manager::theme())->toBe(['evoUi' => false, 'classes' => '', 'theme' => '', 'mode' => 'light']);
});

it('takes the theme and the assets of evo-ui when it is installed', function () {
    require_once aanalyticsPath('tests/stubs/EvoUi.php');
    $this->app->make('view')->addNamespace('evo', aanalyticsPath('tests/stubs/evo-ui'));
    AanalyticsTestCore::$permissions = ['aanalytics'];
    EvoUI\Support\ManagerContext::$theme = 'evodark';

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest())->getContent();

    expect(Manager::theme())->toBe(['evoUi' => true, 'classes' => 'dark', 'theme' => 'evodark', 'mode' => 'dark'])
        ->and($html)->toContain('/evo-ui.css')
        ->toMatch('/<body class="evo-ui-page dark" data-theme="evodark" data-theme-mode="dark"/');
});

it('keeps every colour of the page in a variable that both themes define', function () {
    $css = (string) preg_replace('#.*<style>|</style>.*|\{\{--.*?--\}\}#s', '', (string) file_get_contents(aanalyticsPath('views/page.blade.php')));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $defined = $fixed = [];
    $dark = '[data-theme-mode="dark"] .aa,.darkness .aa';

    foreach ($rules as [, $selector, $body]) {
        $selector = trim($selector);
        if (preg_match_all('/(--aa-[a-z0-9]+):/', $body, $names)) {
            $defined[$selector] = $names[1];
            $body = (string) preg_replace('/--aa-[a-z0-9]+:[^;]*;?/', '', $body);
        }
        // White on a status pill or on --aa-fill, and the modal's shade, are the same on both themes.
        if (preg_match('/#[0-9a-f]{3}|\brgb|prefers-color-scheme/i', $body) && !str_contains($body, 'var(--aa-fill)') && !preg_match('/^\.aa-status|::backdrop$/', $selector)) {
            $fixed[] = $selector;
        }
    }

    preg_match_all('/var\((--evo-ui-[a-z-]+)/', $css, $evoUi);
    preg_match_all('/var\((--aa-[a-z0-9]+)/', $css, $used);

    expect($fixed)->toBe([])
        ->and($css)->not->toContain('prefers-color-scheme')
        ->and(array_keys($defined))->toBe(['.aa', $dark])
        // --aa-fill carries white text on both themes.
        ->and(array_values(array_diff($defined['.aa'], $defined[$dark])))->toBe(['--aa-fill'])
        ->and(array_values(array_diff($used[1], $defined['.aa'])))->toBe([])
        // A name evo-ui does not have falls back silently: these are the ones it defines.
        ->and(array_values(array_diff($evoUi[1], ['--evo-ui-text', '--evo-ui-bg', '--evo-ui-surface', '--evo-ui-border'])))->toBe([]);
});

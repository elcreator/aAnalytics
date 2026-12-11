<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Collect\Collector;
use Elcreator\aAnalytics\Collect\DownloadGuard;
use Elcreator\aAnalytics\Goals\Funnels;
use Elcreator\aAnalytics\Goals\Goals;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

const AA_GOALS_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->router = new Router(new Dispatcher($this->app), $this->app);
    $this->app->instance('router', $this->router);
    (new aAnalyticsServiceProvider($this->app))->boot();
    Carbon::setTestNow(Carbon::parse('2026-12-08 09:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
});

/** One beacon item posted by the client at `$ip`, at `$at`, written as its own batch. */
function aanalyticsGoalsPost(string $ip, string $at, array $item): void
{
    static $n = 0;
    Carbon::setTestNow(Carbon::parse($at));
    $item += ['id' => 'goal-beacon-' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT), 'd' => 0];
    $request = Request::create('http://example.com/_e', 'POST', [], [], [], [
        'REMOTE_ADDR' => $ip,
        'HTTP_ORIGIN' => 'http://example.com',
        'HTTP_USER_AGENT' => AA_GOALS_UA,
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
    ], json_encode($item));
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    expect(test()->router->dispatch($request)->getStatusCode())->toBe(204);
    aanalyticsRunDeferred();
}

function aanalyticsGoalsPv(string $ip, string $at, string $path, int $doc = 0): void
{
    aanalyticsGoalsPost($ip, $at, ['k' => 'pv', 'd' => $doc, 'u' => 'http://example.com' . $path, 'r' => '', 's' => 'lg', 'l' => 'en']);
}

function aanalyticsGoalsEvent(string $ip, string $at, string $name, ?array $props = null, $value = null): void
{
    aanalyticsGoalsPost($ip, $at, array_filter(['k' => 'ev', 'u' => 'http://example.com/', 'n' => $name, 'pr' => $props, 'v' => $value], static fn ($v) => $v !== null));
}

/** The checkout fixture, every item in its own batch as e.js sends them. Hand-counted in the tests. */
function aanalyticsCheckoutFixture(): void
{
    // A: cart, checkout in the same second as the cart view, thanks in the same second as a second checkout.
    aanalyticsGoalsPv('203.0.113.1', '2026-12-08 10:00:00', '/cart');
    aanalyticsGoalsEvent('203.0.113.1', '2026-12-08 10:00:00', 'checkout', ['step' => 'address']);
    aanalyticsGoalsEvent('203.0.113.1', '2026-12-08 10:02:00', 'checkout', ['step' => 'pay']);
    aanalyticsGoalsPv('203.0.113.1', '2026-12-08 10:02:00', '/thanks/');
    // B: cart, checkout four minutes later, gives up.
    aanalyticsGoalsPv('203.0.113.2', '2026-12-08 10:01:00', '/cart');
    aanalyticsGoalsEvent('203.0.113.2', '2026-12-08 10:05:00', 'checkout', ['step' => 'pay']);
    // C: cart only.
    aanalyticsGoalsPv('203.0.113.3', '2026-12-08 10:03:00', '/cart');
    // D: a checkout event with no pageview at all (no session): never step 1.
    aanalyticsGoalsEvent('203.0.113.4', '2026-12-08 10:04:00', 'checkout', ['step' => 'pay']);
    // E: thanks before cart: only step 1.
    aanalyticsGoalsPv('203.0.113.5', '2026-12-08 10:06:00', '/thanks');
    aanalyticsGoalsPv('203.0.113.5', '2026-12-08 10:07:00', '/cart');
}

function aanalyticsCheckoutFunnel(string|int $window = 'session'): array
{
    return Funnels::normalise('checkout', ['label' => 'Checkout', 'window' => $window, 'steps' => [
        ['type' => 'pageview', 'path' => '/cart', 'label' => 'Cart'],
        ['type' => 'event', 'event' => 'checkout'],
        'thanks',
    ]], ['thanks' => Goals::normalise('thanks', ['type' => 'pageview', 'path' => '/thanks', 'label' => 'Thank you'])]);
}

// --- definitions ---

it('normalises goals and refuses rules that can match nothing', function () {
    expect(Goals::normalise('Signup', ['path' => '/thanks/*'])['key'])->toBe('signup')
        ->and(Goals::normalise('lead', ['type' => 'event', 'event' => 'form', 'props' => ['form' => 'contact', 'bad key!' => 'x', 'n' => ['list']]])['props'])->toBe(['form' => 'contact'])
        ->and(Goals::normalise('doc', ['doc_id' => '12, 14,x'])['doc_id'])->toBe([12, 14])
        ->and(Goals::normalise('bad key', ['path' => '/']))->toBeNull()
        ->and(Goals::normalise('x', ['type' => 'nope', 'path' => '/']))->toBeNull()
        ->and(Goals::normalise('x', ['type' => 'pageview']))->toBeNull()
        ->and(Goals::normalise('x', ['type' => 'event', 'event' => 'bad name']))->toBeNull();
});

it('turns path globs into anchored literal patterns', function () {
    $goal = Goals::normalise('t', ['path' => '/thanks/*']);
    $exact = Goals::normalise('e', ['path' => '/a.b(c)']);

    expect(Goals::matchesPageview($goal, 0, '/thanks/order-1', null))->toBeTrue()
        ->and(Goals::matchesPageview($goal, 0, '/thanks', null))->toBeTrue()
        ->and(Goals::matchesPageview($goal, 0, '/en/thanks/x', null))->toBeFalse()
        ->and(Goals::matchesPageview($exact, 0, '/a.b(c)/', null))->toBeTrue()
        ->and(Goals::matchesPageview($exact, 0, '/aXb(c)', null))->toBeFalse()
        ->and(Goals::matchesPageview(Goals::normalise('t', ['template' => 4]), 9, '/x', 4))->toBeTrue()
        ->and(Goals::matchesPageview(Goals::normalise('t', ['template' => 4]), 9, '/x', null))->toBeFalse();
});

it('matches event goals by name and a props filter, with * for any value', function () {
    $goal = Goals::normalise('lead', ['type' => 'event', 'event' => 'form', 'props' => ['form' => 'contact', 'plan' => '*', 'ok' => true]]);

    expect(Goals::matchesEvent($goal, 'form', ['form' => 'contact', 'plan' => 'pro', 'ok' => true]))->toBeTrue()
        ->and(Goals::matchesEvent($goal, 'form', ['form' => 'contact', 'plan' => null, 'ok' => 1]))->toBeTrue()
        ->and(Goals::matchesEvent($goal, 'form', ['form' => 'other', 'plan' => 'x', 'ok' => true]))->toBeFalse()
        ->and(Goals::matchesEvent($goal, 'form', ['form' => 'contact', 'ok' => true]))->toBeFalse()
        ->and(Goals::matchesEvent($goal, 'form', null))->toBeFalse()
        ->and(Goals::matchesEvent($goal, 'submit', ['form' => 'contact', 'plan' => 'x', 'ok' => true]))->toBeFalse();
});

it('merges config goals with stored ones, config first, and stores and deletes from the form input', function () {
    $this->app['config']->set(Config::KEY . '.goals', ['signup' => ['label' => 'Sign-up', 'path' => '/thanks'], 'broken' => ['type' => 'event']]);

    $id = Goals::add(['key' => 'lead', 'label' => 'Lead', 'type' => 'event', 'match' => 'form', 'props' => 'form=contact, plan=*', 'value' => '12.5']);

    expect($id)->toBeInt()
        ->and(Goals::add(['key' => 'signup', 'type' => 'pageview', 'by' => 'path', 'match' => '/x']))->toBeNull()
        ->and(Goals::add(['key' => 'lead', 'type' => 'pageview', 'by' => 'path', 'match' => '/x']))->toBeNull()
        ->and(Goals::add(['key' => 'v', 'type' => 'pageview', 'by' => 'path', 'match' => '/x', 'value' => 'ten']))->toBeNull()
        ->and(Goals::add(['key' => 'd', 'type' => 'pageview', 'by' => 'doc_id', 'match' => 'none']))->toBeNull()
        ->and(Goals::add(['key' => 't', 'type' => 'pageview', 'by' => 'template', 'match' => '3,4']))->toBeInt();

    $all = Goals::all();

    expect(array_keys($all))->toBe(['signup', 'lead', 't'])
        ->and($all['signup']['source'])->toBe('config')
        ->and($all['lead'])->toMatchArray(['source' => 'db', 'id' => $id, 'event' => 'form', 'props' => ['form' => 'contact', 'plan' => '*'], 'value' => 12.5])
        ->and($all['t']['template'])->toBe([3, 4])
        ->and(Goals::describe($all['lead']))->toBe('event form (form=contact, plan=*)')
        ->and(Goals::describe($all['signup']))->toBe('path /thanks')
        ->and(Goals::delete($id))->toBeTrue()
        ->and(Goals::delete($id))->toBeFalse()
        ->and(array_keys(Goals::all()))->toBe(['signup', 't']);
});

// --- rollup ---

it('rolls goals up: pageview goals once per session, event goals every time, values from the event or the goal', function () {
    $this->app['config']->set(Config::KEY . '.goals', [
        'thanks' => ['type' => 'pageview', 'path' => '/thanks*', 'value' => 2],
        'docs' => ['type' => 'pageview', 'template' => 7],
        'lead' => ['type' => 'event', 'event' => 'form', 'props' => ['form' => 'contact'], 'value' => 10],
        'order' => ['type' => 'server', 'event' => 'scommerce.order'],
    ]);
    Capsule::schema()->create('site_content', function ($t) {
        $t->increments('id');
        $t->string('pagetitle')->default('');
        $t->integer('parent')->default(0);
        $t->integer('template')->default(0);
        $t->string('alias')->default('');
    });
    Capsule::table('site_content')->insert([['id' => 3, 'template' => 7], ['id' => 4, 'template' => 1]]);
    $a = 'AAAAAAAA';
    $b = 'BBBBBBBB';
    $hit = static fn (array $row) => Capsule::table('aa_hits')->insert($row + ['site_key' => 'default', 'source' => 'beacon', 'doc_id' => 0, 'status' => 200]);
    $event = static fn (array $row) => Capsule::table('aa_events')->insert($row + ['site_key' => 'default', 'doc_id' => 0]);

    $hit(['ts' => '2026-12-08 10:00:00', 'path' => '/thanks', 'visitor' => $a, 'session' => 'sessionA']);
    $hit(['ts' => '2026-12-08 10:01:00', 'path' => '/thanks/again', 'visitor' => $a, 'session' => 'sessionA']);
    $hit(['ts' => '2026-12-08 10:02:00', 'path' => '/thanks', 'visitor' => $b, 'session' => 'sessionB']);
    $hit(['ts' => '2026-12-08 10:03:00', 'path' => '/thanks']);
    $hit(['ts' => '2026-12-08 10:04:00', 'path' => '/docs/a', 'doc_id' => 3, 'visitor' => $b, 'session' => 'sessionB']);
    $hit(['ts' => '2026-12-08 10:05:00', 'path' => '/other', 'doc_id' => 4, 'visitor' => $b, 'session' => 'sessionB']);
    $hit(['ts' => '2026-12-08 10:06:00', 'path' => '/thanks', 'is_bot' => true, 'visitor' => $b]);
    $event(['ts' => '2026-12-08 10:00:30', 'name' => 'form', 'props' => '{"form":"contact"}', 'visitor' => $a]);
    $event(['ts' => '2026-12-08 10:00:40', 'name' => 'form', 'props' => '{"form":"contact"}', 'visitor' => $a, 'value' => 25]);
    $event(['ts' => '2026-12-08 10:00:50', 'name' => 'form', 'props' => '{"form":"search"}', 'visitor' => $a]);
    $event(['ts' => '2026-12-08 11:00:00', 'name' => 'scommerce.order', 'props' => '{"order_id":"7"}', 'value' => 149.9]);
    $event(['ts' => '2026-12-08 11:10:00', 'name' => 'scommerce.order', 'props' => '{"order_id":"8"}', 'value' => -20]);

    (new Runner())->recompute('default', '2026-12-08');
    $rows = Capsule::table(Day::table('goals'))->orderBy('goal')->get()->keyBy('goal');

    // thanks: A once (two matching views in one session), B once, one view without a session.
    expect((int) $rows['thanks']->conversions)->toBe(3)
        ->and((int) $rows['thanks']->visitors)->toBe(2)
        ->and((float) $rows['thanks']->value_sum)->toBe(6.0)
        ->and((int) $rows['docs']->conversions)->toBe(1)
        ->and((int) $rows['lead']->conversions)->toBe(2)
        ->and((int) $rows['lead']->visitors)->toBe(1)
        ->and((float) $rows['lead']->value_sum)->toBe(35.0)
        ->and((int) $rows['order']->conversions)->toBe(2)
        ->and((int) $rows['order']->visitors)->toBe(0)
        ->and(round((float) $rows['order']->value_sum, 2))->toBe(129.9)
        ->and((new Elcreator\aAnalytics\Reports\Query('default'))->goals('2026-12-01', '2026-12-10')['lead']['conversions'])->toBe(2);
});

it('writes no goal rows and changes no other rollup when no goals are defined', function () {
    Capsule::table('aa_hits')->insert(['ts' => '2026-12-08 10:00:00', 'site_key' => 'default', 'source' => 'beacon', 'path' => '/thanks', 'visitor' => 'AAAAAAAA', 'session' => 'sessionA']);

    $rows = (new Day())->build('default', '2026-12-08');

    expect($rows[Day::table('goals')])->toBe([])
        ->and($rows[Day::table('totals')][0]['views'])->toBe(1);
});

it('counts downloads of one file by one visitor once per window in the events rollup', function () {
    $event = static fn (string $ts, string $url, ?string $visitor) => Capsule::table('aa_events')->insert([
        'ts' => $ts, 'site_key' => 'default', 'name' => 'download', 'props' => json_encode(['url' => $url, 'ext' => 'pdf']), 'visitor' => $visitor,
    ]);
    $event('2026-12-08 10:00:00', '/a.pdf', 'XXXXXXXX');
    $event('2026-12-08 10:10:00', '/a.pdf', 'XXXXXXXX');
    $event('2026-12-08 10:29:59', '/a.pdf', 'XXXXXXXX');
    $event('2026-12-08 10:30:00', '/a.pdf', 'XXXXXXXX');
    $event('2026-12-08 10:11:00', '/b.pdf', 'XXXXXXXX');
    $event('2026-12-08 10:12:00', '/a.pdf', 'YYYYYYYY');
    $event('2026-12-08 10:13:00', '/a.pdf', null);
    $event('2026-12-08 10:14:00', '/a.pdf', null);

    $rows = (new Day())->build('default', '2026-12-08')[Day::table('events')];

    // X: 10:00 and 10:30 for a.pdf, one b.pdf; Y once; the two hashless downloads each.
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['count'])->toBe(6)
        ->and($rows[0]['visitors'])->toBe(2);

    $this->app['config']->set(Config::KEY . '.events.download_window', 0);

    expect((new Day())->build('default', '2026-12-08')[Day::table('events')][0]['count'])->toBe(8);
});

it('recounts every kept day after a goal is added on the manager tab', function () {
    Capsule::table('aa_hits')->insert(['ts' => '2026-12-03 10:00:00', 'site_key' => 'default', 'source' => 'beacon', 'path' => '/thanks', 'visitor' => 'AAAAAAAA', 'session' => 'sessionA']);
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    (new Runner())->run();
    // A later pass sees no dirty old day.
    (new Runner())->run();

    expect(Capsule::table(Day::table('goals'))->count())->toBe(0);

    Goals::add(['key' => 'thanks', 'type' => 'pageview', 'by' => 'path', 'match' => '/thanks']);
    (new Runner())->run();

    expect(Capsule::table(Day::table('goals'))->where('day', '2026-12-03')->value('conversions'))->toBe(1);

    Goals::delete((int) Capsule::table('aa_goals')->value('id'));
    (new Runner())->run();

    expect(Capsule::table(Day::table('goals'))->count())->toBe(0);
});

// --- funnels ---

it('counts funnel steps per session from beacons sent one by one, same-second steps included', function () {
    aanalyticsCheckoutFixture();

    // Events joined the session of the pageview before them (D had none).
    expect(Capsule::table('aa_events')->whereNotNull('session')->count())->toBe(3)
        ->and(Capsule::table('aa_events')->whereNull('session')->count())->toBe(1)
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(4);

    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    $report = Funnels::report(aanalyticsCheckoutFunnel(), 'default', '2026-12-08', '2026-12-08');

    expect(array_column($report['steps'], 'count'))->toBe([4, 2, 1])
        ->and(array_column($report['steps'], 'label'))->toBe(['Cart', 'step2', 'Thank you'])
        ->and(array_column($report['steps'], 'rate'))->toBe([null, 50.0, 50.0])
        ->and(array_column($report['steps'], 'overall'))->toBe([null, 50.0, 25.0])
        ->and(array_column($report['steps'], 'drop'))->toBe([0, 2, 1])
        ->and(Funnels::counts(aanalyticsCheckoutFunnel(), 'shop', '2026-12-08', '2026-12-08'))->toBe([0, 0, 0])
        ->and(Funnels::counts(aanalyticsCheckoutFunnel(), 'default', '2026-12-09', '2026-12-10'))->toBe([0, 0, 0]);
});

it('counts funnel steps per visitor inside a time window from the first step', function () {
    aanalyticsCheckoutFixture();

    // 60 s: A reaches checkout (same second) but thanks comes 120 s after the cart; B's checkout is 240 s late.
    expect(Funnels::counts(aanalyticsCheckoutFunnel(60), 'default', '2026-12-08', '2026-12-08'))->toBe([4, 1, 0])
        ->and(Funnels::counts(aanalyticsCheckoutFunnel(300), 'default', '2026-12-08', '2026-12-08'))->toBe([4, 2, 1]);
});

it('tries every start of the first step and never uses one row twice', function () {
    $rows = [
        ['t' => 0, 'steps' => [0]],
        ['t' => 500, 'steps' => [0]],
        ['t' => 510, 'steps' => [1]],
        ['t' => 510, 'steps' => [0, 1]],
    ];

    expect(Funnels::depth($rows, 2, 60))->toBe(2)
        ->and(Funnels::depth($rows, 3, 'session'))->toBe(2)
        ->and(Funnels::depth([['t' => 5, 'steps' => [0, 1]]], 2, 'session'))->toBe(1)
        ->and(Funnels::depth([['t' => 5, 'steps' => [1]]], 2, 'session'))->toBe(0);
});

it('refuses funnels with unknown goals or fewer than two steps, and caches reports in the bound store', function () {
    expect(Funnels::normalise('f', ['steps' => ['missing', ['type' => 'event', 'event' => 'x']]], []))->toBeNull()
        ->and(Funnels::normalise('f', ['steps' => [['type' => 'event', 'event' => 'x']]], []))->toBeNull()
        ->and(Funnels::normalise('f', ['window' => 999999, 'steps' => [['event' => 'x', 'type' => 'event'], ['event' => 'y', 'type' => 'event']]], [])['window'])->toBe(Funnels::WINDOW_MAX);

    $this->app->instance('cache', new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    $first = Funnels::report(aanalyticsCheckoutFunnel(), 'default', '2026-12-08', '2026-12-08');
    aanalyticsGoalsPv('203.0.113.9', '2026-12-08 11:00:00', '/cart');
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    $cached = Funnels::report(aanalyticsCheckoutFunnel(), 'default', '2026-12-08', '2026-12-08');

    expect($cached)->toBe($first)
        ->and(Funnels::counts(aanalyticsCheckoutFunnel(), 'default', '2026-12-08', '2026-12-08')[0])->toBe(1);
});

// --- automatic events and the download guard ---

it('keeps only the link of automatic events: no query, no address, no number', function () {
    expect(Collector::eventProps('download', ['url' => '/f/a.pdf?token=1#x', 'ext' => 'PDF', 'extra' => 'y']))->toBe(['url' => '/f/a.pdf', 'ext' => 'pdf'])
        ->and(Collector::eventProps('outbound', ['url' => 'other.test/p?q=secret']))->toBe(['url' => 'other.test/p'])
        ->and(Collector::eventProps('mailto', ['to' => 'me@example.com']))->toBeNull()
        ->and(Collector::eventProps('tel', ['n' => '+1']))->toBeNull()
        ->and(Collector::eventProps('form', ['form' => 'contact']))->toBe(['form' => 'contact']);
});

it('raises one download_repeat signal when one visitor downloads one file too often', function () {
    $this->app['config']->set(Config::KEY . '.events', ['download_signal' => 3, 'download_window' => 600]);

    foreach (['10:00:00', '10:01:00', '10:02:00', '10:03:00'] as $time) {
        aanalyticsGoalsEvent('198.51.100.7', '2026-12-08 ' . $time, 'download', ['url' => '/files/a.pdf?v=' . $time, 'ext' => 'pdf']);
    }

    aanalyticsGoalsEvent('198.51.100.7', '2026-12-08 10:04:00', 'download', ['url' => '/files/b.pdf', 'ext' => 'pdf']);
    aanalyticsGoalsEvent('198.51.100.8', '2026-12-08 10:05:00', 'download', ['url' => '/files/a.pdf', 'ext' => 'pdf']);
    // Outside the window of the first three: the count starts again below the threshold.
    aanalyticsGoalsEvent('198.51.100.7', '2026-12-08 10:30:00', 'download', ['url' => '/files/a.pdf', 'ext' => 'pdf']);

    $signals = Capsule::table('aa_signals')->get();

    expect(Capsule::table('aa_events')->where('name', 'download')->count())->toBe(7)
        ->and(json_decode(Capsule::table('aa_events')->value('props'), true))->toBe(['url' => '/files/a.pdf', 'ext' => 'pdf'])
        ->and($signals)->toHaveCount(1)
        ->and($signals[0]->kind)->toBe(DownloadGuard::SIGNAL)
        ->and($signals[0]->origin)->toBe('collect')
        ->and(inet_ntop($signals[0]->ip))->toBe('198.51.100.7')
        ->and($signals[0]->path)->toBe('/files/a.pdf')
        ->and(json_decode($signals[0]->detail, true))->toBe(['downloads' => 3, 'window' => 600]);
});

it('raises no download signal for visitors without a hash or when the guard is off', function () {
    $this->app['config']->set(Config::KEY . '.events', ['download_signal' => 2]);

    foreach (['10:00:00', '10:01:00'] as $time) {
        aanalyticsGoalsPost('198.51.100.7', '2026-12-08 ' . $time, ['k' => 'ev', 'u' => 'http://example.com/', 'n' => 'download', 'pr' => ['url' => '/a.pdf'], 'dnt' => true]);
    }

    expect(Capsule::table('aa_signals')->count())->toBe(0);

    $this->app['config']->set(Config::KEY . '.events', ['download_signal' => 0]);

    foreach (['11:00:00', '11:01:00', '11:02:00'] as $time) {
        aanalyticsGoalsEvent('198.51.100.7', '2026-12-08 ' . $time, 'download', ['url' => '/a.pdf']);
    }

    expect(Capsule::table('aa_signals')->count())->toBe(0);
});

// --- manager ---

it('shows goals with conversions and funnels on the goals tab, and answers them as JSON', function () {
    aanalyticsViews();
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    $_SESSION = ['_token' => 'tok-123'];
    $this->app['config']->set(Config::KEY . '.goals', ['thanks' => ['label' => 'Thank you', 'path' => '/thanks']]);
    $this->app['config']->set(Config::KEY . '.funnels', ['checkout' => ['label' => 'Checkout', 'steps' => [['type' => 'pageview', 'path' => '/cart', 'label' => 'Cart'], 'thanks']]]);
    Goals::add(['key' => 'lead', 'label' => 'Lead <b>', 'type' => 'event', 'match' => 'form']);
    aanalyticsCheckoutFixture();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    (new Runner())->run();

    $html = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'goals', 'period' => '7d']))->getContent();
    $json = (new ManagerController())->goals(aanalyticsManagerRequest('GET', '/goals.json', ['period' => '7d']))->getData(true);

    expect($html)->toContain('id="aa-goals"')
        ->toContain('Thank you')
        ->toContain('Lead &lt;b&gt;')
        ->toContain('action="/manager/modules/' . md5('aAnalytics') . '/goals"')
        ->toContain('/goals/1/delete')
        ->toContain('id="aa-funnels"')
        ->toContain('Checkout')
        ->toContain('name="tab" value="goals"')
        ->and($json['goals'][0])->toMatchArray(['key' => 'thanks', 'conversions' => 2, 'source' => 'config'])
        ->and($json['goals'][1])->toMatchArray(['key' => 'lead', 'conversions' => 0, 'source' => 'db'])
        ->and(array_column($json['funnels'][0]['steps'], 'count'))->toBe([4, 1]);
});

it('adds and deletes goals with permission and token, back on the goals tab', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_manage'];
    $_SESSION = ['_token' => 'tok-123'];
    $controller = new ManagerController();
    $base = '/manager/modules/' . md5('aAnalytics');

    $added = $controller->storeGoal(aanalyticsManagerRequest('POST', '/goals', ['_token' => 'tok-123', 'tab' => 'goals', 'key' => 'signup', 'type' => 'pageview', 'by' => 'path', 'match' => '/welcome/*']));
    $invalid = $controller->storeGoal(aanalyticsManagerRequest('POST', '/goals', ['_token' => 'tok-123', 'tab' => 'goals', 'key' => 'signup', 'type' => 'pageview', 'by' => 'path', 'match' => '/x']));
    $refused = $controller->storeGoal(aanalyticsManagerRequest('POST', '/goals', ['key' => 'x', 'type' => 'event', 'match' => 'y']));
    $id = (int) Capsule::table('aa_goals')->value('id');
    $deleted = $controller->deleteGoal(aanalyticsManagerRequest('POST', "/goals/{$id}/delete", ['_token' => 'tok-123', 'tab' => 'goals']), $id);
    $missing = $controller->deleteGoal(aanalyticsManagerRequest('POST', "/goals/{$id}/delete", ['_token' => 'tok-123'], ['Accept' => 'application/json']), $id);

    expect($added->getStatusCode())->toBe(303)
        ->and($added->headers->get('Location'))->toBe($base . '/?tab=goals&notice=goal_added')
        ->and($invalid->headers->get('Location'))->toBe($base . '/?tab=goals&notice=goal_invalid')
        ->and($refused->getStatusCode())->toBe(419)
        ->and($deleted->headers->get('Location'))->toBe($base . '/?tab=goals&notice=goal_deleted')
        ->and($missing->getStatusCode())->toBe(404)
        ->and(Capsule::table('aa_goals')->count())->toBe(0);

    AanalyticsTestCore::$permissions = ['aanalytics'];

    expect($controller->storeGoal(aanalyticsManagerRequest('POST', '/goals', ['_token' => 'tok-123', 'key' => 'x', 'type' => 'event', 'match' => 'y']))->getStatusCode())->toBe(403);
});

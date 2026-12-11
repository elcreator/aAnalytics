<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Capture\ServerCapture;
use Elcreator\aAnalytics\Integrations\Conversions;
use Elcreator\aAnalytics\Retention\Pruner;
use Elcreator\aAnalytics\Security\Batch;
use Elcreator\aAnalytics\Security\Detectors\LoginFailures;
use Elcreator\aAnalytics\Security\FormGuard;
use Elcreator\aAnalytics\Security\LoginPipe;
use Elcreator\aAnalytics\Security\Patterns;
use Elcreator\aAnalytics\Security\RateCounter;
use Elcreator\aAnalytics\Security\Scorer;
use Elcreator\aAnalytics\Security\Sensors;
use Elcreator\aAnalytics\Security\Signal;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;

const AASEC_PASSWORD = 'Tr0ub4dor&3-hunter2';

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->events = new Dispatcher($this->app);
    $this->app->instance('events', $this->events);
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00'));
    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Bind a request from one client the way the core does. */
function aasecRequest(string $ip, string $uri = 'http://example.com/', array $server = [], string $method = 'GET'): Request
{
    $request = Request::create($uri, $method, [], [], [], $server + [
        'REMOTE_ADDR' => $ip,
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/133.0',
        'HTTP_ACCEPT' => 'text/html',
        'HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.8',
    ]);
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    return $request;
}

/** One real 404 (or document hit) from a client, written as the end of the request would. */
function aasecServerHit(string $ip, string $uri, int $status = 404, array $server = []): void
{
    $request = aasecRequest($ip, $uri, $server);
    ServerCapture::$status = static fn () => $status;

    if ($status === 404) {
        ServerCapture::pageNotFound($request);
    } else {
        ServerCapture::pageInit($request, 1);
    }

    aanalyticsRunDeferred();
}

/** A beacon pageview of some other visitor today: the site-day has the beacon installed. */
function aasecSiteHasBeacons(): void
{
    Capsule::table('aa_hits')->insert(['ts' => '2026-12-08 09:00:00', 'site_key' => 'default', 'source' => 'beacon', 'path' => '/', 'visitor' => random_bytes(8), 'browser' => 'Firefox']);
}

/** A raw `aa_signals` row, as a sensor or a sibling would have written it. */
function aasecSignal(string $kind, string $ip, string $ts, array $detail = [], string $path = '/'): int
{
    return (int) Capsule::table('aa_signals')->insertGetId([
        'ts' => $ts,
        'site_key' => 'default',
        'ip' => inet_pton($ip),
        'subnet' => (string) Ip::subnet($ip),
        'kind' => $kind,
        'severity' => 1,
        'path' => $path,
        'detail' => $detail === [] ? null : json_encode($detail),
        'origin' => 'test',
    ]);
}

/** A login attempt through the pipe; a wrong password throws like the core's UserLogin. */
function aasecLogin(string $ip, string $username, bool $ok, string $stage = 'login'): void
{
    aasecRequest($ip, 'http://example.com/manager/', [], 'POST');
    $attempt = (object) ['stage' => $stage, 'data' => ['username' => $username, 'password' => AASEC_PASSWORD]];

    try {
        (new LoginPipe())->handle($attempt, static function () use ($ok) {
            if (!$ok) {
                throw new RuntimeException('Incorrect username or password entered!');
            }

            return (object) ['id' => 1];
        });
    } catch (RuntimeException) {
        // The pipe rethrows: the login form shows the error.
    }

    aanalyticsRunDeferred();
}

/** @return list<object> evidence rows of one IP */
function aasecEvidence(string $ip, ?string $detector = null): array
{
    return Capsule::table('aa_actor_evidence')
        ->where('actor_key', Ip::actorKey($ip)['key'])
        ->when($detector !== null, static fn ($q) => $q->where('detector', $detector))
        ->orderBy('id')
        ->get()
        ->all();
}

function aasecReasons(string $ip, string $detector): array
{
    return array_map(static fn ($row) => json_decode($row->evidence, true)['reason'], aasecEvidence($ip, $detector));
}

/** Rows as JSON, binary columns in hex, for "never stored" checks. */
function aasecDump(iterable $rows): string
{
    $out = [];

    foreach ($rows as $row) {
        $out[] = array_map(static fn ($v) => is_string($v) && !mb_check_encoding($v, 'UTF-8') ? bin2hex($v) : $v, (array) $row);
    }

    return (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function aasecScore(?Carbon $at = null): array
{
    return (new Scorer())->run($at ?? Carbon::now()->addSeconds(30));
}

// --- patterns ---

it('matches probe paths, payload categories and spam referrers from the bundled lists', function () {
    foreach (['/wp-login.php', '/wp-admin/setup.php', '/.env', '/.git/config', '/backup.sql', '/site.tar.gz', '/phpmyadmin/', '/vendor/phpunit/x.php', '/xmlrpc.php', '/index.php~'] as $path) {
        expect(Patterns::probe($path))->not->toBeNull($path);
    }

    foreach (['/about/', '/blog/2024/wp-tips', '/products/zip-hoodie'] as $path) {
        expect(Patterns::probe($path))->toBeNull($path);
    }

    expect(Patterns::payloads('/item', 'id=1%20UNION%20SELECT%20password%20FROM%20users'))->toBe(['sqli'])
        ->and(Patterns::payloads('/search', 'q=%253Cscript%253Ealert(1)'))->toBe(['xss'])
        ->and(Patterns::payloads('/download', 'file=../../../etc/passwd'))->toBe(['lfi'])
        ->and(Patterns::payloads('/x', 'cmd=;cat%20/etc/hosts'))->toContain('rce')
        ->and(Patterns::payloads('/search', 'q=union+station+select+seats&page=2'))->toBe([])
        ->and(Patterns::payloads('/blog/how-to-sleep-better', ''))->toBe([])
        ->and(Patterns::referrerSpam('www.semalt.com'))->toBe('semalt.com')
        ->and(Patterns::referrerSpam('x.darodar.com'))->toBe('darodar.com')
        ->and(Patterns::referrerSpam('notsemalt.com'))->toBeNull();
});

it('takes extra probe patterns and spam hosts from the config, and drops a broken regex', function () {
    $this->app['config']->set(Config::KEY . '.security.probe_paths', ['legacy' => '^/old-admin', 'broken' => '([']);
    $this->app['config']->set(Config::KEY . '.security.referrer_spam', ['spam.example']);
    Patterns::reset();

    expect(Patterns::probe('/old-admin/login'))->toBe('legacy')
        ->and(Patterns::referrerSpam('a.spam.example'))->toBe('spam.example');
});

// --- inline sensors ---

it('turns a probing 404 into a probe_path signal with the IP and visitor, never the query', function () {
    aasecServerHit('198.51.100.7', 'http://example.com/wp-login.php?redirect_to=x&pwd=' . AASEC_PASSWORD);

    $signal = Capsule::table('aa_signals')->where('kind', Sensors::PROBE)->first();
    $detail = json_decode($signal->detail, true);

    expect(inet_ntop($signal->ip))->toBe('198.51.100.7')
        ->and($signal->path)->toBe('/wp-login.php')
        ->and($signal->origin)->toBe(Sensors::ORIGIN)
        ->and($detail['pattern'])->toBe('wordpress')
        ->and($detail['visitor'])->toMatch('/^[0-9a-f]{16}$/')
        ->and(Capsule::table('aa_signals')->where('kind', Sensors::NOT_FOUND)->count())->toBe(0);

    aasecServerHit('198.51.100.7', 'http://example.com/old-news/');

    expect(Capsule::table('aa_signals')->where('kind', Sensors::NOT_FOUND)->count())->toBe(1);
});

it('flags payloads, header anomalies, odd methods and spam referrers on server hits', function () {
    aasecServerHit('198.51.100.8', 'https://example.com/catalog/?id=1%27%20OR%201=1--', 200, [
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'HTTP_ACCEPT_LANGUAGE' => '',
        'HTTPS' => 'on',
        'HTTP_REFERER' => 'https://semalt.com/promo',
    ]);

    $kinds = Capsule::table('aa_signals')->pluck('detail', 'kind')->map(static fn ($d) => json_decode($d, true))->all();

    expect($kinds)->toHaveKeys([Sensors::PAYLOAD, Sensors::HEADERS, Sensors::REFERRER])
        ->and($kinds[Sensors::PAYLOAD]['cats'])->toBe('sqli')
        ->and($kinds[Sensors::HEADERS]['reasons'])->toContain('no_client_hints')
        ->and($kinds[Sensors::REFERRER]['host'])->toBe('semalt.com');

    expect(Sensors::headerAnomalies(['method' => 'PROPFIND', 'ua' => 'curl/8.0']))->toBe(['method'])
        ->and(Sensors::headerAnomalies(['method' => 'GET', 'ua' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']))->toBe([])
        ->and(Sensors::headerAnomalies(['method' => 'GET', 'ua' => 'Mozilla/5.0 (X11) Gecko/20100101 Firefox/133.0', 'accept' => true, 'accept_language' => true, 'client_hints' => true]))->toBe(['hints_mismatch']);
});

it('still senses a client that sends Do Not Track, which only loses the visitor hash', function () {
    aasecServerHit('198.51.100.9', 'http://example.com/.env', 404, ['HTTP_DNT' => '1']);

    $signal = Capsule::table('aa_signals')->where('kind', Sensors::PROBE)->first();

    expect($signal)->not->toBeNull()
        ->and(json_decode($signal->detail, true))->not->toHaveKey('visitor')
        ->and(Capsule::table('aa_hits')->value('visitor'))->toBeNull();
});

it('records nothing inline when the sensors are off', function () {
    $this->app['config']->set(Config::KEY . '.security.sensors', false);
    aasecServerHit('198.51.100.10', 'http://example.com/wp-login.php');

    expect(Capsule::table('aa_signals')->count())->toBe(0)
        ->and(Capsule::table('aa_hits')->count())->toBe(1);
});

it('counts rate, breadth and sequential ids per IP and minute, each crossing once', function () {
    $this->app['config']->set(Config::KEY . '.security.rate', ['hits' => 30, 'paths' => 25, 'sequential' => 10]);
    $flags = [];
    $now = 1_800_000_000;

    for ($i = 1; $i <= 40; $i++) {
        foreach (RateCounter::hit('192.0.2.1', '/item/' . $i, '', $now)['flags'] as $flag) {
            $flags[$flag][] = $i;
        }
    }

    expect($flags)->toBe(['sequential' => [10], 'breadth' => [25], 'rate' => [30]])
        ->and(RateCounter::hit('192.0.2.2', '/item/1', '', $now)['flags'])->toBe([])
        ->and(RateCounter::numbers('/list', 'page=3&q=x&code=123456&token=42'))->toBe(['/list?page' => 3]);

    // Far-apart ids are not a sequence.
    $spread = [];

    foreach ([5, 900, 31000, 77, 123456, 4000, 52, 9999, 600000, 314, 2718] as $id) {
        $spread = array_merge($spread, RateCounter::hit('192.0.2.3', '/item/' . $id, '', $now)['flags']);
    }

    expect($spread)->not->toContain('sequential');
});

it('leaves a named crawler out of the rate counter', function () {
    $this->app['config']->set(Config::KEY . '.security.rate', ['hits' => 3, 'paths' => 0, 'sequential' => 0]);

    for ($i = 0; $i < 5; $i++) {
        aasecServerHit('66.249.66.1', 'http://example.com/p' . $i . '/', 200, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']);
        aasecServerHit('203.0.113.77', 'http://example.com/p' . $i . '/', 200, ['HTTP_USER_AGENT' => 'python-requests/2.31']);
    }

    $rate = Capsule::table('aa_signals')->where('kind', Sensors::RATE)->get();

    expect($rate)->toHaveCount(1)
        ->and(inet_ntop($rate[0]->ip))->toBe('203.0.113.77');
});

// --- login pipe ---

it('installs the login pipe first under * once, reading a flat list as *', function () {
    $config = $this->app['config'];

    expect($config->get('cms.auth.pipeline'))->toBe(['*' => [LoginPipe::class]]);

    $config->set('cms.auth.pipeline', ['Acme\\Throttle', 'Acme\\Sso']);
    LoginPipe::install($config);
    LoginPipe::install($config);

    expect($config->get('cms.auth.pipeline'))->toBe(['*' => [LoginPipe::class, 'Acme\\Throttle', 'Acme\\Sso']]);

    $config->set('cms.auth.pipeline', ['login' => ['Acme\\Sso']]);
    $config->set(Config::KEY . '.security.login_pipe', false);
    LoginPipe::install($config);

    expect($config->get('cms.auth.pipeline'))->toBe(['login' => ['Acme\\Sso']]);
});

it('records failures and successes with a username hash, rethrows, and never sees the password', function () {
    $attempt = (object) ['stage' => 'login', 'data' => ['username' => 'Admin ', 'password' => AASEC_PASSWORD]];
    aasecRequest('203.0.113.20', 'http://example.com/manager/', [], 'POST');
    $error = new RuntimeException('wrong');

    expect(fn () => (new LoginPipe())->handle($attempt, static fn () => throw $error))->toThrow(RuntimeException::class, 'wrong');

    $user = (object) ['id' => 1];
    expect((new LoginPipe())->handle($attempt, static fn () => $user))->toBe($user);

    aanalyticsRunDeferred();
    $rows = Capsule::table('aa_signals')->orderBy('id')->get();

    expect($rows->pluck('kind')->all())->toBe([LoginPipe::FAILED, LoginPipe::OK])
        ->and(json_decode($rows[0]->detail, true))->toBe(['stage' => 'login', 'uh' => LoginPipe::userHash('admin')])
        ->and(inet_ntop($rows[0]->ip))->toBe('203.0.113.20')
        ->and($rows[0]->method)->toBe('POST')
        ->and($rows[0]->origin)->toBe(LoginPipe::ORIGIN)
        ->and(aasecDump($rows))->not->toContain('hunter2')
        ->and(aasecDump($rows))->not->toContain('Admin');
});

it('does not record remember-me logins', function () {
    aasecLogin('203.0.113.21', 'admin', false, 'loginById');
    aasecLogin('203.0.113.21', 'admin', true, 'loginById');

    expect(Capsule::table('aa_signals')->count())->toBe(0);
});

it('does not count a pending second factor as a failure', function () {
    if (!class_exists('EvolutionCMS\\Auth\\TwoFactor')) {
        require_once aanalyticsPath('tests/stubs/TwoFactor.php');
    }

    $pending = new EvolutionCMS\Exceptions\ServiceActionException('second factor', EvolutionCMS\Auth\TwoFactor::PENDING);
    $attempt = (object) ['stage' => 'login', 'data' => ['username' => 'admin']];

    expect(fn () => (new LoginPipe())->handle($attempt, static fn () => throw $pending))->toThrow(EvolutionCMS\Exceptions\ServiceActionException::class);

    aanalyticsRunDeferred();

    expect(Capsule::table('aa_signals')->count())->toBe(0);
})->skip(!class_exists('EvolutionCMS\\Exceptions\\ServiceActionException'), 'core without ServiceActionException');

it('sees a failure through the core login pipeline with the config it installed', function () {
    aasecRequest('203.0.113.30', 'http://example.com/manager/', [], 'POST');
    $attempt = new EvolutionCMS\Auth\LoginAttempt('login', ['username' => 'admin', 'password' => AASEC_PASSWORD], new stdClass());
    $pipeline = new EvolutionCMS\Auth\LoginPipeline(Illuminate\Container\Container::getInstance());

    expect($pipeline->pipesFor('login'))->toBe([LoginPipe::class])
        ->and(fn () => $pipeline->run($attempt, static fn () => throw new RuntimeException('Incorrect password')))->toThrow(RuntimeException::class);

    $user = (object) ['id' => 3];
    expect($pipeline->run($attempt, static fn () => $user))->toBe($user);

    aanalyticsRunDeferred();

    expect(Capsule::table('aa_signals')->orderBy('id')->pluck('kind')->all())->toBe([LoginPipe::FAILED, LoginPipe::OK]);
})->skip(!class_exists('EvolutionCMS\\Auth\\LoginPipeline') || !class_exists('Illuminate\\Pipeline\\Pipeline'), 'core without the login pipeline');

// --- login detectors: stuffing vs distributed vs typos ---

it('scores credential stuffing: many usernames from one IP', function () {
    foreach (['anna', 'bob', 'carla', 'dmitri', 'eve', 'frank'] as $name) {
        aasecLogin('198.51.100.50', $name, false);
    }

    aasecScore();

    expect(aasecReasons('198.51.100.50', LoginFailures::NAME))->toBe(['stuffing'])
        ->and(json_decode(aasecEvidence('198.51.100.50')[0]->evidence, true))->toMatchArray(['users' => 6, 'count' => 6])
        ->and((int) Capsule::table('aa_actors')->value('score'))->toBe(30);
});

it('scores a distributed attack: one username from many IPs, each IP once', function () {
    foreach (range(1, 6) as $n) {
        aasecLogin('203.0.113.' . (100 + $n), 'admin', false);
    }

    aasecScore();

    $evidence = Capsule::table('aa_actor_evidence')->where('detector', LoginFailures::NAME)->get();

    expect($evidence)->toHaveCount(6)
        ->and($evidence->map(static fn ($row) => json_decode($row->evidence, true)['reason'])->unique()->all())->toBe(['distributed'])
        ->and(json_decode($evidence[0]->evidence, true)['user'])->toBe(LoginPipe::userHash('admin'))
        ->and(Capsule::table('aa_actors')->pluck('score')->unique()->all())->toBe([10]);

    // A seventh IP joining later gets its own finding; the six are not scored again.
    Carbon::setTestNow(Carbon::now()->addMinute());
    aasecLogin('203.0.113.107', 'admin', false);
    aasecScore();

    expect(Capsule::table('aa_actor_evidence')->where('detector', LoginFailures::NAME)->count())->toBe(7)
        ->and(aasecReasons('203.0.113.107', LoginFailures::NAME))->toBe(['distributed']);
});

it('ignores ordinary typos followed by a successful login', function () {
    foreach (['198.51.100.60' => 'alice', '198.51.100.61' => 'bruno', '198.51.100.62' => 'chen'] as $ip => $name) {
        aasecLogin($ip, $name, false);
        aasecLogin($ip, $name, false);
        aasecLogin($ip, $name, true);
    }

    $result = aasecScore();

    expect($result['signals'])->toBe(9)
        ->and($result['deltas'])->toBe(0)
        ->and(Capsule::table('aa_actor_evidence')->count())->toBe(0)
        ->and(Capsule::table('aa_actors')->count())->toBe(0);
});

it('scores brute force on one account and a success after many failures, marked for notice', function () {
    foreach (range(1, 10) as $_) {
        aasecLogin('198.51.100.70', 'admin', false);
    }

    aasecLogin('198.51.100.70', 'admin', true);
    aasecScore();

    $reasons = aasecReasons('198.51.100.70', LoginFailures::NAME);
    sort($reasons);
    $success = collect(aasecEvidence('198.51.100.70'))->map(static fn ($row) => json_decode($row->evidence, true))->firstWhere('reason', 'success_after_failures');

    expect($reasons)->toBe(['brute_force', 'success_after_failures'])
        ->and($success['notify'])->toBeTrue()
        ->and($success['failures'])->toBe(10)
        ->and((int) Capsule::table('aa_actors')->value('score'))->toBe(20 + 40);
});

// --- other detectors ---

it('scores probes, a 404 burst and payloads in combination', function () {
    $this->app['config']->set(Config::KEY . '.security.thresholds', ['not_found_count' => 5]);
    aasecSiteHasBeacons();

    foreach (['/wp-login.php', '/.env', '/.git/HEAD'] as $path) {
        aasecServerHit('192.0.2.50', 'http://example.com' . $path);
    }

    foreach (range(1, 3) as $n) {
        aasecServerHit('192.0.2.50', 'http://example.com/missing-' . $n . '/');
    }

    aasecServerHit('192.0.2.50', 'http://example.com/item/?id=1%20union%20select%201,2', 200);
    aasecScore();

    $detectors = collect(aasecEvidence('192.0.2.50'))->pluck('detector')->all();
    $payload = json_decode(aasecEvidence('192.0.2.50', 'payload_signatures')[0]->evidence, true);
    $burst = json_decode(aasecEvidence('192.0.2.50', 'not_found_burst')[0]->evidence, true);

    expect($detectors)->toBe(['probe_paths', 'not_found_burst', 'payload_signatures', 'no_js_client'])
        ->and($payload['reason'])->toBe('combined')
        ->and($burst['window_count'])->toBe(6)
        ->and($burst['ratio'])->toBe(0.86)
        ->and((int) Capsule::table('aa_actors')->value('score'))->toBe(75 + 15 + 20 + 5);
});

it('keeps a 404 burst quiet when most of the visitor\'s hits are fine', function () {
    $this->app['config']->set(Config::KEY . '.security.thresholds', ['not_found_count' => 3, 'not_found_ratio' => 0.5]);

    foreach (range(1, 8) as $n) {
        aasecServerHit('192.0.2.60', 'http://example.com/page-' . $n . '/', 200);
    }

    foreach (range(1, 3) as $n) {
        aasecServerHit('192.0.2.60', 'http://example.com/old-' . $n . '/');
    }

    aasecScore();

    expect(aasecEvidence('192.0.2.60'))->toBe([]);
});

it('scores a low payload alone, impersonation, header anomalies, spam referrers and soft signals', function () {
    $ts = '2026-12-08 09:59:00';
    aasecSignal('payload', '192.0.2.70', $ts, ['cats' => 'xss']);
    aasecSignal('bot_impersonation', '192.0.2.71', $ts, ['bot' => 'Googlebot']);
    aasecSignal('header_anomaly', '192.0.2.72', $ts, ['reasons' => 'no_accept,no_language']);
    aasecSignal('referrer_spam', '192.0.2.73', $ts, ['host' => 'semalt.com']);
    aasecSignal('afina_payment_refused', '192.0.2.74', $ts);
    aasecSignal('payment_failed', '192.0.2.74', $ts);
    aasecSignal('bot_claim', '192.0.2.75', $ts, ['bot' => 'Googlebot']);

    aasecScore();

    $scores = Capsule::table('aa_actors')->pluck('score', 'key')->map(static fn ($s) => (int) $s)->all();

    expect($scores)->toBe([
        Ip::actorKey('192.0.2.70')['key'] => 5,
        Ip::actorKey('192.0.2.71')['key'] => 50,
        Ip::actorKey('192.0.2.72')['key'] => 6,
        Ip::actorKey('192.0.2.73')['key'] => 10,
        Ip::actorKey('192.0.2.74')['key'] => 4,
    ]);
});

it('leaves rate findings of a verified crawler alone', function () {
    $ts = '2026-12-08 09:59:00';
    aasecSignal('rate', '66.249.66.2', $ts, ['flags' => 'rate']);
    aasecSignal('rate', '192.0.2.80', $ts, ['flags' => 'rate,sequential', 'hits' => 130, 'sequence' => 25]);
    Capsule::table('aa_bot_checks')->insert(['actor_key' => Ip::actorKey('66.249.66.2')['key'], 'bot' => 'Googlebot', 'result' => 'ok', 'host' => 'x.googlebot.com', 'ts' => $ts]);

    aasecScore();

    $evidence = json_decode(aasecEvidence('192.0.2.80', 'rate_and_breadth')[0]->evidence, true);

    expect(aasecEvidence('66.249.66.2'))->toBe([])
        ->and($evidence)->toMatchArray(['flags' => 'rate,sequential', 'hits' => 130, 'sequence' => 25])
        ->and(aasecEvidence('192.0.2.80')[0]->delta)->toBe(10 + 15);
});

it('turns rejected voucher codes into code guessing, without the code', function () {
    $this->app['config']->set(Config::KEY . '.security.thresholds', ['code_count' => 4]);

    foreach (range(1, 4) as $n) {
        $this->events->dispatch(Conversions::VOUCHER_EVENT, [['ip' => '192.0.2.90', 'code' => 'SUMMER-' . $n, 'reason' => 'unknown']]);
    }

    aanalyticsRunDeferred();
    aasecScore();

    expect(Capsule::table('aa_signals')->where('kind', Conversions::VOUCHER_SIGNAL)->count())->toBe(4)
        ->and(aasecDump(Capsule::table('aa_signals')->get()))->not->toContain('SUMMER')
        ->and(aasecReasons('192.0.2.90', 'code_guessing'))->toBe(['guessing']);
});

it('adds no-js only to actors something else flagged', function () {
    aasecSiteHasBeacons();
    aasecServerHit('192.0.2.95', 'http://example.com/old-page/');
    aasecServerHit('192.0.2.96', 'http://example.com/wp-login.php');
    aasecServerHit('192.0.2.97', 'http://example.com/.env', 404, ['HTTP_USER_AGENT' => 'python-requests/2.31']);
    aasecScore();

    expect(aasecEvidence('192.0.2.95'))->toBe([])
        ->and(collect(aasecEvidence('192.0.2.96'))->pluck('detector')->all())->toBe(['probe_paths', 'no_js_client'])
        // A script is not a browser with JavaScript off.
        ->and(collect(aasecEvidence('192.0.2.97'))->pluck('detector')->all())->toBe(['probe_paths']);
});

it('adds no no-js on a site-day without any beacon', function () {
    aasecServerHit('192.0.2.98', 'http://example.com/wp-login.php');
    aasecScore();

    expect(collect(aasecEvidence('192.0.2.98'))->pluck('detector')->all())->toBe(['probe_paths']);
});

// --- form guard ---

it('checks honeypot, time to submit and links, and records a failure without the fields', function () {
    FormGuard::$clock = static fn () => 1_800_000_000;
    $html = FormGuard::fields('contact');
    preg_match('/name="aa_ts" value="([^"]+)"/', $html, $m);
    $token = $m[1];

    expect($html)->toContain('name="aa_hp"');

    FormGuard::$clock = static fn () => 1_800_000_010;
    $ok = FormGuard::check(['aa_hp' => '', 'aa_ts' => $token, 'message' => 'Hello, see https://example.org'], 'contact');

    expect($ok)->toMatchArray(['ok' => true, 'reasons' => [], 'seconds' => 10]);

    aasecRequest('192.0.2.99', 'http://example.com/contact/', [], 'POST');
    FormGuard::$clock = static fn () => 1_800_000_001;
    $spam = FormGuard::check(['aa_hp' => 'http://spam', 'aa_ts' => $token, 'message' => 'buy http://a http://b www.c [url]d[/url] my-secret-text'], 'contact');

    // A forged or foreign token disables the time check, it is not spam by itself.
    $forged = FormGuard::check(['aa_ts' => '1800000000.' . str_repeat('0', 32), 'message' => 'hi'], 'contact');
    $otherForm = FormGuard::check(['aa_ts' => $token, 'message' => 'hi'], 'newsletter');

    aanalyticsRunDeferred();
    $signal = Capsule::table('aa_signals')->where('kind', FormGuard::SIGNAL)->first();

    expect($spam['reasons'])->toBe(['honeypot', 'too_fast', 'links'])
        ->and($forged)->toMatchArray(['ok' => true, 'seconds' => null])
        ->and($otherForm['ok'])->toBeTrue()
        ->and(Capsule::table('aa_signals')->count())->toBe(1)
        ->and(json_decode($signal->detail, true))->toBe(['form' => 'contact', 'reasons' => 'honeypot,too_fast,links', 'links' => 4, 'seconds' => 1])
        ->and(aasecDump([$signal]))->not->toContain('my-secret-text');

    aasecScore();

    expect(aasecEvidence('192.0.2.99', 'form_spam')[0]->delta)->toBe(20);
});

// --- scorer invariants ---

it('backs every score change with evidence, and a second pass changes nothing', function () {
    foreach (['anna', 'bob', 'carla', 'dmitri', 'eve'] as $name) {
        aasecLogin('198.51.100.90', $name, false);
    }

    aasecServerHit('198.51.100.91', 'http://example.com/wp-admin/');
    aasecServerHit('198.51.100.92', 'http://example.com/a/?q=%3Cscript%3E', 200);
    aasecLogin('198.51.100.93', 'zoe', false);
    aasecLogin('198.51.100.93', 'zoe', true);

    $scorer = new Scorer();
    $at = Carbon::now()->addSeconds(30);
    $first = $scorer->run($at);
    $snapshot = static fn () => [Capsule::table('aa_actors')->orderBy('key')->get()->all(), Capsule::table('aa_actor_evidence')->orderBy('id')->get()->all()];
    [$actors, $evidence] = $snapshot();

    expect($first['deltas'])->toBe(count($evidence))
        ->and($actors)->not->toBe([]);

    foreach ($actors as $actor) {
        $rows = array_filter($evidence, static fn ($row) => $row->actor_key === $actor->key);
        $sum = array_sum(array_map(static fn ($row) => (int) $row->delta, $rows));

        expect($rows)->not->toBe([])
            ->and((int) $actor->score)->toBe($sum)
            ->and((int) $actor->score)->toBe($scorer->score($actor->key, $at));

        foreach ($rows as $row) {
            $data = json_decode($row->evidence, true);
            expect($data['reason'])->toBeString()
                ->and($data['signals'])->not->toBe([]);
        }
    }

    $second = $scorer->run($at->copy()->addSeconds(10));

    expect($second)->toBe(['signals' => 0, 'deltas' => 0, 'actors' => 0, 'refreshed' => 0])
        ->and($snapshot())->toEqual([$actors, $evidence]);
});

it('stores no password, body or full query anywhere', function () {
    aasecLogin('198.51.100.95', 'admin', false);
    aasecLogin('198.51.100.95', AASEC_PASSWORD, false);
    aasecServerHit('198.51.100.95', 'http://example.com/wp-login.php?log=admin&pwd=' . rawurlencode(AASEC_PASSWORD) . '&marker=full-query-marker');
    aasecRequest('198.51.100.95', 'http://example.com/contact/', [], 'POST');
    FormGuard::check(['aa_hp' => 'x', 'message' => 'body-marker ' . AASEC_PASSWORD], 'contact');
    aanalyticsRunDeferred();
    aasecScore();

    $dump = '';

    foreach (['aa_hits', 'aa_events', 'aa_signals', 'aa_actors', 'aa_actor_evidence'] as $table) {
        $dump .= aasecDump(Capsule::table($table)->get());
    }

    expect(Capsule::table('aa_actor_evidence')->count())->toBeGreaterThan(0)
        ->and($dump)->not->toContain('hunter2')
        ->and($dump)->not->toContain(rawurlencode(AASEC_PASSWORD))
        ->and($dump)->not->toContain('body-marker')
        ->and(Capsule::table('aa_signals')->where('path', 'like', '%?%')->count())->toBe(0)
        ->and(Capsule::table('aa_signals')->where('detail', 'like', '%full-query-marker%')->count())->toBe(0);
});

it('decays scores by each detector\'s half-life and refreshes stale ones', function () {
    aasecSignal('probe_path', '192.0.2.120', '2026-12-08 09:59:00', ['pattern' => 'env']);
    aasecSignal('header_anomaly', '192.0.2.120', '2026-12-08 09:59:00', ['reasons' => 'no_accept']);
    aasecScore(Carbon::parse('2026-12-08 09:59:30'));

    $key = Ip::actorKey('192.0.2.120')['key'];

    expect((int) Capsule::table('aa_actors')->value('score'))->toBe(25 + 3);

    // One day later: the header finding (1 day) halves, the probe (7 days) barely moves.
    $result = (new Scorer())->run(Carbon::parse('2026-12-09 09:59:00'));

    expect($result['refreshed'])->toBe(1)
        ->and((int) Capsule::table('aa_actors')->where('key', $key)->value('score'))->toBe((int) round(25 * 0.5 ** (1 / 7) + 1.5));
});

it('waits for rows that may still have lower ids committing', function () {
    $early = aasecSignal('bot_impersonation', '192.0.2.130', '2026-12-08 09:59:00');
    aasecSignal('bot_impersonation', '192.0.2.131', '2026-12-08 10:00:28');
    aasecSignal('bot_impersonation', '192.0.2.132', '2026-12-08 09:59:30');

    $result = (new Scorer())->run(Carbon::parse('2026-12-08 10:00:30'));

    expect($result['signals'])->toBe(1)
        ->and((int) Capsule::table('aa_rollup_state')->where('name', Scorer::WATERMARK)->value('last_id'))->toBe($early);

    expect((new Scorer())->run(Carbon::parse('2026-12-08 10:01:00'))['signals'])->toBe(2);
});

it('prunes actors not seen within the security retention unless an edge action still runs', function () {
    $old = '2026-11-01 00:00:00';
    $rows = [
        ['key' => 'aa01', 'status' => 'observe', 'status_until' => null],
        ['key' => 'aa02', 'status' => 'block', 'status_until' => null],
        ['key' => 'aa03', 'status' => 'block', 'status_until' => '2026-11-02 00:00:00'],
        ['key' => 'aa04', 'status' => 'challenge', 'status_until' => '2027-01-01 00:00:00'],
    ];

    foreach ($rows as $row) {
        Capsule::table('aa_actors')->insert($row + ['kind' => 'ip', 'first_seen' => $old, 'last_seen' => $old]);
    }

    Capsule::table('aa_actors')->insert(['key' => 'aa05', 'kind' => 'ip', 'first_seen' => $old, 'last_seen' => '2026-12-07 00:00:00']);

    $result = (new Pruner())->run(Carbon::now());

    expect($result['aa_actors']['rows'])->toBe(2)
        ->and(Capsule::table('aa_actors')->orderBy('key')->pluck('key')->all())->toBe(['aa02', 'aa04', 'aa05']);
});

it('runs as aa:score and as the score job, and lets a detector be switched off', function () {
    aasecSignal('bot_impersonation', '192.0.2.140', '2026-12-08 09:59:00');
    $this->app['config']->set(Config::KEY . '.security.detectors', ['impersonation' => ['enable' => false]]);
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:01:00'));

    [$code, $output] = aanalyticsRunCommand('aa:score');

    expect($code)->toBe(0)
        ->and($output)->toContain('1 signal(s), 0 score change(s)')
        ->and(Capsule::table('aa_actors')->count())->toBe(0);

    $this->app['config']->set(Config::KEY . '.security.detectors', ['impersonation' => ['weight' => 70]]);
    aasecSignal('bot_impersonation', '192.0.2.141', '2026-12-08 10:00:00');
    $job = Elcreator\aAnalytics\Queue\Jobs::run('score');

    expect($job['result']['deltas'])->toBe(1)
        ->and((int) Capsule::table('aa_actors')->value('score'))->toBe(70);
});

it('keeps signal ids and actor keys in a batch consistent with the stored rows', function () {
    $id = aasecSignal('probe_path', '2001:db8::1', '2026-12-08 09:59:00', ['pattern' => 'env', 'visitor' => str_repeat('ab', 8)]);
    $signal = Signal::fromRow(Capsule::table('aa_signals')->find($id));
    $batch = new Batch([$signal], $id);

    expect($signal->ip)->toBe('2001:db8::1')
        ->and($signal->visitor())->toBe(str_repeat('ab', 8))
        ->and($batch->byActor(['probe_path']))->toHaveKey(Ip::actorKey('2001:db8::1')['key'])
        ->and($batch->history(['probe_path'], '2001:db8::1', '2026-12-08 00:00:00'))->toHaveCount(1);
});

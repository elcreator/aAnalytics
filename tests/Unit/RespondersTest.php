<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Capture\Listeners;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Http\CollectController;
use Elcreator\aAnalytics\Http\DashboardWidget;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Reports\Security;
use Elcreator\aAnalytics\Security\Blocklist;
use Elcreator\aAnalytics\Security\Challenge;
use Elcreator\aAnalytics\Security\Digest;
use Elcreator\aAnalytics\Security\Guard;
use Elcreator\aAnalytics\Security\LoginPipe;
use Elcreator\aAnalytics\Security\Policy;
use Elcreator\aAnalytics\Security\ProofOfWork;
use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Security\ScoreDelta;
use Elcreator\aAnalytics\Security\Scorer;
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
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $this->fired = [];
    foreach ([Responder::THREAT_DETECTED, Responder::THREAT_CLEARED] as $name) {
        $this->events->listen($name, function ($payload) use ($name) {
            $this->fired[] = [$name, $payload];
        });
    }
    $this->terminated = [];
    Guard::$terminate = function (int $status, array $headers, string $body) {
        $this->terminated[] = [$status, $headers];
    };
    $_SESSION = ['_token' => 'tok-123'];
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
});

function aaresMode(string $mode): void
{
    Illuminate\Container\Container::getInstance()['config']->set(Config::KEY . '.security.mode', $mode);
}

/** Give an IP `$points` of fresh evidence through the scorer's own write path. */
function aaresScore(string $ip, int $points, ?string $ts = null, string $detector = 'probe_paths'): void
{
    $key = Ip::actorKey($ip);
    $ts ??= Carbon::now()->format('Y-m-d H:i:s');
    (new Scorer())->apply([new ScoreDelta($key['key'], 'ip', $ip, $detector, $points, ['reason' => 'test'], $ts)], Carbon::now());
}

function aaresActor(string $ipOrKey): ?object
{
    $key = Responder::resolve($ipOrKey);

    return Capsule::table('aa_actors')->where('key', $key['key'])->first();
}

function aaresRequest(string $ip, string $uri = 'http://example.com/', string $method = 'GET', array $post = []): Request
{
    $request = Request::create($uri, $method, $post, [], [], [
        'REMOTE_ADDR' => $ip,
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/133.0',
        'HTTP_ORIGIN' => 'http://example.com',
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
    ], $method === 'POST' && $post === [] ? '{"v":1,"items":[]}' : null);
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    return $request;
}

/** @return object a fake acloudflare.edge v1 binding that records its calls */
function aaresEdge(bool $canBlock = true): object
{
    $edge = new class ($canBlock) {
        public array $calls = [];

        public function __construct(public bool $can)
        {
        }

        public function contractVersion(): int
        {
            return 1;
        }

        public function canBlock(): bool
        {
            return $this->can;
        }

        public function blockIp(string $ip, string $mode, string $note, ?int $ttl): bool
        {
            $this->calls[] = ['block', $ip, $mode, $ttl];

            return true;
        }

        public function unblockIp(string $ip): bool
        {
            $this->calls[] = ['unblock', $ip];

            return true;
        }
    };
    Illuminate\Container\Container::getInstance()->instance('acloudflare.edge', $edge);

    return $edge;
}

/** Run a login attempt through the pipe; answers the exception message or 'ok'. */
function aaresLogin(string $ip, array $post = []): string
{
    aaresRequest($ip, 'http://example.com/manager/', 'POST', $post + ['username' => 'admin']);
    $attempt = (object) ['stage' => 'login', 'data' => ['username' => 'admin', 'password' => 'x']];

    try {
        (new LoginPipe())->handle($attempt, static fn () => (object) ['id' => 1]);

        return 'ok';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

// --- config, states, decay --------------------------------------------------------------

it('reads modes, thresholds, ttls and limits with safe fallbacks', function () {
    expect(Config::securityMode())->toBe('observe')
        ->and(Config::securityStateThreshold('challenge'))->toBe(50)
        ->and(Config::securityStateThreshold('block'))->toBe(100)
        ->and(Config::securityTtl('block'))->toBe(86400)
        ->and(Config::securityAutoLimit('edge'))->toBe(10);

    aaresMode('respond');
    expect(Config::securityMode())->toBe('auto');
    aaresMode('panic');
    expect(Config::securityMode())->toBe('observe');

    $this->app['config']->set(Config::KEY . '.security.states', ['challenge' => 80, 'block' => 30]);
    $this->app['config']->set(Config::KEY . '.security.subnet', ['min_ips' => 1]);
    expect(Config::securityStateThreshold('block'))->toBe(80)
        ->and(Config::securitySubnet())->toBe(['min_ips' => 2, 'min_score' => 50]);
});

it('maps scores to states at the thresholds', function () {
    expect(Policy::recommend(49))->toBe('observe')
        ->and(Policy::recommend(50))->toBe('challenge')
        ->and(Policy::recommend(99))->toBe('challenge')
        ->and(Policy::recommend(100))->toBe('block');
});

it('decays evidence by half per half-life of its detector, subnets included', function () {
    aaresScore('203.0.113.7', 80, '2026-12-09 12:00:00');
    $key = Ip::actorKey('203.0.113.7')['key'];
    $scorer = new Scorer();

    // probe_paths: 7-day half-life.
    expect($scorer->score($key, Carbon::parse('2026-12-16 12:00:00')))->toBe(40);

    Capsule::table('aa_actor_evidence')->insert(['actor_key' => '203.0.113.0/24', 'ts' => '2026-12-10 12:00:00', 'detector' => Scorer::SUBNET, 'delta' => 100, 'evidence' => '{}']);
    expect($scorer->score('203.0.113.0/24', Carbon::parse('2026-12-11 12:00:00')))->toBe(50)
        ->and($scorer->score('203.0.113.0/24', Carbon::parse('2026-12-12 12:00:00')))->toBe(25);
});

it('escalates a subnet only from several strong IPs, once per change', function () {
    $delta = static fn (string $ip, int $points) => new ScoreDelta(Ip::actorKey($ip)['key'], 'ip', $ip, 'probe_paths', $points, ['reason' => 'x'], '2026-12-10 12:00:00');
    $scorer = new Scorer();

    // One noisy IP and a weak neighbour: no subnet blame (CGNAT).
    $scorer->apply([$delta('198.51.100.1', 300), $delta('198.51.100.2', 10)], Carbon::now());
    expect($scorer->escalateSubnets([$delta('198.51.100.1', 0)], Carbon::now()))->toBe(0)
        ->and(aaresActor('198.51.100.0/24'))->toBeNull();

    $scorer->apply([$delta('198.51.100.3', 60), $delta('198.51.100.4', 70)], Carbon::now());
    expect($scorer->escalateSubnets([$delta('198.51.100.3', 0)], Carbon::now()))->toBe(1);

    $subnet = aaresActor('198.51.100.0/24');
    $row = Capsule::table('aa_actor_evidence')->where('actor_key', '198.51.100.0/24')->first();
    expect($subnet->kind)->toBe('subnet')
        // The level three members reach (300, 70, 60 -> 60), never their sum.
        ->and((int) $subnet->score)->toBe(60)
        ->and($row->detector)->toBe('subnet')
        ->and(json_decode($row->evidence, true))->toMatchArray(['reason' => 'subnet_ips', 'ips' => 3, 'level' => 60])
        // A rerun adds nothing; an IPv6 key never matches an IPv4 prefix.
        ->and($scorer->escalateSubnets([$delta('198.51.100.3', 0)], Carbon::now()))->toBe(0)
        ->and(Scorer::strongMembers('198.51.100.0/24', 50))->toHaveCount(3);
});

// --- observe guarantee -------------------------------------------------------------------

it('blocks nothing in observe mode, whatever the score or state', function () {
    $edge = aaresEdge();
    aaresScore('203.0.113.9', 500);
    // Even a manager's block stays unenforced while the mode is observe.
    expect((new Responder())->manual('203.0.113.9', 'block', 'test'))->toBeTrue();
    $result = (new Responder())->run();

    expect($result['applied'])->toBe(0)
        ->and($edge->calls)->toBe([])
        ->and($this->fired)->toBe([])
        ->and(Guard::decide('203.0.113.9'))->toBeNull();

    aaresRequest('203.0.113.9', 'http://example.com/page');
    Listeners::onWebPageInit();
    Listeners::onPageNotFound();
    expect($this->terminated)->toBe([]);

    $response = (new CollectController())->handle(aaresRequest('203.0.113.9', 'http://example.com/_e', 'POST'));
    expect($response->getStatusCode())->not->toBe(403)
        ->and(aaresLogin('203.0.113.9'))->toBe('ok');

    // An unblocked high scorer stays observe after a pass.
    aaresScore('203.0.113.10', 500);
    (new Responder())->run();
    expect(aaresActor('203.0.113.10')->status)->toBe('observe');
});

// --- auto mode ---------------------------------------------------------------------------

it('challenges and blocks automatically with an expiry and tells the edge by event', function () {
    aaresMode('auto');
    aaresScore('203.0.113.20', 60);
    aaresScore('203.0.113.21', 150);
    $result = (new Responder())->run();

    $challenged = aaresActor('203.0.113.20');
    $blocked = aaresActor('203.0.113.21');
    expect($result['applied'])->toBe(2)
        ->and($challenged->status)->toBe('challenge')
        ->and($challenged->status_until)->toBe('2026-12-10 13:00:00')
        ->and($blocked->status)->toBe('block')
        ->and($blocked->status_until)->toBe('2026-12-11 12:00:00')
        ->and($blocked->edge_ref)->toBe(Responder::EDGE_EVENT_REF)
        ->and($this->fired)->toHaveCount(2);

    $payload = collect($this->fired)->first(fn ($f) => $f[1]['ip'] === '203.0.113.21')[1];
    expect(array_keys($payload))->toBe(['ip', 'subnet', 'score', 'kinds', 'evidence', 'recommended', 'ttl'])
        ->and($payload)->toMatchArray(['subnet' => '203.0.113.0/24', 'score' => 150, 'kinds' => ['probe_paths'], 'recommended' => 'block', 'ttl' => 86400]);

    // A second pass without new evidence does nothing.
    expect((new Responder())->run()['applied'])->toBe(0)
        ->and($this->fired)->toHaveCount(2);

    // New evidence takes the challenged actor to a block.
    Carbon::setTestNow('2026-12-10 12:10:00');
    aaresScore('203.0.113.20', 60);
    (new Responder())->run();
    expect(aaresActor('203.0.113.20')->status)->toBe('block');
});

it('uses blockIp when the edge can block, never both', function () {
    aaresMode('auto');
    $edge = aaresEdge();
    aaresScore('203.0.113.30', 120);
    (new Responder())->run();

    expect($edge->calls)->toBe([['block', '203.0.113.30', 'block', 86400]])
        ->and($this->fired)->toBe([])
        ->and(aaresActor('203.0.113.30')->edge_ref)->toBe(Responder::EDGE_BINDING_REF);
});

it('keeps to the hourly auto limits and leaves the rest as suggestions', function () {
    aaresMode('auto');
    $this->app['config']->set(Config::KEY . '.security.auto', ['block' => 1, 'challenge' => 0, 'edge' => 0]);
    $edge = aaresEdge();
    aaresScore('203.0.113.40', 200);
    aaresScore('203.0.113.41', 150);
    aaresScore('203.0.113.42', 60);
    $result = (new Responder())->run();

    expect($result['applied'])->toBe(1)
        ->and($result['limited'])->toBe(2)
        ->and(aaresActor('203.0.113.40')->status)->toBe('block')
        ->and(aaresActor('203.0.113.41')->status)->toBe('observe')
        ->and(aaresActor('203.0.113.42')->status)->toBe('observe')
        // Edge limit 0: the event instead of blockIp.
        ->and($edge->calls)->toBe([])
        ->and($this->fired)->toHaveCount(1)
        ->and(Security::build('suggested')['actors'])->toHaveCount(2);

    // The limited actors are not counted again without new evidence.
    expect((new Responder())->run()['limited'])->toBe(0);

    // An hour later the window has room again, but only new evidence brings an actor back.
    Carbon::setTestNow('2026-12-10 13:30:00');
    aaresScore('203.0.113.41', 10);
    $again = (new Responder())->run();
    expect($again['applied'])->toBe(1)
        ->and(aaresActor('203.0.113.41')->status)->toBe('block');
});

it('never touches allowed actors: manual allow, allowlist, verified bots, managers', function () {
    aaresMode('auto');
    $this->app['config']->set(Config::KEY . '.security.allowlist', ['192.0.2.0/24']);
    aaresScore('192.0.2.5', 500);
    aaresScore('203.0.113.50', 500);
    Capsule::table('aa_actors')->where('key', Ip::actorKey('203.0.113.50')['key'])->update(['verified_bot' => 'Googlebot']);
    aaresScore('203.0.113.51', 500);
    (new Responder())->manual('203.0.113.51', 'allow', 'our monitor');
    Capsule::schema()->create('active_user_sessions', function ($table) {
        $table->string('sid', 128);
        $table->unsignedInteger('internalKey')->default(0);
        $table->unsignedInteger('lasthit')->default(0);
        $table->string('ip', 45)->default('');
    });
    Capsule::table('active_user_sessions')->insert(['sid' => 's', 'internalKey' => 1, 'lasthit' => time(), 'ip' => '203.0.113.52']);
    aaresScore('203.0.113.52', 500);
    aaresScore('127.0.0.1', 500);

    expect((new Responder())->run()['applied'])->toBe(0);

    foreach (['192.0.2.5', '203.0.113.50', '203.0.113.52', '127.0.0.1'] as $ip) {
        expect(aaresActor($ip)->status)->toBe('observe');
    }

    expect(aaresActor('203.0.113.51')->status)->toBe('allow')
        ->and(aaresActor('203.0.113.51')->status_until)->toBeNull();
});

it('expires states, clears the edge, and renews only on new evidence', function () {
    aaresMode('auto');
    $edge = aaresEdge();
    aaresScore('203.0.113.60', 150);
    (new Responder())->run();

    Carbon::setTestNow('2026-12-11 12:00:01');
    $result = (new Responder())->run();
    $actor = aaresActor('203.0.113.60');

    expect($result['expired'])->toBe(1)
        ->and($actor->status)->toBe('observe')
        ->and($actor->status_until)->toBeNull()
        ->and($actor->edge_ref)->toBe('')
        ->and($edge->calls[1])->toBe(['unblock', '203.0.113.60'])
        ->and($this->fired)->toBe([[Responder::THREAT_CLEARED, ['ip' => '203.0.113.60']]])
        // The decayed score is still over the block threshold, but there is nothing new.
        ->and((int) $actor->score)->toBeGreaterThanOrEqual(100)
        ->and(aaresActor('203.0.113.60')->status)->toBe('observe');

    aaresScore('203.0.113.60', 5);
    (new Responder())->run();
    expect(aaresActor('203.0.113.60')->status)->toBe('block');
});

// --- local responder -----------------------------------------------------------------------

it('compiles challenged and blocked actors into a PHP array and reads it without a query', function () {
    aaresMode('suggest');
    (new Responder())->manual('203.0.113.70', 'block', 'probing', 600);
    (new Responder())->manual('203.0.113.71', 'challenge', 'logins');
    (new Responder())->manual('198.51.100.0/24', 'block', 'botnet');
    (new Responder())->manual('198.51.100.9', 'allow', 'partner');

    $list = include Blocklist::path();
    expect($list['ip'])->toHaveKey(Ip::actorKey('203.0.113.70')['key'])
        ->and($list['net'])->toHaveKey('198.51.100.0/24')
        ->and($list['allow'])->toHaveKey(Ip::actorKey('198.51.100.9')['key']);

    Capsule::connection()->enableQueryLog();
    $block = Guard::decide('203.0.113.70');
    $challenge = Guard::decide('203.0.113.71');
    $subnet = Guard::decide('198.51.100.20');
    $allowed = Guard::decide('198.51.100.9');
    expect(Capsule::connection()->getQueryLog())->toBe([])
        ->and($block['state'])->toBe('block')
        ->and($block['retry'])->toBeGreaterThan(590)->toBeLessThanOrEqual(600)
        ->and($challenge['state'])->toBe('challenge')
        ->and($subnet['state'])->toBe('block')
        ->and($allowed)->toBeNull()
        // Expired by time alone, before the next pass rewrites the file.
        ->and(Guard::decide('203.0.113.70', Carbon::now()->getTimestamp() + 601))->toBeNull();

    // A missing or broken file means no list.
    file_put_contents(Blocklist::path(), '<?php return "nope";');
    expect(Guard::decide('203.0.113.70'))->toBeNull();
});

it('never lets a subnet block catch a manager or a verified bot inside it', function () {
    aaresMode('suggest');
    Capsule::schema()->create('active_user_sessions', function ($table) {
        $table->string('sid', 128);
        $table->unsignedInteger('internalKey')->default(0);
        $table->unsignedInteger('lasthit')->default(0);
        $table->string('ip', 45)->default('');
    });
    Capsule::table('active_user_sessions')->insert(['sid' => 's', 'internalKey' => 1, 'lasthit' => time(), 'ip' => '198.51.100.5']);
    aaresScore('198.51.100.6', 10);
    Capsule::table('aa_actors')->where('key', Ip::actorKey('198.51.100.6')['key'])->update(['verified_bot' => 'Googlebot']);

    // Rule-allowed actors cannot be blocked by hand either.
    expect((new Responder())->manual('198.51.100.5', 'block', 'x'))->toBeFalse()
        ->and((new Responder())->manual('198.51.100.0/24', 'block', 'botnet'))->toBeTrue()
        ->and(Guard::decide('198.51.100.7')['state'])->toBe('block')
        ->and(Guard::decide('198.51.100.5'))->toBeNull()
        ->and(Guard::decide('198.51.100.6'))->toBeNull();
});

it('refuses blocked clients on pages and at the collector, leaves challenged ones alone', function () {
    aaresMode('suggest');
    (new Responder())->manual('203.0.113.80', 'block', 'probing', 600);
    (new Responder())->manual('203.0.113.81', 'challenge', 'logins');

    aaresRequest('203.0.113.80', 'http://example.com/wp-login.php');
    Listeners::onPageNotFound();
    expect($this->terminated)->toHaveCount(1)
        ->and($this->terminated[0][0])->toBe(403)
        ->and($this->terminated[0][1]['Retry-After'])->toBe('600');

    aaresRequest('203.0.113.81', 'http://example.com/');
    Listeners::onWebPageInit();
    expect($this->terminated)->toHaveCount(1);

    $this->app['config']->set(Config::KEY . '.security.local.status', 429);
    Capsule::connection()->enableQueryLog();
    $response = (new CollectController())->handle(aaresRequest('203.0.113.80', 'http://example.com/_e', 'POST'));
    expect($response->getStatusCode())->toBe(429)
        ->and($response->headers->get('Retry-After'))->toBe('600')
        ->and(Capsule::connection()->getQueryLog())->toBe([]);

    // A signed-in manager is never stopped on the front end.
    AanalyticsTestCore::$manager = 1;
    aaresRequest('203.0.113.80', 'http://example.com/');
    Listeners::onWebPageInit();
    expect($this->terminated)->toHaveCount(1);
});

it('refuses blocked logins before the credentials and challenges the challenged', function () {
    aaresMode('suggest');
    $this->app['config']->set(Config::KEY . '.security.challenge.method', 'captcha');
    (new Responder())->manual('203.0.113.90', 'block', 'probing', 600);
    (new Responder())->manual('203.0.113.91', 'challenge', 'logins');
    $reached = false;
    aaresRequest('203.0.113.90', 'http://example.com/manager/', 'POST', ['username' => 'admin']);

    try {
        (new LoginPipe())->handle((object) ['stage' => 'login', 'data' => ['username' => 'admin']], static function () use (&$reached) {
            $reached = true;
        });
    } catch (Throwable $e) {
        expect($e->getMessage())->toContain('10 minute');
    }

    aanalyticsRunDeferred();
    expect($reached)->toBeFalse()
        ->and(Capsule::table('aa_signals')->where('kind', LoginPipe::FAILED)->count())->toBe(0)
        // Remember-me logins are left alone.
        ->and(aaresLogin('203.0.113.91', []))->toBe(Elcreator\aAnalytics\Support\Lang::get('login_challenge'));

    $_SESSION['veriword'] = 'ab12';
    expect(aaresLogin('203.0.113.91', ['captcha_code' => 'zz']))->toBe(Elcreator\aAnalytics\Support\Lang::get('login_challenge'))
        ->and(aaresLogin('203.0.113.91', ['captcha_code' => 'ab12']))->toBe('ok');
});

it('picks the challenge method: Turnstile pipe, else captcha, else proof of work', function () {
    expect(Challenge::method())->toBe(function_exists('imagecreatetruecolor') ? 'captcha' : 'pow');
    $this->app['config']->set(Config::KEY . '.security.challenge.method', 'pow');
    expect(Challenge::method())->toBe('pow')
        ->and(Challenge::passed('turnstile', '1.2.3.4', []))->toBeTrue()
        ->and(Challenge::passed('captcha', '1.2.3.4', ['captcha_code' => ''], ['veriword' => '']))->toBeFalse();

    // The core captcha is switched on for a challenged client only.
    aaresMode('suggest');
    $this->app['config']->set(Config::KEY . '.security.challenge.method', 'captcha');
    (new Responder())->manual('203.0.113.95', 'challenge', 'logins');
    expect(Challenge::forceCaptcha('203.0.113.96'))->toBeFalse()
        ->and(evo()->getConfig('use_captcha'))->toBeNull()
        ->and(Challenge::forceCaptcha('203.0.113.95'))->toBeTrue()
        ->and(evo()->getConfig('use_captcha'))->toBe(1);
});

it('verifies a proof of work bound to the IP and its expiry', function () {
    $this->app['config']->set(Config::KEY . '.security.challenge.pow_bits', 8);
    $token = ProofOfWork::issue('203.0.113.99', 1_000_000);
    $answer = ProofOfWork::solve($token);

    expect($answer)->not->toBeNull()
        ->and(ProofOfWork::verify($answer, '203.0.113.99', 1_000_100))->toBeTrue()
        ->and(ProofOfWork::verify($answer, '203.0.113.98', 1_000_100))->toBeFalse()
        ->and(ProofOfWork::verify($answer, '203.0.113.99', 1_000_000 + ProofOfWork::TTL + 1))->toBeFalse()
        ->and(ProofOfWork::verify(str_replace('.8.', '.1.', $answer), '203.0.113.99', 1_000_100))->toBeFalse()
        ->and(ProofOfWork::leadingZeroBits("\x00\x0f"))->toBe(12)
        ->and(ProofOfWork::leadingZeroBits("\x80"))->toBe(0);
});

it('recompiles the local list when aCloudflare reports an IP action', function () {
    aaresMode('suggest');
    Events::ipActioned(['ip' => '203.0.113.110', 'mode' => 'block', 'ttl' => 600, 'note' => 'x', 'source' => 'panel']);

    expect(Guard::decide('203.0.113.110')['state'])->toBe('block')
        ->and($this->fired)->toBe([]);
});

// --- manual actions, tab, export, notify ---------------------------------------------------------

it('applies manual actions with a reason and writes them to the timeline', function () {
    aaresMode('suggest');
    $edge = aaresEdge();
    $responder = new Responder();

    expect($responder->manual('203.0.113.120', 'block', ''))->toBeFalse()
        ->and($responder->manual('not-an-ip', 'block', 'x'))->toBeFalse()
        ->and($responder->manual('203.0.113.120', 'nuke', 'x'))->toBeFalse()
        ->and($responder->manual('203.0.113.120', 'block', 'scanner', 3600, 7))->toBeTrue()
        ->and($edge->calls)->toBe([['block', '203.0.113.120', 'block', 3600]])
        ->and($responder->manual('203.0.113.120', 'unblock', 'false positive', null, 7))->toBeTrue()
        ->and($edge->calls[1])->toBe(['unblock', '203.0.113.120']);

    $actor = Security::actor('203.0.113.120');
    expect($actor['status'])->toBe('observe')
        ->and(array_column(array_column($actor['timeline'], 'detail'), 'action'))->toContain('unblock', 'block')
        ->and($actor['timeline'][0]['detail'])->toMatchArray(['reason' => 'false positive', 'user' => 7]);
});

it('shows the Security tab, takes actions and exports CSV', function () {
    aanalyticsViews();
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security', 'aanalytics_manage'];
    aaresScore('203.0.113.130', 70);
    $controller = new ManagerController();

    $html = $controller->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'security', 'actor' => '203.0.113.130']))->getContent();
    expect($html)->toContain('203.0.113.130')
        ->and($html)->toContain('security/action')
        ->and($html)->toContain('probe_paths')
        ->and($html)->toContain('security.csv');

    $missing = $controller->securityAction(aanalyticsManagerRequest('POST', '/security/action', ['_token' => 'tok-123', 'target' => '203.0.113.130', 'action' => 'block'], ['Accept' => 'application/json']));
    $csrf = $controller->securityAction(aanalyticsManagerRequest('POST', '/security/action', ['target' => '203.0.113.130', 'action' => 'block', 'reason' => 'x']));
    $done = $controller->securityAction(aanalyticsManagerRequest('POST', '/security/action', ['_token' => 'tok-123', 'target' => '203.0.113.130', 'action' => 'block', 'reason' => 'scanner', 'ttl' => '3600', 'tab' => 'security', 'actor' => Ip::actorKey('203.0.113.130')['key']]));

    expect($missing->getStatusCode())->toBe(422)
        ->and($csrf->getStatusCode())->toBe(419)
        ->and($done->getStatusCode())->toBe(303)
        ->and($done->headers->get('Location'))->toContain('tab=security')->toContain('notice=security_done')
        ->and(aaresActor('203.0.113.130')->status)->toBe('block');

    Capsule::table('aa_actors')->where('key', Ip::actorKey('203.0.113.130')['key'])->update(['note' => '=HYPERLINK("x")']);
    $csv = $controller->securityExport(aanalyticsManagerRequest('GET', '/security.csv'));
    expect($csv->headers->get('Content-Type'))->toContain('text/csv')
        ->and($csv->getContent())->toContain('203.0.113.130')
        ->and($csv->getContent())->toContain("'=HYPERLINK");

    $json = json_decode($controller->security(aanalyticsManagerRequest('GET', '/security.json', ['filter' => 'block']))->getContent(), true);
    expect($json['ok'])->toBeTrue()
        ->and($json['actors'][0]['ip'])->toBe('203.0.113.130');

    AanalyticsTestCore::$permissions = ['aanalytics'];
    expect($controller->securityExport(aanalyticsManagerRequest('GET', '/security.csv'))->getStatusCode())->toBe(403)
        ->and($controller->securityAction(aanalyticsManagerRequest('POST', '/security/action', ['_token' => 'tok-123']))->getStatusCode())->toBe(403);
});

it('keeps actors and their IPs from a role without the security permission', function () {
    aanalyticsViews();
    aaresScore('203.0.113.150', 70);
    $controller = new ManagerController();
    $page = static fn (array $query = []) => $controller->index(aanalyticsManagerRequest('GET', '/', $query))->getContent();

    foreach ([['aanalytics'], ['aanalytics', 'aanalytics_manage']] as $permissions) {
        AanalyticsTestCore::$permissions = $permissions;
        $json = $controller->security(aanalyticsManagerRequest('GET', '/security.json'));

        expect($json->getStatusCode())->toBe(403)
            ->and($json->getContent())->not->toContain('203.0.113.150')
            ->and($controller->securityExport(aanalyticsManagerRequest('GET', '/security.csv'))->getStatusCode())->toBe(403)
            ->and($controller->export(aanalyticsManagerRequest('GET', '/export', ['report' => 'actors']))->getStatusCode())->toBe(403)
            ->and($page())->not->toContain('tab=security')
            ->and($page(['tab' => 'security', 'actor' => '203.0.113.150']))->not->toContain('203.0.113.150')->not->toContain('security.csv');
    }

    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security'];
    expect($controller->security(aanalyticsManagerRequest('GET', '/security.json'))->getContent())->toContain('203.0.113.150')
        ->and($page())->toContain('tab=security')
        ->and($page(['tab' => 'security']))->toContain('203.0.113.150')->not->toContain('security.csv')
        ->and($controller->securityExport(aanalyticsManagerRequest('GET', '/security.csv'))->getStatusCode())->toBe(403)
        ->and($controller->export(aanalyticsManagerRequest('GET', '/export', ['report' => 'actors']))->getStatusCode())->toBe(403);

    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security', 'aanalytics_manage'];
    expect($controller->securityExport(aanalyticsManagerRequest('GET', '/security.csv'))->getContent())->toContain('203.0.113.150')
        ->and($controller->export(aanalyticsManagerRequest('GET', '/export', ['report' => 'actors']))->getContent())->toContain('203.0.113.150');
});

it('refuses a security action to a role that cannot see actors', function () {
    aanalyticsViews();
    $controller = new ManagerController();
    $post = static fn () => $controller->securityAction(aanalyticsManagerRequest('POST', '/security/action', ['_token' => 'tok-123', 'target' => '203.0.113.131', 'action' => 'block', 'reason' => 'scanner']));

    foreach ([['aanalytics_manage'], ['aanalytics', 'aanalytics_manage'], ['aanalytics', 'aanalytics_security']] as $permissions) {
        AanalyticsTestCore::$permissions = $permissions;
        expect($post()->getStatusCode())->toBe(403);
    }

    expect(Capsule::table('aa_actors')->count())->toBe(0);

    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security', 'aanalytics_manage'];
    expect($post()->getStatusCode())->toBe(303)
        ->and(aaresActor('203.0.113.131')->status)->toBe('block');
});

it('alerts on the dashboard and builds the daily digest', function () {
    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security'];
    aaresMode('suggest');
    aaresScore('203.0.113.140', 70);
    (new Responder())->manual('203.0.113.141', 'block', 'scanner');

    expect(Digest::counts())->toBe(['challenge' => 0, 'block' => 1, 'suggested' => 1])
        ->and(DashboardWidget::securityAlert())->toContain('1 blocked')
        ->and(Digest::build()['body'])->toContain('203.0.113.140')->toContain('manual:block')->toContain('1 blocked')
        // No recipient: nothing is sent.
        ->and(Digest::send())->toBeFalse();

    // A viewer without the security permission gets no security line, not even counts.
    AanalyticsTestCore::$permissions = ['aanalytics'];
    expect(DashboardWidget::securityAlert())->toBe('')
        ->and(DashboardWidget::body())->not->toContain('aa-security-alert');

    AanalyticsTestCore::$permissions = ['aanalytics', 'aanalytics_security'];
    $this->app['config']->set(Config::KEY . '.security.responders.notify', false);
    expect(DashboardWidget::securityAlert())->toBe('');
});

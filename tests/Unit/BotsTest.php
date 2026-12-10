<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Classify\BotClaims;
use Elcreator\aAnalytics\Classify\Bots;
use Elcreator\aAnalytics\Classify\DnsResolver;
use Elcreator\aAnalytics\Classify\Resolver;
use Elcreator\aAnalytics\Classify\Verification;
use Elcreator\aAnalytics\Classify\VerifyJob;
use Elcreator\aAnalytics\Contract\Edge;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Queue\Jobs;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Retention\Pruner;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

const AA_BOTS_HUMAN = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
const AA_BOTS_GOOGLE = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
const AA_BOTS_GOOGLE_IP = '66.249.66.1';

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->router = new Router(new Dispatcher($this->app), $this->app);
    $this->app->instance('router', $this->router);
    (new aAnalyticsServiceProvider($this->app))->boot();
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
});

/** Post one beacon (a list of items) from `$ip` with `$ua` at `$at` and run the deferred flush. */
function aanalyticsBotsPost(string $ua, string $ip, string $at, array $items): void
{
    static $n = 0;
    Carbon::setTestNow(Carbon::parse($at));

    foreach ($items as $i => $item) {
        $items[$i] = $item + ['id' => 'bots-beacon-' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT), 'd' => 1, 'u' => 'http://example.com/'];
    }

    $request = Request::create('http://example.com/_e', 'POST', [], [], [], [
        'REMOTE_ADDR' => $ip,
        'HTTP_ORIGIN' => 'http://example.com',
        'HTTP_USER_AGENT' => $ua,
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
    ], json_encode($items));
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    expect(test()->router->dispatch($request)->getStatusCode())->toBe(204);
    aanalyticsRunDeferred();
}

/** One raw hit row with neutral defaults. */
function aanalyticsBotsHit(array $row): void
{
    Capsule::table('aa_hits')->insert($row + [
        'site_key' => 'default', 'source' => 'beacon', 'doc_id' => 1, 'path' => '/', 'status' => 200,
        'channel' => 'direct', 'device' => 'desktop', 'browser' => 'Chrome', 'os' => 'Windows',
    ]);
}

/** A resolver with fixed answers; records every lookup. */
function aanalyticsResolver(array $ptr, array $a): Resolver
{
    return new class ($ptr, $a) implements Resolver {
        public array $calls = [];

        public function __construct(private array $ptr, private array $a)
        {
        }

        public function reverse(string $ip): ?string
        {
            $this->calls[] = 'ptr ' . $ip;

            return array_key_exists($ip, $this->ptr) ? $this->ptr[$ip] : null;
        }

        public function forward(string $host): ?array
        {
            $this->calls[] = 'a ' . $host;

            return array_key_exists($host, $this->a) ? $this->a[$host] : null;
        }
    };
}

// --- user-agent fixtures ---

it('classifies user-agent fixtures by class and name', function (string $ua, ?string $class, string $name) {
    $bot = Bots::classify($ua);

    expect($bot['class'] ?? null)->toBe($class)
        ->and($bot['name'] ?? '')->toBe($name);
})->with([
    'Googlebot' => [AA_BOTS_GOOGLE, 'search', 'Googlebot'],
    'Googlebot smartphone' => ['Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.69 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'search', 'Googlebot'],
    'Googlebot-Image' => ['Googlebot-Image/1.0', 'search', 'Googlebot-Image'],
    'bingbot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/116.0.1938.76 Safari/537.36', 'search', 'bingbot'],
    'YandexBot' => ['Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)', 'search', 'YandexBot'],
    'Applebot' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)', 'search', 'Applebot'],
    'GPTBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)', 'ai', 'GPTBot'],
    'ClaudeBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'ai', 'ClaudeBot'],
    'CCBot' => ['CCBot/2.0 (https://commoncrawl.org/faq/)', 'ai', 'CCBot'],
    'PerplexityBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)', 'ai', 'PerplexityBot'],
    'AhrefsBot' => ['Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', 'seo', 'AhrefsBot'],
    'SemrushBot' => ['Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)', 'seo', 'SemrushBot'],
    'facebookexternalhit' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'social', 'facebookexternalhit'],
    'TelegramBot' => ['TelegramBot (like TwitterBot)', 'social', 'TelegramBot'],
    'UptimeRobot' => ['Mozilla/5.0+(compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)', 'monitor', 'UptimeRobot'],
    'Feedly' => ['Feedly/1.0 (+http://www.feedly.com/fetcher.html; 42 subscribers)', 'feed', 'Feedly'],
    'curl' => ['curl/8.4.0', 'library', 'curl'],
    'python-requests' => ['python-requests/2.31.0', 'library', 'python-requests'],
    'HeadlessChrome' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36', 'headless', 'HeadlessChrome'],
    'unknown crawler' => ['Mozilla/5.0 (compatible; Acmebot/1.0)', 'other', ''],
    'empty' => ['', 'library', ''],
    'Chrome' => [AA_BOTS_HUMAN, null, ''],
    'Safari iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', null, ''],
    'Firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0', null, ''],
    'Pinterest in-app browser' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [Pinterest/iOS]', null, ''],
    'Pinterest crawler' => ['Pinterest/0.2 (+https://www.pinterest.com/bot.html)', 'social', 'Pinterestbot'],
    'Sogou browser' => ['Mozilla/5.0 (Linux; Android 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/88.0 Mobile Safari/537.36 SogouMobileBrowser/5.29.10', null, ''],
    'Sogou spider' => ['Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07)', 'search', 'Sogou'],
    'a phone named CUBOT' => ['Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36', null, ''],
]);

it('puts bots.extra in front of the bundled list and skips broken entries', function () {
    $this->app['config']->set(Config::KEY . '.bots.extra', [
        ['Acme Spider', 'seo', 'Acmebot', []],
        ['Broken', 'seo', '(unclosed', []],
        ['Wrong class', 'nonsense', 'Firefox', []],
    ]);
    Bots::reset();

    expect(Bots::classify('Mozilla/5.0 (compatible; Acmebot/1.0)'))->toBe(['class' => 'seo', 'name' => 'Acme Spider', 'verify' => []])
        ->and(Bots::classify('Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0'))->toBeNull()
        ->and(Bots::classify(AA_BOTS_GOOGLE)['name'])->toBe('Googlebot')
        ->and(Bots::verifyDomains('Googlebot'))->toBe(['googlebot.com', 'google.com'])
        ->and(Bots::aiNames())->toContain('GPTBot');
});

it('needs webdriver or two weak headless hints', function () {
    expect(Bots::headless(0))->toBeFalse()
        ->and(Bots::headless(Bots::HINT_WEBDRIVER))->toBeTrue()
        ->and(Bots::headless(Bots::HINT_NO_LANGUAGES))->toBeFalse()
        ->and(Bots::headless(Bots::HINT_ZERO_SCREEN))->toBeFalse()
        ->and(Bots::headless(Bots::HINT_NO_LANGUAGES | Bots::HINT_ZERO_SCREEN))->toBeTrue();
});

it('sends the headless bits from e.js only when one is set', function () {
    $js = file_get_contents(aanalyticsPath('resources/js/e.js'));

    expect($js)->toContain('n.webdriver ? 1 : 0')->toContain('if (hb) o.h = hb;');
});

// --- collection ---

it('flags a webdriver beacon as headless and keeps none of its events or vitals', function () {
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.5', '2026-12-08 10:00:00', [
        ['k' => 'pv', 'h' => 1],
        ['k' => 'ev', 'n' => 'signup'],
        ['k' => 'vi', 'm' => 'LCP', 'v' => 1200],
    ]);

    $hit = Capsule::table('aa_hits')->first();

    expect((bool) $hit->is_bot)->toBeTrue()
        ->and($hit->bot_kind)->toBe('headless')
        ->and($hit->bot_name)->toBe('webdriver')
        ->and(Capsule::table('aa_events')->count())->toBe(0)
        ->and(Capsule::table('aa_vitals')->count())->toBe(0);
});

it('drops the events of a webdriver client sent in their own beacons', function () {
    $this->app['config']->set(Config::KEY . '.goals', ['signup' => ['type' => 'event', 'event' => 'signup']]);

    // e.js sends every item alone, each with the headless bits.
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.6', '2026-12-08 10:00:00', [['k' => 'pv', 'h' => 1]]);
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.6', '2026-12-08 10:00:05', [['k' => 'ev', 'n' => 'signup', 'h' => 1]]);
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.5', '2026-12-08 10:01:00', [['k' => 'pv']]);
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.5', '2026-12-08 10:01:05', [['k' => 'ev', 'n' => 'signup']]);

    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    (new Runner())->run();

    expect(Capsule::table('aa_events')->count())->toBe(1)
        ->and((new Query('default'))->goals('2026-12-08', '2026-12-08')['signup']['conversions'])->toBe(1)
        ->and((new Query('default'))->totals('2026-12-08', '2026-12-08')['views'])->toBe(1);
});

it('builds reverse-lookup names for IPv4 and IPv6', function () {
    expect(DnsResolver::arpa('66.249.66.1'))->toBe('1.66.249.66.in-addr.arpa')
        ->and(DnsResolver::arpa('2001:db8::1'))->toBe('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa')
        ->and(DnsResolver::arpa('not an ip'))->toBeNull();
});

it('keeps a human with one weak headless hint', function () {
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.5', '2026-12-08 10:00:00', [['k' => 'pv', 'h' => 2], ['k' => 'ev', 'n' => 'signup']]);

    expect((bool) Capsule::table('aa_hits')->value('is_bot'))->toBeFalse()
        ->and(Capsule::table('aa_events')->count())->toBe(1);
});

it('leaves one bot_claim signal per IP, visitor and day for a verifiable crawler', function () {
    aanalyticsBotsPost(AA_BOTS_GOOGLE, AA_BOTS_GOOGLE_IP, '2026-12-08 10:00:00', [['k' => 'pv']]);
    aanalyticsBotsPost(AA_BOTS_GOOGLE, AA_BOTS_GOOGLE_IP, '2026-12-08 10:05:00', [['k' => 'pv']]);
    // A crawler without verify domains never leaves a claim.
    aanalyticsBotsPost('Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', '203.0.113.8', '2026-12-08 10:06:00', [['k' => 'pv']]);

    $claims = Capsule::table('aa_signals')->where('kind', BotClaims::SIGNAL)->get();
    $detail = json_decode($claims[0]->detail, true);
    $visitor = Capsule::table('aa_hits')->where('bot_name', 'Googlebot')->value('visitor');

    expect($claims)->toHaveCount(1)
        ->and(inet_ntop($claims[0]->ip))->toBe(AA_BOTS_GOOGLE_IP)
        ->and($detail['bot'])->toBe('Googlebot')
        ->and($detail['visitor'])->toBe(bin2hex($visitor))
        ->and(Capsule::table('aa_hits')->where('bot_name', 'Googlebot')->count())->toBe(2)
        ->and(Capsule::table('aa_hits')->where('bot_check', '<>', '')->count())->toBe(0);
});

it('stamps a cached verification result at collection time, without a new claim', function () {
    Capsule::table(Verification::CACHE)->insert(['actor_key' => Ip::actorKey(AA_BOTS_GOOGLE_IP)['key'], 'bot' => 'Googlebot', 'result' => 'ok', 'host' => 'crawl-66-249-66-1.googlebot.com', 'ts' => '2026-12-07 09:00:00']);

    aanalyticsBotsPost(AA_BOTS_GOOGLE, AA_BOTS_GOOGLE_IP, '2026-12-08 10:00:00', [['k' => 'pv']]);

    expect(Capsule::table('aa_hits')->value('bot_check'))->toBe('ok')
        ->and(Capsule::table('aa_signals')->count())->toBe(0);
});

// --- verification ---

it('matches verify domains on a label boundary only', function () {
    expect(Verification::inDomains('crawl-1.googlebot.com', ['googlebot.com']))->toBeTrue()
        ->and(Verification::inDomains('googlebot.com', ['googlebot.com']))->toBeTrue()
        ->and(Verification::inDomains('evilgooglebot.com', ['googlebot.com']))->toBeFalse()
        ->and(Verification::inDomains('googlebot.com.evil.net', ['googlebot.com']))->toBeFalse();
});

it('verifies by reverse DNS plus forward confirmation, and tells failures from lookup errors', function () {
    $domains = ['googlebot.com', 'google.com'];
    $resolver = aanalyticsResolver(
        ['66.249.66.1' => 'crawl-66-249-66-1.googlebot.com.', '66.249.66.2' => 'crawl.googlebot.com', '198.51.100.7' => 'evil.example.net', '198.51.100.8' => '', '2001:4860:4801::1' => 'crawl-v6.googlebot.com'],
        ['crawl-66-249-66-1.googlebot.com' => ['66.249.66.1'], 'crawl.googlebot.com' => ['66.249.99.99'], 'crawl-v6.googlebot.com' => ['2001:4860:4801:0:0:0:0:1']],
    );

    expect(Verification::check('66.249.66.1', $domains, $resolver))->toBe(['result' => 'ok', 'host' => 'crawl-66-249-66-1.googlebot.com'])
        ->and(Verification::check('2001:4860:4801::1', $domains, $resolver)['result'])->toBe('ok')
        ->and(Verification::check('66.249.66.2', $domains, $resolver)['result'])->toBe('fail')
        ->and(Verification::check('198.51.100.7', $domains, $resolver))->toBe(['result' => 'fail', 'host' => 'evil.example.net'])
        ->and(Verification::check('198.51.100.8', $domains, $resolver)['result'])->toBe('fail')
        ->and(Verification::check('198.51.100.9', $domains, $resolver))->toBeNull()
        ->and(Verification::check('66.249.66.1', [], $resolver))->toBeNull();
});

it('checks claims in aa:verify-bots, caches per IP, back-fills hits and flags impersonators', function () {
    aanalyticsBotsPost(AA_BOTS_GOOGLE, AA_BOTS_GOOGLE_IP, '2026-12-08 10:00:00', [['k' => 'pv']]);
    aanalyticsBotsPost(AA_BOTS_GOOGLE, '198.51.100.7', '2026-12-08 10:01:00', [['k' => 'pv']]);
    aanalyticsBotsPost(AA_BOTS_GOOGLE, '198.51.100.9', '2026-12-08 10:02:00', [['k' => 'pv']]);

    $resolver = aanalyticsResolver(
        [AA_BOTS_GOOGLE_IP => 'crawl-66-249-66-1.googlebot.com', '198.51.100.7' => 'evil.example.net'],
        ['crawl-66-249-66-1.googlebot.com' => [AA_BOTS_GOOGLE_IP]],
    );
    $first = (new Verification($resolver))->run(null, Carbon::parse('2026-12-08 10:10:00'));
    $lookups = count($resolver->calls);
    $second = (new Verification($resolver))->run(null, Carbon::parse('2026-12-08 10:20:00'));

    $checks = Capsule::table('aa_hits')->orderBy('id')->pluck('bot_check')->all();
    $impostor = Capsule::table('aa_signals')->where('kind', Verification::IMPERSONATION)->get();

    expect($first)->toMatchArray(['ips' => 3, 'looked_up' => 3, 'ok' => 1, 'fail' => 1, 'unknown' => 1, 'hits' => 2])
        ->and($checks)->toBe(['ok', 'fail', ''])
        ->and(Capsule::table(Verification::CACHE)->count())->toBe(2)
        ->and($impostor)->toHaveCount(1)
        ->and(inet_ntop($impostor[0]->ip))->toBe('198.51.100.7')
        ->and(json_decode($impostor[0]->detail, true))->toMatchArray(['bot' => 'Googlebot', 'host' => 'evil.example.net'])
        // The second run reuses the cache; only the failed lookup is retried, and no second impersonation signal.
        ->and($second)->toMatchArray(['looked_up' => 1, 'ok' => 1, 'fail' => 1, 'unknown' => 1, 'hits' => 0])
        ->and(count($resolver->calls) - $lookups)->toBe(1)
        ->and(Capsule::table('aa_signals')->where('kind', Verification::IMPERSONATION)->count())->toBe(1);
});

it('caps lookups per run and runs as the verify-bots job and command', function () {
    aanalyticsBotsPost(AA_BOTS_GOOGLE, '198.51.100.7', '2026-12-08 10:01:00', [['k' => 'pv']]);
    aanalyticsBotsPost(AA_BOTS_GOOGLE, '198.51.100.8', '2026-12-08 10:02:00', [['k' => 'pv']]);
    $resolver = aanalyticsResolver([], []);

    expect((new Verification($resolver))->run(1, Carbon::parse('2026-12-08 10:10:00')))->toMatchArray(['ips' => 2, 'looked_up' => 1, 'unknown' => 2])
        ->and((function () {
            (new aAnalyticsServiceProvider($this->app))->register();

            return Jobs::has(VerifyJob::NAME);
        })())->toBeTrue();

    Capsule::table('aa_signals')->delete();
    [$code, $output] = aanalyticsRunCommand('aa:verify-bots');

    expect($code)->toBe(0)->and($output)->toContain('0 IP(s)');
});

it('prunes verification results with the security rows', function () {
    Capsule::table(Verification::CACHE)->insert([
        ['actor_key' => 'aa', 'bot' => 'Googlebot', 'result' => 'ok', 'host' => '', 'ts' => '2026-11-01 10:00:00'],
        ['actor_key' => 'bb', 'bot' => 'Googlebot', 'result' => 'ok', 'host' => '', 'ts' => '2026-12-07 10:00:00'],
    ]);

    (new Pruner())->run(Carbon::parse('2026-12-08 10:00:00'));

    expect(Capsule::table(Verification::CACHE)->pluck('actor_key')->all())->toBe(['bb']);
});

// --- rollups: humans without bots, a bots report ---

it('keeps every bot out of the human reports and counts them in the bots rollups', function () {
    $this->app['config']->set(Config::KEY . '.goals', ['signup' => ['type' => 'event', 'event' => 'signup']]);

    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.5', '2026-12-08 10:00:00', [['k' => 'pv'], ['k' => 'ev', 'n' => 'signup']]);
    aanalyticsBotsPost(AA_BOTS_HUMAN, '203.0.113.6', '2026-12-08 10:01:00', [['k' => 'pv', 'h' => 1], ['k' => 'ev', 'n' => 'signup']]);
    aanalyticsBotsPost(AA_BOTS_GOOGLE, AA_BOTS_GOOGLE_IP, '2026-12-08 10:02:00', [['k' => 'pv'], ['k' => 'ev', 'n' => 'signup']]);
    aanalyticsBotsPost('Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)', '203.0.113.7', '2026-12-08 10:03:00', [['k' => 'pv', 'u' => 'http://example.com/blog/']]);

    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    (new Runner())->run();
    $query = new Query('default');

    expect($query->totals('2026-12-08', '2026-12-08'))->toMatchArray(['views' => 1, 'visitors' => 1, 'sessions' => 1])
        ->and($query->events('2026-12-08', '2026-12-08'))->toHaveCount(1)
        ->and($query->events('2026-12-08', '2026-12-08')[0]['count'])->toBe(1)
        ->and($query->goals('2026-12-08', '2026-12-08')['signup']['conversions'])->toBe(1)
        ->and($query->bots('2026-12-08', '2026-12-08', ['bot_kind']))->toEqualCanonicalizing([
            ['bot_kind' => 'headless', 'hits' => 1, 'visitors' => 1],
            ['bot_kind' => 'search', 'hits' => 1, 'visitors' => 1],
            ['bot_kind' => 'ai', 'hits' => 1, 'visitors' => 1],
        ])
        ->and($query->bots('2026-12-08', '2026-12-08', ['bot_name'], 20, 'ai'))->toBe([['bot_name' => 'GPTBot', 'hits' => 1, 'visitors' => 1]])
        ->and($query->botPages('2026-12-08', '2026-12-08'))->toBe([
            ['doc_id' => 1, 'path' => '/', 'hits' => 2, 'ai_hits' => 0],
            ['doc_id' => 1, 'path' => '/blog/', 'hits' => 1, 'ai_hits' => 1],
        ]);
});

it('counts server hits of a browser UA without a beacon as no-js, once the window is over', function () {
    $a = "\x0a\x0a\x0a\x0a\x0a\x0a\x0a\x0a";
    $b = "\x0b\x0b\x0b\x0b\x0b\x0b\x0b\x0b";
    $c = "\x0c\x0c\x0c\x0c\x0c\x0c\x0c\x0c";

    // A: a human whose beacon follows the server hit.
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'source' => 'server', 'visitor' => $a]);
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:02', 'visitor' => $a]);
    // B: two server hits, no beacon at all; one more too recent to decide.
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'source' => 'server', 'visitor' => $b, 'path' => '/a']);
    aanalyticsBotsHit(['ts' => '2026-12-08 11:00:00', 'source' => 'server', 'visitor' => $b, 'path' => '/b']);
    aanalyticsBotsHit(['ts' => '2026-12-08 11:50:00', 'source' => 'server', 'visitor' => $b, 'path' => '/c']);
    // A beacon far outside the window does not count, an unknown browser and a hashless hit are never no-js.
    aanalyticsBotsHit(['ts' => '2026-12-08 06:00:00', 'source' => 'server', 'visitor' => $c]);
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'visitor' => $c]);
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'source' => 'server', 'visitor' => "\x0d\x0d\x0d\x0d\x0d\x0d\x0d\x0d", 'browser' => 'Other']);
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'source' => 'server', 'visitor' => null]);
    // Another site has server hits but no beacons at all: nothing is decided there.
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'source' => 'server', 'visitor' => $b, 'site_key' => 'shop']);

    Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00'));
    (new Runner())->run();

    expect((new Query('default'))->bots('2026-12-08', '2026-12-08'))->toBe([['bot_kind' => 'no-js', 'bot_name' => '', 'bot_check' => '', 'hits' => 3, 'visitors' => 2]])
        ->and((new Query('shop'))->bots('2026-12-08', '2026-12-08'))->toBe([])
        ->and((new Query('default'))->totals('2026-12-08', '2026-12-08')['views'])->toBe(2);
});

it('splits a claimed crawler by its verification result', function () {
    aanalyticsBotsHit(['ts' => '2026-12-08 10:00:00', 'is_bot' => true, 'bot_kind' => 'search', 'bot_name' => 'Googlebot', 'bot_check' => 'ok', 'visitor' => "\x01\x01\x01\x01\x01\x01\x01\x01"]);
    aanalyticsBotsHit(['ts' => '2026-12-08 10:01:00', 'is_bot' => true, 'bot_kind' => 'search', 'bot_name' => 'Googlebot', 'bot_check' => 'fail', 'source' => 'server', 'visitor' => "\x02\x02\x02\x02\x02\x02\x02\x02"]);
    (new Runner())->run(Carbon::parse('2026-12-08 12:00:00'));

    expect((new Query('default'))->bots('2026-12-08', '2026-12-08', ['bot_check']))->toEqualCanonicalizing([
        ['bot_check' => 'ok', 'hits' => 1, 'visitors' => 1],
        ['bot_check' => 'fail', 'hits' => 1, 'visitors' => 1],
    ]);
});

// --- the Bots tab ---

it('renders the Bots tab and bots.json, with edge pageviews and the aCloudflare link when bound', function () {
    aanalyticsViews();
    AanalyticsTestCore::$permissions = ['aanalytics'];
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    aanalyticsDaily('totals', '2026-12-09', ['views' => 40, 'visitors' => 10]);
    aanalyticsDaily('bots', '2026-12-09', ['hits' => 7, 'visitors' => 2], ['ai', 'GPTBot', '']);
    aanalyticsDaily('bots', '2026-12-09', ['hits' => 5, 'visitors' => 1], ['search', 'Googlebot', 'ok']);
    aanalyticsDaily('bot_pages', '2026-12-09', ['hits' => 9, 'ai_hits' => 7], [4, '/<b>scraped</b>']);

    $html = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'bots', 'period' => '7d']))->getContent();

    expect($html)->toContain('id="aa-ai"')
        ->toContain('GPTBot')
        ->toContain('/&lt;b&gt;scraped&lt;/b&gt;')
        ->toContain('verified')
        ->toContain('name="tab" value="bots"')
        ->not->toContain('id="aa-edge"')
        ->not->toContain('/modules/' . md5('aCloudflare'));

    $seen = [];
    $this->app->instance(Edge::BINDING, new class ($seen) {
        public function __construct(public array $seen)
        {
        }

        public function contractVersion(): int
        {
            return 1;
        }

        public function edgeStats(DateTimeInterface $from, DateTimeInterface $to, ?string $host): ?array
        {
            $this->seen = [$from->format('Y-m-d H:i'), $to->format('Y-m-d H:i'), $host];

            return ['requests' => 900, 'page_views' => 100];
        }
    });

    $html = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'bots', 'period' => '7d']))->getContent();
    $json = (new ManagerController())->bots(aanalyticsManagerRequest('GET', '/bots.json', ['period' => '7d']))->getData(true);

    expect($html)->toContain('id="aa-edge"')
        ->toContain('About 60.0% not human')
        ->toContain('/modules/' . md5('aCloudflare'))
        ->and($this->app->make(Edge::BINDING)->seen)->toBe(['2026-12-04 00:00', '2026-12-11 00:00', 'localhost'])
        ->and($json)->toMatchArray(['ok' => true, 'hits' => 12, 'humans' => 40])
        ->and($json['edge'])->toEqual(['requests' => 900, 'page_views' => 100, 'humans' => 40, 'bot_share' => 60])
        ->and($json['ai'])->toBe([['bot_name' => 'GPTBot', 'bot_check' => '', 'hits' => 7, 'visitors' => 2]]);
});

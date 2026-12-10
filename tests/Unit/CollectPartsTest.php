<?php

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Collect\Enricher;
use Elcreator\aAnalytics\Collect\RateLimiter;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = aanalyticsBoot(false);
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
});

it('parses one item or a list and drops invalid items', function () {
    $one = BeaconPayload::parse('{"id":"abcdefgh","k":"pv","d":"7","u":"/a","s":"huge","l":"en_US","dnt":true}', 8192, 20);
    $list = BeaconPayload::parse(json_encode([
        ['id' => 'short', 'k' => 'pv'],
        ['id' => 'abcdefgh1', 'k' => 'nope'],
        ['id' => 'abcdefgh2', 'k' => 'ev', 'n' => 'bad name'],
        ['id' => 'abcdefgh3', 'k' => 'vi', 'm' => 'lcp', 'v' => -1],
        ['id' => 'abcdefgh4', 'k' => 'vi', 'm' => 'cls', 'v' => 0.12, 'rt' => 'meh'],
        ['id' => 'abcdefgh5', 'k' => 'en', 'pid' => 'abcdefgh', 'e' => 99999999999, 'p' => 140],
        ['id' => 'abcdefgh5', 'k' => 'en', 'pid' => 'abcdefgh', 'e' => 1, 'p' => 1],
    ]), 8192, 20);

    expect($one->items)->toHaveCount(1)
        ->and($one->items[0])->toMatchArray(['doc_id' => 7, 'url' => '/a', 'screen' => '', 'lang' => '', 'kind' => 'pv'])
        ->and($one->dnt)->toBeTrue()
        ->and($one->gpc)->toBeFalse()
        ->and($list->items)->toHaveCount(2)
        ->and($list->items[0])->toMatchArray(['metric' => 'CLS', 'value' => 0.12, 'rating' => ''])
        ->and($list->items[1])->toMatchArray(['engaged_ms' => 86400000, 'scroll_pct' => 100]);
});

it('refuses bodies that are empty, too large, not JSON, too many items or all invalid', function () {
    $item = ['id' => 'abcdefgh', 'k' => 'pv'];

    expect(BeaconPayload::parse('', 8192, 20))->toBeNull()
        ->and(BeaconPayload::parse(json_encode($item), 10, 20))->toBeNull()
        ->and(BeaconPayload::parse('{"id":', 8192, 20))->toBeNull()
        ->and(BeaconPayload::parse('"text"', 8192, 20))->toBeNull()
        ->and(BeaconPayload::parse('[]', 8192, 20))->toBeNull()
        ->and(BeaconPayload::parse(json_encode([$item, $item + ['id' => 'abcdefgi']]), 8192, 1))->toBeNull()
        ->and(BeaconPayload::parse('[{"k":"pv"}]', 8192, 20))->toBeNull();
});

it('keeps event props flat, bounded and redacted', function () {
    $props = ['plan' => 'pro', 'n' => 3, 'ok' => true, 'nested' => ['x' => 1], 'bad key!' => 1, 'password' => 'x', 'long' => str_repeat('é', 300)];
    $payload = BeaconPayload::parse(json_encode(['id' => 'abcdefgh', 'k' => 'ev', 'n' => 'cta.click', 'pr' => $props, 'v' => 12]), 8192, 20);
    $event = $payload->items[0];

    expect(array_keys($event['props']))->toBe(['plan', 'n', 'ok', 'password', 'long'])
        ->and($event['props']['password'])->toBe('REDACTED')
        ->and(mb_strlen($event['props']['long']))->toBe(200)
        ->and($event['value'])->toBe(12.0)
        ->and(BeaconPayload::parse('{"id":"abcdefgh","k":"ev","n":"x","pr":[1,2]}', 8192, 20)->items[0]['props'])->toBeNull();
});

it('classifies user agents coarsely and flags declared bots', function () {
    $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
    $tablet = 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
    $edge = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36 Edg/120.0';
    $firefox = 'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0';

    expect([Enricher::device($iphone), Enricher::browser($iphone), Enricher::os($iphone)])->toBe(['mobile', 'Safari', 'iOS'])
        ->and([Enricher::device($tablet), Enricher::browser($tablet), Enricher::os($tablet)])->toBe(['tablet', 'Chrome', 'Android'])
        ->and([Enricher::device($edge), Enricher::browser($edge), Enricher::os($edge)])->toBe(['desktop', 'Edge', 'Windows'])
        ->and([Enricher::browser($firefox), Enricher::os($firefox)])->toBe(['Firefox', 'Linux'])
        ->and(Enricher::os($edge, '"macOS"'))->toBe('macOS')
        ->and(Enricher::device($edge, true))->toBe('mobile')
        ->and(Enricher::botKind($edge))->toBe('')
        ->and(Enricher::botKind('Mozilla/5.0 (compatible; bingbot/2.0)'))->toBe('search')
        ->and(Enricher::botKind('Mozilla/5.0 HeadlessChrome/120.0'))->toBe('headless')
        ->and(Enricher::botKind('curl/8.4.0'))->toBe('library')
        ->and(Enricher::botKind(''))->toBe('library');
});

it('assigns a placeholder channel', function () {
    expect(Enricher::channel('', 'example.com', []))->toBe('direct')
        ->and(Enricher::channel('', 'example.com', ['gclid' => 'x']))->toBe('paid')
        ->and(Enricher::channel('www.google.de', 'example.com', ['utm_medium' => 'cpc']))->toBe('paid')
        ->and(Enricher::channel('', 'example.com', ['utm_medium' => 'Email']))->toBe('email')
        ->and(Enricher::channel('www.example.com', 'example.com', []))->toBe('internal')
        ->and(Enricher::channel('www.google.co.uk', 'example.com', []))->toBe('organic')
        ->and(Enricher::channel('duckduckgo.com', 'example.com', []))->toBe('organic')
        ->and(Enricher::channel('l.facebook.com', 'example.com', []))->toBe('social')
        ->and(Enricher::channel('t.co', 'example.com', []))->toBe('social')
        ->and(Enricher::channel('blog.other.org', 'example.com', []))->toBe('referral')
        ->and(Enricher::channel('', 'example.com', ['utm_source' => 'partner']))->toBe('referral');
});

it('splits a page URL and a referrer without keeping secrets', function () {
    expect(Enricher::page('https://example.com/a/b?x=1&password=p#frag'))->toBe(['path' => '/a/b', 'query' => 'x=1&password=REDACTED', 'params' => ['x' => '1', 'password' => 'p']])
        ->and(Enricher::page('')['path'])->toBe('/')
        ->and(Enricher::referrer('https://News.Example.org/story?id=5'))->toBe(['host' => 'news.example.org', 'path' => '/story'])
        ->and(Enricher::referrer('android-app://x'))->toBe(['host' => 'x', 'path' => ''])
        ->and(Enricher::referrer('/relative'))->toBe(['host' => '', 'path' => '']);
});

it('takes the country from aCloudflare, then CF-IPCountry from a Cloudflare peer only', function () {
    $fromEdge = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_CF_IPCOUNTRY' => 'DE']);
    $fromCf = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '173.245.48.1', 'HTTP_CF_IPCOUNTRY' => 'cz']);
    $tor = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '173.245.48.1', 'HTTP_CF_IPCOUNTRY' => 'T1']);

    expect(Enricher::country($fromEdge, '203.0.113.5'))->toBe('')
        ->and(Enricher::country($fromCf, '198.51.100.1'))->toBe('CZ')
        ->and(Enricher::country($tor, '198.51.100.1'))->toBe('')
        ->and(Enricher::iso('XX'))->toBe('');

    $this->app->instance(Ip::EDGE_BINDING, new class {
        public function contractVersion(): int
        {
            return 1;
        }

        public function visitorCountry(): ?string
        {
            return 'ua';
        }
    });

    expect(Enricher::country($fromEdge, '203.0.113.5'))->toBe('UA');
});

it('ignores a configured GeoIP database that does not exist', function () {
    $this->app['config']->set(Config::KEY . '.geoip.database', aanalyticsPath('missing.mmdb'));

    expect(Enricher::country(Request::create('/', 'POST'), '203.0.113.5'))->toBe('');
});

it('limits each actor per minute in process memory', function () {
    RateLimiter::reset();
    $now = 1_800_000_000 - (1_800_000_000 % 60);

    $results = [];
    for ($i = 0; $i < 4; $i++) {
        $results[] = RateLimiter::attempt('203.0.113.5', 3, $now);
    }

    expect($results)->toBe([true, true, true, false])
        ->and(RateLimiter::attempt('203.0.113.6', 3, $now))->toBeTrue()
        ->and(RateLimiter::attempt('203.0.113.5', 3, $now + 60))->toBeTrue()
        ->and(RateLimiter::attempt('203.0.113.5', 0, $now))->toBeTrue();
});

it('normalises the collector settings', function () {
    $this->app['config']->set(Config::KEY . '.collector', [
        'max_bytes' => 10,
        'max_items' => 500,
        'rate_limit' => -5,
        'hosts' => ['https://Shop.Example.net:8443/path', ' blog.example.com ', 'blog.example.com:81', ''],
        'require_origin' => 0,
    ]);

    expect(Config::collectorMaxBytes())->toBe(512)
        ->and(Config::collectorMaxItems())->toBe(50)
        ->and(Config::collectorRateLimit())->toBe(0)
        ->and(Config::collectorHosts())->toBe(['shop.example.net', 'blog.example.com'])
        ->and(Config::collectorRequiresOrigin())->toBeFalse()
        ->and(Config::geoipDatabase())->toBe('');
});

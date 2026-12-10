<?php

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = aanalyticsBoot(false);
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
});

afterEach(function () {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

/** @param array<string, string> $headers HTTP_* server keys */
function aanalyticsRequest(string $peer, array $headers = []): Request
{
    return Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $peer] + $headers);
}

it('ignores CF-Connecting-IP sent by a peer outside the Cloudflare ranges', function () {
    $request = aanalyticsRequest('203.0.113.7', ['HTTP_CF_CONNECTING_IP' => '198.51.100.1']);

    expect(Ip::client($request))->toBe('203.0.113.7');
});

it('honours CF-Connecting-IP from a Cloudflare edge peer, IPv4 and IPv6', function () {
    expect(Ip::client(aanalyticsRequest('172.64.10.20', ['HTTP_CF_CONNECTING_IP' => '198.51.100.1'])))->toBe('198.51.100.1')
        ->and(Ip::client(aanalyticsRequest('2606:4700:10::1', ['HTTP_CF_CONNECTING_IP' => '2001:db8::5'])))->toBe('2001:db8::5');
});

it('falls back to the peer when the edge sends an invalid CF-Connecting-IP or trust is off', function () {
    expect(Ip::client(aanalyticsRequest('172.64.10.20', ['HTTP_CF_CONNECTING_IP' => 'not-an-ip'])))->toBe('172.64.10.20');

    $this->app['config']->set(Config::KEY . '.ip.cloudflare', false);

    expect(Ip::client(aanalyticsRequest('172.64.10.20', ['HTTP_CF_CONNECTING_IP' => '198.51.100.1'])))->toBe('172.64.10.20');
});

it('ignores X-Forwarded-For unless the peer is a configured proxy', function () {
    $request = aanalyticsRequest('203.0.113.7', ['HTTP_X_FORWARDED_FOR' => '198.51.100.1']);

    expect(Ip::client($request))->toBe('203.0.113.7');

    $this->app['config']->set(Config::KEY . '.ip.trusted_proxies', ['10.0.0.0/8']);

    expect(Ip::client($request))->toBe('203.0.113.7');
});

it('takes the first untrusted X-Forwarded-For hop from the right, not a forged leftmost one', function () {
    $this->app['config']->set(Config::KEY . '.ip.trusted_proxies', ['10.0.0.0/8', '192.168.1.1']);

    $request = aanalyticsRequest('10.0.0.2', ['HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.9, 192.168.1.1']);

    expect(Ip::client($request))->toBe('198.51.100.9');
});

it('stops at the proxy when it forwards garbage', function () {
    $this->app['config']->set(Config::KEY . '.ip.trusted_proxies', ['10.0.0.2']);

    expect(Ip::client(aanalyticsRequest('10.0.0.2', ['HTTP_X_FORWARDED_FOR' => 'junk'])))->toBe('10.0.0.2');
});

it('follows Cloudflare behind a local proxy', function () {
    $this->app['config']->set(Config::KEY . '.ip.trusted_proxies', ['127.0.0.1']);

    $request = aanalyticsRequest('127.0.0.1', [
        'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 172.64.10.20',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
    ]);

    expect(Ip::client($request))->toBe('198.51.100.1');
});

it('trusts request()->ip() when aCloudflare has normalised the request', function () {
    $this->app->instance(Ip::EDGE_BINDING, new stdClass());

    // Headers are not re-read: the edge package already decided.
    expect(Ip::client(aanalyticsRequest('172.64.10.20', ['HTTP_CF_CONNECTING_IP' => '198.51.100.1'])))->toBe('172.64.10.20');

    Request::setTrustedProxies(['172.64.0.0/13'], Request::HEADER_X_FORWARDED_FOR);

    expect(Ip::client(aanalyticsRequest('172.64.10.20', ['HTTP_X_FORWARDED_FOR' => '198.51.100.1'])))->toBe('198.51.100.1');
});

it('reads the bound request and returns null without one', function () {
    expect(Ip::client())->toBeNull();

    $this->app->instance('request', aanalyticsRequest('::ffff:203.0.113.7'));

    expect(Ip::client())->toBe('203.0.113.7');
});

it('computes /24 and /64 subnets', function () {
    expect(Ip::subnet('203.0.113.77'))->toBe('203.0.113.0/24')
        ->and(Ip::subnet('2001:db8:aaaa:bbbb:cccc:dddd:eeee:ffff'))->toBe('2001:db8:aaaa:bbbb::/64')
        ->and(Ip::subnet('::ffff:10.1.2.3'))->toBe('10.1.2.0/24')
        ->and(Ip::subnet('nope'))->toBeNull();
});

it('matches ranges and rejects malformed ones', function () {
    expect(Ip::inRange('10.20.30.40', '10.0.0.0/8'))->toBeTrue()
        ->and(Ip::inRange('11.0.0.1', '10.0.0.0/8'))->toBeFalse()
        ->and(Ip::inRange('10.0.0.1', '10.0.0.1'))->toBeTrue()
        ->and(Ip::inRange('2a06:98c7::1', '2a06:98c0::/29'))->toBeTrue()
        ->and(Ip::inRange('10.0.0.1', '::/0'))->toBeFalse()
        ->and(Ip::isValidRange('10.0.0.0/33'))->toBeFalse()
        ->and(Ip::isValidRange('10.0.0.0/x'))->toBeFalse()
        ->and(Ip::isCloudflare('104.16.0.1'))->toBeTrue()
        ->and(Ip::isCloudflare('8.8.8.8'))->toBeFalse();
});

it('drops invalid trusted proxy entries', function () {
    $this->app['config']->set(Config::KEY . '.ip.trusted_proxies', ['10.0.0.0/8', 'garbage', '', ' 192.168.0.1 ', '1.2.3.4/40']);

    expect(Config::trustedProxies())->toBe(['10.0.0.0/8', '192.168.0.1']);
});

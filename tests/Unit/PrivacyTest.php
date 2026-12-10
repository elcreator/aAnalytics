<?php

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Privacy;
use Elcreator\aAnalytics\Support\Redactor;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = aanalyticsBoot(false);
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
});

it('counts DNT and GPC in aggregate by default', function () {
    expect(Privacy::decide(false, false))->toBe(Privacy::FULL)
        ->and(Privacy::decide(true, false))->toBe(Privacy::AGGREGATE)
        ->and(Privacy::decide(false, true))->toBe(Privacy::AGGREGATE)
        ->and(Privacy::allowsVisitorHash(Privacy::AGGREGATE))->toBeFalse()
        ->and(Privacy::allowsCounting(Privacy::AGGREGATE))->toBeTrue()
        ->and(Privacy::allowsCounting(Privacy::DROP))->toBeFalse()
        ->and(Privacy::allowsVisitorHash(Privacy::FULL))->toBeTrue();
});

it('applies the stricter policy when both signals are present', function () {
    $this->app['config']->set(Config::KEY . '.privacy.dnt', 'ignore');
    $this->app['config']->set(Config::KEY . '.privacy.gpc', 'drop');

    expect(Privacy::decide(true, false))->toBe(Privacy::FULL)
        ->and(Privacy::decide(false, true))->toBe(Privacy::DROP)
        ->and(Privacy::decide(true, true))->toBe(Privacy::DROP);

    $this->app['config']->set(Config::KEY . '.privacy.gpc', 'aggregate');

    expect(Privacy::decide(true, true))->toBe(Privacy::AGGREGATE);
});

it('reads the DNT and Sec-GPC headers and client-side flags', function () {
    $plain = Request::create('/', 'GET');
    $dnt = Request::create('/', 'GET', [], [], [], ['HTTP_DNT' => '1']);
    $dntOff = Request::create('/', 'GET', [], [], [], ['HTTP_DNT' => '0']);
    $gpc = Request::create('/', 'GET', [], [], [], ['HTTP_SEC_GPC' => '1']);

    expect(Privacy::fromRequest($plain))->toBe(Privacy::FULL)
        ->and(Privacy::fromRequest($dnt))->toBe(Privacy::AGGREGATE)
        ->and(Privacy::fromRequest($dntOff))->toBe(Privacy::FULL)
        ->and(Privacy::fromRequest($gpc))->toBe(Privacy::AGGREGATE)
        ->and(Privacy::fromRequest($plain, ['gpc' => true]))->toBe(Privacy::AGGREGATE);
});

it('redacts listed query parameters and keeps the rest byte for byte', function () {
    expect(Redactor::query('page=2&token=abc123&q=a%20b'))->toBe('page=2&token=REDACTED&q=a%20b')
        ->and(Redactor::query('?Password=x&utm_source=mail'))->toBe('Password=REDACTED&utm_source=mail')
        ->and(Redactor::query('token=a&token=b'))->toBe('token=REDACTED&token=REDACTED')
        ->and(Redactor::query('token=&flag&code'))->toBe('token=&flag&code')
        ->and(Redactor::query(''))->toBe('');
});

it('matches names by word, not by substring', function () {
    expect(Redactor::query('access_token=1&api-key=2&apiKey=3&user%5Bpassword%5D=4&token%5B%5D=5'))
        ->toBe('access_token=REDACTED&api-key=REDACTED&apiKey=REDACTED&user%5Bpassword%5D=REDACTED&token%5B%5D=REDACTED')
        ->and(Redactor::query('postcode=12345&keyword=shoes&monkey=1'))->toBe('postcode=12345&keyword=shoes&monkey=1')
        ->and(Redactor::isSensitive('X-Auth-Token'))->toBeTrue()
        ->and(Redactor::isSensitive('session_id'))->toBeTrue()
        ->and(Redactor::isSensitive('side'))->toBeFalse();
});

it('honours a custom list, including multi-word names', function () {
    $this->app['config']->set(Config::KEY . '.privacy.redact', ['order_ref']);

    expect(Redactor::query('order_ref=9&my_order_ref=8&ref=7&token=6'))->toBe('order_ref=REDACTED&my_order_ref=REDACTED&ref=7&token=6')
        ->and(Redactor::query('token=6', []))->toBe('token=6');
});

it('redacts the query and a parameter-like fragment of a URL', function () {
    expect(Redactor::url('/login?email=a%40b.c&next=%2F#access_token=xyz&state=1'))
        ->toBe('/login?email=REDACTED&next=%2F#access_token=REDACTED&state=1')
        ->and(Redactor::url('https://example.com/a?b=1#section-2'))->toBe('https://example.com/a?b=1#section-2')
        ->and(Redactor::url('/plain'))->toBe('/plain');
});

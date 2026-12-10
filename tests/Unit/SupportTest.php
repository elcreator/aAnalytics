<?php

use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Lang;

beforeEach(function () {
    $this->app = aanalyticsBoot(false);
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
});

function aanalyticsConfigure(array $values): void
{
    foreach ($values as $key => $value) {
        Illuminate\Container\Container::getInstance()["config"]->set(Config::KEY . '.' . $key, $value);
    }
}

it('reads the shipped defaults', function () {
    expect(Config::isEnabled())->toBeTrue()
        ->and(Config::collectorPath())->toBe('/_e')
        ->and(Config::scriptPath())->toBe('/assets/e.js')
        ->and(Config::rawRetentionDays())->toBe(60)
        ->and(Config::securityRetentionDays())->toBe(14)
        ->and(Config::privacyPolicy('dnt'))->toBe('aggregate')
        ->and(Config::privacyPolicy('gpc'))->toBe('aggregate')
        ->and(Config::securityMode())->toBe('observe')
        ->and(Config::queueDriver())->toBe('auto')
        ->and(Config::cookiesEnabled())->toBeFalse()
        ->and(Config::trustCloudflareRanges())->toBeTrue()
        ->and(Config::trustedProxies())->toBe([])
        ->and(Config::redactList())->toContain('token', 'key', 'password', 'code');
});

it('falls back to safe values for invalid settings', function () {
    aanalyticsConfigure([
        'security.mode' => 'nuke',
        'privacy.dnt' => 'whatever',
        'queue.driver' => 'redis',
        'retention.raw_days' => -5,
        'collector_path' => 'https://evil.example/_e',
        'script_path' => '/',
    ]);

    expect(Config::securityMode())->toBe('observe')
        ->and(Config::privacyPolicy('dnt'))->toBe('aggregate')
        ->and(Config::queueDriver())->toBe('auto')
        ->and(Config::rawRetentionDays())->toBe(1)
        ->and(Config::collectorPath())->toBe('/_e')
        ->and(Config::scriptPath())->toBe('/assets/e.js');
});

it('normalises paths and the redaction list', function () {
    aanalyticsConfigure([
        'collector_path' => ' px/ ',
        'privacy.redact' => [' Token ', 'token', '', 'API_KEY'],
        'privacy.gpc' => 'DROP',
    ]);

    expect(Config::collectorPath())->toBe('/px')
        ->and(Config::redactList())->toBe(['token', 'api_key'])
        ->and(Config::privacyPolicy('gpc'))->toBe('drop');
});

it('translates from the English file when no translator is bound', function () {
    expect(Lang::get('queue_unknown_job', ['job' => 'x']))->toBe('Unknown aAnalytics job "x".')
        ->and(Lang::get('aAnalytics::global.module_name'))->toBe('Analytics')
        ->and(Lang::get('no_such_key'))->toBe('aAnalytics::global.no_such_key');
});

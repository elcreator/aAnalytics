<?php

use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Queue\SystemQueue;
use Elcreator\aAnalytics\Queue\SystemTaskHandler;
use EvolutionCMS\Services\SystemTasks\SystemTaskRegistry;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = aanalyticsBoot(false);
    SystemTaskRegistry::forget(SystemQueue::TYPE);
});

afterEach(function () {
    SystemTaskRegistry::forget(SystemQueue::TYPE);
});

it('merges its defaults under cms.settings.aAnalytics', function () {
    (new aAnalyticsServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aAnalytics.collector_path'))->toBe('/_e')
        ->and($this->app['config']->get('cms.settings.aAnalytics.security.mode'))->toBe('observe');
});

it('keeps what the site overrode', function () {
    $this->app['config']->set('cms.settings.aAnalytics', ['collector_path' => '/_x']);

    (new aAnalyticsServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aAnalytics.collector_path'))->toBe('/_x');
});

it('declares its job task type to the CMS task queue as concurrent', function () {
    (new aAnalyticsServiceProvider($this->app))->register();
    (new aAnalyticsServiceProvider($this->app))->register();

    expect(SystemTaskRegistry::has(SystemQueue::TYPE))->toBeTrue()
        ->and(SystemTaskRegistry::mode(SystemQueue::TYPE))->toBe(SystemTaskRegistry::MODE_CONCURRENT)
        ->and(SystemTaskRegistry::handler(SystemQueue::TYPE))->toBeInstanceOf(SystemTaskHandler::class)
        ->and(SystemTaskRegistry::permissions(SystemQueue::TYPE))->toBe(['aanalytics_manage']);
});

it('registers the manager module with a routes file that exists', function () {
    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->modules)->toHaveCount(1)
        ->and($this->app->modules[0][0])->toBe('aAnalytics')
        ->and(is_file($this->app->modules[0][1]))->toBeTrue()
        ->and($this->app->modules[0][2])->toBe(aAnalyticsServiceProvider::MODULE_ICON);
});

it('registers nothing in the manager when disabled', function () {
    $this->app['config']->set('cms.settings.aAnalytics', ['enable' => false]);

    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->modules)->toBe([]);
});

// The test core has no sTask; a full CMS build (the Docker suite) ships it. Either way boot must work.
it('boots in a console with or without sTask installed', function () {
    $this->app->console = true;

    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->modules)->toHaveCount(1);
});

it('exposes its English messages under the aAnalytics namespace', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), aanalyticsPath('lang')), 'en');
    $this->app->instance('translator', $translator);

    (new aAnalyticsServiceProvider($this->app))->boot();

    expect($translator->get('aAnalytics::global.module_name'))->toBe('Analytics');
});

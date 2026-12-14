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
        ->and($this->app->modules[0][2])->toBeIn(aAnalyticsServiceProvider::MODULE_ICONS);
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

it('picks the menu icon the installed Tabler set has, else Font Awesome', function (array $svgs, string $icon) {
    $dir = sys_get_temp_dir() . '/aanalytics-tabler-' . bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($svgs as $svg) {
        file_put_contents($dir . '/' . $svg . '.svg', '<svg/>');
    }
    $provider = new class(new Illuminate\Container\Container(), $dir) extends aAnalyticsServiceProvider {
        public function __construct($app, private string $dir)
        {
            parent::__construct($app);
        }

        public function icon(): string
        {
            return $this->moduleIcon();
        }

        protected function tablerSvgDir(): ?string
        {
            return $this->dir;
        }
    };

    try {
        expect($provider->icon())->toBe($icon);
    } finally {
        array_map('unlink', glob($dir . '/*.svg') ?: []);
        rmdir($dir);
    }
})->with([
    'Tabler set' => [['chart-line'], 'tabler-chart-line'],
    'no Tabler SVG' => [[], 'fa fa-chart-line'],
]);

it('prefers a Tabler icon the installed set has', function () {
    $package = 'secondnetwork/blade-tabler-icons';
    if (!class_exists(Composer\InstalledVersions::class) || !Composer\InstalledVersions::isInstalled($package)) {
        $this->markTestSkipped('blade-tabler-icons is not installed.');
    }

    $svg = Composer\InstalledVersions::getInstallPath($package) . '/resources/svg/' . substr(aAnalyticsServiceProvider::MODULE_ICONS[0], 7) . '.svg';

    expect(is_file($svg))->toBeTrue();
});

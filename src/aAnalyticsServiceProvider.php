<?php

namespace Elcreator\aAnalytics;

use Elcreator\aAnalytics\Capture\Beacon;
use Elcreator\aAnalytics\Capture\LatteExtension;
use Elcreator\aAnalytics\Classify\VerifyJob;
use Elcreator\aAnalytics\Capture\Listeners;
use Elcreator\aAnalytics\Console\DemoCommand;
use Elcreator\aAnalytics\Console\DigestCommand;
use Elcreator\aAnalytics\Console\DoctorCommand;
use Elcreator\aAnalytics\Console\EraseCommand;
use Elcreator\aAnalytics\Console\ExportCommand;
use Elcreator\aAnalytics\Console\PartitionsCommand;
use Elcreator\aAnalytics\Console\PruneCommand;
use Elcreator\aAnalytics\Console\ReportCommand;
use Elcreator\aAnalytics\Console\RollupCommand;
use Elcreator\aAnalytics\Console\SaltCommand;
use Elcreator\aAnalytics\Console\ScoreCommand;
use Elcreator\aAnalytics\Console\Schedules;
use Elcreator\aAnalytics\Console\VerifyBotsCommand;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Http\CollectController;
use Elcreator\aAnalytics\Http\DashboardWidget;
use Elcreator\aAnalytics\Http\DocumentPanel;
use Elcreator\aAnalytics\Http\ScriptController;
use Elcreator\aAnalytics\Integrations\Conversions;
use Elcreator\aAnalytics\Mcp\Registration;
use Elcreator\aAnalytics\Queue\Jobs;
use Elcreator\aAnalytics\Queue\STaskQueue;
use Elcreator\aAnalytics\Queue\SystemQueue;
use Elcreator\aAnalytics\Queue\SystemTaskHandler;
use Elcreator\aAnalytics\Retention\PartitionJob;
use Elcreator\aAnalytics\Retention\PruneJob;
use Elcreator\aAnalytics\Rollup\RollupJob;
use Elcreator\aAnalytics\Security\Challenge;
use Elcreator\aAnalytics\Security\LoginPipe;
use Elcreator\aAnalytics\Security\ScoreJob;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Permissions;
use EvolutionCMS\ServiceProvider;
use EvolutionCMS\Services\SystemTasks\SystemTaskRegistry;

/**
 * Package composition. Every sibling integration is soft, so nothing here references another
 * package's classes except by string behind a capability check.
 */
class aAnalyticsServiceProvider extends ServiceProvider
{
    /** Translation namespace, config key under `cms.settings` and the name the module prefix derives from. */
    public const NAME = 'aAnalytics';

    /**
     * Menu icons, best first: Tabler names need their SVG in the installed blade-tabler-icons, the
     * last one is Font Awesome 5 for a manager without them (3.6 no longer loads Font Awesome).
     */
    public const MODULE_ICONS = ['tabler-chart-line', 'fa fa-chart-line'];

    /** aLatteX's engine, by name: a soft integration. */
    public const LATTE_ENGINE = 'Elcreator\\aLatteX\\LattexEngine';

    public function register(): void
    {
        // In `register()`: the task worker resolves handlers before any boot method runs.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aAnalytics.php', Config::KEY);

        $this->registerTaskType();
        $this->registerJobs();
        $this->registerSignals();
        $this->registerLoginPipe();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadViewsFrom(dirname(__DIR__) . '/views', self::NAME);

        if (!Config::isEnabled()) {
            return;
        }

        if ($this->inBackend()) {
            STaskQueue::ensureRegistered();
        }

        $this->registerConsole();

        $this->registerContractEvents();

        // Every context: eMCP serves tools over HTTP (front end), the manager and its CLI.
        Registration::register($this->app);

        $this->registerManagerModule();

        $this->registerDashboardWidget();

        $this->registerDocumentPanel();

        $this->registerLoginChallenge();

        $this->registerCollector();

        $this->registerCapture();
    }

    /**
     * Declare `aanalytics.job` to the CMS task queue. Unconditional and in `register()`: the
     * consumer is `system:task-worker`, a CLI process with no manager. Concurrent, because a
     * rollup must never block a site update.
     */
    protected function registerTaskType(): void
    {
        if (!class_exists(SystemTaskRegistry::class) || SystemTaskRegistry::has(SystemQueue::TYPE)) {
            return;
        }

        SystemTaskRegistry::register(SystemQueue::TYPE, SystemTaskHandler::class, [
            'mode' => SystemTaskRegistry::MODE_CONCURRENT,
            'parallelism' => 1,
            'permissions' => [Permissions::MANAGE],
            'label' => 'aAnalytics job',
        ]);
    }

    /** Before any boot: a worker resolves and runs a queued job without booting the module. */
    protected function registerJobs(): void
    {
        foreach ([RollupJob::NAME => RollupJob::class, PruneJob::NAME => PruneJob::class, PartitionJob::NAME => PartitionJob::class, VerifyJob::NAME => VerifyJob::class, ScoreJob::NAME => ScoreJob::class] as $name => $class) {
            if (!Jobs::has($name)) {
                Jobs::register($name, $class);
            }
        }
    }

    /**
     * Commands exist only in a console; the schedule entry is added whenever the scheduler is
     * resolved, with a guard against a second entry.
     */
    protected function registerConsole(): void
    {
        if (method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole()) {
            $this->commands([SaltCommand::class, RollupCommand::class, PruneCommand::class, PartitionsCommand::class, EraseCommand::class, DoctorCommand::class, ReportCommand::class, VerifyBotsCommand::class, ScoreCommand::class, DigestCommand::class, ExportCommand::class, DemoCommand::class]);
        }

        Schedules::cron($this->app, SaltCommand::NAME, SaltCommand::CRON);
        Schedules::cron($this->app, RollupCommand::NAME, RollupCommand::CRON);
        Schedules::cron($this->app, PartitionsCommand::NAME, PartitionsCommand::CRON);
        Schedules::cron($this->app, PruneCommand::NAME, PruneCommand::CRON);
        Schedules::cron($this->app, ReportCommand::NAME, ReportCommand::CRON);
        Schedules::cron($this->app, VerifyBotsCommand::NAME, VerifyBotsCommand::CRON);
        Schedules::cron($this->app, ScoreCommand::NAME, ScoreCommand::CRON);
        Schedules::cron($this->app, DigestCommand::NAME, DigestCommand::CRON);
    }

    /**
     * `aanalytics.signals` for other packages, in `register()` so a sibling's boot finds it
     * whatever the provider order. Not bound when the package is disabled.
     */
    protected function registerSignals(): void
    {
        if (!Config::isEnabled() || $this->app->bound(Signals::BINDING)) {
            return;
        }

        $this->app->singleton(Signals::BINDING, static fn () => new Signals());
    }

    /**
     * The failed-login sensor on the core login pipeline, in every context (manager and web
     * logins alike). In `register()`: the pipeline reads its config when a login runs.
     */
    protected function registerLoginPipe(): void
    {
        if (Config::isEnabled() && $this->app->bound('config')) {
            LoginPipe::install($this->app['config']);
        }
    }

    /**
     * Contract events in every context: purges, IP actions, `aAnalytics.Track` and the sibling
     * conversions (orders, sign-ins, payment webhooks) come from the manager and the console as
     * often as from the front end.
     */
    protected function registerContractEvents(): void
    {
        if ($this->app->bound('events')) {
            Events::register($this->app['events']);
            Conversions::register($this->app['events']);
        }
    }

    /** `registerRoutingModule()` refuses outside the backend, so the routes exist only in the manager. */
    protected function registerManagerModule(): void
    {
        if (!method_exists($this->app, 'registerRoutingModule')) {
            return;
        }

        $this->app->registerRoutingModule(self::NAME, __DIR__ . '/Http/routes.php', $this->moduleIcon());
    }

    /** The manager home widget: manager requests only, never the front end or a console. */
    protected function registerDashboardWidget(): void
    {
        $console = method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();

        if ($console || !$this->inBackend() || !$this->app->bound('events')) {
            return;
        }

        $this->app['events']->listen('evolution.OnManagerWelcomeHome', [DashboardWidget::class, 'handle']);
    }

    /**
     * Manager requests only: a challenged client gets the core captcha on the login form and its
     * POST (the core checks `use_captcha` before the login pipeline runs). Again on the form
     * event, in case the settings were loaded after this boot. Reads only the compiled list.
     */
    protected function registerLoginChallenge(): void
    {
        $console = method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();

        if ($console || !(defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true)) {
            return;
        }

        Challenge::forceCaptcha(Ip::client());

        if ($this->app->bound('events')) {
            $this->app['events']->listen('evolution.OnManagerLoginFormPrerender', static function (): void {
                Challenge::forceCaptcha(Ip::client());
            });
        }
    }

    /** The "Analytics" tab of the document form: manager requests only, like the widget. */
    protected function registerDocumentPanel(): void
    {
        $console = method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();

        if ($console || !$this->inBackend() || !$this->app->bound('events')) {
            return;
        }

        $this->app['events']->listen('evolution.OnDocFormRender', [DocumentPanel::class, 'handle']);
    }

    /**
     * The beacon endpoint, on front-end requests only. Straight on the router, like sCommerce's
     * front routes, but outside the `web` group: that group is the CMS's global stack with
     * StartSession, and the collector must never send a cookie.
     */
    protected function registerCollector(): void
    {
        if ($this->inBackend() || !$this->app->bound('router')) {
            return;
        }

        CollectController::register($this->app['router']);
    }

    /**
     * The beacon tag and server-side capture, front end only: event listeners, the script route,
     * the `aaBeacon` snippet, Blade directive and Latte tag.
     */
    protected function registerCapture(): void
    {
        if ($this->inBackend()) {
            return;
        }

        if ($this->app->bound('router')) {
            ScriptController::register($this->app['router']);
        }

        if ($this->app->bound('events')) {
            Listeners::register($this->app['events']);
        }

        if (method_exists($this->app, 'addSnippet')) {
            $this->app->addSnippet('aaBeacon', static function ($params = []): string {
                $id = is_array($params) && isset($params['id']) && is_numeric($params['id']) ? (int) $params['id'] : null;

                return Beacon::tag($id);
            }, '');
        }

        $this->whenResolved('blade.compiler', static function ($blade): void {
            if (is_object($blade) && method_exists($blade, 'directive')) {
                $blade->directive('aaBeacon', static fn ($expression) => '<?php echo \\' . Beacon::class . '::tag(' . (trim((string) $expression) !== '' ? '(int) (' . $expression . ')' : '') . '); ?>');
            }
        });

        if (class_exists(self::LATTE_ENGINE) && class_exists(LatteExtension::class)) {
            $this->whenResolved(self::LATTE_ENGINE, static function ($engine): void {
                if (is_object($engine) && method_exists($engine, 'addExtension')) {
                    $engine->addExtension(new LatteExtension());
                }
            });
        }
    }

    /**
     * Run `$attach` on a service now if it is already built, else when it is: Blade and Latte
     * take directives and extensions only before they compile.
     */
    protected function whenResolved(string $abstract, \Closure $attach): void
    {
        $guarded = static function ($service) use ($attach): void {
            try {
                $attach($service);
            } catch (\Throwable) {
                // A template engine we cannot extend simply lacks the helper.
            }
        };

        try {
            if ($this->app->resolved($abstract)) {
                $guarded($this->app->make($abstract));

                return;
            }

            $this->app->afterResolving($abstract, $guarded);
        } catch (\Throwable) {
            // Same: no helper.
        }
    }

    /** Console and manager requests only: never a cost on the front end. */
    protected function inBackend(): bool
    {
        $console = method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();

        return $console || (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true);
    }

    /** The first of MODULE_ICONS the manager can draw: `svg()` throws on a Tabler name the installed set lacks. */
    protected function moduleIcon(): string
    {
        $dir = function_exists('svg') ? $this->tablerSvgDir() : null;
        foreach (self::MODULE_ICONS as $icon) {
            if (!str_starts_with($icon, 'tabler-')) {
                return $icon;
            }
            if ($dir !== null && is_file($dir . '/' . substr($icon, 7) . '.svg')) {
                return $icon;
            }
        }

        return 'fa fa-cube';
    }

    protected function tablerSvgDir(): ?string
    {
        $package = 'secondnetwork/blade-tabler-icons';
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            return null;
        }
        $path = \Composer\InstalledVersions::getInstallPath($package);

        return $path === null ? null : $path . '/resources/svg';
    }
}

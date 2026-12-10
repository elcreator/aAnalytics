<?php

namespace Elcreator\aAnalytics;

use Elcreator\aAnalytics\Console\SaltCommand;
use Elcreator\aAnalytics\Console\Schedules;
use Elcreator\aAnalytics\Http\CollectController;
use Elcreator\aAnalytics\Queue\STaskQueue;
use Elcreator\aAnalytics\Queue\SystemQueue;
use Elcreator\aAnalytics\Queue\SystemTaskHandler;
use Elcreator\aAnalytics\Support\Config;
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

    public const MODULE_ICON = 'fa fa-chart-line';

    public function register(): void
    {
        // In `register()`: the task worker resolves handlers before any boot method runs.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aAnalytics.php', Config::KEY);

        $this->registerTaskType();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        if (!Config::isEnabled()) {
            return;
        }

        if ($this->inBackend()) {
            STaskQueue::ensureRegistered();
        }

        $this->registerConsole();

        $this->registerManagerModule();

        $this->registerCollector();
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

    /**
     * Commands exist only in a console; the schedule entry is added whenever the scheduler is
     * resolved, with a guard against a second entry.
     */
    protected function registerConsole(): void
    {
        if (method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole()) {
            $this->commands([SaltCommand::class]);
        }

        Schedules::cron($this->app, SaltCommand::NAME, SaltCommand::CRON);
    }

    /** `registerRoutingModule()` refuses outside the backend, so the routes exist only in the manager. */
    protected function registerManagerModule(): void
    {
        if (!method_exists($this->app, 'registerRoutingModule')) {
            return;
        }

        $this->app->registerRoutingModule(self::NAME, __DIR__ . '/Http/routes.php', self::MODULE_ICON);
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

    /** Console and manager requests only: never a cost on the front end. */
    protected function inBackend(): bool
    {
        $console = method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();

        return $console || (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true);
    }
}

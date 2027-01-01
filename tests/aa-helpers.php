<?php

use Elcreator\aAnalytics\Queue\SystemQueue;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/**
 * Shared setup for the suite. Helpers are prefixed `aanalytics` so they never collide with
 * another package's.
 */

/** The package root, for tests that read its files. */
function aanalyticsPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** @return list<string> migration files in the order the CMS runs them */
function aanalyticsMigrations(): array
{
    $files = glob(aanalyticsPath('database/migrations/*.php')) ?: [];
    sort($files);

    return $files;
}

/**
 * A fresh container with an in-memory SQLite database built by the package's real migrations
 * (none when `$migrate` is false), plus an empty config repository.
 */
function aanalyticsBoot(bool $migrate = true): AanalyticsTestContainer
{
    $container = new AanalyticsTestContainer();
    AanalyticsTestContainer::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Illuminate\Container\Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    AanalyticsTestCore::$config = [];
    AanalyticsTestCore::$permissions = [];
    AanalyticsTestCore::$deferred = [];
    AanalyticsTestCore::$manager = false;
    AanalyticsTestCore::$urls = [];
    Elcreator\aAnalytics\Support\Documents::reset();
    Elcreator\aAnalytics\Goals\Goals::reset();
    Elcreator\aAnalytics\Classify\Bots::reset();
    $evo = evo();
    $evo->documentIdentifier = 0;
    $evo->documentOutput = '';
    $evo->documentObject = [];
    $evo->contentTypes = [];
    Elcreator\aAnalytics\Capture\ServerCapture::reset();
    Elcreator\aAnalytics\Capture\ServerCapture::$status = null;
    Elcreator\aAnalytics\Capture\ServerCapture::$random = null;
    Elcreator\aAnalytics\Collect\Buffer::reset();
    Elcreator\aAnalytics\Collect\RateLimiter::reset();
    Elcreator\aAnalytics\Security\RateCounter::reset();
    Elcreator\aAnalytics\Doctor\Doctor::$apcu = null;
    Elcreator\aAnalytics\Security\Patterns::reset();
    Elcreator\aAnalytics\Security\FormGuard::$clock = null;
    Elcreator\aAnalytics\Security\Guard::$terminate = null;
    Elcreator\aAnalytics\Security\Policy::reset();
    Elcreator\aAnalytics\Security\Blocklist::$path = sys_get_temp_dir() . '/aanalytics-test-' . getmypid() . '/blocklist.php';
    if (is_file(Elcreator\aAnalytics\Security\Blocklist::$path)) {
        unlink(Elcreator\aAnalytics\Security\Blocklist::$path);
    }

    if ($migrate) {
        aanalyticsMigrate();
    }

    return $container;
}

/** Run what the code deferred until after the response, as the CMS would at shutdown. */
function aanalyticsRunDeferred(): void
{
    while (AanalyticsTestCore::$deferred !== []) {
        $callback = array_shift(AanalyticsTestCore::$deferred);
        $callback();
    }
}

function aanalyticsMigrate(string $direction = 'up'): void
{
    $files = aanalyticsMigrations();

    if ($direction === 'down') {
        $files = array_reverse($files);
    }

    foreach ($files as $file) {
        (require $file)->{$direction}();
    }
}

/**
 * Run one of the package's console commands against the current test container.
 *
 * @param array<string, mixed> $arguments
 * @return array{int, string} exit code and output
 */
function aanalyticsRunCommand(string $name, array $arguments = []): array
{
    $classes = [
        'aa:salt' => Elcreator\aAnalytics\Console\SaltCommand::class,
        'aa:rollup' => Elcreator\aAnalytics\Console\RollupCommand::class,
        'aa:prune' => Elcreator\aAnalytics\Console\PruneCommand::class,
        'aa:partitions' => Elcreator\aAnalytics\Console\PartitionsCommand::class,
        'aa:erase' => Elcreator\aAnalytics\Console\EraseCommand::class,
        'aa:doctor' => Elcreator\aAnalytics\Console\DoctorCommand::class,
        'aa:report' => Elcreator\aAnalytics\Console\ReportCommand::class,
        'aa:verify-bots' => Elcreator\aAnalytics\Console\VerifyBotsCommand::class,
        'aa:score' => Elcreator\aAnalytics\Console\ScoreCommand::class,
        'aa:export' => Elcreator\aAnalytics\Console\ExportCommand::class,
        'aa:demo' => Elcreator\aAnalytics\Console\DemoCommand::class,
    ];
    $command = new $classes[$name]();
    $command->setLaravel(Illuminate\Container\Container::getInstance());

    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $code = $command->run(new Symfony\Component\Console\Input\ArrayInput($arguments), $output);

    return [$code, $output->fetch()];
}

/** A Schedule that needs no cache store: the mutexes are inert fakes. */
function aanalyticsSchedule(): Illuminate\Console\Scheduling\Schedule
{
    $container = Illuminate\Container\Container::getInstance();

    $container->instance(Illuminate\Console\Scheduling\EventMutex::class, new class implements Illuminate\Console\Scheduling\EventMutex {
        public function create($event) { return true; }
        public function exists($event) { return false; }
        public function forget($event) {}
    });
    $container->instance(Illuminate\Console\Scheduling\SchedulingMutex::class, new class implements Illuminate\Console\Scheduling\SchedulingMutex {
        public function create($event, DateTimeInterface $time) { return true; }
        public function exists($event, DateTimeInterface $time) { return false; }
    });

    return new Illuminate\Console\Scheduling\Schedule('UTC');
}

/** The subset of the core's ACL tables the permissions migration writes to. */
function aanalyticsCreateAclTables(): void
{
    $schema = Capsule::schema();

    $schema->create('permissions_groups', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name')->unique();
        $table->string('lang_key')->default('');
        $table->timestamps();
    });

    $schema->create('permissions', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name');
        $table->string('key')->unique();
        $table->string('lang_key')->default('');
        $table->integer('group_id')->nullable();
        $table->integer('disabled')->nullable();
        $table->timestamps();
    });

    $schema->create('role_permissions', function (Blueprint $table) {
        $table->increments('id');
        $table->string('permission');
        $table->integer('role_id');
        $table->timestamps();
    });
}

/** The columns of the core's `system_cli_tasks` that {@see SystemQueue} writes. */
function aanalyticsCreateSystemTasksTable(): void
{
    Capsule::schema()->create('system_cli_tasks', function (Blueprint $table) {
        $table->increments('id');
        $table->string('uuid', 36)->unique();
        $table->string('type', 64);
        $table->string('target', 191)->default('');
        $table->string('requested_version', 191)->default('');
        $table->string('status', 32)->default('queued');
        $table->string('step', 64)->default('');
        $table->unsignedSmallInteger('progress')->default(0);
        $table->string('message', 255)->default('');
        $table->longText('payload_json')->nullable();
        $table->longText('result_json')->nullable();
        $table->unsignedInteger('created_by')->nullable();
        $table->string('locked_by', 191)->default('');
        $table->unsignedInteger('attempt_count')->default(0);
        $table->string('worker_host', 191)->default('');
        $table->integer('worker_pid')->nullable();
        $table->string('error_code', 64)->default('');
        $table->string('catalog_snapshot_hash', 64)->default('');
        $table->longText('requested_by_snapshot')->nullable();
        $table->dateTime('cancellation_requested_at')->nullable();
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    });
}

/**
 * A real Blade view factory on the current container with the package's `aAnalytics::` views,
 * compiled into a temporary directory. No `evo::` namespace: evo-ui is absent, as on 3.5.
 */
function aanalyticsViews(): Illuminate\View\Factory
{
    $container = Illuminate\Container\Container::getInstance();
    $files = new Illuminate\Filesystem\Filesystem();
    $cache = sys_get_temp_dir() . '/aanalytics-views-' . getmypid();
    $files->ensureDirectoryExists($cache);

    $resolver = new Illuminate\View\Engines\EngineResolver();
    $compiler = new Illuminate\View\Compilers\BladeCompiler($files, $cache);
    $resolver->register('blade', static fn () => new Illuminate\View\Engines\CompilerEngine($compiler, $files));
    $resolver->register('php', static fn () => new Illuminate\View\Engines\PhpEngine($files));

    $finder = new Illuminate\View\FileViewFinder($files, []);
    $finder->addNamespace('aAnalytics', aanalyticsPath('views'));

    $factory = new Illuminate\View\Factory($resolver, $finder, new Illuminate\Events\Dispatcher($container));
    $factory->setContainer($container);
    $container->instance('view', $factory);
    $container->instance(Illuminate\Contracts\View\Factory::class, $factory);

    return $factory;
}

/** A manager request to the module, as the routing module would hand it over. */
function aanalyticsManagerRequest(string $method = 'GET', string $path = '/', array $parameters = [], array $headers = []): Illuminate\Http\Request
{
    $request = Illuminate\Http\Request::create('/manager/modules/' . md5('aAnalytics') . $path, $method, $parameters);

    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    return $request;
}

/** One rollup row; `$dims` are the rollup's dimension values in order. */
function aanalyticsDaily(string $name, string $day, array $values, array $dims = [], string $site = 'default'): void
{
    $columns = Elcreator\aAnalytics\Rollup\Day::DIMENSIONS[$name];
    Capsule::table(Elcreator\aAnalytics\Rollup\Day::table($name))->insert(['day' => $day, 'site_key' => $site, 'dim_hash' => Elcreator\aAnalytics\Rollup\Day::dimHash(array_values($dims))]
        + ($columns === [] ? [] : array_combine($columns, array_values($dims))) + $values);
}

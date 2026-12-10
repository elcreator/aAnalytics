<?php

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting it. The database is
 * in-memory SQLite built by the package's real migrations.
 */

require __DIR__ . '/autoload.php';

if (!defined('IN_MANAGER_MODE')) {
    define('IN_MANAGER_MODE', false);
    define('IN_INSTALL_MODE', false);
    define('EVO_API_MODE', false);
}

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class AanalyticsTestCore
{
    public static ?AanalyticsTestCore $instance = null;

    /** @var array<string, mixed> */
    public static array $config = [];

    /** @var list<string> */
    public static array $permissions = [];

    /** @var list<callable> after-response callbacks, run by `aanalyticsRunDeferred()` */
    public static array $deferred = [];

    /** What `getLoginUserID('mgr')` answers: a signed-in manager's id, or false. */
    public static int|false $manager = false;

    public $documentIdentifier = 0;

    public $documentOutput = '';

    public $documentObject = [];

    public $contentTypes = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig($key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    public function setConfig($key, $value): void
    {
        self::$config[$key] = $value;
    }

    public function hasPermission($key): bool
    {
        return in_array((string) $key, self::$permissions, true);
    }

    public function deferAfterResponse(callable $callback): void
    {
        self::$deferred[] = $callback;
    }

    public function getLoginUserID($context = '')
    {
        return $context === 'mgr' ? self::$manager : false;
    }

    /** @var array<int, string> what `makeUrl()` answers per document id */
    public static array $urls = [];

    public function makeUrl($id, $alias = '', $args = '', $scheme = '')
    {
        return self::$urls[(int) $id] ?? '';
    }

    /** Like the core's: a row of `site_content` (when the test created it), null for a missing document. */
    public function getAliasListing($id): ?array
    {
        $schema = \Illuminate\Database\Capsule\Manager::schema();

        if (!$schema->hasTable('site_content')) {
            return null;
        }

        $row = \Illuminate\Database\Capsule\Manager::table('site_content')->where('id', (int) $id)->first();

        return $row === null ? null : ['id' => (int) $row->id, 'alias' => (string) $row->alias, 'parent' => (int) $row->parent, 'isfolder' => (int) $row->isfolder, 'alias_visible' => 1];
    }

    public function isFrontend(): bool
    {
        return true;
    }
}

define('EVO_CLASS', AanalyticsTestCore::class);

/**
 * The test container: answers the two application methods the provider calls, and records the
 * manager module instead of registering routes.
 */
final class AanalyticsTestContainer extends \Illuminate\Container\Container
{
    public bool $console = false;

    /** @var list<array{string, string, string}> */
    public array $modules = [];

    /** @var array<string, mixed> snippets registered through `addSnippet()` */
    public array $snippets = [];

    public function addSnippet($name, $phpCode, $namespace = '#', array $defaultParams = [])
    {
        $this->snippets[$namespace . $name] = $phpCode;
    }

    public function runningInConsole(): bool
    {
        return $this->console;
    }

    public function runningUnitTests(): bool
    {
        return true;
    }

    public function registerRoutingModule($name, $file, $icon = 'fa fa-cube', $hidden = false)
    {
        $this->modules[] = [(string) $name, (string) $file, (string) $icon];

        return md5((string) $name);
    }
}

// Loaded from here rather than a `Pest.php`: Pest's root is the borrowed core, which would never
// discover one living in this package.
require __DIR__ . '/aa-helpers.php';

<?php

namespace Elcreator\aAnalytics\Mcp;

use Elcreator\aAnalytics\Support\Config;

/**
 * Registers {@see ToolProvider} with eMCP's ToolRegistry, only when every eMCP type the tools
 * implement exists: a half-installed or older eMCP must not fatal on autoload. The class names
 * are properties so a test can point them at a fake registry or at nothing.
 */
final class Registration
{
    public static string $registry = 'EvolutionCMS\\eMCP\\Services\\ToolRegistry';

    /** @var list<string> interfaces the provider and the tools implement */
    public static array $contracts = [
        'EvolutionCMS\\eMCP\\Contracts\\ToolProvider',
        'EvolutionCMS\\eMCP\\Contracts\\RequiresPermission',
        'EvolutionCMS\\eMCP\\Contracts\\WritesSite',
    ];

    /** The base class of every tool (laravel/mcp, which eMCP requires). */
    public static string $tool = 'Laravel\\Mcp\\Server\\Tool';

    public static function available(): bool
    {
        foreach (self::$contracts as $contract) {
            if (!interface_exists($contract)) {
                return false;
            }
        }

        return class_exists(self::$registry) && class_exists(self::$tool);
    }

    /** @param object|null $container anything with make() (the provider's app) */
    public static function register(?object $container = null): bool
    {
        if (!Config::mcpEnabled()) {
            return false;
        }

        try {
            if (!self::available()) {
                return false;
            }

            $registry = $container !== null && method_exists($container, 'make') ? $container->make(self::$registry) : new (self::$registry)();
            $registry->register(new ToolProvider());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}

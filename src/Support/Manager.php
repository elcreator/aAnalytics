<?php

namespace Elcreator\aAnalytics\Support;

use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Throwable;

/**
 * What the manager offers for looks. Evolution 3.6+ may have evo-ui (shared shell, theme sync);
 * 3.5 has neither, so the page must stand alone. Nothing here assumes either.
 */
final class Manager
{
    /** evo-ui is installed and its assets are published: the page can live in its shell. */
    public static function hasEvoUi(): bool
    {
        try {
            return class_exists('EvoUI\Support\ManagerContext')
                && function_exists('view') && view()->exists('evo::partials.assets');
        } catch (Throwable) {
            return false;
        }
    }

    /** 3.6+ ships the Tabler icon classes the menu and widgets use; 3.5 has Font Awesome. */
    public static function hasEvoIcons(): bool
    {
        $base = defined('EVO_BASE_PATH') ? rtrim((string) EVO_BASE_PATH, '/\\') : '';
        $manager = defined('MGR_DIR') ? trim((string) MGR_DIR, '/') : 'manager';

        return $base !== '' && is_file($base . '/' . $manager . '/media/style/common/icons/manager-icons.css');
    }

    /** The widget icon class for this manager (the core prefixes it with `evo-icon `). */
    public static function icon(string $tabler, string $fontAwesome): string
    {
        return self::hasEvoIcons() ? 'evo-icon-' . $tabler : 'fa fa-' . $fontAwesome;
    }

    /**
     * The look of the module page: evo-ui's theme when it is installed (its script then follows the
     * manager's switch), else the core's mode. Only `darkness` is dark there: the core's `dark`
     * darkens the header and the tree and leaves pages light.
     *
     * @return array{evoUi: bool, classes: string, theme: string, mode: string}
     */
    public static function theme(): array
    {
        if (self::hasEvoUi()) {
            try {
                $manager = app('EvoUI\Support\ManagerContext');
                $theme = (string) $manager->theme();

                return [
                    'evoUi' => true,
                    'classes' => (string) $manager->themeClasses($theme),
                    'theme' => $theme,
                    'mode' => (string) $manager->themeMode($theme),
                ];
            } catch (Throwable) {
            }
        }

        try {
            $dark = app('ManagerTheme')->getThemeStyle() === 'darkness';
        } catch (Throwable) {
            $dark = false;
        }

        return ['evoUi' => false, 'classes' => $dark ? 'darkness' : '', 'theme' => '', 'mode' => $dark ? 'dark' : 'light'];
    }

    /**
     * HTML-escaped text that the manager's parser will not read as a tag either: the dashboard
     * widgets go through `parseText()`, and paths or referrer hosts come from visitors.
     * `escape_html_and_tags()` exists from core 3.5.8; the fallback writes the same entities.
     */
    public static function escape($value): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '';
        }

        if (function_exists('escape_html_and_tags')) {
            return escape_html_and_tags((string) $value);
        }

        return self::escapeFallback((string) $value);
    }

    /** What `escape_html_and_tags()` does, for cores before 3.5.8. */
    public static function escapeFallback(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
            '[' => '&#91;', ']' => '&#93;', '{' => '&#123;', '}' => '&#125;', '`' => '&#96;',
        ]);
    }

    /**
     * The module's page as seen from another manager page (the dashboard): `registerRoutingModule()`
     * prefixes the routes with `modules/<md5 of the module name>`.
     */
    public static function moduleUrl(string $path = ''): string
    {
        return self::managerUrl() . '/modules/' . md5(aAnalyticsServiceProvider::NAME) . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    /** Another routing module's page (same `modules/<md5 of its name>` rule), e.g. aCloudflare's. */
    public static function siblingModuleUrl(string $name, string $path = ''): string
    {
        return self::managerUrl() . '/modules/' . md5($name) . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    /** `EVO_MANAGER_URL` under a request, the default manager directory otherwise. */
    private static function managerUrl(): string
    {
        $base = defined('EVO_MANAGER_URL') ? (string) EVO_MANAGER_URL : '';

        if ($base === '' || !preg_match('#^(?:https?:)?//|^/#', $base)) {
            $base = '/' . (defined('MGR_DIR') ? trim((string) MGR_DIR, '/') : 'manager') . '/';
        }

        return rtrim($base, '/');
    }
}

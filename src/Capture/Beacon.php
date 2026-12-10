<?php

namespace Elcreator\aAnalytics\Capture;

use Elcreator\aAnalytics\Support\Config;

/**
 * The `e.js` tag and the script behind it. One renderer for every way the tag reaches a page
 * (injector, `[[aaBeacon]]`, `@aaBeacon`, `{aaBeacon}`, a manual `Beacon::tag()` in a custom
 * layout), so the injector can recognise a tag that is already there.
 */
final class Beacon
{
    private static ?string $version = null;

    /**
     * Queues `aa()` calls until e.js has loaded, which replays them. The injector puts it before
     * `</head>` (`beacon.stub`), also for managers, so page scripts can always call `aa()`.
     */
    public const STUB = '<script>window.aa=window.aa||function(){(window.aa.q=window.aa.q||[]).push(arguments)}</script>';

    /**
     * `<script defer src=… data-e=… data-d=… data-dl=…>`. The doc id is printed, not `[*id*]`: the injector runs after the parser. With no id given,
     * the current document's. `data-dl` lists the download extensions, `data-na` turns the
     * other automatic events off.
     */
    public static function tag(?int $docId = null): string
    {
        $docId ??= self::currentDocId();
        $attributes = [
            'src' => self::scriptUrl() . '?v=' . self::version(),
            'data-e' => self::collectorUrl(),
            'data-d' => (string) max(0, $docId),
        ];

        $extensions = Config::downloadExtensions();

        if ($extensions !== []) {
            $attributes['data-dl'] = implode(' ', $extensions);
        }

        if (!Config::autoEvents()) {
            $attributes['data-na'] = '1';
        }

        if (Config::beaconSpa()) {
            $attributes['data-spa'] = '1';
        }

        $html = '<script defer';

        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        }

        return $html . '></script>';
    }

    /** The public URL of the script (a site in a subdirectory gets its base path in front). */
    public static function scriptUrl(): string
    {
        return self::basePath() . Config::scriptPath();
    }

    public static function collectorUrl(): string
    {
        return self::basePath() . Config::collectorPath();
    }

    public static function file(): string
    {
        return dirname(__DIR__, 2) . '/resources/js/e.js';
    }

    /** Changes with the file, for the `?v=` cache buster and the ETag. */
    public static function version(): string
    {
        if (self::$version === null) {
            $file = self::file();
            self::$version = substr(hash('sha256', (string) @file_get_contents($file)), 0, 12);
        }

        return self::$version;
    }

    /** Whether the page already carries the tag (any query string on the script URL). */
    public static function present(string $html): bool
    {
        return preg_match(self::pattern(), $html) === 1;
    }

    /** The page without the tag, for managers whose cached page holds a snippet's output. */
    public static function strip(string $html): string
    {
        return (string) preg_replace(self::pattern(), '', $html);
    }

    private static function pattern(): string
    {
        return '#<script\b[^>]*\bsrc="' . preg_quote(htmlspecialchars(self::scriptUrl(), ENT_QUOTES, 'UTF-8'), '#') . '(?:\?[^"]*)?"[^>]*>\s*</script>#i';
    }

    /** `base_url` without its trailing slash: empty for a site at the domain root. */
    private static function basePath(): string
    {
        $base = defined('MODX_BASE_URL') ? (string) MODX_BASE_URL : '/';

        try {
            if (function_exists('evo') && method_exists(evo(), 'getConfig')) {
                $base = (string) (evo()->getConfig('base_url') ?: $base);
            }
        } catch (\Throwable) {
            // Keep the constant.
        }

        $base = '/' . trim(str_replace('\\', '/', $base), '/');

        return $base === '/' ? '' : $base;
    }

    private static function currentDocId(): int
    {
        try {
            return function_exists('evo') ? (int) (evo()->documentIdentifier ?? 0) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}

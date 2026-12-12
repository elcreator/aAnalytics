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
    /** @var array<string, string> file => version */
    private static array $versions = [];

    /**
     * Queues `aa()` calls until e.js has loaded, which replays them. The injector puts it before
     * `</head>` (`beacon.stub`), also for managers, so page scripts can always call `aa()`.
     */
    public const STUB = '<script>window.aa=window.aa||function(){(window.aa.q=window.aa.q||[]).push(arguments)}</script>';

    /**
     * `<script defer src=… data-e=… data-d=… data-dl=… data-v=… data-vs=…>`. The doc id is printed, not `[*id*]`: the injector runs after the parser. With no id given,
     * the current document's. `data-dl` lists the download extensions, `data-na` turns the
     * other automatic events off. `data-v` is the vitals module that e.js loads when idle on a
     * `data-vs` share of page loads (sampled in the browser: the HTML may come from a cache).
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

        if (Config::vitalsEnabled() && Config::vitalsSample() > 0) {
            $attributes['data-v'] = self::vitalsUrl() . '?v=' . self::version(self::vitalsFile());
            $attributes['data-vs'] = rtrim(rtrim(number_format(Config::vitalsSample(), 4, '.', ''), '0'), '.');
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

    public static function vitalsUrl(): string
    {
        return self::basePath() . Config::vitalsScriptPath();
    }

    public static function file(): string
    {
        return dirname(__DIR__, 2) . '/resources/js/e.js';
    }

    public static function vitalsFile(): string
    {
        return dirname(__DIR__, 2) . '/resources/js/v.js';
    }

    /** Changes with the file (e.js by default), for the `?v=` cache buster and the ETag. */
    public static function version(?string $file = null): string
    {
        $file ??= self::file();

        return self::$versions[$file] ??= substr(hash('sha256', (string) @file_get_contents($file)), 0, 12);
    }

    /**
     * What the CMS serves for a script file: the source without indentation and whole-line `//`
     * comments (line breaks stay, so automatic semicolons are untouched). The size budgets apply
     * to this; a copy the web server serves directly is the readable source.
     */
    public static function source(string $file): string
    {
        $lines = [];

        foreach (preg_split('/\R/', (string) @file_get_contents($file)) as $line) {
            $line = trim($line);

            if ($line !== '' && !str_starts_with($line, '//')) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines) . "\n";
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

    private static function basePath(): string
    {
        $setting = '';

        try {
            if (function_exists('evo') && method_exists(evo(), 'getConfig')) {
                $setting = (string) evo()->getConfig('base_url');
            }
        } catch (\Throwable) {
            // The constant, or the domain root.
        }

        return self::installPath(defined('MODX_BASE_URL') ? (string) MODX_BASE_URL : null, $setting);
    }

    /**
     * The site's install path without its trailing slash: empty for a site at the domain root. The
     * MODX_BASE_URL constant wins over the `base_url` setting, which language plugins (sLang) rewrite
     * to `/en/` on translated pages, where `/en/assets/e.js` and `/en/_e` do not exist.
     *
     * @internal
     */
    public static function installPath(?string $constant, string $setting): string
    {
        $base = '/' . trim(str_replace('\\', '/', $constant ?? $setting), '/');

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

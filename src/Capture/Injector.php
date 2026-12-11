<?php

namespace Elcreator\aAnalytics\Capture;

use Elcreator\aAnalytics\Support\Config;

/**
 * Puts the beacon tag before the last `</body>` of an HTML document, once, and the `aa()` stub
 * before the first `</head>` (for managers too: they are not counted, but page scripts that call
 * `aa()` must not fail). Pure string work:
 * {@see Listeners::onWebPagePrerender()} supplies the output, the content type and whether the
 * viewer is a manager.
 */
final class Injector
{
    /**
     * @param string $contentType the document's content type (`text/html`, `application/json`, ...)
     * @param bool $skip true for a viewer who must not be counted (a signed-in manager): the tag is
     *                   left out, and taken out if a cached snippet put it there
     */
    public static function inject(string $html, int $docId, string $contentType, bool $skip = false): string
    {
        if ($html === '' || !self::isHtml($contentType) || self::looksLikeJson($html)) {
            return $html;
        }

        $html = self::stub($html);

        if ($skip) {
            return Beacon::present($html) ? Beacon::strip($html) : $html;
        }

        if (Beacon::present($html)) {
            return $html;
        }

        $at = strripos($html, '</body>');

        if ($at === false) {
            return $html;
        }

        return substr($html, 0, $at) . Beacon::tag($docId) . substr($html, $at);
    }

    /** The stub before the first `</head>`, once; a page without a head gets none. */
    private static function stub(string $html): string
    {
        if (!Config::beaconStub() || str_contains($html, Beacon::STUB)) {
            return $html;
        }

        $at = stripos($html, '</head>');

        return $at === false ? $html : substr($html, 0, $at) . Beacon::STUB . substr($html, $at);
    }

    public static function isHtml(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return $type === '' || $type === 'text/html' || $type === 'application/xhtml+xml';
    }

    /** A JSON body served under the default HTML type (an API template that forgot its type). */
    private static function looksLikeJson(string $html): bool
    {
        $first = ltrim($html)[0] ?? '';

        return ($first === '{' || $first === '[') && json_validate(trim($html));
    }
}

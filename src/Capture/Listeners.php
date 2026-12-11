<?php

namespace Elcreator\aAnalytics\Capture;

use Elcreator\aAnalytics\Security\Guard;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;

/**
 * The CMS events the capture rides on. Every handler returns nothing and swallows its errors:
 * a `false` from a listener would stop the dispatcher, and `OnPageNotFound` routes other
 * packages' URLs.
 */
final class Listeners
{
    public static function register(Dispatcher $events): void
    {
        $events->listen('evolution.OnWebPagePrerender', [self::class, 'onWebPagePrerender']);
        $events->listen('evolution.OnWebPageInit', [self::class, 'onWebPageInit']);
        $events->listen('evolution.OnPageNotFound', [self::class, 'onPageNotFound']);
    }

    /** Fires for cached and uncached pages alike, after the parser: the output is final HTML. */
    public static function onWebPagePrerender($params = []): void
    {
        try {
            if (!Config::beaconInject() || !self::frontend()) {
                return;
            }

            $evo = evo();
            $docId = (int) ($evo->documentIdentifier ?? 0);
            $skip = Config::beaconSkipManagers() && self::isManager();

            $evo->documentOutput = Injector::inject((string) ($evo->documentOutput ?? ''), $docId, self::contentType($docId), $skip);
        } catch (\Throwable) {
            // The page goes out as it was.
        }
    }

    public static function onWebPageInit($params = []): void
    {
        self::guard();

        try {
            // A manager gets no beacon tag, so a server hit would make every manager a no-js visitor.
            if (self::frontend() && !(Config::beaconSkipManagers() && self::isManager())) {
                ServerCapture::pageInit(self::request(), (int) (evo()->documentIdentifier ?? 0));
            }
        } catch (\Throwable) {
            // Analytics never breaks a page.
        }
    }

    public static function onPageNotFound($params = []): void
    {
        self::guard();

        try {
            if (self::frontend() && !(Config::beaconSkipManagers() && self::isManager())) {
                ServerCapture::pageNotFound(self::request());
            }
        } catch (\Throwable) {
            // Analytics never breaks a router.
        }
    }

    /**
     * The local responder, before the capture (a refused request feeds no sensor). The
     * decision reads the compiled list only; ending the request stays outside the try, because
     * a worker runtime ends it by throwing.
     */
    private static function guard(): void
    {
        $decision = null;

        try {
            if (self::frontend() && !self::isManager()) {
                $decision = Guard::blocked(Ip::client(self::request()));
            }
        } catch (\Throwable) {
            return;
        }

        if ($decision !== null) {
            Guard::terminate($decision);
        }
    }

    /**
     * The type the core already sent for this document (the header precedes the event), else
     * the document's own, else HTML.
     */
    private static function contentType(int $docId): string
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                return trim(substr($header, 13));
            }
        }

        $evo = evo();
        $types = $evo->contentTypes ?? [];

        if (is_array($types) && !empty($types[$docId])) {
            return (string) $types[$docId];
        }

        $object = $evo->documentObject ?? [];

        return is_array($object) && !empty($object['contentType']) ? (string) $object['contentType'] : 'text/html';
    }

    private static function isManager(): bool
    {
        $evo = evo();

        return method_exists($evo, 'getLoginUserID') && !empty($evo->getLoginUserID('mgr'));
    }

    private static function frontend(): bool
    {
        if (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true) {
            return false;
        }

        $evo = evo();

        return !method_exists($evo, 'isFrontend') || $evo->isFrontend();
    }

    private static function request(): ?Request
    {
        if (app()->bound('request')) {
            $request = app('request');

            if ($request instanceof Request) {
                return $request;
            }
        }

        return in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? null : Request::createFromGlobals();
    }
}

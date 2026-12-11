<?php

namespace Elcreator\aAnalytics\Http;

use Illuminate\Http\Request;

/**
 * The manager's CSRF token (`$_SESSION['_token']`, what core's `csrf_token()` hands out). The
 * `mgr` middleware checks it too, but only fails closed from core 3.5.8 on, so every state
 * change here checks it again.
 */
final class Csrf
{
    public static function token(): string
    {
        try {
            if (function_exists('csrf_token')) {
                $token = (string) csrf_token();

                if ($token !== '') {
                    return $token;
                }
            }
        } catch (\Throwable) {
            // No session machinery in this process.
        }

        return isset($_SESSION['_token']) && is_string($_SESSION['_token']) ? $_SESSION['_token'] : '';
    }

    public static function valid(Request $request): bool
    {
        $expected = $_SESSION['_token'] ?? null;
        $given = $request->request->all()['_token'] ?? $request->headers->get('X-CSRF-TOKEN', '');

        return is_string($expected) && $expected !== '' && is_string($given) && $given !== '' && hash_equals($expected, $given);
    }
}

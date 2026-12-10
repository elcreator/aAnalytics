<?php

namespace Elcreator\aAnalytics\Contract;

/**
 * aCloudflare's side of the soft contract: the `acloudflare.edge` binding, used only when it is
 * bound and its `contractVersion()` is at least {@see self::MIN_VERSION}. An older or broken
 * binding counts as absent, so every caller has a fallback. Request normalisation (real IP,
 * scheme) happens in aCloudflare's autoload whatever the version: that check stays in
 * {@see \Elcreator\aAnalytics\Support\Ip::edgeNormalised()}.
 */
final class Edge
{
    public const BINDING = 'acloudflare.edge';

    public const MIN_VERSION = 1;

    /** The binding when it is usable, else null. */
    public static function get(): ?object
    {
        try {
            if (!function_exists('app') || !app()->bound(self::BINDING)) {
                return null;
            }

            $edge = app(self::BINDING);

            if (!is_object($edge) || !method_exists($edge, 'contractVersion') || (int) $edge->contractVersion() < self::MIN_VERSION) {
                return null;
            }

            return $edge;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Call one contract method; null when the binding is unusable, lacks the method or throws.
     *
     * @param list<mixed> $arguments
     */
    public static function call(string $method, array $arguments = []): mixed
    {
        $edge = self::get();

        if ($edge === null || !method_exists($edge, $method)) {
            return null;
        }

        try {
            return $edge->{$method}(...$arguments);
        } catch (\Throwable) {
            return null;
        }
    }
}

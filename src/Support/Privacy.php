<?php

namespace Elcreator\aAnalytics\Support;

use Illuminate\Http\Request;

/**
 * Do-Not-Track (`DNT: 1`) and Global Privacy Control (`Sec-GPC: 1`), each mapped through its
 * configured policy. When both are present the stricter outcome wins.
 */
final class Privacy
{
    /** Count normally, with a visitor hash and a session. */
    public const FULL = 'full';

    /** Count in aggregate only: no visitor hash, no session. */
    public const AGGREGATE = 'aggregate';

    /** Do not count at all. */
    public const DROP = 'drop';

    private const RANK = [self::FULL => 0, self::AGGREGATE => 1, self::DROP => 2];

    public static function decide(bool $dnt, bool $gpc): string
    {
        $outcome = self::FULL;

        foreach (['dnt' => $dnt, 'gpc' => $gpc] as $signal => $present) {
            if (!$present) {
                continue;
            }

            $policy = Config::privacyPolicy($signal);
            $candidate = $policy === 'ignore' ? self::FULL : $policy;

            if (self::RANK[$candidate] > self::RANK[$outcome]) {
                $outcome = $candidate;
            }
        }

        return $outcome;
    }

    /**
     * From the request headers, plus flags the beacon read client-side (`navigator.doNotTrack`,
     * `navigator.globalPrivacyControl`), which a proxy cannot strip.
     *
     * @param array{dnt?: bool, gpc?: bool} $client
     */
    public static function fromRequest(Request $request, array $client = []): string
    {
        $dnt = trim((string) $request->headers->get('DNT', '')) === '1' || !empty($client['dnt']);
        $gpc = trim((string) $request->headers->get('Sec-GPC', '')) === '1' || !empty($client['gpc']);

        return self::decide($dnt, $gpc);
    }

    public static function allowsVisitorHash(string $outcome): bool
    {
        return $outcome === self::FULL;
    }

    public static function allowsCounting(string $outcome): bool
    {
        return $outcome !== self::DROP;
    }
}

<?php

namespace Elcreator\aAnalytics\Collect;

use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * Download inflation guard, run in the deferred flush after the visitor hashes are made and
 * before the IPs are dropped. Every download is stored; the rollup counts one per visitor,
 * file and `events.download_window`. When one visitor's downloads of one file inside the window
 * reach `events.download_signal`, a `download_repeat` signal (with the client IP, like every
 * `aa_signals` row) joins the batch, once: when the count crosses the threshold.
 */
final class DownloadGuard
{
    public const SIGNAL = 'download_repeat';

    public const ORIGIN = 'collect';

    /**
     * @param list<Record> $records hashed, IPs still present
     * @return list<Record> signal records to write with the batch
     */
    public static function inspect(array $records): array
    {
        $threshold = Config::downloadSignal();
        $window = Config::downloadWindow();

        if ($threshold <= 0 || $window <= 0) {
            return [];
        }

        $groups = [];

        foreach ($records as $record) {
            if ($record->kind !== BeaconPayload::EVENT || ($record->row['name'] ?? '') !== 'download' || $record->visitor === null || $record->ip === null) {
                continue;
            }

            $url = self::url($record->row['props'] ?? null);
            $key = $record->siteKey . "\0" . $record->visitor . "\0" . $url;
            $groups[$key] ??= ['record' => $record, 'url' => $url, 'count' => 0];
            $groups[$key]['count']++;
        }

        $signals = [];

        foreach ($groups as $group) {
            $record = $group['record'];
            $since = (new \DateTimeImmutable($record->ts))->modify('-' . $window . ' seconds')->format('Y-m-d H:i:s');
            $before = 0;

            $earlier = DB::table('aa_events')
                ->where('site_key', $record->siteKey)
                ->where('visitor', $record->visitor)
                ->where('name', 'download')
                ->where('ts', '>=', $since)
                ->pluck('props');

            foreach ($earlier as $props) {
                if (self::url($props) === $group['url']) {
                    $before++;
                }
            }

            $total = $before + $group['count'];

            if ($before < $threshold && $total >= $threshold) {
                $signal = Signals::signalRecord(self::SIGNAL, [
                    'ip' => $record->ip,
                    'ua' => (string) $record->userAgent,
                    'severity' => 1,
                    'path' => $group['url'],
                    'downloads' => $total,
                    'window' => $window,
                ], $record->siteKey, self::ORIGIN);

                if ($signal !== null) {
                    $signals[] = $signal;
                }
            }
        }

        return $signals;
    }

    private static function url(mixed $props): string
    {
        $props = is_string($props) ? json_decode($props, true) : $props;

        return is_array($props) && is_string($props['url'] ?? null) ? $props['url'] : '';
    }
}

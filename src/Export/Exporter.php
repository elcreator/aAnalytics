<?php

namespace Elcreator\aAnalytics\Export;

use Carbon\Carbon;
use Elcreator\aAnalytics\Reports\GoalReport;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Reports\Security;
use Elcreator\aAnalytics\Reports\Vitals;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * CSV and JSONL exports: one report's rows over a period (from the rollups, like the page), or
 * the raw rows of a day range (`aa_hits`, `aa_events`, `aa_vitals`; reaches back as far as raw
 * rows are kept). Shared by the manager route and `aa:export`.
 *
 * `aa_signals` is never exported raw: it holds packed IPs (the actors report gives the security
 * view). Binary hashes are written as hex. CSV cells that a spreadsheet would run as a formula
 * are quoted with `'` ({@see Security::cell()}): paths, referrers and UTM values come from
 * visitors.
 */
final class Exporter
{
    public const FORMATS = ['csv', 'jsonl'];

    public const REPORTS = ['series', 'pages', 'entries', 'exits', 'sources', 'channels', 'campaigns', 'devices', 'countries', 'events', 'goals', 'vitals', 'bots', 'bot_pages', 'actors'];

    public const RAW = ['hits', 'events', 'vitals'];

    /** Rows of one report: enough for "everything", bounded so a page request stays small. */
    public const REPORT_ROWS = 10000;

    /** Reports with raw IPs, for managers only (like the Security tab's CSV). */
    public const MANAGE_REPORTS = ['actors'];

    /** Reports with raw IPs: they also need `aanalytics_security`. */
    public const SECURITY_REPORTS = ['actors'];

    private const BINARY = ['visitor', 'session'];

    private const CHUNK = 1000;

    /** @return list<array<string, mixed>> */
    public static function report(string $report, Query $query, Period $period, array $options = []): array
    {
        [$from, $to, $n] = [$period->from, $period->to, self::REPORT_ROWS];

        return match ($report) {
            'series' => $query->series($from, $to),
            'pages' => $query->pages($from, $to, $n),
            'entries' => $query->entryPages($from, $to, $n),
            'exits' => $query->exitPages($from, $to, $n),
            'sources' => $query->sources($from, $to, $n),
            'channels' => $query->channels($from, $to, $n),
            'campaigns' => $query->campaigns($from, $to, $n),
            'devices' => $query->devices($from, $to, [], $n),
            'countries' => $query->countries($from, $to, $n),
            'events' => $query->events($from, $to, $n),
            'goals' => GoalReport::build($query, $period)['goals'],
            'vitals' => Vitals::build($query, $period, $options['metric'] ?? null, $options['device'] ?? null, $options['group'] ?? null)['groups'],
            'bots' => $query->bots($from, $to, [], $n),
            'bot_pages' => $query->botPages($from, $to, $n),
            'actors' => Security::rows($options['filter'] ?? 'all', Security::EXPORT),
            default => throw new \InvalidArgumentException('Unknown report ' . $report),
        };
    }

    /**
     * The raw rows of one site over whole local days, oldest first, read in id chunks (never the
     * whole range in memory), at most {@see Config::exportMaxRows()} rows.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public static function raw(string $table, string $siteKey, Period $period): \Generator
    {
        if (!in_array($table, self::RAW, true)) {
            throw new \InvalidArgumentException('Unknown raw table ' . $table);
        }

        $start = $period->from . ' 00:00:00';
        $end = Carbon::parse($period->to)->addDay()->format('Y-m-d') . ' 00:00:00';
        $left = Config::exportMaxRows();
        $last = 0;

        while ($left > 0) {
            $rows = DB::table('aa_' . $table)->where('site_key', $siteKey)->where('ts', '>=', $start)->where('ts', '<', $end)
                ->where('id', '>', $last)->orderBy('id')->limit(min(self::CHUNK, $left))->get();

            foreach ($rows as $row) {
                $last = (int) $row->id;
                $left--;

                yield self::plain((array) $row);
            }

            if ($rows->count() < self::CHUNK) {
                return;
            }
        }
    }

    /**
     * Writes rows to a stream; the CSV header is the first row's keys (later rows are written in
     * that column order). Nested values become JSON in a CSV cell.
     *
     * @param iterable<array<string, mixed>> $rows
     * @param resource $out
     * @return int rows written
     */
    public static function write(iterable $rows, string $format, $out): int
    {
        $columns = null;
        $count = 0;

        foreach ($rows as $row) {
            if ($format === 'jsonl') {
                fwrite($out, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
            } else {
                if ($columns === null) {
                    $columns = array_keys($row);
                    fputcsv($out, array_map([Security::class, 'cell'], $columns), ',', '"', '');
                }

                fputcsv($out, array_map(static fn ($column) => self::cell($row[$column] ?? null), $columns), ',', '"', '');
            }

            $count++;
        }

        return $count;
    }

    /** @param iterable<array<string, mixed>> $rows */
    public static function toString(iterable $rows, string $format): string
    {
        $out = fopen('php://temp', 'r+');
        self::write($rows, $format, $out);
        rewind($out);
        $text = (string) stream_get_contents($out);
        fclose($out);

        return $text;
    }

    public static function filename(string $what, Period $period, string $format): string
    {
        return 'aanalytics-' . preg_replace('/[^a-z_]/', '', $what) . '-' . $period->from . '_' . $period->to . '.' . $format;
    }

    public static function contentType(string $format): string
    {
        return $format === 'jsonl' ? 'application/x-ndjson; charset=utf-8' : 'text/csv; charset=utf-8';
    }

    /** @param array<string, mixed> $row */
    private static function plain(array $row): array
    {
        foreach (self::BINARY as $column) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $row[$column] = bin2hex($row[$column]);
            }
        }

        return $row;
    }

    private static function cell(mixed $value): string
    {
        // A number is never a formula; quoting it would break a negative value.
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (string) $value;
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        }

        return Security::cell((string) $value);
    }
}

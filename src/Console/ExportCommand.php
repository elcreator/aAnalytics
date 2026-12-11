<?php

namespace Elcreator\aAnalytics\Console;

use Elcreator\aAnalytics\Export\Exporter;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Support\Lang;
use Illuminate\Console\Command;

/**
 * `aa:export pages --period=30d --format=jsonl --out=file`, or `aa:export hits --raw` for the
 * raw rows of the range. Writes to stdout without `--out`.
 */
final class ExportCommand extends Command
{
    public const NAME = 'aa:export';

    protected $signature = 'aa:export {what : A report (pages, sources, ...) or with --raw: hits, events, vitals}
        {--raw : Export raw rows instead of a report}
        {--format=csv : csv or jsonl}
        {--period= : today, 7d, 30d or 90d}
        {--from= : First day, Y-m-d}
        {--to= : Last day, Y-m-d}
        {--site= : Site key (default: the current site)}
        {--out= : File to write (default: stdout)}';

    protected $description = 'Export an aAnalytics report or raw rows as CSV or JSONL';

    public function handle(): int
    {
        $what = (string) $this->argument('what');
        $raw = (bool) $this->option('raw');
        $format = (string) $this->option('format');

        if (!in_array($format, Exporter::FORMATS, true) || !in_array($what, $raw ? Exporter::RAW : Exporter::REPORTS, true)) {
            $this->error(Lang::get('export_invalid', ['reports' => implode(', ', Exporter::REPORTS), 'raw' => implode(', ', Exporter::RAW)]));

            return self::FAILURE;
        }

        $period = Period::make($this->option('period') ?: null, $this->option('from') ?: null, $this->option('to') ?: null);
        $site = trim((string) $this->option('site'));
        $query = new Query($site !== '' ? $site : null);
        $path = (string) $this->option('out');
        $out = $path !== '' ? @fopen($path, 'wb') : fopen('php://output', 'wb');

        if ($out === false) {
            $this->error(Lang::get('export_unwritable', ['path' => $path]));

            return self::FAILURE;
        }

        $rows = $raw ? Exporter::raw($what, $query->siteKey(), $period) : Exporter::report($what, $query, $period);
        $count = Exporter::write($rows, $format, $out);
        fclose($out);

        if ($path !== '') {
            $this->line(Lang::get('export_done', ['count' => $count, 'path' => $path, 'from' => $period->from, 'to' => $period->to]));
        }

        return self::SUCCESS;
    }
}

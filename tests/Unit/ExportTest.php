<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\Export\Exporter;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Database\Capsule\Manager as Capsule;

function aanalyticsExportHit(string $ts, array $row = []): void
{
    Capsule::table('aa_hits')->insert($row + [
        'ts' => $ts, 'site_key' => 'default', 'source' => 'beacon', 'doc_id' => 1, 'path' => '/', 'status' => 200, 'channel' => 'direct',
    ]);
}

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    aanalyticsViews();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
    aanalyticsDaily('pages', '2026-12-09', ['views' => 20, 'visitors' => 7], [3, '=HYPERLINK("http://x")']);
    aanalyticsDaily('events', '2026-12-09', ['count' => 2, 'visitors' => 1, 'value_sum' => -5.5], ['refund', 0]);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('writes a report as CSV with formula cells quoted and numbers left alone', function () {
    $period = Period::make('7d');
    $pages = Exporter::toString(Exporter::report('pages', new Query(), $period), 'csv');
    $events = Exporter::toString(Exporter::report('events', new Query(), $period), 'csv');

    expect($pages)->toStartWith("doc_id,path,views,visitors,entries,bounces,engaged_ms\n")
        ->and($pages)->toContain("3,\"'=HYPERLINK(\"\"http://x\"\")\",20,7")
        ->and($events)->toContain('refund,0,2,1,-5.5')
        ->and(Exporter::toString([['n' => '-3', 'f' => '-cmd']], 'csv'))->toBe("n,f\n-3,'-cmd\n");
});

it('writes a report as JSON lines, one object per row', function () {
    $lines = explode("\n", trim(Exporter::toString(Exporter::report('pages', new Query(), Period::make('7d')), 'jsonl')));

    expect($lines)->toHaveCount(1)
        ->and(json_decode($lines[0], true))->toMatchArray(['doc_id' => 3, 'path' => '=HYPERLINK("http://x")', 'views' => 20]);
});

it('builds every listed report on an empty install', function () {
    Capsule::table('aa_hits')->delete();

    foreach (Exporter::REPORTS as $report) {
        expect(Exporter::report($report, new Query(), Period::make('30d')))->toBeArray();
    }

    expect(fn () => Exporter::report('signals', new Query(), Period::make('30d')))->toThrow(InvalidArgumentException::class);
});

it('exports raw rows of whole days in id order with hashes as hex and stops at the row cap', function () {
    aanalyticsExportHit('2026-12-08 23:59:59', ['path' => '/before']);
    aanalyticsExportHit('2026-12-09 00:00:00', ['path' => '/first', 'visitor' => "\x01\x02\x03\x04\x05\x06\x07\x08"]);
    aanalyticsExportHit('2026-12-10 23:59:59', ['path' => '/last']);
    aanalyticsExportHit('2026-12-10 10:00:00', ['path' => '/other-site', 'site_key' => 'other']);
    $period = Period::make(null, '2026-12-09', '2026-12-10');

    $rows = iterator_to_array(Exporter::raw('hits', 'default', $period), false);

    expect(array_column($rows, 'path'))->toBe(['/first', '/last'])
        ->and($rows[0]['visitor'])->toBe('0102030405060708')
        ->and($rows[0])->not->toHaveKey('ip')
        ->and(fn () => iterator_to_array(Exporter::raw('signals', 'default', $period)))->toThrow(InvalidArgumentException::class);

    $this->app['config']->set(Config::KEY . '.export.max_rows', 1);
    expect(iterator_to_array(Exporter::raw('hits', 'default', $period), false))->toHaveCount(1)
        ->and(json_decode(trim(Exporter::toString(Exporter::raw('hits', 'default', $period), 'jsonl')), true)['path'])->toBe('/first');
});

it('serves reports to viewers and raw rows and actors to managers only', function () {
    aanalyticsExportHit('2026-12-09 10:00:00', ['path' => '/raw']);
    $controller = new ManagerController();
    $export = static fn (array $query) => $controller->export(aanalyticsManagerRequest('GET', '/export', $query));

    expect($export(['report' => 'pages'])->getStatusCode())->toBe(403);

    AanalyticsTestCore::$permissions = [Permissions::VIEW];
    $csv = $export(['report' => 'pages', 'format' => 'csv', 'period' => '7d']);

    expect($csv->getStatusCode())->toBe(200)
        ->and($csv->headers->get('Content-Type'))->toBe('text/csv; charset=utf-8')
        ->and($csv->headers->get('Content-Disposition'))->toBe('attachment; filename="aanalytics-pages-2026-12-04_2026-12-10.csv"')
        ->and($csv->getContent())->toContain('HYPERLINK')
        ->and($export(['report' => 'pages', 'format' => 'xml'])->getStatusCode())->toBe(422)
        ->and($export(['report' => 'secrets'])->getStatusCode())->toBe(422)
        ->and($export(['raw' => 'hits'])->getStatusCode())->toBe(403)
        ->and($export(['report' => 'actors'])->getStatusCode())->toBe(403);

    AanalyticsTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];
    expect($export(['report' => 'actors'])->getStatusCode())->toBe(403);

    AanalyticsTestCore::$permissions = [Permissions::VIEW, Permissions::SECURITY, Permissions::MANAGE];
    $raw = $export(['raw' => 'hits', 'format' => 'jsonl', 'period' => '7d']);
    ob_start();
    $raw->sendContent();
    $body = (string) ob_get_clean();

    expect($raw->headers->get('Content-Type'))->toBe('application/x-ndjson; charset=utf-8')
        ->and(json_decode(trim($body), true)['path'])->toBe('/raw')
        ->and($export(['report' => 'actors'])->getStatusCode())->toBe(200);
});

it('links the exports on the page and keeps the module base for the export route', function () {
    AanalyticsTestCore::$permissions = [Permissions::VIEW];
    $html = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['period' => '7d']))->getContent();

    expect($html)->toContain('/export?report=pages&amp;format=csv&amp;period=7d')
        ->and($html)->not->toContain('raw=hits');

    AanalyticsTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];
    $html = (new ManagerController())->index(aanalyticsManagerRequest('GET', '/export'))->getContent();

    expect($html)->toContain('/manager/modules/' . md5('aAnalytics') . '/export?raw=hits');
});

it('exports from the console to a file or stdout and refuses unknown reports', function () {
    $file = sys_get_temp_dir() . '/aanalytics-export-' . getmypid() . '.csv';
    if (is_file($file)) {
        unlink($file);
    }

    [$code, $output] = aanalyticsRunCommand('aa:export', ['what' => 'pages', '--period' => '7d', '--out' => $file]);

    expect($code)->toBe(0)
        ->and($output)->toContain('1 rows')
        ->and((string) file_get_contents($file))->toContain('HYPERLINK');

    [$code] = aanalyticsRunCommand('aa:export', ['what' => 'hits']);
    expect($code)->toBe(1);

    if (is_file($file)) {
        unlink($file);
    }
});

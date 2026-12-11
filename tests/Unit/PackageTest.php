<?php

use Elcreator\aAnalytics\aAnalyticsServiceProvider;

function aanalyticsManifest(): array
{
    return json_decode(file_get_contents(aanalyticsPath('composer.json')), true, 512, JSON_THROW_ON_ERROR);
}

/** @return list<string> package files that ship (no tests, no maintainer notes) */
function aanalyticsShippedFiles(): array
{
    $files = [];

    foreach (['src', 'config', 'lang', 'database', 'views', 'tests'] as $dir) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(aanalyticsPath($dir), FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            $files[] = $item->getPathname();
        }
    }

    return array_merge($files, [aanalyticsPath('composer.json')]);
}

it('declares the package identity and runtime baseline', function () {
    $manifest = aanalyticsManifest();

    expect($manifest['name'])->toBe('elcreator/aanalytics')
        ->and($manifest['type'])->toBe('evolutioncms-plugin')
        ->and($manifest['license'])->toBe('GPL-3.0-or-later')
        ->and($manifest['require'])->toBe(['php' => '^8.3', 'evolution-cms/evolution' => '^3.5.2'])
        ->and($manifest['require-dev']['pestphp/pest'])->toBe('^4.0');
});

it('maps its namespace and announces the provider for package discovery', function () {
    $manifest = aanalyticsManifest();

    expect($manifest['autoload']['psr-4'])->toBe(['Elcreator\\aAnalytics\\' => 'src/'])
        ->and($manifest['extra']['laravel']['providers'])->toBe([aAnalyticsServiceProvider::class])
        ->and(class_exists(aAnalyticsServiceProvider::class))->toBeTrue();
});

it('keeps optional integrations in suggest only', function () {
    $manifest = aanalyticsManifest();

    expect(array_keys($manifest['suggest']))->toContain('geoip2/geoip2', 'seiger/stask', 'evolution-cms/emcp', 'seiger/sapi');

    foreach (array_keys($manifest['suggest']) as $package) {
        expect($manifest['require'])->not->toHaveKey($package);
    }
});

it('contains no control characters from a mangled class name', function () {
    foreach (aanalyticsShippedFiles() as $file) {
        expect(preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', (string) file_get_contents($file)))->toBe(0, $file);
    }
});

it('ships public defaults without secrets', function () {
    $config = require aanalyticsPath('config/aAnalytics.php');
    $keys = array_keys(iterator_to_array(new RecursiveIteratorIterator(new RecursiveArrayIterator($config))));

    expect($config['collector_path'])->toBe('/_e')
        ->and($config['script_path'])->toBe('/assets/e.js')
        ->and($config['security']['mode'])->toBe('observe')
        ->and(preg_grep('/secret|password|token|key$/i', $keys))->toBe([]);
});

it('ships English source messages as flat strings', function () {
    $messages = require aanalyticsPath('lang/en/global.php');

    expect($messages)->toBeArray()->not->toBeEmpty();

    foreach ($messages as $key => $text) {
        expect($key)->toBeString()->and($text)->toBeString()->not->toBe('');
    }
});

it('has an English message for every key the code uses', function () {
    $messages = require aanalyticsPath('lang/en/global.php');
    $used = [];

    foreach (aanalyticsShippedFiles() as $file) {
        if (!str_contains(str_replace('\\', '/', $file), '/tests/') && str_ends_with($file, '.php')) {
            $source = (string) file_get_contents($file);
            preg_match_all('/aAnalytics::global\.([a-z0-9_]+)/', $source, $full);
            preg_match_all('/Lang::get\(\'([a-z0-9_]+)\'\s*[,)]/', $source, $short);
            preg_match_all('/\$t\(\'([a-z0-9_]+)\'\s*[,)]/', $source, $view);
            $used = array_merge($used, $full[1], $short[1], $view[1]);
        }
    }

    expect($used)->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($used), array_keys($messages))))->toBe([]);
});

it('has an English message for every dynamically built key', function () {
    $messages = require aanalyticsPath('lang/en/global.php');
    $keys = [];

    foreach (array_keys(Elcreator\aAnalytics\Reports\Period::PRESETS) as $preset) {
        $keys[] = 'period_' . $preset;
    }

    foreach (['ok', 'info', 'warn', 'fail'] as $status) {
        $keys[] = 'status_' . $status;
    }

    aanalyticsBoot();

    foreach (Elcreator\aAnalytics\Doctor\Doctor::run(null, true, false) as $check) {
        $keys[] = 'check_' . $check['id'];
    }

    foreach (['device', 'browser', 'country'] as $column) {
        $keys[] = 'col_' . $column;
    }

    foreach (['forbidden', 'csrf'] as $error) {
        $keys[] = 'error_' . $error;
    }

    expect(array_values(array_diff($keys, array_keys($messages))))->toBe([]);
});

it('writes a custom composer.json that installs the --with sibling plugins from path repositories', function () {
    $out = tempnam(sys_get_temp_dir(), 'aa-custom');
    // The child inherits these; putenv works the same on Windows and POSIX shells.
    putenv('PLUGIN_PACKAGE=elcreator/aanalytics');
    putenv('PLUGIN_SLUG=aanalytics');
    putenv('PLUGIN_WITH= elcreator/acloudflare=acloudflare broken= ');
    $cmd = sprintf('"%s" %s %s', PHP_BINARY, escapeshellarg(aanalyticsPath('ci/lib/write-custom-composer.php')), escapeshellarg($out));

    exec($cmd, $output, $code);
    putenv('PLUGIN_PACKAGE');
    putenv('PLUGIN_SLUG');
    putenv('PLUGIN_WITH');
    $json = json_decode((string) file_get_contents($out), true);
    @unlink($out);

    expect($code)->toBe(0)
        ->and(array_column($json['repositories'], 'url'))->toBe(['packages/aanalytics', 'packages/acloudflare'])
        ->and($json['require'])->toBe(['elcreator/aanalytics' => '@dev', 'elcreator/acloudflare' => '@dev']);
});

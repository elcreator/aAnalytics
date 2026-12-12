<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\Demo\Seeder;
use Elcreator\aAnalytics\Support\Config;
use Illuminate\Database\Capsule\Manager as Capsule;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    Carbon::setTestNow(Carbon::parse('2026-12-10 15:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function aanalyticsDemoCounts(): array
{
    $out = [];

    foreach (['aa_hits', 'aa_events', 'aa_vitals', 'aa_signals', 'aa_actors', 'aa_actor_evidence', 'aa_annotations', 'aa_goals', 'aa_totals_daily'] as $table) {
        $out[$table] = Capsule::table($table)->count();
    }

    return $out;
}

it('writes nothing without --run', function () {
    [$code, $output] = aanalyticsRunCommand('aa:demo');

    expect($code)->toBe(0)
        ->and($output)->toContain('--run')
        ->and(array_sum(aanalyticsDemoCounts()))->toBe(0);
});

it('seeds hits, events, vitals, goals and annotations, then rolls every day up', function () {
    [$code, $output] = aanalyticsRunCommand('aa:demo', ['--run' => true, '--days' => 10]);
    $counts = aanalyticsDemoCounts();

    expect($code)->toBe(0)
        ->and($output)->toContain('Demo data for 10 day(s)')
        ->and($counts['aa_hits'])->toBeGreaterThan(1000)
        ->and($counts['aa_events'])->toBeGreaterThan(20)
        ->and($counts['aa_vitals'])->toBeGreaterThan(500)
        ->and($counts['aa_goals'])->toBe(6)
        // Notes 9 and 2 days back plus the purge 4 days back; the 21-day note is outside 10 days.
        ->and($counts['aa_annotations'])->toBe(3)
        ->and(Capsule::table('aa_totals_daily')->distinct()->count('day'))->toBe(10)
        ->and((int) Capsule::table('aa_totals_daily')->sum('views'))->toBe(Capsule::table('aa_hits')->where('source', 'beacon')->count())
        ->and(Capsule::table('aa_goals_daily')->count())->toBeGreaterThan(0)
        ->and(Capsule::table('aa_vitals_daily')->count())->toBeGreaterThan(0)
        ->and(Capsule::table('aa_bots_daily')->count())->toBeGreaterThan(0)
        ->and(Capsule::table('aa_hits')->where('ts', '>', '2026-12-10 15:00:00')->count())->toBe(0);

    // Every channel the classifier knows shows up, and vitals ratings come from the thresholds.
    expect(Capsule::table('aa_hits')->where('source', 'beacon')->distinct()->pluck('channel')->all())
        ->toContain('direct', 'organic', 'social', 'referral', 'paid', 'email', 'internal')
        ->and(Capsule::table('aa_vitals')->where('metric', 'LCP')->distinct()->pluck('rating')->all())->toContain('good', 'poor');
});

it('scores the seeded attackers into actors with evidence, subnet included, and enforces nothing in observe mode', function () {
    aanalyticsRunCommand('aa:demo', ['--run' => true, '--days' => 5]);

    $actors = Capsule::table('aa_actors')->pluck('score', 'key')->all();
    $detectors = Capsule::table('aa_actor_evidence')->distinct()->pluck('detector')->all();

    expect(count($actors))->toBeGreaterThanOrEqual(6)
        ->and($actors)->toHaveKey('203.0.113.0/24')
        ->and($actors[bin2hex(inet_pton('203.0.113.10'))])->toBeGreaterThanOrEqual(50)
        ->and($detectors)->toContain('probe_paths', 'login_failures', 'payload_signatures', 'rate_and_breadth', 'referrer_spam', 'subnet')
        ->and(Capsule::table('aa_actors')->where('status', '<>', 'observe')->count())->toBe(0);

    // Documentation ranges only: no real address is ever blamed by the demo.
    foreach (Capsule::table('aa_signals')->pluck('ip') as $ip) {
        expect(inet_ntop($ip))->toMatch('/^(192\.0\.2\.|198\.51\.100\.|203\.0\.113\.|2001:db8:)/');
    }
});

it('refuses to mix demo rows into existing data, and --fresh gives the same data again', function () {
    aanalyticsRunCommand('aa:demo', ['--run' => true, '--days' => 3]);
    $first = aanalyticsDemoCounts();

    [$code, $output] = aanalyticsRunCommand('aa:demo', ['--run' => true, '--days' => 3]);
    expect($code)->toBe(1)
        ->and($output)->toContain('--fresh')
        ->and(aanalyticsDemoCounts())->toBe($first);

    [$code] = aanalyticsRunCommand('aa:demo', ['--run' => true, '--fresh' => true, '--days' => 3]);
    $again = aanalyticsDemoCounts();

    // Goals are kept by --fresh and not added twice.
    expect($code)->toBe(0)->and($again)->toBe($first);
});

it('keeps synthetic page ids when there is no site_content table', function () {
    $result = (new Seeder(2))->run();

    expect($result['documents'])->toBe(0)
        ->and(Capsule::table('aa_hits')->where('source', 'beacon')->min('doc_id'))->toBe(1);
});

it('leaves a page on a template rendered from a view file alone: it is empty in the database', function () {
    Capsule::schema()->create('site_content', function ($table) {
        $table->increments('id');
        $table->string('pagetitle')->default('');
        $table->string('alias')->default('');
        $table->integer('parent')->default(0);
        $table->integer('template')->default(0);
        $table->integer('deleted')->default(0);
    });
    Capsule::schema()->create('site_templates', function ($table) {
        $table->increments('id');
        $table->string('templatename')->default('');
        $table->string('templatealias')->default('');
        $table->string('description')->default('');
        $table->text('content')->nullable();
        $table->integer('createdon')->default(0);
        $table->integer('editedon')->default(0);
    });
    Capsule::table('site_content')->insert(['id' => 1, 'pagetitle' => 'Home', 'template' => 12]);
    Capsule::table('site_content')->insert(['id' => 2, 'pagetitle' => 'Thank you', 'alias' => 'thank-you', 'template' => 13]);
    Capsule::table('site_templates')->insert(['id' => 12, 'templatename' => 'Shop: home', 'templatealias' => 'shop-home', 'content' => '']);
    Capsule::table('site_templates')->insert(['id' => 13, 'templatename' => 'Plain', 'templatealias' => 'plain', 'content' => '']);

    (new Seeder(1, viewExists: static fn (string $name) => $name === 'shop-home'))->run();

    $demo = (int) Capsule::table('site_templates')->where('templatealias', 'aanalytics-demo')->value('id');

    expect(Capsule::table('site_content')->where('id', 1)->value('template'))->toBe(12)
        ->and(Capsule::table('site_content')->where('id', 2)->value('template'))->toBe($demo);
});

it('gives demo pages whose template prints no </body> the demo HTML template, so the beacon has a place', function () {
    Capsule::schema()->create('site_content', function ($table) {
        $table->increments('id');
        $table->string('pagetitle')->default('');
        $table->string('alias')->default('');
        $table->integer('parent')->default(0);
        $table->integer('template')->default(0);
        $table->integer('deleted')->default(0);
    });
    Capsule::schema()->create('site_templates', function ($table) {
        $table->increments('id');
        $table->string('templatename')->default('');
        $table->string('templatealias')->default('');
        $table->string('description')->default('');
        $table->text('content')->nullable();
        $table->integer('createdon')->default(0);
        $table->integer('editedon')->default(0);
    });
    Capsule::table('site_content')->insert(['id' => 1, 'pagetitle' => 'Home', 'template' => 0]);
    Capsule::table('site_content')->insert(['id' => 2, 'pagetitle' => 'About', 'alias' => 'about', 'template' => 7]);
    Capsule::table('site_content')->insert(['id' => 3, 'pagetitle' => 'Pricing', 'alias' => 'pricing', 'template' => 8]);
    // A stock install's "Minimal Template" prints the content only; a real one is left alone.
    Capsule::table('site_templates')->insert(['id' => 7, 'templatename' => 'Minimal Template', 'content' => '[*content*]']);
    Capsule::table('site_templates')->insert(['id' => 8, 'templatename' => 'Site', 'content' => '<html><body>[*content*]</body></html>']);

    (new Seeder(1))->run();
    Capsule::table('site_templates')->where('templatealias', 'aanalytics-demo')->update(['content' => 'stale']);
    (new Seeder(1))->run();

    $template = Capsule::table('site_templates')->where('templatealias', 'aanalytics-demo')->first();

    expect(Capsule::table('site_templates')->count())->toBe(3)
        ->and($template->content)->toContain('</body>')->toContain('[~2~]')->toContain('[*content*]')->toContain('data-aa-form="contact"')->toContain('mailto:')
        ->and(Capsule::table('site_content')->whereIn('id', [1, 2])->pluck('template')->unique()->values()->all())->toBe([(int) $template->id])
        ->and(Capsule::table('site_content')->where('id', 3)->value('template'))->toBe(8)
        ->and(Capsule::table('aa_hits')->where('doc_id', 2)->exists())->toBeTrue();
});

it('builds friendly paths from aliases when makeUrl() only knows the bare id of a page created in this process', function () {
    Capsule::schema()->create('site_content', function ($table) {
        $table->increments('id');
        $table->string('pagetitle')->default('');
        $table->string('alias')->default('');
        $table->integer('parent')->default(0);
        $table->integer('template')->default(0);
        $table->integer('deleted')->default(0);
    });
    Capsule::table('site_content')->insert(['id' => 1, 'pagetitle' => 'Home']);
    Capsule::table('site_content')->insert(['id' => 2, 'pagetitle' => 'About', 'alias' => 'about']);
    Capsule::table('site_content')->insert(['id' => 3, 'pagetitle' => 'Pricing', 'alias' => 'pricing']);
    AanalyticsTestCore::$config = ['friendly_urls' => 1, 'friendly_url_suffix' => '/'];
    AanalyticsTestCore::$urls = [1 => '/', 2 => '2', 3 => '/pricing.html'];

    (new Seeder(2))->run();
    $paths = Capsule::table('aa_hits')->where('source', 'beacon')->whereIn('doc_id', [1, 2, 3])->distinct()->pluck('path', 'doc_id')->all();

    expect($paths)->toBe([1 => '/', 2 => '/about/', 3 => '/pricing.html']);
});

<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Collect\Channel;
use Elcreator\aAnalytics\Collect\Collector;
use Elcreator\aAnalytics\Http\DocumentPanel;
use Elcreator\aAnalytics\Http\ManagerController;
use Elcreator\aAnalytics\Reports\Content;
use Elcreator\aAnalytics\Reports\DocumentStats;
use Elcreator\aAnalytics\Reports\Period;
use Elcreator\aAnalytics\Reports\Query;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Documents;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    aanalyticsViews();
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function aanalyticsAttrConfig(array $settings): void
{
    Illuminate\Container\Container::getInstance()->make('config')->set(Config::KEY, $settings);
}

/** A raw beacon pageview with neutral defaults. */
function aanalyticsAttrHit(array $row): void
{
    Capsule::table('aa_hits')->insert($row + [
        'site_key' => 'default', 'source' => 'beacon', 'doc_id' => 1, 'path' => '/', 'status' => 200, 'channel' => 'direct',
    ]);
}

/**
 * A small site: home (1) with a blog folder (2) holding two posts (3, 4), a poster (5) in a
 * catalogue folder (6), and a TV "kind" (posters: "poster||sale").
 */
function aanalyticsAttrSite(): void
{
    $schema = Capsule::schema();
    $schema->create('site_content', function (Blueprint $t) {
        $t->increments('id');
        $t->string('pagetitle')->default('');
        $t->string('alias')->default('');
        $t->integer('parent')->default(0);
        $t->integer('template')->default(0);
        $t->boolean('isfolder')->default(false);
        $t->integer('menuindex')->default(0);
        $t->boolean('deleted')->default(false);
    });
    $schema->create('site_templates', function (Blueprint $t) {
        $t->increments('id');
        $t->string('templatename');
    });
    $schema->create('site_tmplvars', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('caption')->default('');
        $t->text('default_text')->nullable();
    });
    $schema->create('site_tmplvar_contentvalues', function (Blueprint $t) {
        $t->increments('id');
        $t->integer('tmplvarid');
        $t->integer('contentid');
        $t->text('value')->nullable();
    });

    Capsule::table('site_content')->insert([
        ['id' => 1, 'pagetitle' => 'Home', 'alias' => 'index', 'parent' => 0, 'template' => 1, 'isfolder' => 0, 'menuindex' => 0, 'deleted' => 0],
        ['id' => 2, 'pagetitle' => 'Blog', 'alias' => 'blog', 'parent' => 0, 'template' => 1, 'isfolder' => 1, 'menuindex' => 1, 'deleted' => 0],
        ['id' => 3, 'pagetitle' => 'Post A', 'alias' => 'a', 'parent' => 2, 'template' => 2, 'isfolder' => 0, 'menuindex' => 0, 'deleted' => 0],
        ['id' => 4, 'pagetitle' => 'Post B', 'alias' => 'b', 'parent' => 2, 'template' => 2, 'isfolder' => 0, 'menuindex' => 1, 'deleted' => 0],
        ['id' => 6, 'pagetitle' => 'Catalogue', 'alias' => 'shop', 'parent' => 0, 'template' => 1, 'isfolder' => 1, 'menuindex' => 2, 'deleted' => 0],
        ['id' => 5, 'pagetitle' => 'Poster', 'alias' => 'poster', 'parent' => 6, 'template' => 3, 'isfolder' => 0, 'menuindex' => 0, 'deleted' => 0],
        ['id' => 7, 'pagetitle' => 'Trash', 'alias' => 'trash', 'parent' => 0, 'template' => 1, 'isfolder' => 0, 'menuindex' => 3, 'deleted' => 1],
    ]);
    Capsule::table('site_templates')->insert([['id' => 1, 'templatename' => 'Page'], ['id' => 2, 'templatename' => 'Post'], ['id' => 3, 'templatename' => 'Product']]);
    Capsule::table('site_tmplvars')->insert([['id' => 1, 'name' => 'kind', 'caption' => 'Kind', 'default_text' => 'page']]);
    Capsule::table('site_tmplvar_contentvalues')->insert([
        ['tmplvarid' => 1, 'contentid' => 5, 'value' => 'poster||sale'],
        ['tmplvarid' => 1, 'contentid' => 3, 'value' => 'post'],
        ['tmplvarid' => 1, 'contentid' => 4, 'value' => 'post'],
    ]);
}

/** Pages rollup rows for 2026-12-09: doc => views (visitors = views, one entry each). */
function aanalyticsAttrPages(array $views): void
{
    foreach ($views as $doc => $count) {
        aanalyticsDaily('pages', '2026-12-09', ['views' => $count, 'visitors' => $count, 'entries' => 1, 'exits' => 1, 'bounces' => 0, 'engaged_ms' => 1000 * $count], [$doc, '/doc-' . $doc]);
    }
}

// --- Channel classifier --------------------------------------------------------------------

dataset('channel fixtures', [
    'nothing at all' => ['', [], 'direct'],
    'gclid' => ['', ['gclid' => 'abc'], 'paid'],
    'gclid beats a search referrer' => ['www.google.com', ['gclid' => 'abc'], 'paid'],
    'fbclid alone is not paid' => ['l.facebook.com', ['fbclid' => 'x'], 'social'],
    'gbraid' => ['', ['gbraid' => 'x'], 'paid'],
    'yclid' => ['yandex.ru', ['yclid' => '1'], 'paid'],
    'msclkid' => ['', ['msclkid' => '1'], 'paid'],
    'empty click id is ignored' => ['', ['gclid' => ''], 'direct'],
    'utm_medium cpc' => ['www.google.de', ['utm_medium' => 'cpc'], 'paid'],
    'utm_medium display' => ['', ['utm_medium' => 'Display'], 'paid'],
    'utm_medium email' => ['', ['utm_medium' => 'Email'], 'email'],
    'utm_medium newsletter' => ['', ['utm_source' => 'dec', 'utm_medium' => 'newsletter'], 'email'],
    'utm_medium social without referrer' => ['', ['utm_medium' => 'social'], 'social'],
    'utm_medium organic' => ['', ['utm_medium' => 'organic'], 'organic'],
    'utm_medium affiliate' => ['www.google.com', ['utm_medium' => 'affiliate'], 'referral'],
    'unknown utm_medium falls through to the referrer' => ['www.bing.com', ['utm_medium' => 'qr'], 'organic'],
    'own host' => ['example.com', [], 'internal'],
    'own host with www' => ['www.example.com', [], 'internal'],
    'own subdomain' => ['shop.example.com', [], 'internal'],
    'google.co.uk' => ['www.google.co.uk', [], 'organic'],
    'google.com.br' => ['google.com.br', [], 'organic'],
    'google app' => ['com.google.android.googlequicksearchbox', [], 'organic'],
    'duckduckgo' => ['duckduckgo.com', [], 'organic'],
    'yandex.ru' => ['yandex.ru', [], 'organic'],
    'ya.ru' => ['ya.ru', [], 'organic'],
    'bing' => ['www.bing.com', [], 'organic'],
    'search.yahoo.co.jp' => ['search.yahoo.co.jp', [], 'organic'],
    'gmail web is email, not search' => ['mail.google.com', [], 'email'],
    'gmail app' => ['com.google.android.gm', [], 'email'],
    'yandex mail is email' => ['mail.yandex.ru', [], 'email'],
    'outlook' => ['outlook.live.com', [], 'email'],
    'webmail of any host' => ['webmail.provider.net', [], 'email'],
    'facebook redirect' => ['l.facebook.com', [], 'social'],
    't.co' => ['t.co', [], 'social'],
    'youtube' => ['m.youtube.com', [], 'social'],
    'pinterest.de' => ['www.pinterest.de', [], 'social'],
    'mastodon instance' => ['mastodon.social', [], 'social'],
    'vk' => ['vk.com', [], 'social'],
    'another site' => ['blog.other.org', [], 'referral'],
    'lookalike host is not google' => ['notgoogle.com', [], 'referral'],
    'host that only ends like a list entry' => ['mybing.com', [], 'referral'],
    'utm_source host-like social' => ['', ['utm_source' => 'facebook'], 'social'],
    'utm_source google' => ['', ['utm_source' => 'google'], 'organic'],
    'utm_source domain' => ['', ['utm_source' => 'news.ycombinator.com'], 'referral'],
    'utm_source partner' => ['', ['utm_source' => 'partner'], 'referral'],
]);

it('classifies every fixture into its channel', function (string $refHost, array $query, string $expected) {
    expect(Channel::classify($refHost, 'example.com', $query))->toBe($expected)
        ->and(in_array($expected, Channel::ALL, true))->toBeTrue();
})->with('channel fixtures');

it('keeps the shipped config lists equal to the code defaults', function () {
    $config = require aanalyticsPath('config/aAnalytics.php');

    expect($config['channels'])->toBe(Channel::DEFAULTS);
});

it('lets the config replace one list while the others keep their defaults', function () {
    aanalyticsAttrConfig([
        'channels' => ['search' => ['example-search.net'], 'internal' => ['example.org']],
        'collector' => ['hosts' => ['shop.example.net']],
    ]);

    expect(Channel::classify('www.example-search.net', 'example.com', []))->toBe('organic')
        ->and(Channel::classify('www.google.com', 'example.com', []))->toBe('referral')
        ->and(Channel::classify('l.facebook.com', 'example.com', []))->toBe('social')
        ->and(Channel::classify('example.org', 'example.com', []))->toBe('internal')
        ->and(Channel::classify('shop.example.net', 'example.com', []))->toBe('internal')
        ->and(Channel::classify('', 'example.com', ['gclid' => '1']))->toBe('paid');
});

it('stores the channel and UTM values on every hit from the page URL and referrer', function () {
    aanalyticsAttrConfig(['privacy' => ['redact' => ['token']]]);
    $columns = Collector::pageColumns('https://example.com/p?utm_source=News&utm_medium=email&utm_campaign=dec&utm_term=t&utm_content=c&token=s', '', 'example.com');

    expect($columns)->toMatchArray([
        'channel' => 'email', 'utm_source' => 'News', 'utm_medium' => 'email', 'utm_campaign' => 'dec', 'utm_term' => 't', 'utm_content' => 'c',
    ])->and($columns['query_redacted'])->toContain('token=REDACTED');
});

it('labels channels and shows unknown stored values as they are', function () {
    expect(Channel::label(''))->toBe('Direct')
        ->and(Channel::label('organic'))->toBe('Organic search')
        ->and(Channel::label('legacy'))->toBe('legacy');
});

// --- Rollup: touches, exits, bounce, scroll -------------------------------------------------

it('credits sessions to the first and the last external touch and counts exits and scroll depth', function () {
    $v = "\x01\x01\x01\x01\x01\x01\x01\x01";
    $w = "\x02\x02\x02\x02\x02\x02\x02\x02";
    // Session S1: arrives from Google, reads on (internal, a direct reload), comes back from a newsletter.
    aanalyticsAttrHit(['ts' => '2026-12-09 10:00:00', 'visitor' => $v, 'session' => 'S1aaaaaa', 'channel' => 'organic', 'ref_host' => 'google.com', 'scroll_pct' => 100, 'engaged_ms' => 30000]);
    aanalyticsAttrHit(['ts' => '2026-12-09 10:01:00', 'visitor' => $v, 'session' => 'S1aaaaaa', 'doc_id' => 3, 'path' => '/blog/a', 'channel' => 'internal', 'ref_host' => 'example.com', 'scroll_pct' => 60]);
    aanalyticsAttrHit(['ts' => '2026-12-09 10:02:00', 'visitor' => $v, 'session' => 'S1aaaaaa', 'doc_id' => 3, 'path' => '/blog/a', 'channel' => 'direct', 'scroll_pct' => 10]);
    aanalyticsAttrHit(['ts' => '2026-12-09 10:03:00', 'visitor' => $v, 'session' => 'S1aaaaaa', 'doc_id' => 4, 'path' => '/blog/b', 'channel' => 'email', 'utm_source' => 'news', 'utm_medium' => 'email', 'utm_campaign' => 'dec', 'scroll_pct' => 25]);
    // Session S2: one direct pageview, 3 s engaged: a bounce.
    aanalyticsAttrHit(['ts' => '2026-12-09 11:00:00', 'visitor' => $w, 'session' => 'S2aaaaaa', 'doc_id' => 3, 'path' => '/blog/a', 'engaged_ms' => 3000, 'scroll_pct' => 80]);

    (new Runner())->run();
    $q = new Query();

    expect($q->channels('2026-12-09', '2026-12-09'))->toBe([
        ['channel' => 'direct', 'sessions' => 1, 'last_sessions' => 1, 'views' => 1, 'visitors' => 1],
        ['channel' => 'organic', 'sessions' => 1, 'last_sessions' => 0, 'views' => 4, 'visitors' => 1],
        ['channel' => 'email', 'sessions' => 0, 'last_sessions' => 1, 'views' => 0, 'visitors' => 0],
    ])
        ->and($q->campaigns('2026-12-09', '2026-12-09'))->toBe([['utm_source' => 'news', 'utm_medium' => 'email', 'utm_campaign' => 'dec', 'sessions' => 0, 'last_sessions' => 1, 'views' => 0]])
        ->and($q->entryPages('2026-12-09', '2026-12-09'))->toBe([
            ['doc_id' => 1, 'path' => '/', 'entries' => 1, 'bounces' => 0, 'views' => 1],
            ['doc_id' => 3, 'path' => '/blog/a', 'entries' => 1, 'bounces' => 1, 'views' => 3],
        ])
        ->and($q->exitPages('2026-12-09', '2026-12-09'))->toBe([
            ['doc_id' => 3, 'path' => '/blog/a', 'exits' => 1, 'views' => 3],
            ['doc_id' => 4, 'path' => '/blog/b', 'exits' => 1, 'views' => 1],
        ])
        ->and($q->totals('2026-12-09', '2026-12-09'))->toMatchArray(['sessions' => 2, 'bounces' => 1])
        ->and($q->scroll('2026-12-09', '2026-12-09'))->toBe(['views' => 5, 'bands' => ['0' => 1, '25' => 1, '50' => 1, '75' => 1, '100' => 1]])
        ->and($q->scroll('2026-12-09', '2026-12-09', 3)['bands'])->toBe(['0' => 1, '25' => 0, '50' => 1, '75' => 1, '100' => 0])
        // The pinned shape of pages() does not grow.
        ->and(array_keys($q->pages('2026-12-09', '2026-12-09')[0]))->toBe(['doc_id', 'path', 'views', 'visitors', 'entries', 'bounces', 'engaged_ms']);
});

it('applies the configured bounce rule: pageviews and engaged time', function () {
    $hit = fn (string $session, string $ts, int $ms) => aanalyticsAttrHit(['ts' => '2026-12-09 ' . $ts, 'visitor' => substr($session . 'xxxxxxxx', 0, 8), 'session' => substr($session . 'xxxxxxxx', 0, 8), 'engaged_ms' => $ms]);
    $hit('A', '10:00:00', 30000); // one long pageview
    $hit('B', '10:00:00', 2000);  // one short pageview
    $hit('C', '10:00:00', 1000);  // two short pageviews
    $hit('C', '10:01:00', 1000);

    $bounces = function (): int {
        (new Runner())->recompute('default', '2026-12-09');

        return (new Query())->totals('2026-12-09', '2026-12-09')['bounces'];
    };

    $default = $bounces();
    aanalyticsAttrConfig(['reports' => ['bounce_engaged_s' => 0]]);
    $pageviewsOnly = $bounces();
    aanalyticsAttrConfig(['reports' => ['bounce_pageviews' => 2, 'bounce_engaged_s' => 5]]);
    $twoPages = $bounces();

    expect([$default, $pageviewsOnly, $twoPages])->toBe([1, 2, 2])
        ->and(Config::bounceEngagedMs())->toBe(5000);
});

// --- Content reports ------------------------------------------------------------------------

it('groups pageviews by document, parent, template and TV value', function () {
    aanalyticsAttrSite();
    aanalyticsAttrPages([1 => 10, 3 => 4, 4 => 6, 5 => 7, 99 => 2]);
    $q = new Query();
    $p = Period::make('7d');
    $pick = fn (array $rows) => array_map(static fn ($r) => [$r['key'], $r['label'], $r['docs'], $r['views']], $rows);

    expect($pick(Content::grouped($q, $p, 'document')))->toBe([['1', 'Home', 1, 10], ['5', 'Poster', 1, 7], ['4', 'Post B', 1, 6], ['3', 'Post A', 1, 4], ['99', '#99', 1, 2]])
        ->and($pick(Content::grouped($q, $p, 'parent')))->toBe([['0', '', 2, 12], ['2', 'Blog', 2, 10], ['6', 'Catalogue', 1, 7]])
        ->and($pick(Content::grouped($q, $p, 'template')))->toBe([['1', 'Page', 1, 10], ['2', 'Post', 2, 10], ['3', 'Product', 1, 7], ['-1', '', 1, 2]])
        // A multi-value TV counts the poster under both values; documents without a value get the default.
        ->and($pick(Content::grouped($q, $p, 'tv', 'kind')))->toBe([['page', 'page', 2, 12], ['post', 'post', 2, 10], ['poster', 'poster', 1, 7], ['sale', 'sale', 1, 7]])
        ->and(Content::grouped($q, $p, 'tv', 'missing'))->toBe([]);
});

it('walks the document tree with subtree totals through the alias listing', function () {
    aanalyticsAttrSite();
    aanalyticsAttrPages([1 => 10, 2 => 1, 3 => 4, 4 => 6, 5 => 7]);
    $q = new Query();
    $p = Period::make('7d');

    $root = Content::tree($q, $p);
    $blog = Content::tree($q, $p, 2);
    $row = static fn (array $c) => [$c['id'], $c['own']['views'], $c['subtree']['views'], $c['docs']];

    expect(array_map($row, $root['children']))->toBe([[2, 1, 11, 3], [1, 10, 10, 1], [6, 0, 7, 1]])
        ->and($root['trail'])->toBe([])
        ->and(array_map($row, $blog['children']))->toBe([[4, 6, 6, 1], [3, 4, 4, 1]])
        ->and($blog['own']['views'])->toBe(1)
        ->and($blog['title'])->toBe('Blog')
        ->and($blog['trail'])->toBe([['id' => 2, 'title' => 'Blog']])
        ->and(Documents::ancestors(5))->toBe([6])
        ->and(Documents::ancestors(0))->toBe([]);
});

it('stops at a cycle in the document tree', function () {
    aanalyticsAttrSite();
    Capsule::table('site_content')->where('id', 2)->update(['parent' => 3]);

    expect(Documents::ancestors(3))->toBe([2]);
});

it('returns empty content reports when the CMS tables are missing', function () {
    aanalyticsAttrPages([1 => 10]);
    $q = new Query();
    $p = Period::make('7d');

    expect(Content::grouped($q, $p, 'document')[0]['label'])->toBe('#1')
        ->and(Content::grouped($q, $p, 'tv', 'kind'))->toBe([])
        ->and(Content::tree($q, $p)['children'])->toBe([]);
});

// --- Document panel -------------------------------------------------------------------------

it('builds the document stats: windows, engagement, sources, events and 404s at former paths', function () {
    aanalyticsDaily('pages', '2026-12-10', ['views' => 5, 'visitors' => 4, 'entries' => 4, 'exits' => 2, 'bounces' => 1, 'engaged_ms' => 50000, 'scroll_25' => 4, 'scroll_50' => 2], [5, '/shop/poster']);
    aanalyticsDaily('pages', '2026-11-20', ['views' => 3, 'visitors' => 3], [5, '/posters/poster'], 'shop');
    aanalyticsDaily('pages', '2026-09-20', ['views' => 9, 'visitors' => 9], [5, '/old-poster']);
    aanalyticsDaily('events', '2026-12-10', ['count' => 3, 'visitors' => 2, 'value_sum' => 0], ['download', 5]);
    aanalyticsAttrHit(['ts' => '2026-12-10 09:00:00', 'doc_id' => 5, 'channel' => 'organic', 'ref_host' => 'google.com']);
    aanalyticsAttrHit(['ts' => '2026-12-10 09:01:00', 'doc_id' => 5, 'channel' => 'organic', 'ref_host' => 'google.com']);
    aanalyticsAttrHit(['ts' => '2026-12-10 09:02:00', 'doc_id' => 5, 'channel' => 'internal', 'ref_host' => 'example.com']);
    aanalyticsAttrHit(['ts' => '2026-12-10 09:03:00', 'doc_id' => 0, 'source' => 'server', 'status' => 404, 'path' => '/posters/poster']);
    aanalyticsAttrHit(['ts' => '2026-12-10 09:04:00', 'doc_id' => 0, 'source' => 'server', 'status' => 404, 'path' => '/posters/poster']);
    aanalyticsAttrHit(['ts' => '2026-12-10 09:05:00', 'doc_id' => 0, 'source' => 'server', 'status' => 404, 'path' => '/unrelated']);
    AanalyticsTestCore::$urls[5] = 'https://example.com/shop/poster';

    $s = DocumentStats::build(5);

    expect(array_map(static fn ($r) => $r['views'], $s['views']))->toBe([7 => 5, 30 => 8, 90 => 17])
        ->and($s['engagement'])->toBe(['engaged_s' => 6, 'bounce_rate' => 25.0, 'entries' => 4, 'exits' => 2, 'exit_rate' => 25.0])
        ->and($s['scroll']['bands'])->toBe(['0' => 4, '25' => 2, '50' => 2, '75' => 0, '100' => 0])
        ->and($s['sources'])->toBe([['channel' => 'organic', 'ref_host' => 'google.com', 'views' => 2]])
        ->and($s['events'])->toBe([['name' => 'download', 'count' => 3, 'visitors' => 2]])
        ->and($s['not_found']['current'])->toBe('/shop/poster')
        ->and($s['not_found']['paths'])->toBe(['/posters/poster', '/old-poster'])
        ->and($s['not_found']['hits'])->toBe([['path' => '/posters/poster', 'hits' => 2, 'last' => '2026-12-10 09:04']]);
});

it('takes the newest recorded path as the current one when no URL can be built', function () {
    aanalyticsDaily('pages', '2026-12-10', ['views' => 1], [5, '/new']);
    aanalyticsDaily('pages', '2026-12-01', ['views' => 1], [5, '/old']);

    expect(DocumentStats::build(5)['not_found'])->toMatchArray(['current' => '/new', 'paths' => ['/old']]);
});

it('renders the document tab without forms or named inputs, escaped, and only when allowed', function () {
    aanalyticsDaily('events', '2026-12-10', ['count' => 1, 'visitors' => 1, 'value_sum' => 0], ['<b>x</b>', 5]);
    AanalyticsTestCore::$permissions = ['aanalytics'];

    $html = (string) DocumentPanel::handle(['id' => 5, 'template' => 3]);

    expect($html)->toContain('class="tab-page" id="tabAanalytics"')
        ->toContain('tpSettings.addTabPage')
        ->toContain('Last 90 days')
        ->toContain('&lt;b&gt;x&lt;/b&gt;')
        ->not->toContain('<b>x</b>')
        ->not->toContain('<form')
        ->not->toContain('name="')
        ->and(DocumentPanel::handle(['id' => 0]))->toBeNull()
        ->and(DocumentPanel::handle('nonsense'))->toBeNull();

    AanalyticsTestCore::$permissions = [];
    expect(DocumentPanel::handle(['id' => 5]))->toBeNull();
});

it('renders nothing instead of breaking the document form when the tables are missing', function () {
    aanalyticsMigrate('down');
    AanalyticsTestCore::$permissions = ['aanalytics'];

    expect(DocumentPanel::handle(['id' => 5]))->toBeNull();
});

it('listens to OnDocFormRender only in a manager request', function () {
    $events = new Dispatcher($this->app);
    $this->app->instance('events', $events);

    $front = new aAnalyticsServiceProvider($this->app);
    $front->register();
    $front->boot();
    $onFront = $events->hasListeners('evolution.OnDocFormRender');

    $manager = new class ($this->app) extends aAnalyticsServiceProvider {
        protected function inBackend(): bool
        {
            return true;
        }
    };
    $manager->boot();

    expect($onFront)->toBeFalse()
        ->and($events->hasListeners('evolution.OnDocFormRender'))->toBeTrue();
});

// --- Manager page ---------------------------------------------------------------------------

it('shows channels, campaigns, entry and exit pages and scroll depth on the overview', function () {
    AanalyticsTestCore::$permissions = ['aanalytics'];
    aanalyticsDaily('sources', '2026-12-10', ['views' => 4, 'visitors' => 2, 'sessions' => 2, 'last_sessions' => 1], ['organic', 'google.com', '', '', '']);
    aanalyticsDaily('sources', '2026-12-10', ['views' => 1, 'visitors' => 1, 'sessions' => 0, 'last_sessions' => 1], ['email', '', 'news', 'email', 'dec']);
    aanalyticsDaily('pages', '2026-12-10', ['views' => 5, 'visitors' => 2, 'entries' => 2, 'exits' => 1, 'bounces' => 1, 'scroll_25' => 2], [3, '/blog/a']);

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest())->getContent();

    expect($html)->toContain('Organic search')
        ->toContain('news / email / dec')
        ->toContain('Entry pages')
        ->toContain('Exit pages')
        ->toContain('Scroll depth')
        ->toContain('First touch');
});

it('renders the content tab with groups, a TV picker and the tree, and serves it as JSON', function () {
    AanalyticsTestCore::$permissions = ['aanalytics'];
    aanalyticsAttrSite();
    aanalyticsAttrPages([1 => 10, 3 => 4, 4 => 6]);

    $html = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'content', 'group' => 'tv', 'tv' => 'kind']))->getContent();
    $tree = (string) (new ManagerController())->index(aanalyticsManagerRequest('GET', '/', ['tab' => 'content', 'parent' => '2']))->getContent();
    $json = (new ManagerController())->content(aanalyticsManagerRequest('GET', '/content.json', ['group' => 'parent']));
    $data = json_decode((string) $json->getContent(), true);

    expect($html)->toContain('Pageviews by content')
        ->toMatch('/<option value="kind"\s+selected\s*>/')
        ->toContain('group=parent')
        ->toContain('Document tree')
        ->toContain('name="tab" value="content"')
        ->and($tree)->toContain('Post B')->toContain('›')
        ->and($data['ok'])->toBeTrue()
        ->and($data['group'])->toBe('parent')
        ->and(array_column($data['rows'], 'views', 'key'))->toBe([0 => 10, 2 => 10])
        ->and($data['tree']['children'][0]['id'])->toBe(2);

    AanalyticsTestCore::$permissions = [];
    expect((new ManagerController())->content(aanalyticsManagerRequest('GET', '/content.json'))->getStatusCode())->toBe(403);
});

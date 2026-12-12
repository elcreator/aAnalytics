<?php

namespace Elcreator\aAnalytics\Demo;

use Carbon\Carbon;
use Elcreator\aAnalytics\Classify\Bots;
use Elcreator\aAnalytics\Collect\Collector;
use Elcreator\aAnalytics\Collect\Enricher;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Goals\Goals;
use Elcreator\aAnalytics\Reports\Annotations;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Security\LoginPipe;
use Elcreator\aAnalytics\Security\Patterns;
use Elcreator\aAnalytics\Security\Responder;
use Elcreator\aAnalytics\Security\Scorer;
use Elcreator\aAnalytics\Security\Sensors;
use Elcreator\aAnalytics\Support\SiteKey;
use Elcreator\aAnalytics\Support\WebVitals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demo data for `aa:demo --run`: `$days` days of beacon pageviews with engagement, events,
 * web vitals, bot and 404 server hits, and a few attackers' security signals, written as raw
 * rows the way the collector would have written them. The real scorer, responders and
 * rollup then turn them into actors with evidence and daily reports, so every number on the
 * page comes from the package's own code. Deterministic for a given seed and day.
 *
 * Attackers use documentation addresses only (RFC 5737 / RFC 3849), and their signals sit in
 * the last three days so decay leaves them visible.
 */
final class Seeder
{
    /** Raw and derived tables `--fresh` empties; goals, salts and settings are kept. */
    public const TABLES = [
        'aa_hits', 'aa_events', 'aa_vitals', 'aa_signals', 'aa_actors', 'aa_actor_evidence', 'aa_annotations',
        'aa_sessions_live', 'aa_beacons', 'aa_bot_checks', 'aa_rollup_state',
        'aa_totals_daily', 'aa_pages_daily', 'aa_sources_daily', 'aa_devices_daily', 'aa_geo_daily', 'aa_events_daily',
        'aa_goals_daily', 'aa_vitals_daily', 'aa_bots_daily', 'aa_bot_pages_daily', 'aa_security_daily',
    ];

    public const HOST = 'localhost';

    /** [pagetitle, alias, parent alias, landing weight, link weight]; '' alias = the start page. */
    private const PAGES = [
        ['Home', '', '', 30, 10],
        ['About us', 'about', '', 6, 10],
        ['Pricing', 'pricing', '', 12, 25],
        ['Docs', 'docs', '', 12, 20],
        ['Contact', 'contact', '', 4, 10],
        ['Blog', 'blog', '', 4, 8],
        ['Privacy-first analytics without cookies', 'privacy-first-analytics', 'blog', 14, 6],
        ['Core Web Vitals in practice', 'core-web-vitals', 'blog', 10, 5],
        ['Release notes', 'release-notes', 'blog', 5, 4],
        ['Thank you', 'thank-you', '', 0, 0],
    ];

    /** [weight, user agent, screen class] */
    private const AGENTS = [
        [30, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'lg'],
        [14, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'xl'],
        [5, 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'lg'],
        [7, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', 'lg'],
        [20, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'xs'],
        [18, 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'xs'],
        [6, 'Mozilla/5.0 (iPad; CPU OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'md'],
    ];

    /** [weight, country, language] */
    private const COUNTRIES = [
        [26, 'US', 'en-US'], [9, 'GB', 'en-GB'], [12, 'DE', 'de-DE'], [7, 'FR', 'fr-FR'], [8, 'UA', 'uk-UA'],
        [6, 'PL', 'pl-PL'], [5, 'NL', 'nl-NL'], [5, 'CA', 'en-CA'], [7, 'IN', 'en-IN'], [5, 'BR', 'pt-BR'],
        [4, 'ES', 'es-ES'], [3, 'JP', 'ja-JP'], [3, '', ''],
    ];

    /** [weight, referrer, landing query] */
    private const SOURCES = [
        [28, '', ''],
        [30, 'https://www.google.com/', ''],
        [4, 'https://www.bing.com/', ''],
        [4, 'https://duckduckgo.com/', ''],
        [3, 'https://www.linkedin.com/', ''],
        [3, 'https://www.facebook.com/', ''],
        [3, 'https://news.ycombinator.com/item', ''],
        [5, 'https://github.com/evolution-cms/evolution', ''],
        [2, 'https://mail.google.com/', ''],
        [3, '', '?utm_source=google&utm_medium=cpc&utm_campaign=brand&gclid=1'],
        [2, '', '?utm_source=newsletter&utm_medium=email&utm_campaign=monthly'],
    ];

    /** [hits per day, user agent, verified] */
    private const BOTS = [
        [40, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'ok'],
        [12, 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', 'ok'],
        [15, 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)', ''],
        [8, 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', ''],
        [20, 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', ''],
        [24, 'Mozilla/5.0+(compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)', ''],
        [6, 'python-requests/2.32.3', ''],
    ];

    private const STALE = ['/old-pricing', '/blog/2019/launch', '/downloads/brochure.pdf', '/team'];

    private const PROBES = [
        '/.env', '/wp-login.php', '/.git/config', '/phpmyadmin/index.php', '/backup.sql', '/wp-admin/setup-config.php',
        '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php', '/config.php.bak',
    ];

    private const SCANNER_UA = 'Mozilla/5.0 zgrab/0.x';

    private const CHUNK = 500;

    /** @var list<array{id: int, path: string, landing: int, link: int, alias: string, index: int, real: bool}> */
    private array $pages = [];

    private int $serial = 0;

    /** @var array<string, list<array<string, mixed>>> */
    private array $rows = [];

    /** @var array<string, int> */
    private array $counts = [];

    private Carbon $now;

    public function __construct(
        private readonly int $days = 30,
        private readonly int $seed = 20261210,
        private readonly string $siteKey = SiteKey::DEFAULT,
        /** @var (\Closure(string): bool)|null whether a view file renders this name; default: the core's view factory */
        private readonly ?\Closure $viewExists = null,
    ) {
    }

    /** Raw tables hold any data already: the command refuses to mix demo rows into it. */
    public static function hasData(): bool
    {
        foreach (['aa_hits', 'aa_events', 'aa_signals'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Empty every table in {@see TABLES} that exists. */
    public static function wipe(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    /**
     * @return array{hits: int, events: int, vitals: int, signals: int, annotations: int, goals: int, documents: int,
     *     score: array<string, int>, responder: array<string, int>, rollup: array<string, mixed>}
     */
    public function run(?\DateTimeInterface $now = null): array
    {
        $this->now = Carbon::instance($now ?? Carbon::now())->setTimezone(date_default_timezone_get());
        mt_srand($this->seed);
        $this->counts = ['hits' => 0, 'events' => 0, 'vitals' => 0, 'signals' => 0];
        $documents = $this->pages();
        $goals = $this->goals();

        for ($back = $this->days - 1; $back >= 0; $back--) {
            $this->day($back);
            $this->flush();
        }

        $this->attacks();
        $this->flush();
        $annotations = $this->annotations();

        // The scorer runs before the rollup: the rollup's security report reads aa_signals only,
        // but the actors' scores are what the Security tab shows.
        $score = ['signals' => 0, 'deltas' => 0, 'actors' => 0, 'refreshed' => 0];

        do {
            $pass = (new Scorer())->run($this->now);

            foreach ($score as $key => $value) {
                $score[$key] = $value + $pass[$key];
            }
        } while ($pass['signals'] > 0);

        $responder = (new Responder())->run($this->now);
        $rollup = (new Runner())->run($this->now);

        return $this->counts + [
            'annotations' => $annotations,
            'goals' => $goals,
            'documents' => $documents,
            'score' => $score,
            'responder' => $responder,
            'rollup' => $rollup,
        ];
    }

    /**
     * The demo pages: existing documents found by alias (the start page by `site_start`), the
     * missing ones created through the core's document model when there is a `site_content`
     * table. Without one (tests, a bare database) the pages keep synthetic ids from 1.
     *
     * @return int documents created
     */
    private function pages(): int
    {
        $created = 0;
        $ids = [];
        $hasContent = Schema::hasTable('site_content');
        $start = 1;

        try {
            $start = max(1, (int) evo()->getConfig('site_start', 1));
        } catch (\Throwable) {
        }

        foreach (self::PAGES as $i => [$title, $alias, $parent]) {
            $id = $alias === '' ? $start : null;

            if ($hasContent && $alias !== '') {
                $id = $this->documentId($alias, $parent === '' ? 0 : (int) ($ids[$parent] ?? 0), $title, $created);
            }

            $ids[$alias] = $id ?? 1000 + $i;
            $this->pages[] = [
                'id' => (int) $ids[$alias],
                'path' => $alias === '' ? '/' : '/' . ($parent !== '' ? $parent . '/' : '') . $alias,
                'real' => $hasContent && $id !== null,
                'landing' => self::PAGES[$i][3],
                'link' => self::PAGES[$i][4],
                'alias' => $alias,
                'index' => $i,
            ];
        }

        if (($hasContent && $this->template()) || $created > 0) {
            try {
                evo()->clearCache('full');
            } catch (\Throwable) {
            }
        }

        // After the cache is cleared, so documents created above have their friendly URLs.
        foreach ($this->pages as $i => $page) {
            if ($page['real']) {
                $this->pages[$i]['path'] = $this->path($page['id'], $page['path']);
            }
        }

        return $created;
    }

    /**
     * A stock install's start page uses the "Minimal Template" (`[*content*]` only), so its
     * output has no `</body>` for the injector. Demo pages without a template, or with one that
     * prints no `</body>`, get a plain HTML template with links to each other; a full template
     * the site already uses is left alone.
     *
     * @return bool whether a template was created or assigned
     */
    private function template(): bool
    {
        try {
            if (!Schema::hasTable('site_templates')) {
                return false;
            }

            $links = implode(' ', array_map(
                static fn (array $p) => '<a href="[~' . $p['id'] . '~]">' . htmlspecialchars(self::PAGES[$p['index']][0]) . '</a>',
                array_filter($this->pages, static fn (array $p) => $p['link'] > 0 && self::PAGES[$p['index']][2] === '' && $p['alias'] !== 'blog'),
            ));
            $content = "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>[*pagetitle*]</title>\n</head>\n<body>\n<nav>" . $links
                        . "</nav>\n<main>\n<h1>[*pagetitle*]</h1>\n[*content*]\n<form data-aa-form=\"contact\" onsubmit=\"return false\"><input type=\"email\" placeholder=\"Your email\" aria-label=\"Email\"> <button type=\"submit\">Subscribe</button></form>\n</main>\n<footer><a href=\"/assets/files/aanalytics-guide.pdf\">Guide (PDF)</a> <a href=\"https://github.com/evolution-cms/evolution\">Evolution CMS on GitHub</a> <a href=\"mailto:hello@example.com\">Email us</a></footer>\n</body>\n</html>\n";
            $template = DB::table('site_templates')->where('templatealias', 'aanalytics-demo')->first(['id', 'content']);
            $id = $template !== null ? (int) $template->id : null;
            $changed = $template === null || (string) $template->content !== $content;

            // Our own template is rewritten every run: its links name the demo pages' current ids.
            if ($id === null) {
                $id = DB::table('site_templates')->insertGetId([
                    'templatename' => 'aAnalytics demo',
                    'templatealias' => 'aanalytics-demo',
                    'description' => 'Plain page template created by aa:demo',
                    'content' => $content,
                    'createdon' => $this->now->getTimestamp(),
                    'editedon' => $this->now->getTimestamp(),
                ]);
            } elseif ($changed) {
                DB::table('site_templates')->where('id', $id)->update(['content' => $content, 'editedon' => $this->now->getTimestamp()]);
            }

            $full = DB::table('site_templates')->where('content', 'like', '%</body>%')->pluck('id')->map(static fn ($v) => (int) $v)->all();
            // A template rendered from a view file (Blade, or Latte with aLatteX) is empty in the database: it is the site's own.
            foreach (DB::table('site_templates')->where('id', '!=', $id)->get(['id', 'templatealias']) as $row) {
                if ((string) $row->templatealias !== '' && $this->viewExists((string) $row->templatealias)) {
                    $full[] = (int) $row->id;
                }
            }
            $changed = DB::table('site_content')
                ->whereIn('id', array_column($this->pages, 'id'))
                ->whereNotIn('template', $full)
                ->update(['template' => (int) $id]) > 0 || $changed;

            return $changed;
        } catch (\Throwable) {
            return false;
        }
    }

    private function viewExists(string $name): bool
    {
        try {
            return $this->viewExists !== null ? ($this->viewExists)($name) : (bool) app('view')->exists($name);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The path the CMS links a document with (friendly URL settings applied), else `$fallback`. */
    private function path(int $id, string $fallback): string
    {
        if ($id === 0) {
            return $fallback;
        }

        try {
            $path = '/' . ltrim((string) parse_url((string) evo()->makeUrl($id), PHP_URL_PATH), '/');

            // A document created in this process is missing from the alias listing the core loaded
            // earlier: makeUrl() answers its bare id. Build the friendly path from the aliases then.
            if (preg_match('~^/\d+$~', $path) === 1 || str_contains($path, 'index.php')) {
                return (bool) evo()->getConfig('friendly_urls', false) && $fallback !== '/'
                    ? $fallback . (string) evo()->getConfig('friendly_url_suffix', '')
                    : $fallback;
            }

            return $path;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private function documentId(string $alias, int $parent, string $title, int &$created): ?int
    {
        try {
            $id = DB::table('site_content')->where('alias', $alias)->where('parent', $parent)->where('deleted', 0)->value('id');

            if ($id !== null) {
                return (int) $id;
            }

            $model = 'EvolutionCMS\\Models\\SiteContent';

            if (!class_exists($model)) {
                return null;
            }

            $now = $this->now->getTimestamp();
            $document = $model::create([
                'pagetitle' => $title,
                'alias' => $alias,
                'parent' => $parent,
                'isfolder' => $alias === 'blog' ? 1 : 0,
                'published' => 1,
                'template' => 0,
                'content' => '<p>' . $title . ': demo page created by aa:demo.</p>',
                'createdon' => $now,
                'editedon' => $now,
                'publishedon' => $now,
                'menuindex' => count($this->pages),
            ]);
            $created++;

            return (int) $document->id;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return int goals stored (keys already taken are left alone) */
    private function goals(): int
    {
        $added = 0;

        foreach ([
            ['key' => 'signup', 'label' => 'Signup', 'type' => 'event', 'match' => 'signup'],
            ['key' => 'thank_you', 'label' => 'Thank-you page', 'type' => 'pageview', 'by' => 'path', 'match' => '/thank-you'],
            ['key' => 'guide_download', 'label' => 'Guide download', 'type' => 'event', 'match' => 'download', 'value' => '2'],
            ['key' => 'contact_form', 'label' => 'Contact form', 'type' => 'event', 'match' => 'form', 'props' => 'form=contact'],
            ['key' => 'outbound_click', 'label' => 'Outbound click', 'type' => 'event', 'match' => 'outbound'],
            ['key' => 'email_click', 'label' => 'Email link click', 'type' => 'event', 'match' => 'mailto'],
        ] as $goal) {
            $added += Goals::add($goal) !== null ? 1 : 0;
        }

        return $added;
    }

    private function day(int $back): void
    {
        $date = $this->now->copy()->startOfDay()->subDays($back);
        $weekend = in_array((int) $date->dayOfWeekIso, [6, 7], true);
        // Gentle growth over the period, quieter weekends, the newsletter spike nine days ago.
        $visitors = (int) round(70 * ($weekend ? 0.6 : 1.0) * (1 + 0.012 * ($this->days - $back)) * $this->between(0.85, 1.15));
        $newsletter = $back === 9;

        if ($newsletter) {
            $visitors += 60;
        }

        for ($v = 0; $v < $visitors; $v++) {
            $source = $newsletter && $v < 60 ? self::SOURCES[10] : $this->pick(self::SOURCES);
            $this->visit($date, $back, $source);
        }

        foreach (self::BOTS as [$hits, $ua, $check]) {
            $visitor = $this->bytes('bot', $ua . $back);

            for ($i = 0; $i < $hits; $i++) {
                $page = $this->pages[mt_rand(0, count($this->pages) - 1)];
                $this->serverHit($this->time($date, true), $page['id'], $page['path'], 200, $ua, $visitor, $check);
            }
        }

        foreach (self::STALE as $i => $path) {
            for ($n = mt_rand(0, 2 + (3 - $i)); $n > 0; $n--) {
                $agent = $this->pick(self::AGENTS);
                $this->serverHit($this->time($date), 0, $path, 404, $agent[1], $this->bytes('stale', $path . $back . $n));
            }
        }
    }

    /** @param array{int, string, string} $source */
    private function visit(Carbon $date, int $back, array $source): void
    {
        $time = $this->time($date);

        if ($time === null) {
            return;
        }

        [, $referrer, $query] = $source;
        [, $ua, $screen] = $this->pick(self::AGENTS);
        [, $country, $lang] = $this->pick(self::COUNTRIES);
        $visitor = $this->bytes('v', (string) ++$this->serial);
        $session = $this->bytes('s', (string) $this->serial);
        $device = Enricher::device($ua);
        $context = ['device' => $device, 'browser' => Enricher::browser($ua), 'os' => Enricher::os($ua), 'country' => $country,
            'is_bot' => false, 'bot_kind' => '', 'bot_name' => ''];
        $page = $this->pickPage('landing');
        $views = mt_rand(1, 100) <= 45 ? 1 : mt_rand(2, 6);
        $ts = $time->copy();

        for ($n = 0; $n < $views; $n++) {
            if ($n > 0) {
                $ts->addSeconds(mt_rand(20, 240));
                $page = $page['alias'] === 'pricing' && mt_rand(1, 100) <= 14 ? $this->page('thank-you') : $this->pickPage('link');
            }

            if ($ts->greaterThan($this->now)) {
                break;
            }

            $url = 'https://' . self::HOST . $page['path'] . ($n === 0 ? $query : '');
            $row = ['beacon' => 'demo-' . bin2hex($this->bytes('b', $this->serial . '.' . $n)), 'source' => 'beacon', 'doc_id' => $page['id'], 'status' => 200]
                + Collector::pageColumns($url, $n === 0 ? $referrer : 'https://' . self::HOST . '/', self::HOST)
                + Collector::contextColumns($context, $lang, $screen);
            $row['engaged_ms'] = $views === 1 ? mt_rand(800, 25000) : mt_rand(6000, 180000);
            $row['scroll_pct'] = min(100, 10 * mt_rand(1, 10));
            $this->add('aa_hits', $ts, $row + ['visitor' => $visitor, 'session' => $session]);
            $this->events($ts, $page, $visitor, $session);

            if (mt_rand(1, 100) <= 30) {
                $this->vitals($ts, $page, $device, $back);
            }
        }
    }

    /** @param array{id: int, path: string, alias: string, index: int, real: bool} $page */
    private function events(Carbon $ts, array $page, string $visitor, string $session): void
    {
        $events = [];

        if ($page['alias'] === 'docs' && mt_rand(1, 100) <= 30) {
            $events[] = ['download', ['url' => '/assets/files/aanalytics-guide.pdf', 'ext' => 'pdf'], null];
        }

        if ($page['alias'] === 'contact' && mt_rand(1, 100) <= 35) {
            $events[] = ['form', ['form' => 'contact'], null];
        }

        if ($page['alias'] === 'thank-you') {
            $plan = mt_rand(1, 100) <= 70 ? ['pro', 29] : ['team', 99];
            $events[] = ['signup', ['plan' => $plan[0]], $plan[1]];
        }

        if (mt_rand(1, 100) <= 6) {
            $events[] = ['outbound', ['url' => 'https://github.com/evolution-cms/evolution'], null];
        }

        if (mt_rand(1, 100) <= 4) {
            $events[] = ['newsletter_subscribe', ['placement' => mt_rand(0, 1) ? 'footer' : 'article'], null];
        }

        if (mt_rand(1, 100) <= 2) {
            $events[] = ['mailto', null, null];
        }

        foreach ($events as $i => [$name, $props, $value]) {
            $this->add('aa_events', $ts->copy()->addSeconds(5 + $i), [
                'visitor' => $visitor,
                'session' => $session,
                'doc_id' => $page['id'],
                'name' => $name,
                'props' => $props !== null ? json_encode($props, JSON_UNESCAPED_SLASHES) : null,
                'value' => $value,
            ]);
        }
    }

    /**
     * One page load's five metrics. Mobile is slower; the blog's hero image made mobile LCP poor
     * until it was resized two days ago (the annotation says so); the pricing menu is a slow INP.
     *
     * @param array{id: int, path: string, alias: string, index: int, real: bool} $page
     */
    private function vitals(Carbon $ts, array $page, string $device, int $back): void
    {
        $mobile = $device !== 'desktop';
        $blog = in_array($page['alias'], ['privacy-first-analytics', 'core-web-vitals', 'release-notes'], true);
        $lcp = ($mobile ? 2300 : 1400) * ($blog && $mobile && $back >= 2 ? 1.9 : 1.0) * $this->spread();
        $metrics = [
            'LCP' => $lcp,
            'FCP' => $lcp * $this->between(0.45, 0.7),
            'TTFB' => ($mobile ? 520 : 330) * $this->spread(),
            'INP' => ($mobile ? 150 : 70) * ($page['alias'] === 'pricing' ? 2.4 : 1.0) * $this->spread(),
            'CLS' => ($blog ? 0.12 : 0.03) * $this->spread(),
        ];
        $lcpAttribution = $blog
            ? ['el' => 'img', 'url' => '/assets/images/blog/hero-' . $page['alias'] . '.jpg', 'bytes' => $back >= 2 ? 840000 : 160000,
                'w' => $mobile ? 390 : 1100, 'h' => $mobile ? 260 : 620, 'nw' => $back >= 2 ? 2400 : 1200]
            : ['el' => 'text'];

        foreach ($metrics as $metric => $value) {
            $value = $metric === 'CLS' ? round($value, 3) : round($value);
            $attribution = match ($metric) {
                'LCP' => WebVitals::attribution('LCP', $lcpAttribution),
                'INP' => WebVitals::attribution('INP', $page['alias'] === 'pricing' ? ['sel' => 'button.menu-toggle', 'ev' => 'click'] : ['sel' => 'a.nav-link', 'ev' => 'pointerup']),
                default => null,
            };
            $this->add('aa_vitals', $ts->copy()->addSeconds(3), [
                'doc_id' => $page['id'],
                'path' => $page['path'],
                'metric' => $metric,
                'value' => $value,
                'rating' => WebVitals::rating($metric, (float) $value),
                'device' => $device,
                'attribution' => $attribution !== null ? json_encode($attribution, JSON_UNESCAPED_SLASHES) : null,
            ]);
        }
    }

    private function serverHit(?Carbon $ts, int $docId, string $path, int $status, string $ua, ?string $visitor, string $check = ''): void
    {
        if ($ts === null) {
            return;
        }

        $bot = Bots::classify($ua);
        $context = [
            'device' => $bot !== null ? 'bot' : Enricher::device($ua),
            'browser' => Enricher::browser($ua),
            'os' => Enricher::os($ua),
            'country' => '',
            'is_bot' => $bot !== null,
            'bot_kind' => $bot['class'] ?? '',
            'bot_name' => $bot['name'] ?? '',
        ];
        $row = ['beacon' => null, 'source' => 'server', 'doc_id' => $docId, 'status' => $status]
            + Collector::pageColumns('https://' . self::HOST . $path, '', self::HOST)
            + Collector::contextColumns($context, '');
        $row['bot_check'] = $bot !== null ? $check : '';
        $this->add('aa_hits', $ts, $row + ['visitor' => $visitor, 'session' => null]);
    }

    /**
     * Attackers of the last three days, as the sensors and the login pipe would have reported
     * them: a scanner and two neighbours probing from one /24 (subnet evidence), a brute force,
     * credential stuffing, injection payloads with probes, a scraper over IPv6, a spam referrer.
     */
    private function attacks(): void
    {
        $day = $this->now->copy()->startOfDay();
        $scan = $this->now->copy()->subDay()->setTime(2, 14);
        $this->probes('203.0.113.10', $scan, self::PROBES);
        $this->probes('203.0.113.11', $scan->copy()->addMinutes(9), array_slice(self::PROBES, 0, 5));
        $this->probes('203.0.113.12', $scan->copy()->addMinutes(17), array_slice(self::PROBES, 2, 5));

        $brute = $this->now->copy()->subHours(5);
        for ($i = 0; $i < 14; $i++) {
            $this->signal('198.51.100.23', LoginPipe::FAILED, $brute->copy()->addSeconds(25 * $i), '/manager/', 1, ['uh' => LoginPipe::userHash('admin')], 'POST', LoginPipe::ORIGIN);
        }

        $stuffing = $this->now->copy()->subDays(2)->setTime(23, 40);
        foreach (['admin', 'editor', 'manager', 'root', 'test', 'info', 'webmaster'] as $i => $user) {
            $this->signal('198.51.100.77', LoginPipe::FAILED, $stuffing->copy()->addSeconds(40 * $i), '/manager/', 1, ['uh' => LoginPipe::userHash($user)], 'POST', LoginPipe::ORIGIN);
        }

        $inject = $this->now->copy()->subDay()->setTime(16, 5);
        $this->probes('192.0.2.44', $inject->copy()->subMinutes(2), ['/.env']);
        foreach (['sqli', 'xss', 'sqli', 'lfi'] as $i => $cat) {
            $this->signal('192.0.2.44', Sensors::PAYLOAD, $inject->copy()->addSeconds(30 * $i), '/search', 1, ['cats' => $cat], 'GET');
        }
        $this->signal('192.0.2.44', Sensors::HEADERS, $inject->copy()->addMinutes(3), '/search', 0, ['reasons' => 'no_accept,no_language'], 'GET');

        $scrape = $day->copy()->setTime(4, 30);
        if ($scrape->lessThan($this->now)) {
            foreach ([['hits', 140, 52], ['hits,paths', 210, 88], ['hits,paths,sequential', 260, 120]] as $i => [$flags, $hits, $paths]) {
                $this->signal('2001:db8:85a3::8a2e:370:7334', Sensors::RATE, $scrape->copy()->addMinutes($i), '/blog', 1,
                    ['flags' => $flags, 'hits' => $hits, 'paths' => $paths, 'sequence' => $i === 2 ? 24 : 0, 'family' => '/blog'], 'GET');
            }
        }

        $spam = $this->now->copy()->subDays(2)->setTime(11, 0);
        $this->signal('192.0.2.99', Sensors::REFERRER, $spam, '/', 1, ['host' => 'semalt.com'], 'GET');
    }

    /** @param list<string> $paths */
    private function probes(string $ip, Carbon $start, array $paths): void
    {
        $visitor = $this->bytes('probe', $ip);

        foreach ($paths as $i => $path) {
            $ts = $start->copy()->addSeconds(3 * $i);
            $this->serverHit($ts, 0, $path, 404, self::SCANNER_UA, $visitor);
            $pattern = Patterns::probe($path);
            $this->signal($ip, $pattern !== null ? Sensors::PROBE : Sensors::NOT_FOUND, $ts, $path, $pattern !== null ? 2 : 0,
                ($pattern !== null ? ['pattern' => $pattern] : ['status' => 404]) + ['visitor' => bin2hex($visitor)], 'GET', Sensors::ORIGIN, self::SCANNER_UA);
        }
    }

    /** @param array<string, scalar> $detail */
    private function signal(string $ip, string $kind, Carbon $ts, string $path, int $severity, array $detail, string $method, string $origin = Sensors::ORIGIN, string $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36'): void
    {
        $record = Signals::signalRecord($kind, ['ip' => $ip, 'ua' => $ua, 'method' => $method, 'path' => $path, 'severity' => $severity, 'detail' => $detail], $this->siteKey, $origin);

        if ($record !== null) {
            $row = $record->row;
            unset($row['ts'], $row['site_key']);
            $this->add('aa_signals', $ts, $row);
        }
    }

    /** @return int annotations written */
    private function annotations(): int
    {
        $day = fn (int $back) => $this->now->copy()->startOfDay()->subDays($back)->format('Y-m-d');
        $written = 0;

        foreach ([[21, 'Launched the new pricing page'], [9, 'Monthly newsletter sent'], [2, 'Blog hero images resized for mobile']] as [$back, $text]) {
            if ($back < $this->days) {
                $written += Annotations::add($this->siteKey, $day($back), $text) !== null ? 1 : 0;
            }
        }

        if ($this->days > 4) {
            DB::table(Annotations::TABLE)->insert([
                'ts' => $day(4) . ' 18:30:00',
                'site_key' => $this->siteKey,
                'kind' => Events::ANNOTATION_PURGE,
                'text' => 'Edge cache purged: deploy',
                'meta' => json_encode(['source' => 'acloudflare', 'host' => self::HOST, 'all' => true, 'url_count' => 0, 'urls' => [], 'reason' => 'deploy']),
            ]);
            $written++;
        }

        return $written;
    }

    /** @param array<string, mixed> $row */
    private function add(string $table, Carbon $ts, array $row): void
    {
        $this->rows[$table][] = ['ts' => $ts->format('Y-m-d H:i:s'), 'site_key' => $this->siteKey] + $row;
    }

    /** Insert in ts order per table, so ids grow with time as they do on a live site. */
    private function flush(): void
    {
        $keys = ['aa_hits' => 'hits', 'aa_events' => 'events', 'aa_vitals' => 'vitals', 'aa_signals' => 'signals'];

        foreach ($this->rows as $table => $rows) {
            usort($rows, static fn (array $a, array $b) => strcmp($a['ts'], $b['ts']));

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::table($table)->insert($chunk);
            }

            $this->counts[$keys[$table]] += count($rows);
        }

        $this->rows = [];
    }

    /** A time of day weighted towards office hours; null when it would be in the future. */
    private function time(Carbon $date, bool $flat = false): ?Carbon
    {
        $hour = $flat ? mt_rand(0, 23) : $this->pick([[1, 0], [1, 1], [1, 2], [1, 3], [1, 4], [1, 5], [2, 6], [4, 7], [6, 8], [8, 9], [9, 10], [9, 11],
            [8, 12], [8, 13], [9, 14], [9, 15], [8, 16], [7, 17], [6, 18], [6, 19], [6, 20], [5, 21], [3, 22], [2, 23]])[1];
        $ts = $date->copy()->setTime($hour, mt_rand(0, 59), mt_rand(0, 59));

        return $ts->greaterThan($this->now) ? null : $ts;
    }

    /** @return array{id: int, path: string, landing: int, link: int, alias: string, index: int, real: bool} */
    private function pickPage(string $weight): array
    {
        return $this->pick(array_map(static fn (array $p) => [$p[$weight], $p], $this->pages))[1];
    }

    /** @return array{id: int, path: string, landing: int, link: int, alias: string, index: int, real: bool} */
    private function page(string $alias): array
    {
        foreach ($this->pages as $page) {
            if ($page['alias'] === $alias) {
                return $page;
            }
        }

        return $this->pages[0];
    }

    /**
     * @template T of array
     * @param list<T> $items each starting with its integer weight
     * @return T
     */
    private function pick(array $items): array
    {
        $roll = mt_rand(1, (int) array_sum(array_column($items, 0)));

        foreach ($items as $item) {
            $roll -= $item[0];

            if ($roll <= 0) {
                return $item;
            }
        }

        return $items[0];
    }

    private function between(float $min, float $max): float
    {
        return $min + ($max - $min) * mt_rand() / mt_getrandmax();
    }

    /** A log-normal factor around 1 (most samples within 0.6-1.6). */
    private function spread(): float
    {
        $u = max(1e-9, mt_rand() / mt_getrandmax());

        return exp(0.3 * sqrt(-2 * log($u)) * cos(2 * M_PI * mt_rand() / mt_getrandmax()));
    }

    /** Deterministic 8 bytes standing in for a visitor, session or beacon hash. */
    private function bytes(string $kind, string $key): string
    {
        return substr(hash('sha256', $this->seed . '|' . $kind . '|' . $key, true), 0, 8);
    }
}

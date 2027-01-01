# AGENTS.md - aAnalytics

Context file for AI coding agents. Package `elcreator/aanalytics`, namespace `Elcreator\aAnalytics\` -> `src/`,
PHP 8.3+, an **Evolution CMS 3.5.2+** plugin (`evolutioncms-plugin`). `README.md` is the user-facing view.
`docs/ROADMAP.md` holds the maintainer's working notes and is kept outside git. When it is absent, the code, its
docblocks and this file are what you have.

## What it is

Self-hosted, cookieless, first-party analytics in the site's own database (beacon and server-side capture, then daily
rollups). The same stream feeds an explainable security layer: signals, then actors with scores and evidence, then
responders. Observe-only by default.

## Layout

```
config/aAnalytics.php        merged under cms.settings.aAnalytics (Support\Config::KEY)
database/migrations/         000001 raw (aa_hits|events|vitals|signals), 000002 state (actors, evidence, annotations,
                             salts, sessions_live, identities, goals, bot_checks, rollup_state, beacons), 000003
                             aa_*_daily rollups (incl. aa_totals_daily, aa_bot_pages_daily), 000004 permissions
lang/en/global.php           the only locale; edited by hand
views/                       page.blade.php (the manager page: server-rendered, no JS, evo-ui theme when present;
                             tabs overview, content, goals, vitals, bots, security, doctor), document.blade.php (document form tab), denied.blade.php
resources/cloudflare-ips.php bundled Cloudflare edge ranges for the Ip fallback (refresh from cloudflare.com/ips-v4|v6)
resources/bots.php           bundled known-bot list [name, class, regex, verify domains] (MIT, own work; Classify\Bots)
resources/security.php       bundled probe paths, payload regexes and spam referrers (own work; Security\Patterns)
resources/js/e.js            the beacon, hand-written, no build step; served by the CMS as `Beacon::source()` (indentation
                             and whole-line `//` comments dropped); <= 2048 bytes gzip -9 as served (test)
resources/js/v.js            the vitals module (LCP, INP, CLS, FCP, TTFB + attribution) e.js loads when idle on a
                             `data-vs` share of loads; <= 1250 bytes gzip -9 as served (test)
src/aAnalyticsServiceProvider register(): config + task type `aanalytics.job` + `aanalytics.signals`. boot(): migrations,
                             lang, views, contract + conversion listeners, eMCP tools (every context), module, dashboard widget (manager only), collector route, then capture (front end only): script route, listeners, snippet,
                             Blade directive, Latte extension
src/Capture/                 Beacon (the one tag renderer), Injector, Listeners (OnWebPagePrerender, OnWebPageInit,
                             OnPageNotFound), ServerCapture (server hits and 404s), LatteExtension (file-guarded)
src/Collect/                 BeaconPayload (wire format), Enricher (country, UA class, bot class/name via Classify\Bots), Channel (classifier),
                             OriginGuard, RateLimiter, Collector (payload -> Records), Record, Buffer, Writer, DbWriter,
                             DownloadGuard (download_repeat signal, in the deferred flush)
src/Classify/                Bots (UA list -> class/name, headless hint bits), BotClaims (flush-time: cached result or a
                             `bot_claim` signal), Verification (aa:verify-bots: rDNS + forward, aa_bot_checks cache,
                             back-fill, `bot_impersonation`), Resolver (+ DnsResolver, binding `aanalytics.resolver`),
                             VerifyJob (`verify-bots`)
src/Console/                 SaltCommand (aa:salt), RollupCommand (aa:rollup), PruneCommand (aa:prune), ExportCommand (aa:export),
                             PartitionsCommand (aa:partitions), EraseCommand (aa:erase), DoctorCommand (aa:doctor),
                             ReportCommand (aa:report), VerifyBotsCommand (aa:verify-bots), ScoreCommand (aa:score, then
                             the responders), DigestCommand (aa:digest, 07:15), DemoCommand (aa:demo, never scheduled), Schedules
                             (afterResolving(Schedule) + description guard)
src/Http/CollectController   POST collector_path (`/_e`), a bare route with no middleware
src/Http/ScriptController    GET script_path (`/assets/e.js`) and vitals.script_path (`/assets/v.js`), bare routes; ETag
                             per file, a year with the current `?v=`, else 1 h
src/Http/routes.php          manager module routes: GET / (page), /overview.json, /content.json, /goals.json, /vitals.json, /bots.json,
                             /security.json, /security.csv, /export, /doctor; POST /annotations, /annotations/{id}/delete, /goals,
                             /goals/{id}/delete, /partitions, /security/action
src/Http/ManagerController   the module; Csrf (session `_token`, checked again on every POST); DashboardWidget
                             (OnManagerWelcomeHome); DocumentPanel (OnDocFormRender tab)
src/Contract/                Signals (`aanalytics.signals`, contract v1), Edge (soft accessor of `acloudflare.edge`),
                             Events (aCloudflare.* and aAnalytics.Track listeners), DailyReports (aAnalytics.PageStats,
                             aAnalytics.NotFoundReport)
src/Goals/                   Goals (config `goals` + aa_goals, normalise/match, glob -> anchored regex), Funnels (config
                             `funnels`, raw data, session or visitor window, cached)
src/Integrations/            Conversions (sCommerce.*, aSocial OnSocialAuth*, afina.* string events), AFina (outbox
                             message mapper `aanalytics/conversions.v1`; not registered with aFina yet)
src/Doctor/                  Doctor (read-only checks, shared by aa:doctor and the page), Probe (HTTP self-check, Guzzle)
src/Reports/Query            read side: ranges from the rollups, live() = raw hits of the last minutes
src/Reports/                 Period (validated day ranges + previous), Overview (page/JSON data), GoalReport (Goals tab data), Chart (plain SVG),
                             Annotations (aa_annotations, kind `note`), Content (by document/parent/template/TV, tree),
                             DocumentStats (the document tab's data), BotTraffic (the Bots tab, edgeStats()), Security
                             (the Security tab: feed, actors, timeline, CSV), Vitals (the Vitals tab: raw-pooled p75,
                             rollup trend, worst pages, images slowing pages + cfImage / aIMage actions)
src/Retention/               Pruner, Partitions (MySQL DDL builders + executor), Eraser, PruneJob (`prune`),
                             PartitionJob (`partitions`, the doctor's button = `aa:partitions --init`), Converter (tables
                             with rows: batched copy, RENAME swap, catch-up)
src/Rollup/                  Pageviews (the one pageview filter), Day (one site-day from scratch), Runner (watermark
                             -> dirty days -> replace), RollupJob (`rollup`)
src/Security/                Sensors (inline, in the flush: probe_path, not_found, payload, header_anomaly, referrer_spam,
                             rate signals), Patterns, RateCounter (APCu > cache > memory), LoginPipe (cms.auth.pipeline
                             `*`), FormGuard (honeypot + signed time token), Detector / AbstractDetector / Batch / Signal /
                             ScoreDelta, Scorer (aa:score: detectors -> evidence -> score), ScoreJob (`score`),
                             Detectors/ (ProbePaths, NotFoundBurst, LoginFailures, PayloadSignatures, RateAndBreadth,
                             Impersonation, HeaderAnomalies, FormSpam, ReferrerSpam, CodeGuessing, SoftSignals, NoJsClient),
                             Policy (states, allow), Responder (expiry, auto, manual, edge), Blocklist (compiled PHP array),
                             Guard (request-time check), Challenge (Turnstile / captcha / pow), ProofOfWork, Digest (notify)
src/Queue/                   Dispatcher, Queue, Job, Jobs (name => class), SystemQueue + SystemTaskHandler, STaskQueue + STaskWorker
src/Support/                 Config, Lang, Permissions, Manager (evo-ui detection, escape(), moduleUrl()), Documents
                             (titles, parents, templates, TV values, tree; read-only); privacy core: Ip, Salt, VisitorHash, SiteKey, Sessions
                             (+ SessionStore, DbSessionStore), Privacy (DNT/GPC), Redactor; WebVitals (thresholds,
                             nearest-rank p75, attribution whitelist)
src/Api/                     Operations (every eMCP tool / sApi read as plain functions: args, permission, destructive
                             gate), ApiException, Controller (sApi handlers: stats, vitals, actors, ingest),
                             AnalyticsRoutes + SecurityRoutes (sApi RouteProviderInterface; composer extra.sapi)
src/Mcp/                     Registration (soft eMCP detection + register, seams), ToolProvider, AnalyticsTool (base:
                             RequiresPermission + handle), Tools/ (10 thin tools: #[Name] + schema)
src/Export/Exporter          CSV / JSONL of a report or raw rows (hits, events, vitals), formula-safe CSV
src/Demo/Seeder             aa:demo data: raw rows (hits, events, vitals, bot/404 server hits, attackers' signals),
                             demo pages + template, goals, annotations, then the real Scorer, Responder and Runner
ci/                          CMS build pipeline copied from aMount/aCloudflare (plugin.env, smoke-extra.sh, demo files,
                             router env prefix, compose name/image/port differ, compose-evo.sh --with); joint stand
                             compose.joint.yaml + joint.sh (with ../aCloudflare); .github/ workflows + docker
skills/aanalytics/SKILL.md   the agent skill (format of the sibling packages' skills)
tests/                       Pest, in-memory SQLite built by the package's real migrations; stubs/ (TwoFactor, Mcp, SApi, EvoUi)
```

Planned directory `Gateway` is created by the card that first puts code in it. Do not add empty namespaces.

## Facts and traps

- **Nothing in the response path writes to the DB.** The collector buffers and writes after the response. The
  `Dispatcher` is for background jobs (rollups, pruning, scoring) and is never called while a page is served.
- **Collector** (`Http\CollectController`): registered straight on the router, never in the `web` group (that group
  is the CMS global stack with StartSession). Checks run size (413), origin (403), rate (429), schema (400), then
  privacy; accepted or dropped, the answer is an empty `204` with `Cache-Control: no-store`. No query runs before the
  response: `Collector` builds `Record`s in memory, `Buffer` schedules one `evo()->deferAfterResponse()` flush,
  computes visitor hashes there, strips IP and UA, and hands the records to the `Writer` (`aanalytics.writer` binding,
  else `DbWriter`). A test asserts an empty query log at the 204.
- **Beacon wire format** is documented in `Collect\BeaconPayload`'s docblock (short keys: `id`, `k` = pv|en|ev|vi,
  `d`, `u`, `r`, ...). The `e.js` script must match it. Unknown keys are ignored; the body is never stored.
- **Idempotency**: `DbWriter` claims each beacon id in `aa_beacons` (`insertOrIgnore`, same transaction as the inserts)
  before touching sessions; a taken id is skipped. Not a unique key on the raw tables, whose unique keys must include
  `ts`. Engagement (`en`) updates the pageview hit by `aa_hits.beacon` (raise only, within a day).
- **Beacon tag**: every way in (injector, `[[aaBeacon]]`, `@aaBeacon`, `{aaBeacon}`, `Beacon::tag()`) renders through
  `Capture\Beacon::tag()`, so `Beacon::present()` finds a tag already on the page and the injector adds none. The doc
  id is printed (the injector runs after the parser), `data-e` carries the collector URL, paths get `base_url` in front.
  For a manager the injector strips a tag a cached snippet left in the page; never decide that inside the snippet.
  Injection only for text/html (core's sent header, then `contentTypes`, then `documentObject.contentType`) and never
  for a body that is valid JSON.
- **e.js** must keep to the wire format; every item gets a fresh `id` (engagement carries `pid`). Click-id values are
  replaced by `1` client-side. DNT/GPC go as flags; the policy is the server's. Size budget (2 KB gzip) is tested:
  trim before adding features (it holds only the vitals loader; vitals code goes to v.js). `aa('event', name, props, value)` replaces the inline stub's `window.aa` and replays
  `aa.q`; the stub is `Beacon::STUB`, which the injector puts before the first `</head>` (`beacon.stub`), for managers
  too (never stripped: page scripts calling `aa()` must not throw); `Beacon::tag()` does not include it. Automatic events
  (one delegated capture-phase click and submit listener): `download` (extensions from the tag's `data-dl`, which
  `Beacon::tag()` fills from `events.downloads`), `outbound`, `mailto`, `tel`, `form` (`data-aa-form`); `data-na`
  turns all but downloads off. The server repeats the privacy cut (`Collector::eventProps`): link URLs lose query and
  fragment, `mailto`/`tel` lose all props. The JS is only checked with a node fake-DOM smoke (not in the suite).
- **Web vitals**: `Beacon::tag()` adds `data-v` (v.js URL + its own `?v=`) and `data-vs` (`vitals.sample`, default
  0.25) unless vitals are off or the sample is 0; e.js samples in the browser (pages may be cached) and loads v.js via
  `requestIdleCallback`. v.js finds `script[data-e]` for collector and doc id, observes with `buffered: true`, and
  sends one array (each item its own `id`, `dnt`, `gpc`; path only, no query) once, on the first hidden/pagehide. INP is
  the slowest interaction (no p98 for pages with 50+ interactions); CLS the largest 1 s/5 s session window. The server
  ignores `rt` (`WebVitals::rating()`) and keeps only `WebVitals::attribution()` keys (LCP `el url bytes w h nw`, the
  URL without query; INP `sel ev`). Vitals of bots and with `vitals.enable` off are dropped.
- **p75 is not additive.** `aa_vitals_daily` holds exact nearest-rank rows per (metric, device, doc, path) plus pooled
  rows: device `*` (all devices) and path `*` / doc 0 (whole site); LCP page rows carry the page's most frequent LCP
  resource (`Day::lcpResource()`). Never average p75 rows. The tab pools raw `aa_vitals` for anything over a period
  (so at most raw_days back, `clamped` in the data) and uses rollup rows only for the daily trend. `aa_vitals` has a
  rollup watermark (`vitals`) and is pruned no further than the last pass, like hits and events.
- **Server hits and 404s** (`ServerCapture`): the events only note the request and schedule one deferred `finish()`,
  which reads `http_response_code()` (seam: `ServerCapture::$status`) and writes at most one row: a 404 seen via
  `OnPageNotFound` (never sampled, `doc_id` 0), else the noted document hit with its final status. A router's 200/301
  on `OnPageNotFound` writes nothing. Kind `Record::SERVER`, `source` `server`, or `security` when aCloudflare's
  `htmlEdgeCached()` is true (never a pageview); no beacon id, so no claim and no session. Listeners return void and
  swallow errors (a `false` would stop the dispatcher).
- **Jobs are names, not classes.** A queue row stores `{job, payload}`, and `Queue\Jobs` maps the name to a `Job`
  class. Register a job before anything dispatches it (in the provider, guarded). An unknown name throws, both on
  dispatch and in the worker. `SystemQueue` dedupes only a still-`queued` row with the same job and payload hash
  (`target` = `job:sha1-16`). A running pass may have missed new data, so the job can be queued again.
- **Task type in `register()`**, guarded by `class_exists(SystemTaskRegistry)` (a core without the registry) and
  `has()` (double registration). `concurrent` and needs `aanalytics_manage`. The consumer is `system:task-worker`, a CLI process.
- **sTask is soft.** `STaskWorker` is file-guarded (`return` when `BaseWorker` is missing). The sTask code path is
  written against the API aMount uses, and no test covers it, because sTask is not in the test core.
- **Raw tables are partition-ready.** `ts` is DATETIME, because MySQL refuses `TO_DAYS()` on a TIMESTAMP partition key.
  There are no foreign keys. On mysql/mariadb the PK is `(id, ts)`; on SQLite the PK is plain `id`. Every future
  unique key on these tables must include `ts`.
- **Rollups** have unique `(day, site_key, dim_hash)`, where `dim_hash` is BINARY(8) over the dimension tuple
  (`Rollup\Day::dimHash`). The dimension columns are NOT NULL with defaults.
- **Rollups are recomputed, never incremented.** The watermark (`aa_rollup_state.last_id` per raw table) only picks
  the dirty days: from the oldest `ts` above it through today, plus always yesterday and today (engagement UPDATEs
  hits up to 24 h old without a new id). Each dirty (site, day) is rebuilt by `Day` and its rows replaced in one
  transaction. `last_ts` is the time of the pass. Days before `Runner::floor()` (today - raw_days) are never
  recomputed: their raw rows may be pruned and the rollups are kept forever.
- **Pageviews** = `Rollup\Pageviews::scope()`: `source='beacon'`, not `is_bot`, not the `error_page` document
  (unless it equals `site_start`: a stock install seeds both as 1). Rollups
  and `Query::live()` share it. Sessions, entries and bounces come from `aa_hits.session`, not `aa_sessions_live`
  (purged hourly); a session is credited to the source of its first pageview. Day totals live in
  `aa_totals_daily`: never sum `visitors` across dimension rows. Summing daily visitors over days is correct (the
  hash rotates daily).
- **Bots** (`Classify\Bots`): classes search, seo, ai, social, monitor, feed, library, headless, other (generic
  `bot/`, `crawl`, `spider`, ... for unlisted UAs; an empty UA is library) and `no-js` (rollup only). `aa_hits` keeps
  `is_bot`, `bot_kind` (= class), `bot_name`, `bot_check` ('' | ok | fail). Beacon `h` bits (1 webdriver, 2 no
  languages, 4 zero screen): webdriver alone or 2+4 make the pageview a headless bot; one weak hint never does. A bot
  beacon's `ev`/`vi` items are dropped in `Collector`, so events, goals, funnels and vitals are human-only like
  pageviews. Managers (with `beacon.skip_managers`) get no server hit and no 404 row either, else they would all be no-js.
- **Bot verification**: hits never hold an IP, so `BotClaims` (in `Buffer::flush()` after `DownloadGuard`) either
  stamps `bot_check` from `aa_bot_checks` (key = `Ip::actorKey()` hex, fresh for `bots.verify_days`) or writes one
  `bot_claim` signal per IP + visitor + day (detail `{bot, visitor hex}`). `aa:verify-bots` (*/10, `--limit`) reads
  claims of the last 2 days, checks uncached IPs (`Verification::check()`: PTR, suffix on a label boundary, forward
  A/AAAA must contain the IP; a lookup error is null = retry, never fail), caches, sets `aa_actors.verified_bot` on an
  existing actor, writes `bot_impersonation` (severity 3) on a fresh fail, and back-fills `bot_check` on that visitor's
  hits of the day by the hash in the claim. DNS only in that command (bind `aanalytics.resolver` to swap it; tests
  pass a fake `Resolver`). `aa_bot_checks` is pruned with the security rows.
- **Bot rollups** (`Rollup\Day::bots()`): `aa_bots_daily` (bot_kind, bot_name, bot_check; hits, visitors) from every
  `is_bot` hit of any source, `aa_bot_pages_daily` (doc_id, path; hits, ai_hits). `no-js` = server hit, not a bot,
  browser not ''/Other, with a visitor hash, and no beacon row (any) of that visitor within `bots.nojs_window` seconds
  either side; undecided until the window is over, skipped on a site-day without beacons. Server hits are not
  scaled by the sample rate. The Bots tab compares human pageviews with aCloudflare's `edgeStats()['page_views']`
  (whole local days, `[from 00:00, to+1 00:00)`, the manager request host) and links to aCloudflare's module
  (`Manager::siblingModuleUrl('aCloudflare')`) when `Contract\Edge::get()` is usable.
- **Security, two stages.** `aa_hits` holds no IP and actors are keyed by IP, so `aa_signals` is the bridge. Inline
  (`Security\Sensors`, in `Buffer::flush()` after `DownloadGuard`): server hits only, regexes and an in-memory counter,
  never a query; the IP comes from `Record::$security` (set by `ServerCapture` whatever the privacy outcome, dropped by
  `strip()`), the visitor hash goes into `detail.visitor` as hex when there is one. Signals keep the path only;
  payloads keep the category names, never the matched text. Trade-off, on purpose: the visitor hex on every sensor
  signal (even one plain 404) links a raw IP to that visitor's hits of the day for `security_days`.
  `RateCounter` uses APCu, else the cache only when its store expires keys (redis, memcached, apc; never file or
  database), else process memory; sensitive query names (`Redactor`) never enter it. Job (`Security\Scorer`, `aa:score` */5, job `score`):
  signals above the `score` watermark in `aa_rollup_state` (never in `Runner::SOURCES`), stopping below the first
  row younger than `SETTLE_SECONDS`; every detector sees the whole `Batch`; deltas, actors and the watermark are
  written in one transaction. Never raise signals from the scorer or the rollup.
- **Scores are derived, never incremented**: `Scorer::score()` = sum of the actor's evidence deltas, each halved per
  half-life of its detector (unknown detectors such as `edge`: 7 days). Each `ScoreDelta` is one evidence row
  (`reason`, `count`, `signals` ids, `paths`, detector extras). `refresh()` writes decayed scores back for actors
  whose `score_at` is over an hour old. The scorer never touches `status`; `Responder` does, after the pass. Subnets (`/24`, `/64`) get a `subnet`
  evidence row (half-life 1 day) only when `security.subnet.min_ips` of their IP actors each have `min_score`; its
  delta lifts the subnet to the `min_ips`-th highest member score (never harsher than its members), so a rerun adds
  nothing. A compiled subnet block never catches a manager's recent IP or a verified bot (added to `allow`). Window detectors fire when
  a pass takes the window count across a multiple of the threshold (`AbstractDetector::crossed()`), so a rerun adds
  nothing. Weights/half-lives: class constants, `security.detectors.<name>` overrides; thresholds via
  `Config::securityThreshold()` (per-key defaults, the merge is shallow).
- **Responders** (`Security\Responder`, run by `aa:score` / job `score` after the scorer): states `observe`,
  `challenge` (score 50), `block` (100), `allow`; challenge and block always get `status_until`, manual allow none.
  Modes: `observe` (default) enforces nothing at all, not even a manager's block (Guard, LoginPipe, edge, events
  all check the mode); `suggest` enforces only what a manager does in the Security tab; `auto` also moves actors,
  per state at most `security.auto.<state>` an hour (the rest get a `limited` row and stay suggestions). Auto acts
  only on positive evidence with an id above the actor's last action row (`responder`, `manual`, `edge`), so an
  expired block is not renewed by decay alone. Expiry runs in every mode. Every action is a delta-0 evidence row
  (`responder` / `manual`, `{"action": ...}`; the hourly counts use JSON paths, never LIKE: MySQL reorders keys). Allowed
  = manual allow, verified bot, allowlist / loopback / `SERVER_ADDR` / Cloudflare / trusted proxies, IPs in core
  `active_user_sessions` of the last 7 days (`Policy`). Edge after the commit: `blockIp($ip, state, note, ttl)` when
  `canBlock()` and under `security.auto.edge` (manual pushes are not limited), else `aAnalytics.ThreatDetected`;
  never both; `edge_ref` `aanalytics:edge|event`. Expiry, unblock and allow fire `ThreatCleared` (and `unblockIp`
  for our binding pushes). The contract has no `challengeIp`: challenge goes as `blockIp(..., 'challenge', ...)`.
- **Local responder**: `Blocklist::compile()` writes `EVO_STORAGE_PATH/aanalytics/blocklist.php`
  (`security.local.path`; tests set `Blocklist::$path`) after each pass, each manual action and each `IpActioned`;
  temp file + rename (copy fallback), `opcache_invalidate`. A CLI compile cannot reset FPM's opcache with
  `validate_timestamps=0`. `Guard::decide()` = mode + include + two array lookups (hex key, then subnet), no query
  (tested); expiry is checked against `until` at request time. Front pages (`OnWebPageInit`/`OnPageNotFound`, before
  `ServerCapture`) and the collector refuse only `block` (403, or 429 by `security.local.status`, `Retry-After`);
  signed-in managers are never stopped on the front end. `Guard::terminate()` stays outside try/catch (a worker
  ends a request by throwing); `Guard::$terminate` is the test seam.
- **Challenge**: `LoginPipe` refuses a block before `$next()` (not noted as `login_failed`) with the core's
  `ServiceActionException`, and a challenge unless `Challenge::passed()`. Method `auto` = aCloudflare's
  `TurnstilePipe` on the pipeline (string name; it verifies by itself), else core captcha when GD exists, else
  `ProofOfWork` (stateless HMAC token bound to the IP; no widget yet). Core `LogInOut::simpleLogin()` checks
  `use_captcha` before the pipeline, so `Challenge::forceCaptcha()` sets it at manager boot and on
  `OnManagerLoginFormPrerender` for a challenged client; the pipe also compares `$_SESSION['veriword']` itself.
- **LoginPipe**: installed first under `cms.auth.pipeline['*']` in `register()` (every context, idempotent, a flat list
  read as `*`), no `implements` (cores without auth contracts). A throw from `$next()` is a failure and is rethrown
  untouched, except `ServiceActionException` with `TwoFactor::PENDING` (tests use `tests/stubs/TwoFactor.php` on
  cores without it); `loginById` is not recorded, and 2FA completes through `loginByIdWithoutPipeline`, so a 2FA
  account never gives `login_ok`. NoJsClient follows Part 5: browser UA server hits, no beacon of the visitor, on a
  site-day with beacons. Only the stage and
  `LoginPipe::userHash(username)` are stored; never read other keys of `$attempt->data`.
- **Signal detail goes through `BeaconPayload::props()`**: flat scalars only (lists as comma strings), at most 20
  keys, and keys like `code`, `key`, `auth`, `session`, `email` are masked: name detail keys accordingly (`uh`, `cats`).
- **Channels** (`Collect\Channel::classify()`, at collection time, stored in `aa_hits.channel`): click id / paid
  medium -> paid; email/social/organic/referral `utm_medium`; own host, `channels.internal`, `collector.hosts` ->
  internal; webmail before search engines before social hosts; any other referrer -> referral; no referrer: a
  `utm_source` by the same lists, else direct. Names: direct, organic, paid, social, email, referral, internal (not
  `search`). Each `channels.<list>` falls back to `Channel::DEFAULTS` alone (the config merge is shallow); a test
  keeps the config file equal to the defaults.
- **Touches, exits, bounce, scroll** (in `Rollup\Day`): `aa_sources_daily.sessions` = first touch (first pageview of
  the session), `last_sessions` = last touch (last pageview whose channel is not internal/direct, else the first);
  pageviews are credited to the first touch. `aa_pages_daily.exits` = last pageview of a session; `scroll_25..100` are
  cumulative "reached" counters (`Query::scrollBands()` turns them into bands). Bounce = at most
  `reports.bounce_pageviews` pageviews and under `reports.bounce_engaged_s` engaged in total (0 = time ignored).
- **Events and sessions**: a beacon event gets the session of a pageview in the same batch, else
  `Sessions::find()` (read-only `SessionStore::find()`, never extends or opens one) of the same visitor; server events
  (`Events::emit()`: Track and the adapters) get one the same way on a front-end request. Console events have none.
- **Goals** (`Goals\Goals`): `pageview` (path glob, doc ids, template ids; once per session, every time without a
  session), `event` / `server` (name + props filter, `*` = present; every occurrence; value = event value ?? goal value).
  Config goals win over `aa_goals` rows with the same key; definitions are cached per process (`Goals::reset()`, also at
  the start of every rollup pass and of the Goals tab). Adding/deleting a stored goal rewinds the `hits`/`events`
  watermarks to 0, so the next pass rebuilds every day back to `Runner::floor()`; config edits do not. `Rollup\Day` fills `aa_goals_daily`; a goal edit reaches only days recomputed later
  (raw_days). Template goals read `site_content` once per site-day through `Support\Documents`.
- **Downloads**: every `download` event is stored; the rollup counts one per (visitor, props.url) per
  `events.download_window` (events rollup and goals alike, hashless rows always count). `Collect\DownloadGuard` runs in
  `Buffer::flush()` between hashing and stripping (it needs the IP for the signal), reads earlier downloads of the
  visitor from `aa_events` and adds one `download_repeat` signal (origin `collect`) when the count crosses
  `events.download_signal`. Never raise signals from the rollup: it reruns every 5 minutes.
- **Funnels** (`Goals\Funnels`): config only, at least two valid steps; raw hits (pageview scope) + events, units =
  session (events without one join the visitor's session open at that time) or visitor hash with a window (cookieless:
  never across midnight). Step N+1 at or after step N (same second allowed; one row never fills two steps), every
  first-step occurrence tried as a start. `report()` cuts the range at `Runner::floor()` and caches in the bound
  `cache` store for `funnel_cache` seconds.
- **Sibling conversions** (`Integrations\Conversions`, registered with the contract events in every context, once per
  dispatcher): payloads read via `Conversions::field()` (array, ArrayAccess, `toArray()`, properties), whitelisted
  props only (order id, currency, status, provider). The sCommerce/aSocial/aFina event names and payload shapes come
  from the roadmap, not from their code: verify against the real packages before relying on them.
- **Pinned shapes**: `Query::pages()`, `Signals::pageStats()` and the `aAnalytics.PageStats` payload keep their v1
  keys; new metrics get new `Query` methods (`entryPages`, `exitPages`, `channels`, `campaigns`, `documents`,
  `scroll`).
- **Content reports** sum the pages rollup per `doc_id` and map it at read time (`Support\Documents`: `site_content`,
  `site_templates`, `site_tmplvars` + `site_tmplvar_contentvalues`, all behind `Schema::hasTable`). Parents through
  `evo()->getAliasListing()` (then `getParentIds()`, then `site_content`), cycle- and depth-guarded. Multi-value TVs
  (`a||b`) count a document under each value; a missing value takes the TV default unless it is a `@` binding.
- **Document tab** (`evolution.OnDocFormRender`, manager only): the core echoes it inside `<form name="mutate">`, so it
  is a `tab-page` with no form and no named input; null for id 0, without `aanalytics` or on any error. Data over
  every site key (doc ids are unique per install). Sources (per document) and 404s are raw, so at most raw_days;
  "former paths" = paths the pages rollup recorded for the doc minus `makeUrl()`'s path (or the newest path).
- **Pruning** cuts at whole days and never past the day of the last rollup pass (hits, events). Security rows
  (`aa_signals`, `aa_actor_evidence`, and `aa_actors` by `last_seen` unless an edge action with a future
  `status_until` or without expiry still runs) use `retention.security_days`; `aa_beacons` keeps 2 days. Partitions are
  dropped only where they exist; a batched DELETE by key always follows.
- **Converting a table with rows** never uses a plain `ALTER ... PARTITION BY` (it held every insert for 2 minutes on
  1.25M rows): `Retention\Converter` copies into `<table>_new`, swaps by RENAME, then carries over late rows and changed
  columns from `<table>_old` (a new column that is UPDATEd on a raw table must be added to `Converter::finish()`).
  Covered by `PartitionsMysqlTest`, which needs `AANALYTICS_TEST_MYSQL=host;database;user;password` and is skipped otherwise.
- **Binary columns.** `binary(name, 8, true)` gives BINARY(8) on MySQL and BLOB on SQLite. IPs are
  `inet_pton()`-packed VARBINARY(16). Packed IPs appear only in `aa_signals` (a test enforces no `ip` column elsewhere); `aa_actors.key` and
  `aa_bot_checks.actor_key` hold IPs as hex, so both are security data (pruned or to be pruned like `aa_signals`).
- **Index names** are explicit (`{prefix}{table}_{suffix}`) and at most 48 characters without the prefix, enforced by
  a test.
- **Translations outside a request** go through `Support\Lang::get()`, which falls back to `lang/en`. Never call
  `__()` in a worker or a test.
- **Backslashes.** Never write `Elcreator\aAnalytics` through a double-quoted shell or Python string, because `\a`
  becomes BEL. Use the editor tools. `PackageTest` scans for control characters.
- **Client IP** is `Support\Ip::client()`. With `acloudflare.edge` bound it is `request()->ip()`; otherwise the
  socket peer, then `CF-Connecting-IP` only from a peer in the bundled Cloudflare ranges, then `X-Forwarded-For`
  walked from the right only while the hop is in `ip.trusted_proxies`. Never core `ClientIp::fromServer()`.
  Subnets are CIDR strings (`/24`, `/64`), matching `aa_actors.key`.
- **Visitor hash** = first 8 bytes of `sha256(salt ‖ len+site_key ‖ len+packed ip ‖ ua)`. The salt is 32 random bytes
  per day in `aa_salts`, the day being the PHP default timezone (rollups must use the same day). `Salt::current()`
  creates today's salt on first use; `aa:salt` (hourly, idempotent) creates it and deletes every older one. Never
  fall back to an older salt.
- **Sessions**: 30 minutes of inactivity per visitor hash; no visitor hash (DNT/GPC aggregate) means no session.
  The store is `aanalytics.sessions` when bound to a `SessionStore`, else `aa_sessions_live`. Call it only from the
  deferred write phase. `aa:salt` also purges idle rows.
- **Privacy outcome** (`Privacy::decide`): `full`, `aggregate` (no hash, no session) or `drop`; with DNT and GPC
  together the stricter wins. Client-side flags from the beacon count like headers.
- **Never log secrets.** Login hooks carry plaintext passwords, so their payloads are never stored. Query strings
  pass `Support\Redactor` (names matched by whole word: `access_token` yes, `postcode` no), and request bodies are
  never stored.
- **Manager module**: one server-rendered Blade page (tabs overview, content, goals, bots, security, doctor), no JavaScript, so it works on 3.5 without evo-ui. Views get a
  `$t` closure (`Lang::get`), never `__()`, and the controller resolves `view` from the container (no `view()` /
  `response()` helpers). Reading needs `aanalytics`; annotations, goals, security actions, the security CSV (raw IPs), raw exports and the doctor need
  `aanalytics_manage`.
  `ManagerController::base()` strips a fixed list of route suffixes: add every new route to it; `answer()` keeps `tab`
  (content, goals, vitals, bots, security, doctor; plus `actor` on security) and `notice()` is a whitelist. POSTs check
  the permission first, then `Http\Csrf` (`$_SESSION['_token']`, `_token` field or `X-CSRF-TOKEN`), and answer 303
  back to the page (JSON when the client wants JSON). The `site` parameter is accepted only when that key has rollups.
  URLs come from the request path (`/manager/modules/<md5('aAnalytics')>`), never hardcoded.
- **Page colours**: only through the `--aa-*` variables of `page.blade.php` (light values, dark ones under
  `[data-theme-mode="dark"]` from evo-ui's script or the core's `.darkness` class); white text only on `--aa-fill` or a status pill. The mode is `Manager::theme()`:
  evo-ui's theme (on 3.5 its default is dark), else dark only for the core's `darkness`; never `prefers-color-scheme`.
  evo-ui has `--evo-ui-text/-bg/-surface/-border`, no `--evo-ui-fg`; an unknown name falls back silently (a test lists them).
- **Dashboard widget**: the core unserializes each listener's answer and replaces its widgets with the merge, so
  `DashboardWidget::handle()` returns `serialize($p['widgets'] + ours)` or null (no permission, any error), never
  another string. The body goes through `parseText()`: every value through `Support\Manager::escape()` (core
  `escape_html_and_tags()` from 3.5.8, same entities otherwise) and no `[`, `{` or script in the markup.
- **Doctor** never writes: the salt check reads `aa_salts` (`Salt::current()` would create the row); the collector
  probe posts a body that fails the schema (400) with the site's own Origin. `Probe` verifies TLS and repeats a request
  with `verify => false` only on a certificate errno (a server behind Cloudflare sees the origin's own certificate); the
  verdict stays, ok becomes info with a note. A redirected script is a warning, not a failure. The client IP check judges the manager's
  own request (page only); the `EVO_SITE_URL` check is CLI only (a page always has its host). The `rate_limit`
  and `rate_counter` checks judge APCu on the page only (`Doctor::$apcu` is the test seam): the console's APCu says
  nothing about the web server's, so `aa:doctor` answers info; a Redis or Memcached cache counts in both. Scheduler thresholds
  follow the core's `SchedulerHealthService` (90/180 s).
- **Contract with aCloudflare** (`src/Contract`): `aanalytics.signals` is bound in `register()` (not when disabled);
  its signatures are the contract (a test pins them), and changing one means a `VERSION` bump. Every method swallows
  errors and answers null or `[]`. `record()` buffers a `Record::SIGNAL` (`aa_signals`, packed IP in the row,
  UA only as `ua_hash`, origin `contract`); `humanPageviews`/`pageStats` read rollups (whole days: every local day from
  `$from`'s to `$to`'s, both included; aCloudflare asks `today - (N-1) days .. now`), `notFoundReport`
  raw 404 server hits, `vitalsSummary` raw vitals of the last 28 days (`metric => p75`, nearest rank), `actorScore` `aa_actors` by
  `Ip::actorKey()` (hex of the packed IP, or CIDR for a subnet). In a console `record()` and `Track` flush the buffer
  at once (the core's deferred flush is a shutdown function). `humanPageviews` host: null = all sites, a host of
  this site = the current site, else null.
- **Using `acloudflare.edge`**: always through `Contract\Edge::get()/call()`, which require `contractVersion() >= 1`
  (an old, broken or method-less binding is absent). Only `Ip::edgeNormalised()` stays a bare `bound()` check: the
  request is normalised in aCloudflare's autoload whatever the binding's version.
- **String events**: Laravel spreads an array payload into arguments, so dispatch as `dispatch($name, [$payload])`;
  `Events::payload()` also maps a bare associative payload back by key order. Listeners are registered once per
  dispatcher (WeakMap) in every context, return void (except `CollectBypass`) and swallow errors. `Purged` writes
  `aa_annotations` kind `purge` (not deletable from the page); `IpActioned` upserts `aa_actors` (block/challenge;
  unblock/allow/lift/clear/none return it to `observe`) plus an `edge` evidence row; `Track` buffers an `aa_events`
  row with no beacon id (no claim), the visitor hash on front-end requests only, and never stores `user_id`.
  `aa:report` (03:50) dispatches yesterday's `aAnalytics.PageStats`/`NotFoundReport` per site once (watermark
  `report:daily` in `aa_rollup_state`), after a rollup pass.
- **`app()` is `evo()`** in the CMS helpers (and the test stub has no `runningInConsole()`): ask
  `Container::getInstance()` or the provider's `$this->app` for container-only methods.
- **eMCP** (`Mcp\Registration::register()` in `boot()`, every context, after the contract events): only when the
  registry, the `ToolProvider` / `RequiresPermission` / `WritesSite` interfaces and `Laravel\Mcp\Server\Tool` all
  exist, and `mcp.enable`; any error = no tools. `Mcp\*` classes are never autoloaded otherwise. Tools are thin: the
  logic, the permission re-check and argument validation live in `Api\Operations` (tested without eMCP). Each tool
  has both `#[Name]` and `TOOL` (a test keeps them equal). Permissions: analytics.* `aanalytics`, security.threats /
  actor `aanalytics_security`, security.action `aanalytics_manage` + `aanalytics_security` (eMCP gates only the first; Operations rechecks both). `security.action` is `WritesSite` only; a block
  in `auto` mode asks `CallPermissions::destructiveAllowed()` (string name, seam `Operations::$callGate`) and is
  refused without it, never downgraded. The user id is `getLoginUserID('mgr')` (eMCP impersonation), never an
  argument. An `ApiException` becomes `ValidationException` (field errors, else `[code => message]`).
- **sApi**: discovered from composer `extra.sapi.route_providers` (two descriptors, `version: ""` so the path keeps
  our own `analytics/v1/...`; sApi prefixes only its base path). sApi wraps every provider route in `sapi.jwt` and the
  `web` group; ours add `sapi.jwt:<scope>` (`Config::apiScope()`: read, security, ingest). Only `Api\*Routes`
  implement the sApi interface; `Api\Controller` has no sApi type. Answers `{"data": ...}` / problem+json.
  Ingest takes the visitor from `X-AA-Client-IP/UA/Lang` and `X-AA-Host` (never the caller's own IP/UA: that would
  be one library bot; country by GeoIP only, `Collector::accept(..., forwarded: true)`), no origin check, no per-IP rate limit (the JWT is the gate), the visitor's block applies, and
  it only buffers (no query before the 202, tested).
- **Exports** (`Export\Exporter`): reports from rollups (`REPORT_ROWS` cap), raw rows in id chunks of whole local
  days up to `export.max_rows`, binary `visitor`/`session` as hex, `aa_signals` never (packed IPs). CSV cells via
  `Security::cell()` except numbers. Raw rows and `actors` need `aanalytics_manage`; reports `aanalytics`.
- **Soft integrations only**: string class names, `class_exists`, `Schema::hasTable` and `app()->bound()` inside
  try/catch. No sibling package goes in `require`.

- **Demo** (`aa:demo --run [--fresh] [--days=30] [--seed=]`): nothing without `--run`; refuses tables with data unless
  `--fresh` (empties `Seeder::TABLES`, keeps goals). Deterministic per seed and day (hashes from the seed, `mt_srand`).
  Attackers use documentation ranges only (192.0.2/24, 198.51.100/24, 203.0.113/24, 2001:db8::/32), in the last
  three days (decay). Demo pages are found by alias or created with the core `SiteContent` model; pages whose template
  prints no `</body>` (the stock "Minimal Template") get the `aanalytics-demo` template, else the beacon has no place.
  Paths come from `makeUrl()` after the cache is cleared. Never schedule it (`ConsoleTest` pins the schedule list).
- **CI / Docker**: `ci/compose.yaml` (project `aanalytics-ci`, image `aanalytics-ci:local`), demo project
  `aanalytics-demo` on 8082 (`ci/demo.sh`, which seeds `aa:demo --run --fresh`). `EVO_SRC` defaults to
  `../../evolution` from `ci/`. `ci/router.php` hands paths it never serves (`/.env`, `/.git/...`) to the CMS as unknown
  friendly URLs, so the 404 sensor sees probes. Git Bash: pass `MSYS_NO_PATHCONV=1` for container paths, but not for
  `ci/demo.sh` (it needs the converted compose path). The full CMS build ships sTask (`Queue: stask`).
- **Joint stand** (`ci/compose.joint.yaml`, project `aanalytics-joint`, port 8083, `ci/joint.sh`): aAnalytics plus
  aCloudflare from `../aCloudflare` (`ACLOUDFLARE_SRC`), mounted at `/plugins/acloudflare` and installed by
  `compose-evo.sh --with <dir>` (env `EVO_WITH` in the entrypoint; the sibling's own `ci/plugin.env` names it;
  `write-custom-composer.php` gets `PLUGIN_WITH="package=slug ..."`). Seeds: aAnalytics `security.mode = suggest`
  (site override = the package config with that value, `core/storage/cache/env.php` deleted), then `aa:demo --fresh`
  (it empties annotations), then `cloudflare:demo --seed` (fake_api, real IP on). Its network is 172.64.250.0/24,
  inside a Cloudflare range, so host requests come from a "Cloudflare peer" (172.64.250.1) and `CF-Connecting-IP`
  is believed; that subnet shadows real Cloudflare addresses on the Docker host while the stand runs.
  `tmp/joint_check.py` (outside git) checks the contract end to end. `--with`/`EVO_WITH` are aAnalytics-only drift
  of the shared ci/ files.
- **Manager login by curl** needs `Origin`/`Referer` (core CSRF referer check); on a fresh install `a=2` redirects to the
  settings page (`a=17`), so the dashboard widget is not reachable until they are saved. `tmp/demo_check.py` (outside git)
  holds the curl checks.

## Tests

```
EVO_CORE_PATH_TEST=<core with dev deps> php <core>/vendor/pestphp/pest/bin/pest --no-coverage
```

`tests/bootstrap.php` stubs `evo()` (`AanalyticsTestCore`) and provides `AanalyticsTestContainer`, which records
`registerRoutingModule()` calls and answers `runningInConsole()`. Helpers live in `tests/aa-helpers.php` (not `helpers.php`: Pest auto-loads `tests/Helpers.php`, and on a
case-insensitive bind mount, as in the Docker test, it would be loaded twice):
`aanalyticsBoot()` (fresh SQLite plus migrations, resets the buffer, rate limiter, `ServerCapture` and the stub core's
document fields), `aanalyticsRunDeferred()` (runs
what `AanalyticsTestCore::deferAfterResponse()` recorded), `aanalyticsMigrate('up'|'down')`, `aanalyticsCreateAclTables()`
`aanalyticsCreateSystemTasksTable()`, `aanalyticsViews()` (a real Blade factory with the package views, no `evo::`)
`aanalyticsManagerRequest()` and `aanalyticsDaily()` (one rollup row).
The stub core also answers `makeUrl()` from `AanalyticsTestCore::$urls` and `getAliasListing()` from a test-made
`site_content` table.
The stub core carries `documentIdentifier`, `documentOutput`, `documentObject`, `contentTypes` and
`AanalyticsTestCore::$manager`; the container records `addSnippet()`. The Latte test loads Latte from a sibling
`../aLatteX/vendor` and is skipped when that is absent.

## Conventions

English everywhere in code. Docblocks say *why*. No commented-out code. Use `evo()`, not `$modx`. User-visible strings
go through `aAnalytics::global.*`. Only `lang/en/global.php` is edited.

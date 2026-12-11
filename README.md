# aAnalytics

Self-hosted, first-party analytics for **Evolution CMS 3.5+** that stays in the site's own database, plus an
application-level layer that uses the same data to recognise bots and attacks.

> **Status: early.** Collection, rollups, the manager pages (overview, content, goals, vitals, bots, security) and the
> doctor work, and the package is installed, smoke-tested and demoed inside a real CMS build (`ci/`); none of it has
> run on a production site yet.

## Goals

- **Cookieless by default.** A daily-rotating visitor hash, no cookies and no fingerprinting. Raw IPs are never stored
  in analytics tables.
- **Nothing in the response path writes to the database.** Hits are buffered and written after the response is sent.
- **Correct behind caches.** A small beacon counts human pageviews even when HTML comes from the page cache or an edge
  cache. Server-side capture covers what a beacon cannot see, such as 404s and login attempts.
- **Explainable security.** Signals and scores always carry their evidence. The default is observe-only, and every
  automatic action expires.
- **Do Not Track and Global Privacy Control are honoured.** Such visits are counted only in aggregate, or not at all.

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.2+

Optional:
- `geoip2/geoip2` for the visitor's country from a local MaxMind database
- `seiger/stask` to run background jobs as an sTask worker. Without it the CMS task queue is used.
- `evolution-cms/emcp` to give AI agents the reports and the security layer as MCP tools
- `seiger/sapi` for JWT-protected REST endpoints (stats, vitals, actors, headless ingest)

## Installation

```
php artisan package:installrequire elcreator/aanalytics "*"
php artisan migrate
```

Then make sure of two things the package cannot do for itself:

- the CMS scheduler runs: the site's `* * * * * php core/artisan schedule:run` cron line drives the salt rotation,
  rollups, scoring and pruning;
- the web server passes `/_e` (the collector) and the script paths to `index.php`. nginx with the core's `ng.inx`
  does; with the stock Apache `.htaccess` see `script_path` below. `php artisan aa:doctor` checks both.

The migration adds three manager permissions and gives them to the Administrator role:

| Permission | Allows |
|---|---|
| `aanalytics` | viewing analytics |
| `aanalytics_security` | viewing security signals and actors, which include IP addresses |
| `aanalytics_manage` | changing settings and security responses |

## Configuration

Defaults live in `config/aAnalytics.php`. Override any key in `core/custom/config/cms/settings/aAnalytics.php`:

| Key | Default | Meaning |
|---|---|---|
| `collector_path` | `/_e` | where the beacon posts; deliberately neutral so blocklists leave it alone |
| `script_path` | `/assets/e.js` | URL of the beacon script, served by the CMS when the web server passes the request on. nginx with the core's `ng.inx` does; the stock Apache `.htaccess` never rewrites `assets/`, so there use a path outside `assets/`, `js/`, `css/` and `images/` (such as `/e.js`), or copy `resources/js/e.js` to the configured path |
| `beacon.inject` | `true` | add the beacon tag before `</body>` of every HTML page |
| `beacon.skip_managers` | `true` | do not count signed-in managers |
| `beacon.spa` | `false` | count history API navigations as pageviews (single-page apps) |
| `vitals.enable`, `vitals.sample` | `true`, `0.25` | collect web vitals, and the share of page loads that do (decided in the browser) |
| `vitals.script_path` | `/assets/v.js` | URL of the vitals module (same web-server caveat as `script_path`) |
| `vitals.min_samples` | `5` | pages and images with fewer samples in the period are left out of the vitals rankings |
| `server_hits.enable`, `server_hits.sample` | `true`, `1.0` | record a server-side hit per page request (no-JS clients, bots), and the share recorded on busy sites |
| `not_found` | `true` | record real 404s (checked at the end of the request, so redirects by other packages are not counted) |
| `collector.max_bytes`, `collector.max_items` | `8192`, `20` | largest beacon body accepted, and the most items in one beacon |
| `collector.rate_limit` | `120` | beacons per minute per client IP (APCu when enabled, else per-process memory); `0` turns it off |
| `collector.hosts` | `[]` | extra hosts whose pages may send beacons (the request's own host and `site_url` always may) |
| `collector.require_origin` | `true` | refuse a beacon with neither `Origin` nor `Referer` |
| `geoip.database` | `''` | without aCloudflare: path to a MaxMind GeoLite2/GeoIP2 Country database (needs `geoip2/geoip2`) |
| `channels.*` | see the config file | lists the traffic channel rules use: `click_ids`, `paid_mediums`, `email_mediums`, `social_mediums`, `organic_mediums`, `referral_mediums`, and the host lists `search`, `social`, `email` and `internal` (other hosts of your own site). Each list can be overridden alone |
| `reports.bounce_pageviews`, `reports.bounce_engaged_s` | `1`, `10` | a session is a bounce with at most this many pageviews and less engaged time than this (`0` seconds: pageviews alone decide) |
| `reports.tv` | `''` | the TV the content report groups by first |
| `retention.raw_days` | `60` | days raw hits, events and vitals are kept (rollups are kept indefinitely) |
| `retention.security_days` | `14` | days security signals, which hold raw IPs, are kept |
| `privacy.dnt`, `privacy.gpc` | `aggregate` | `aggregate` counts without a visitor hash, `drop` does not count, `ignore` treats the request like any other |
| `privacy.redact` | `token`, `key`, `password`, … | query parameters whose values are replaced before a query string is stored; matched by whole word, so `access_token` and `apiKey` are covered and `postcode` is not |
| `privacy.cookies` | `false` | opt-in cookie mode with identity stitching |
| `ip.cloudflare` | `true` | without aCloudflare, believe `CF-Connecting-IP` when the connection comes from a Cloudflare edge (bundled ranges) |
| `ip.trusted_proxies` | `[]` | IPs or CIDRs of your own reverse proxies whose `X-Forwarded-For` is believed |
| `security.mode` | `observe` | `observe` (record only, nothing is ever blocked), `suggest` (the Security tab proposes actions; only a manager's actions are enforced) or `auto` (challenge and block automatically within hourly limits; `respond` is an old alias) |
| `security.states`, `security.ttl` | `50`/`100`, `3600`/`86400` | score from which an actor is challenged / blocked, and how long each lasts (seconds) |
| `security.auto` | `50`, `20`, `10` | auto mode: most challenges, blocks and edge blocks per hour |
| `security.subnet` | `3`, `50` | a /24 or /64 is scored only when this many of its IPs reach this score each |
| `security.allowlist` | `[]` | IPs or CIDRs never challenged or blocked (the server's own, loopback, Cloudflare, trusted proxies, verified bots and recent manager IPs never are) |
| `security.responders.*` | all `true` | turn off `local` (compiled PHP list checked on pages, the collector and logins), `challenge` (logins of challenged IPs), `edge` (aCloudflare `blockIp` or the `aAnalytics.ThreatDetected` event), `notify` (dashboard line, digest) |
| `security.local` | `403`, `''` | HTTP status of a local block (`403` or `429`, with `Retry-After`) and the compiled file (default under the core storage) |
| `security.challenge` | `auto`, `16` | `auto` (aCloudflare Turnstile, else the core captcha, else proof of work), `turnstile`, `captcha`, `pow`; proof-of-work bits |
| `security.digest` | `''` | e-mail address for the daily security digest (`aa:digest`) |
| `security.sensors` | `true` | cheap checks on server hits after the response: probe 404s, attack patterns in path and query, header anomalies, spam referrers, request rate |
| `security.login_pipe` | `true` | add a pipe to the CMS login pipeline (`cms.auth.pipeline`, `*`) that sees failed logins; only a hash of the username is kept |
| `security.rate` | `120`, `60`, `20` | per IP and minute: requests, distinct paths, distinct sequential ids before a `rate` signal |
| `security.thresholds.*` | see the config file | detector windows and counts (404 burst, logins, voucher codes); each key can be set alone |
| `security.detectors.<name>` | `[]` | per detector `weight`, `half_life` (seconds) or `enable` |
| `security.probe_paths`, `security.referrer_spam` | `[]` | extra probe patterns (name => regex) and spam referrer hosts on top of `resources/security.php` |
| `queue.driver` | `auto` | `auto` (sTask when installed, else the CMS task queue), `system` or `stask` |

## The beacon

`e.js` (under 2 KB gzipped, no dependencies, no cookies or storage) sends a pageview and, when the tab is hidden or
closed, the visible time and the deepest scroll. It is added to every HTML page automatically. With `beacon.inject`
off, or on pages the CMS events do not reach, place it yourself:

- snippet: `[[aaBeacon]]` (or `[[aaBeacon? &id=`12`]]`)
- Blade: `@aaBeacon` (or `@aaBeacon($id)`)
- Latte with aLatteX: `{aaBeacon}` (or `{aaBeacon(12)}`)
- PHP: `echo \Elcreator\aAnalytics\Capture\Beacon::tag();`

The page keeps a single tag either way. Click ids such as `gclid` are sent as present or absent, never with their value.

On a quarter of page loads (`vitals.sample`), once the browser is idle, e.js loads `v.js` (about 1 KB gzipped). It
measures LCP, INP, CLS, FCP and TTFB and sends them when the page is hidden or left, with the LCP element (kind,
resource URL without its query string, transfer size, rendered and natural width) and the CSS selector of the slowest
interaction. Ratings come from the published thresholds on the server.

## Events, goals and funnels

Page scripts send events with `aa('event', name, {props}, value)`, for example
`aa('event', 'cta.click', {place: 'hero'})`. The tag comes with a one-line inline stub that queues calls made before
`e.js` has loaded: the injector puts it before `</head>` (`beacon.stub`; turn it off under a strict CSP). With
`beacon.inject` off, print `Elcreator\aAnalytics\Capture\Beacon::STUB` in the head yourself. Names are `[A-Za-z0-9_.:-]` (up to 64 characters),
props a flat map (up to 20 keys; keys that look sensitive keep the key and lose the value), the value a number.

`e.js` also reports, without any markup:

- `download`: clicks on links to the extensions in `events.downloads` (`pdf`, `zip`, `docx`, ...), also for files
  that nginx serves directly. Props: the link path (the host for other sites), never the query, and the extension.
  Repeated downloads of one file by one visitor within `events.download_window` (30 minutes) count once, and
  `events.download_signal` (5) downloads inside the window raise a `download_repeat` security signal.
- `outbound`: clicks on links to other hosts (host and path only).
- `mailto` and `tel`: the click only, never the address or number.
- `form`: submits of forms with a `data-aa-form` attribute (`<form data-aa-form="contact">`); only that value is sent.

`events.auto` off keeps only downloads; an empty `events.downloads` turns those off.

**Goals** come from the `goals` config key or the manager's **Goals** tab: a pageview by path pattern (`/thanks/*`),
document id or template id (counted once per session), or an event or server event by name with a props filter
(`form=contact`, `plan=*`), counted every time, with the event's value or a fixed one. **Funnels** (`funnels` config
key) are ordered steps, goal keys or inline rules, within one session or a number of seconds per visitor; the Goals tab
shows how many sessions reached each step, step-to-step conversion and drop-off. Funnels are computed from the raw data
(so at most `retention.raw_days` back) and cached for `funnel_cache` seconds. Goal counts are kept in the daily rollups.
Adding or deleting a goal on the Goals tab makes the next rollup pass recount every day whose raw data is still kept;
a goal changed in the config is counted from the next recomputed days on (yesterday and today).

## Privacy

Visitors are counted with a hash of the daily salt, the site key, the IP and the user agent, truncated to 64 bits. The
salt is random, and `aa:salt` deletes it the next day, so a hash cannot be turned back into an IP or linked to the same
visitor on another day. The CMS scheduler runs `aa:salt` every hour; it only acts when the day has changed. The site's
`schedule:run` cron line must be active. A session ends after 30 minutes of inactivity, and at midnight.

What is stored: the page path (query strings redacted), the referrer host and path, UTM tags, device class, browser,
OS, country, language, screen class, engaged time and scroll depth, against the daily visitor hash. Raw IPs appear
only in the security tables (`aa_signals`, and as keys of `aa_actors` and `aa_bot_checks`), which are pruned after
`retention.security_days` (14). Raw analytics rows go after `retention.raw_days` (60); the daily rollups that remain
hold no visitor-level data.

**Legitimate interest.** In the default mode nothing is stored on or read from the visitor's device and no visitor can
be followed from one day to the next, which is the setup under which many sites measure their audience on the basis of
legitimate interest (GDPR Art. 6(1)(f)) without a consent banner, and under which several EU regulators exempt
audience measurement from consent. The security layer processes IP addresses to keep the site secure (Recital 49). Mention
both in your privacy notice; Do Not Track and Global Privacy Control are honoured by default (`privacy.dnt`,
`privacy.gpc`). The opt-in cookie mode (`privacy.cookies`) does store an identifier and needs consent where the
ePrivacy rules apply. This is a description of the design, not legal advice: your own assessment decides.

The collector endpoint is registered outside the CMS session middleware and sets no cookie itself. It answers `204` before anything
is written: the hits of a request are written in one batch after the response has been sent. Request bodies are never
stored, and query strings are stored only after redaction.

## Rollups and retention

The scheduler runs these through the same `schedule:run` cron line:

| Command | When | What |
|---|---|---|
| `aa:rollup` | every 5 minutes | Recomputes the daily rollups for the days that changed. Running it twice changes nothing. |
| `aa:partitions` | daily, 03:15 | MySQL/MariaDB only: keeps daily partitions of the raw tables ready. Converts only empty tables; `--init` converts tables that already hold rows (this rewrites them). |
| `aa:prune` | daily, 03:30 | Rolls up, then removes raw rows past `retention.raw_days` (default 60) and security rows past `retention.security_days` (default 14). Drops partitions where they exist, otherwise deletes in batches. Rollups are kept. |
| `aa:report` | daily, 03:50 | Dispatches yesterday's `aAnalytics.PageStats` and `aAnalytics.NotFoundReport` events for other packages, once per day (`--day=Y-m-d`, `--force`). |
| `aa:verify-bots` | every 10 minutes | Checks crawlers that claim to be Googlebot, Bingbot, Applebot and the like by reverse DNS plus forward confirmation (`--limit=N` IPs per run); results are reused per IP for `bots.verify_days`. A failed check marks the hits as an impersonator and raises a `bot_impersonation` signal. |
| `aa:score` | every 5 minutes | Runs the detectors over new security signals and updates actor scores; every change is stored with its evidence (`--limit=N` signals per pass). Running it twice changes nothing. |
| `aa:demo --run` | by hand | Writes demo data (30 days of hits, events, vitals, bots, attackers' signals, annotations, demo pages and goals), then scores and rolls it up. Refuses a database with data unless `--fresh` empties the aAnalytics tables first. For demos only. |
| `aa:erase --visitor=<id>` | by hand | Cookie mode only: deletes one visitor's raw rows and identity links, then recomputes the days they touched. |

Reports over date ranges read the rollups, so they trail the raw data by at most one rollup pass. The live view reads
the raw hits of the last 30 minutes.

## Security signals

Signals become scores with evidence; what happens next is `security.mode`:

| Mode | What it does |
|---|---|
| `observe` (default) | records and scores only; nothing is challenged or blocked, not even an actor a manager blocked by hand |
| `suggest` | the Security tab proposes challenges and blocks from the scores; only what a manager does there is enforced |
| `auto` | actors whose score reaches `security.states` are challenged (50) or blocked (100) automatically, at most `security.auto` per state and hour; every action expires (`security.ttl`) |

Enforcement goes through the responders: `local` (a compiled PHP list checked on front-end pages, the collector and
logins: `403`, or `429` with `Retry-After`; signed-in managers are never stopped on the front end), `challenge` (a
challenged IP must pass aCloudflare's Turnstile, the core captcha or proof of work to log in), `edge` (aCloudflare
blocks the IP at Cloudflare, see below) and `notify` (a dashboard line and the daily `aa:digest` mail). Verified
crawlers, the allowlist, the server's own and Cloudflare addresses, trusted proxies and IPs of recent manager sessions
are never acted on.

- **Sensors** (after the response, on server hits): a real 404 on a probe path (`wp-*`, `.env`, `.git/`, phpMyAdmin,
  backups, other CMS admin paths, `/vendor/`, `/core/`) or any other 404, SQLi/XSS/LFI/RCE patterns in the path and
  query (never the body), a browser user agent without the headers browsers send or WebDAV/debug methods, a listed
  spam referrer, and request rate, breadth and sequential ids per IP and minute.
- **Logins**: a pipe on the CMS login pipeline records failed and successful logins with a hash of the username,
  never the password. Detected: brute force on one IP, credential stuffing (many usernames from one IP), distributed
  attempts (one username from many IPs), and a success right after many failures (flagged for notice). A couple of
  typos before a successful login count for nothing.
- **Forms**: `Elcreator\aAnalytics\Security\FormGuard::fields('contact')` prints a honeypot and a signed time token;
  `FormGuard::check($_POST, 'contact')` answers `ok`/`reasons` (`honeypot`, `too_fast`, `links`) and records a failure
  as a signal, without any field value.
- **Siblings**: `afina.WebhookRejected`, `afina.PaymentAttemptRefused`, failed aFina payments and
  `aVoucher.CodeRejected` (repeated rejections are code guessing; the code is never stored); failed crawler
  verification is impersonation.

`aa:score` turns signals into actor scores: each finding is one evidence row, and a score is the sum of its evidence,
each halved after its detector's half-life. Actors not seen within `retention.security_days` are pruned.

## Bots

Human numbers never include bots. A bundled list of user agents (`resources/bots.php`, MIT licence; extend it with
`bots.extra` or replace it with `bots.list`) sorts declared bots into search engines, SEO tools, AI crawlers, social
previews, monitors, feed readers and HTTP libraries; unlisted user agents that still say "bot", "crawler" or "spider"
count as other bots. The beacon adds headless hints (only bits: `navigator.webdriver`, no languages, a zero-sized
screen): webdriver alone, or the other two together, mark the pageview as a headless bot. A bot's events and vitals are
not stored. Visitors with a browser user agent whose server hits never get a beacon within `bots.nojs_window` seconds
are counted as **no JavaScript** in the bot report. The **Bots** tab shows traffic by class and by bot (with the DNS
check result), AI crawlers (with a link to aCloudflare's module, where AI bots can be blocked, when it is installed), the
most scraped pages, and with aCloudflare the edge pageviews against measured human pageviews.

## In the manager

**Modules → Analytics** (permission `aanalytics`) shows visitors, pageviews, sessions, average engaged time and bounce
rate for a period (today, 7, 30 or 90 days, or any range up to a year) compared with the period before, a daily chart,
top pages, sources, channels (direct, organic, paid, social, email, referral, internal) by first and last touch, UTM
campaigns, entry and exit pages, scroll depth, devices, browsers and countries, and the last 30 minutes. The **Goals** tab lists goals with conversions, visitors, rate and value, and the configured funnels. The **Vitals**
tab shows the 75th percentile of each web vital, by document, template and device, a daily trend (with purge
annotations from aCloudflare), the worst pages with their LCP resource ("2.4 MB PNG shown at 300 px") and "Images
slowing pages" with a fix per installed package: resize with aCloudflare's `cfImage` or optimise in aIMage. Figures
pooled over a period read the raw samples, so they reach back `retention.raw_days`; the trend is kept indefinitely. The **Bots** tab is described above. The **Content**
tab groups pageviews by document, parent, template or TV value (for example all posters) and walks the document tree
with totals per section; a renamed alias keeps its history, because hits store the document id. Annotations ("newsletter sent") mark days
on the chart; adding and deleting them needs `aanalytics_manage`. The page is plain HTML and needs no JavaScript; on a
manager with evo-ui it uses evo-ui's theme. The manager home gets an Analytics widget with today's numbers, and the
document form an **Analytics** tab: views over 7, 30 and 90 days, engagement, scroll depth, sources, top events, web
vitals and 404s at the document's former addresses.

The **Security** tab, its JSON and the security line of the home widget need `aanalytics_security` as well; without
it they are not shown.

The **Doctor** tab (`aanalytics_manage`), and `php artisan aa:doctor` in a shell, check the installation: tables and
partitions, the CMS scheduler heartbeat, the last rollup pass, today's salt, the queue, whether the collector and the
script answer without a cookie and uncached (it asks the site over HTTP; `--no-http` skips that), whether your own
request is seen with its real IP rather than a Cloudflare or proxy address (page only), `EVO_SITE_URL` in the CLI, and
whether the core's `track_visitors` or `OnLogPageHit` plugins are still on (aAnalytics uses neither). `aa:doctor` exits
with 1 when a check fails.

## Exports

Every report tab has an **Export** line: pages, sources, channels, campaigns, devices, countries, events, goals,
vitals, bots and the daily series as CSV or JSON lines for the chosen period. Managers (`aanalytics_manage`) also get
the raw rows of the period's days (`hits`, `events`, `vitals`, streamed, at most `export.max_rows`), and with
`aanalytics_security` the actors. In
a shell: `php artisan aa:export pages --period=30d --format=jsonl --out=pages.jsonl`, or
`php artisan aa:export hits --raw --from=2026-12-01 --to=2026-12-07`. Security signals are never exported raw (they
hold IP addresses). CSV cells that a spreadsheet would run as a formula start with `'`.

## AI agents and the REST API

With eMCP installed, agents get `analytics.overview`, `analytics.pages`, `analytics.sources`, `analytics.events`,
`analytics.goals`, `analytics.vitals`, `analytics.bots` (permission `aanalytics`), `security.threats`,
`security.actor` (`aanalytics_security`, raw IPs) and `security.action` (`aanalytics_manage`, an eMCP write tool; a
block in `auto` mode also needs eMCP's destructive permission). The agent skill is `skills/aanalytics/SKILL.md`.
`mcp.enable` turns the tools off, `mcp.server` picks the eMCP server (default `content`).

With sApi installed, its route discovery finds these endpoints (under sApi's base path, JWT required):

| Endpoint | Scope (`api.scopes.*`) | |
|---|---|---|
| `GET analytics/v1/stats` | `analytics:read` | the overview; `period` or `from`/`to`, `site` |
| `GET analytics/v1/vitals` | `analytics:read` | `metric`, `device`, `group` as on the Vitals tab |
| `GET security/v1/actors` | `security:read` | top actors (`filter`, `limit`), or one with `target` |
| `POST analytics/v1/ingest` | `analytics:ingest` | a beacon body forwarded by a headless front-end's server |

Answers are `{"data": ...}`, errors RFC 9457 problem details. For ingest, the front-end's server forwards the
browser's beacon body unchanged and names the visitor with `X-AA-Client-IP`, `X-AA-Client-UA`, `X-AA-Client-Lang`
and `X-AA-Host`; without a client IP the hit is counted without a visitor hash.

## Working with aCloudflare

Both packages work alone; installed together they share one contract, versioned (`contractVersion()`, currently 1)
and called only through container bindings and string-named events:

- aAnalytics binds `aanalytics.signals`. aCloudflare records its own security signals there and reads human
  pageviews, page stats, 404s, web vitals (p75 of the last 28 days) and actor scores for its own module.
- aCloudflare binds `acloudflare.edge`. aAnalytics takes the visitor's real IP (`request()->ip()` after aCloudflare's
  normalisation) and country from it, compares edge pageviews with measured human ones on the Bots tab, and links to
  aCloudflare's module for AI-bot blocking and `cfImage` resizing.
- Security: when `security.responders.edge` is on and the mode enforces, a block or challenge goes to Cloudflare with
  `blockIp($ip, $state, $note, $ttl)` (auto mode at most `security.auto.edge` an hour); without a usable binding the
  `aAnalytics.ThreatDetected` event is fired instead, never both. Expiry, unblock and allow fire
  `aAnalytics.ThreatCleared` (and `unblockIp` for blocks pushed through the binding).
- From aCloudflare: `aCloudflare.CollectBypass` asks for the collector and script paths (kept out of the edge cache
  and WAF), `aCloudflare.Purged` becomes a chart annotation, `aCloudflare.IpActioned` marks the actor as handled at the
  edge. Daily, `aa:report` dispatches `aAnalytics.PageStats` and `aAnalytics.NotFoundReport`.
- Logins: when aCloudflare's Turnstile pipe is on the login pipeline, a challenged IP is challenged with Turnstile.

## For other packages

aAnalytics requires no sibling package and references none of their classes. Other packages, aCloudflare first, use
it through a container binding and string-named events with array payloads:

- `app('aanalytics.signals')` (check `app()->bound()` and `contractVersion()`, currently 1): `record($kind, $context)`
  buffers a security signal; `humanPageviews()`, `pageStats()`, `notFoundReport()`, `vitalsSummary()` and
  `actorScore()` read the numbers.
- `event('aAnalytics.Track', [['name' => 'order.paid', 'props' => ['plan' => 'pro'], 'value' => 49.5]])` records a
  server-side event (pass the payload wrapped in an array: Laravel spreads the outer array into arguments).
- sCommerce (string events): `sCommerce.OrderCreated` becomes the event `scommerce.order` and
  `sCommerce.OrderPaymentStatusChanged` the event `scommerce.payment` (with the order total as value, the order id,
  currency and status as props) for server goals.
- aSocial: `OnSocialAuthLogin`, `OnSocialAuthLink` and `OnSocialAuthEmailVerified` become `asocial.login`,
  `asocial.link` and `asocial.email_verified` with the provider.
- aFina: `afina.WebhookRejected` and `afina.PaymentAttemptRefused` become security signals;
  `Integrations\AFina::consume()` maps outbox messages (`PaymentCaptured` adds value, `PaymentRefunded` lowers it,
  `PaymentFailed` is a signal).
- From aCloudflare: `aCloudflare.CollectBypass` gets the collector and script paths, `aCloudflare.Purged` becomes a
  chart annotation, `aCloudflare.IpActioned` marks the actor as handled at the edge.
- Without aCloudflare everything works: the country comes from GeoIP (when configured), server hits count as usual,
  and annotations are manual.

## Development

The tests borrow an Evolution core's autoloader, so the package has no vendor directory of its own:

```
EVO_CORE_PATH_TEST=<core with dev deps> php <core>/vendor/pestphp/pest/bin/pest --no-coverage
```

`ci/` builds a real Evolution CMS with the package installed, the same way in GitHub Actions and in Docker (on Windows
call `docker.exe`); see [ci/README.md](ci/README.md):

```
docker compose -f ci/compose.yaml run --rm test     # the unit suite inside a CMS build
docker compose -f ci/compose.yaml run --rm build    # install, smoke test, zip into ./dist
ci/demo.sh                                          # seeded demo on http://localhost:8082 (admin / Passw0rd123)
```

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).

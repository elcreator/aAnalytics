# The manager and exports

## In the manager

**Modules → Analytics** (permission `aanalytics`) shows visitors, pageviews, sessions, average engaged time and bounce
rate for a period (today, 7, 30 or 90 days, or any range up to a year) compared with the period before, a daily chart,
top pages, sources, channels (direct, organic, paid, social, email, referral, internal) by first and last touch, UTM
campaigns, entry and exit pages, scroll depth, devices, browsers and countries, and the last 30 minutes. The **Goals** tab lists goals with conversions, visitors, rate and value, and the configured funnels. The **Vitals**
tab shows the 75th percentile of each web vital, by document, template and device, a daily trend (with purge
annotations from aCloudflare), the worst pages with their LCP resource ("2.4 MB PNG shown at 300 px") and "Images
slowing pages" with a fix per installed package: resize with aCloudflare's `cfImage` or optimise in aIMage. Figures
pooled over a period read the raw samples, so they reach back `retention.raw_days`; the trend is kept indefinitely. The **Bots** tab is described in [Security and bots](security.md#bots). The **Content**
tab groups pageviews by document, parent, template or TV value (for example all posters) and walks the document tree
with totals per section; a renamed alias keeps its history, because hits store the document id. Annotations ("newsletter sent") mark days
on the chart; adding and deleting them needs `aanalytics_manage`. The page is plain HTML and needs no JavaScript. It
follows the manager's theme: evo-ui's where evo-ui is installed, else it is dark in the manager's darkest mode. The manager home gets an Analytics widget with today's numbers, and the
document form an **Analytics** tab: views over 7, 30 and 90 days, engagement, scroll depth, sources, top events, web
vitals and 404s at the document's former addresses.

The **Security** tab, its JSON and the security line of the home widget need `aanalytics_security` as well; without
it they are not shown. Security actions (allow, challenge, block, unblock) need both `aanalytics_manage` and
`aanalytics_security`.

The **Doctor** tab (`aanalytics_manage`), and `php artisan aa:doctor` in a shell, check the installation: tables and
partitions, the CMS scheduler heartbeat, the last rollup pass, today's salt, the queue, whether the collector and the
script answer without a cookie and uncached (it asks the site over HTTP; `--no-http` skips that), whether your own
request is seen with its real IP rather than a Cloudflare or proxy address (page only), `EVO_SITE_URL` in the CLI, and
whether the core's `track_visitors` or `OnLogPageHit` plugins are still on (aAnalytics uses neither). `aa:doctor` exits
with 1 when a check fails.

Two checks warn when counting is not shared between the PHP workers: the [beacon rate limit](configuration.md) without
APCu, and the request rate counter of the security sensors without APCu or a Redis or Memcached cache. APCu belongs to
the web server's PHP, so only the Doctor tab judges it (the page's PHP, normally the pool that serves the collector);
`aa:doctor` says it cannot be told from the console. To switch APCu on, install the extension (`php-apcu` or
`pecl install apcu`), set `apc.enabled=1` and restart PHP-FPM or the web server; `apc.enable_cli` does not matter.

A server behind Cloudflare may reach itself directly and be shown the origin's own certificate, which PHP refuses. The
doctor then repeats the request without verifying the certificate and says so. On MySQL/MariaDB the partitions check has
a **Partition the tables** button, see [Rollups and retention](rollups-and-retention.md).

## Exports

Every report tab has an **Export** line: pages, sources, channels, campaigns, devices, countries, events, goals,
vitals, bots and the daily series as CSV or JSON lines for the chosen period. Managers (`aanalytics_manage`) also get
the raw rows of the period's days (`hits`, `events`, `vitals`, streamed, at most `export.max_rows`), and with `aanalytics_security` the actors. In
a shell: `php artisan aa:export pages --period=30d --format=jsonl --out=pages.jsonl`, or
`php artisan aa:export hits --raw --from=2026-12-01 --to=2026-12-07`. Security signals are never exported raw (they
hold IP addresses). CSV cells that a spreadsheet would run as a formula start with `'`.

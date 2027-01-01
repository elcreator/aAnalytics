# Configuration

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
| `collector.rate_limit` | `120` | beacons per minute per client IP (APCu when enabled, else per-process memory, which under PHP-FPM hardly limits anything: the [Doctor tab](manager.md) warns); `0` turns it off |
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

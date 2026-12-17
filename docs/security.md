# Security and bots

## Security signals

Signals become scores with evidence; what happens next is `security.mode`:

| Mode | What it does |
|---|---|
| `observe` (default) | records and scores only; nothing is challenged or blocked, not even an actor a manager blocked by hand |
| `suggest` | the Security tab proposes challenges and blocks from the scores; only what a manager does there is enforced |
| `auto` | actors whose score reaches `security.states` are challenged (50) or blocked (100) automatically, at most `security.auto` per state and hour; every action expires (`security.ttl`) |

The mode is set in `core/custom/config/cms/settings/aAnalytics.php` (`'security' => ['mode' => 'suggest']`; clear the site
cache afterwards). The Security tab explains the modes under **Modes and how to switch**.

Enforcement goes through the responders: `local` (a compiled PHP list checked on front-end pages, the collector and
logins: `403`, or `429` with `Retry-After`; signed-in managers are never stopped on the front end), `challenge` (a
challenged IP must pass aCloudflare's Turnstile, the core captcha or proof of work to log in), `edge` (aCloudflare
blocks the IP at Cloudflare, see [Integrations](integrations.md)) and `notify` (a dashboard line and the daily `aa:digest` mail). Verified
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

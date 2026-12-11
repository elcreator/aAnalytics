# aAnalytics

aAnalytics helps Evolution CMS site owners measure their audience and spot bots and attacks without cookies or third-party services by counting first-party hits in the site's own database and scoring the same data into explainable security signals.

[![aAnalytics overview tab](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/01-overview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/01-overview.mp4)

Hits are buffered and written after the response is sent, so nothing in the response path writes to the database.
A small beacon counts human pageviews even behind page and edge caches, and server-side capture covers 404s and
logins. The default is cookieless and observe-only, and Do Not Track and Global Privacy Control are honoured.

> **Status: early.** Collection, rollups, the manager pages and the doctor work, and the package is installed,
> smoke-tested and demoed inside a real CMS build (`ci/`); none of it has run on a production site yet.

## Features

Analytics

- Cookieless counting with a daily-rotating visitor hash, no fingerprinting, no raw IPs in analytics tables: [Privacy](docs/privacy.md)
- Overview, content, goals and funnels, web vitals, and annotations in the manager: [The manager](docs/manager.md)
- Automatic events (downloads, outbound links, `mailto`, `tel`, forms) and custom events: [Beacon, events and goals](docs/beacon-and-events.md)
  [![Goals and funnels](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/04-goals-and-funnels.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/04-goals-and-funnels.mp4)
- Daily rollups with retention and pruning: [Rollups and retention](docs/rollups-and-retention.md)
- CSV and JSON exports: [The manager and exports](docs/manager.md)

Security and bots

- Signals and scores that always carry their evidence; observe-only by default, every automatic action expires: [Security and bots](docs/security.md)
- Bot checks by reverse DNS, with a Bots tab: [Security and bots](docs/security.md)
  [![Security sensors](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/10-security-sensors.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/10-security-sensors.mp4)
- `aa:doctor` checks the installation: [The manager](docs/manager.md)

Integrations

- MCP tools for AI agents and JWT-protected REST endpoints: [AI agents and the REST API](docs/ai-and-rest.md)
- [aCloudflare](https://github.com/elcreator/aCloudflare) shares country, real IP, edge blocking and annotations; the web-vitals report links to [aIMage](https://github.com/elcreator/aIMage) for image fixes; [aFina](https://github.com/elcreator/aFina) signals and payments feed security signals and goals: [Integrations](docs/integrations.md)

## Requirements

- PHP 8.3+
- Evolution CMS 3.5.2+

Optional:
- `geoip2/geoip2` for the visitor's country from a local MaxMind database
- `seiger/stask` to run background jobs as an sTask worker. Without it the CMS task queue is used.
- `evolution-cms/emcp` to give AI agents the reports and the security layer as MCP tools
- `seiger/sapi` for JWT-protected REST endpoints (stats, vitals, actors, headless ingest)

## Install

```
php artisan package:installrequire elcreator/aanalytics "*"
php artisan migrate
```

Then make sure of two things the package cannot do for itself:

- the CMS scheduler runs: the site's `* * * * * php core/artisan schedule:run` cron line drives the salt rotation,
  rollups, scoring and pruning;
- the web server passes `/_e` (the collector) and the script paths to `index.php`. nginx with the core's `ng.inx`
  does; with the stock Apache `.htaccess` see [`script_path`](docs/configuration.md). `php artisan aa:doctor` checks both.

The migration adds three manager permissions and gives them to the Administrator role:

| Permission | Allows |
|---|---|
| `aanalytics` | viewing analytics |
| `aanalytics_security` | viewing security signals and actors, which include IP addresses |
| `aanalytics_manage` | changing settings; with `aanalytics_security` also security responses (allow, challenge, block, unblock) |

Settings are in [Configuration](docs/configuration.md).

## Quick start

1. Install and migrate as above, and keep the scheduler cron line running.
2. Run `php artisan aa:doctor` and fix anything it reports.
3. Open **Modules → Analytics** in the manager; browse the site and watch **Last 30 minutes**.
4. Optional: `php artisan aa:demo --run` writes 30 days of demo data (see [Rollups and retention](docs/rollups-and-retention.md)).

## Documentation

- [Configuration](docs/configuration.md)
- [Beacon, events and goals](docs/beacon-and-events.md)
- [Privacy](docs/privacy.md)
- [Rollups and retention](docs/rollups-and-retention.md)
- [Security and bots](docs/security.md)
- [The manager and exports](docs/manager.md)
- [AI agents and the REST API](docs/ai-and-rest.md)
- [Integrations](docs/integrations.md)
- [Development](docs/development.md)
- [Videos and screenshots](docs/videos.md)

## Videos

All 16 clips are in [Videos and screenshots](docs/videos.md) and in the
[videoassets gallery](https://github.com/elcreator/videoassets/tree/main/aAnalytics).

[![A visit shows up without a cookie](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/02-cookieless-live-count.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/02-cookieless-live-count.mp4)

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).

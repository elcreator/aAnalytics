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
                             salts, sessions_live, identities, rollup_state), 000003 aa_*_daily rollups, 000004 permissions
lang/en/global.php           the only locale; edited by hand
src/aAnalyticsServiceProvider register(): config + task type `aanalytics.job`. boot(): migrations, lang, module
src/Http/routes.php          manager module routes (placeholder until the manager module card)
src/Queue/                   Dispatcher, Queue, Job, Jobs (name => class), SystemQueue + SystemTaskHandler, STaskQueue + STaskWorker
src/Support/                 Config, Lang, Permissions
tests/                       Pest, in-memory SQLite built by the package's real migrations
```

Planned directories (`Collect`, `Classify`, `Rollup`, `Security`, `Goals`, `Integrations`, `Mcp`, `Console`,
`Gateway`) are created by the card that first puts code in them. Do not add empty namespaces.

## Facts and traps

- **Nothing in the response path writes to the DB.** The collector buffers and writes after the response. The
  `Dispatcher` is for background jobs (rollups, pruning, scoring) and is never called while a page is served.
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
- **Rollups** have unique `(day, site_key, dim_hash)`, where `dim_hash` is BINARY(8) over the dimension tuple. The
  dimension columns are NOT NULL with defaults. Upsert on that key.
- **Binary columns.** `binary(name, 8, true)` gives BINARY(8) on MySQL and BLOB on SQLite. IPs are
  `inet_pton()`-packed VARBINARY(16). Raw IPs appear only in `aa_signals`, and a test enforces this.
- **Index names** are explicit (`{prefix}{table}_{suffix}`) and at most 48 characters without the prefix, enforced by
  a test.
- **Translations outside a request** go through `Support\Lang::get()`, which falls back to `lang/en`. Never call
  `__()` in a worker or a test.
- **Backslashes.** Never write `Elcreator\aAnalytics` through a double-quoted shell or Python string, because `\a`
  becomes BEL. Use the editor tools. `PackageTest` scans for control characters.
- **Never log secrets.** Login hooks carry plaintext passwords, so their payloads are never stored. Query strings
  pass the redaction list (`Config::redactList()`), and request bodies are never stored.
- **Soft integrations only**: string class names, `class_exists`, `Schema::hasTable` and `app()->bound()` inside
  try/catch. No sibling package goes in `require`.

## Tests

```
EVO_CORE_PATH_TEST=<core with dev deps> php <core>/vendor/pestphp/pest/bin/pest --no-coverage
```

`tests/bootstrap.php` stubs `evo()` (`AanalyticsTestCore`) and provides `AanalyticsTestContainer`, which records
`registerRoutingModule()` calls and answers `runningInConsole()`. Helpers live in `tests/helpers.php`:
`aanalyticsBoot()` (fresh SQLite plus migrations), `aanalyticsMigrate('up'|'down')`, `aanalyticsCreateAclTables()`
and `aanalyticsCreateSystemTasksTable()`.

## Conventions

English everywhere in code. Docblocks say *why*. No commented-out code. Use `evo()`, not `$modx`. User-visible strings
go through `aAnalytics::global.*`. Only `lang/en/global.php` is edited.

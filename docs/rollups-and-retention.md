# Rollups and retention

## Rollups and retention

The scheduler runs these through the same `schedule:run` cron line:

| Command | When | What |
|---|---|---|
| `aa:rollup` | every 5 minutes | Recomputes the daily rollups for the days that changed. Running it twice changes nothing. |
| `aa:partitions` | daily, 03:15 | MySQL/MariaDB only: keeps daily partitions of the raw tables ready. Converts only empty tables; `--init` converts tables that already hold rows one after another: rows are copied in batches into a partitioned copy while the site keeps recording, then the tables are swapped. It needs disk space for a copy of the largest table. The Doctor tab's **Partition the tables** button queues the same as a background task (shown while the task worker runs). |
| `aa:prune` | daily, 03:30 | Rolls up, then removes raw rows past `retention.raw_days` (default 60) and security rows past `retention.security_days` (default 14). Drops partitions where they exist, otherwise deletes in batches. Rollups are kept. |
| `aa:report` | daily, 03:50 | Dispatches yesterday's `aAnalytics.PageStats` and `aAnalytics.NotFoundReport` events for other packages, once per day (`--day=Y-m-d`, `--force`). |
| `aa:verify-bots` | every 10 minutes | Checks crawlers that claim to be Googlebot, Bingbot, Applebot and the like by reverse DNS plus forward confirmation (`--limit=N` IPs per run); results are reused per IP for `bots.verify_days`. A failed check marks the hits as an impersonator and raises a `bot_impersonation` signal. |
| `aa:score` | every 5 minutes | Runs the detectors over new security signals and updates actor scores; every change is stored with its evidence (`--limit=N` signals per pass). Running it twice changes nothing. |
| `aa:demo --run` | by hand | Writes demo data (30 days of hits, events, vitals, bots, attackers' signals, annotations, demo pages and goals), then scores and rolls it up. Refuses a database with data unless `--fresh` empties the aAnalytics tables first. For demos only. |
| `aa:erase --visitor=<id>` | by hand | Cookie mode only: deletes one visitor's raw rows and identity links, then recomputes the days they touched. |

Reports over date ranges read the rollups, so they trail the raw data by at most one rollup pass. The live view reads
the raw hits of the last 30 minutes.

# Videos

Short clips of the aAnalytics module in Evolution CMS 3.6.0, recorded on the plugin's demo stand (`ci/demo.sh`,
30 days of seeded demo data, light manager theme). Data a clip needs is prepared off camera and the captions say so.
Click a clip to open the MP4. [COVERAGE.md](https://github.com/elcreator/videoassets/blob/main/aAnalytics/COVERAGE.md) maps every feature to a clip or to the reason it is not recorded.

### 1. Overview

[![Overview tab](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/01-overview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/01-overview.mp4)

Visitors, pageviews, sessions, engaged time and bounce rate; the chart with annotation markers; the 7 day view
compared with the previous 7 days; top pages, sources, devices, browsers, countries and channels.

### 2. Cookieless live count

[![A visit shows up without a cookie](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/02-cookieless-live-count.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/02-cookieless-live-count.mp4)

A visitor in a fresh browser profile reads three pages; the browser holds no cookie and no localStorage entry, and the
visit is in "Last 30 minutes" in the manager.

### 3. Content tab

[![Content tab](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/03-content-tab.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/03-content-tab.mp4)

Pageviews by document, template, parent or template variable, the document tree with totals, and a renamed
document that keeps its history.

### 4. Goals and funnels

[![Goals and funnels](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/04-goals-and-funnels.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/04-goals-and-funnels.mp4)

Goals with conversions, rate and value, a funnel (defined in site config) with drop-off, and a new goal counted back
over the 30 days by the next rollup pass.

### 5. Automatic events

[![Auto events](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/05-auto-events.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/05-auto-events.mp4)

A download, an outbound link, a mailto link and a `data-aa-form` form are recorded without any tracking code on the
links; the Goals tab counts each once more.

### 6. Annotations

[![Annotations](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/06-annotations.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/06-annotations.mp4)

Annotation markers on the chart, the annotation list and adding a note for today.

### 7. Web vitals

[![Web vitals](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/07-web-vitals.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/07-web-vitals.mp4)

Core Web Vitals p75 with ratings, device and metric filters, the worst pages with their LCP element, and the images that keep pages slow.

### 8. Bots

[![Bots](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/08-bots.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/08-bots.mp4)

Bot hits by class next to human pageviews, AI crawlers, per-bot DNS verification (seeded) and the most scraped pages.

### 9. Security: scores with evidence

[![Security: scores with evidence](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/09-security-evidence.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/09-security-evidence.mp4)

Actors with score and recommended action, and one actor's evidence timeline: each detector, the points it added and why.

### 10. Security: probes and failed logins

[![Security: probes and failed logins](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/10-security-sensors.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/10-security-sensors.mp4)

Probe requests, an injection attempt and failed manager logins (sent off camera from a documentation address) become signals and a score.

### 11. Observe mode never blocks

[![Observe mode never blocks](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/11-observe-never-blocks.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/11-observe-never-blocks.mp4)

A manual block in observe mode is recorded, yet the blocked address still gets the page (HTTP 200).

### 12. Permission gate

[![Permission gate](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/12-permission-gate.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/12-permission-gate.mp4)

A role with only the view permission sees no Doctor tab and no add forms; a role without it is refused.

### 13. Doctor tab

[![Doctor](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/13-doctor.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/13-doctor.mp4)

The Installation check: tables, scheduler heartbeat, last rollup pass, daily salt, queue, the collector and beacon script answering without a cookie and uncached, your client IP and the core visitor log. The same checks run as `php artisan aa:doctor`. The notes shown are advice, not failures (SQLite has no partitions; the IP is a private Docker address).

### 14. Exports: CSV and JSON lines

[![Exports](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/14-exports.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/14-exports.mp4)

The Export line of a report tab, the pages report downloaded as CSV and as JSON lines (the downloaded files are shown in a plain page), and the raw-row exports offered to managers.

### 15. Document tab and manager home widget

[![Document tab and widget](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/15-document-tab-and-widget.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/15-document-tab-and-widget.mp4)

The Analytics widget on the manager home (today's numbers, busiest pages, security summary) and the extra "Analytics" tab of the document form: views over 7, 30 and 90 days, engagement, scroll depth, sources, top events, web vitals and 404s at former addresses. On this stand the document form is opened by its direct URL.

### 16. Do Not Track and Global Privacy Control

[![DNT / GPC](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/16-dnt-gpc.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/16-dnt-gpc.mp4)

A visitor sending `DNT: 1` and `Sec-GPC: 1` reads three pages. The manager counts the three pageviews in "Last 30 minutes" with 0 visitors: no visitor hash and no session (`privacy.dnt` and `privacy.gpc` default to `aggregate`).

## Screenshots

| | |
|---|---|
| ![Manager home widget](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/01-home-widget.png) | ![Document Analytics tab](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/02-document-tab.png) |
| ![Overview](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/03-overview.png) | ![Goals](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/04-goals.png) |
| ![Vitals](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/05-vitals.png) | ![Bots](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/06-bots.png) |
| ![Security](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/07-security.png) | ![Doctor](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/08-doctor.png) |
| ![Export line](https://raw.githubusercontent.com/elcreator/videoassets/main/aAnalytics/screenshots/09-export-line.png) |  |

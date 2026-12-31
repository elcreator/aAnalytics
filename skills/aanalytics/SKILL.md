---
name: aanalytics
description: Reads first-party traffic, goals, web vitals, bots and security actors of an Evolution CMS site via aAnalytics eMCP tools, and blocks or allows IPs. Use for "how is the site doing", traffic sources, slow pages, bots or attack questions. Do NOT use for Google Analytics or Cloudflare dashboards.
version: "1.0.0"
license: MIT
compatibility: Evolution CMS 3.5.2+ with evolution-cms/emcp and elcreator/aanalytics installed; an MCP client connected to the site's eMCP server
metadata:
  author: Artur Kyryliuk <mail@artur.work>
  tags:
    - evolution-cms
    - mcp
    - analytics
    - security
  package: elcreator/aanalytics
---

# aAnalytics via eMCP

## Purpose

Answer questions about an Evolution CMS site from its own, cookieless analytics:
visitors, pages, traffic sources, events, goals and funnels, Core Web Vitals, bots,
and the application-level security layer (actors with scores and the evidence
behind them). Every call acts as the manager who owns the eMCP token.

## When to Use

Use when the user asks how the site is doing, where visitors come from, which pages
or campaigns work, why pages are slow, which bots or AI crawlers read the site, who
is probing or attacking it, or asks to block, challenge or allow an IP.

Do NOT use for Google Analytics, Cloudflare or other external dashboards, for sites
without aAnalytics, for changing aAnalytics settings (done in the config file or on
the Analytics page) or for document edits (use the `evolution-cms-mcp` skill).

## Prerequisites

- The site is connected as described in the `evolution-cms-mcp` skill and
  `tools/list` contains `analytics.*` and `security.*` tools; otherwise install
  `php artisan package:installrequire elcreator/aanalytics "*"`.
- The role has `aanalytics` for `analytics.*`, `aanalytics_security` for
  `security.threats` / `security.actor` (raw IPs) and `aanalytics_manage` plus `aanalytics_security` for
  `security.action`. A tool the manager may not use is not listed.
- Read tools need `mcp:read`, `mcp:call`. `security.action` needs write tools
  enabled in **Tools → MCP settings** plus `mcp:write`; a block while the security
  mode is `auto` also needs destructive tools and `mcp:destructive`.
- The scheduler runs `aa:rollup` every 5 minutes; report numbers are that fresh.
- When only `evo.tools.*` are listed, the connection is compact (`/mcp/compact`): the tools
  named here are operations. `evo.tools.search` with `{"package": "aanalytics", "detail": "names"}` lists
  them, with `{"names": ["<operation>"]}` it gives the schema; call each through the `gateway` it
  names, with the arguments shown here.

## Instructions

1. **Pick the range.** Every report takes `period` (`today`, `7d`, `30d`, `90d`) or
   `from`/`to` as `Y-m-d` in site time; say which range the numbers cover.
2. **Start broad.** `analytics.overview` gives KPIs with the change against the
   previous period; go to `analytics.pages`, `analytics.sources`,
   `analytics.events` or `analytics.goals` for detail.
3. **Humans and bots are separate.** Pageviews, events, goals and vitals count
   humans only. Ask `analytics.bots` for crawlers (`bot_check` `ok` = verified by
   reverse DNS, `fail` = impersonator).
4. **Vitals are p75.** Never average p75 values across pages or days.
   `clamped: true` means the range was cut to the raw retention.
5. **Security: explain before acting.** `security.threats` lists actors;
   `security.actor` shows the timeline that explains the score. Tell the user what
   the evidence is before suggesting an action.
6. **Act only when asked.** Call `security.action` with a short `reason` only after
   the user agreed. Read `enforced` in the answer: in `observe` mode the action is
   recorded but nothing is blocked; say so.
7. **Raw IPs stay private.** Security answers contain IP addresses: do not post
   them in public channels or documents.

## Tools

| Tool | Kind | Key arguments |
|---|---|---|
| `analytics.overview` | read | `period` / `from`, `to`, `site` |
| `analytics.pages` | read | range, `limit` |
| `analytics.sources` | read | range, `by` (channel, ref_host, utm_source, utm_medium, utm_campaign), `limit` |
| `analytics.events` | read | range, `limit` |
| `analytics.goals` | read | range |
| `analytics.vitals` | read | range, `metric` (LCP, INP, CLS, FCP, TTFB), `device`, `group` |
| `analytics.bots` | read | range |
| `security.threats` | read | `filter` (all, suggested, observe, challenge, block, allow), `limit` |
| `security.actor` | read | `target`* (IP, CIDR or actor key) |
| `security.action` | write | `target`*, `action`* (allow, challenge, block, unblock), `reason`*, `ttl` (seconds) |

`*` required. `limit` is 1-100 (default 20). Ranges are at most 366 days.

## Examples

### Weekly summary

```json
{"name": "analytics.overview", "arguments": {"period": "7d"}}
{"name": "analytics.sources", "arguments": {"period": "7d", "by": "channel"}}
```

### Slow pages on mobile

```json
{"name": "analytics.vitals", "arguments": {"period": "30d", "metric": "LCP", "device": "mobile"}}
```

Report `worst` pages with their LCP element and the `images` list.

### Someone is probing the site

1. `security.threats` `{"filter": "suggested"}`.
2. `security.actor` `{"target": "203.0.113.9"}`; summarise the evidence.
3. After the user agrees:
   `security.action` `{"target": "203.0.113.9", "action": "block", "reason": "wp-login probes", "ttl": 86400}`.

## Limitations

- No settings changes: the security mode, goals in config and thresholds are edited
  by an administrator. Stored goals are managed on the Analytics page.
- Verified bots, allowlisted, loopback and recently signed-in manager IPs can never
  be challenged or blocked.
- Funnels and pooled vitals reach back only as far as raw data is kept
  (`retention.raw_days`); daily totals are kept longer.
- Exports (CSV/JSONL) are on the Analytics page and `php artisan aa:export`, not MCP.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| No `analytics.*` tools listed | Package or permission missing, or `mcp.enable` off | Install aAnalytics, grant `aanalytics` |
| `security.*` missing | Role lacks `aanalytics_security` / `aanalytics_manage` | Grant the permission |
| `-32602` `forbidden` | Permission removed after listing | Grant it or use another account |
| `-32602` naming `from`, `to`, `period`, `site`, `limit`, `by` or `filter` | Bad argument | Use `Y-m-d`, a listed value (the message lists them) or a site with data |
| `-32602` `destructive_denied` | Block in `auto` mode without destructive permission | Enable destructive tools and `mcp:destructive`, or use `challenge` |
| `-32602` `invalid` from `security.action` | No reason, bad target, or the IP is allowed by rule | Give a reason and a valid IP/CIDR; allowed IPs cannot be blocked |
| All numbers 0 | Fresh install or no rollup yet | Wait for `aa:rollup` (scheduler) or run it |

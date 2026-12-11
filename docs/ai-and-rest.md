# AI agents and the REST API

## AI agents and the REST API

With eMCP installed, agents get `analytics.overview`, `analytics.pages`, `analytics.sources`, `analytics.events`,
`analytics.goals`, `analytics.vitals`, `analytics.bots` (permission `aanalytics`), `security.threats`,
`security.actor` (`aanalytics_security`, raw IPs) and `security.action` (`aanalytics_manage` and `aanalytics_security`, an eMCP write tool; a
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

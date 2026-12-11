# Beacon, events and goals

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

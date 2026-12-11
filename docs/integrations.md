# Integrations

## Working with aCloudflare

Both packages work alone; installed together they share one contract, versioned (`contractVersion()`, currently 1)
and called only through container bindings and string-named events:

- aAnalytics binds `aanalytics.signals`. aCloudflare records its own security signals there and reads human
  pageviews, page stats, 404s, web vitals (p75 of the last 28 days) and actor scores for its own module.
- aCloudflare binds `acloudflare.edge`. aAnalytics takes the visitor's real IP (`request()->ip()` after aCloudflare's
  normalisation) and country from it, compares edge pageviews with measured human ones on the Bots tab, and links to
  aCloudflare's module for AI-bot blocking and `cfImage` resizing.
- Security: when `security.responders.edge` is on and the mode enforces, a block or challenge goes to Cloudflare with
  `blockIp($ip, $state, $note, $ttl)` (auto mode at most `security.auto.edge` an hour); without a usable binding the
  `aAnalytics.ThreatDetected` event is fired instead, never both. Expiry, unblock and allow fire
  `aAnalytics.ThreatCleared` (and `unblockIp` for blocks pushed through the binding).
- From aCloudflare: `aCloudflare.CollectBypass` asks for the collector and script paths (kept out of the edge cache
  and WAF), `aCloudflare.Purged` becomes a chart annotation, `aCloudflare.IpActioned` marks the actor as handled at the
  edge. Daily, `aa:report` dispatches `aAnalytics.PageStats` and `aAnalytics.NotFoundReport`.
- Logins: when aCloudflare's Turnstile pipe is on the login pipeline, a challenged IP is challenged with Turnstile.

## For other packages

aAnalytics requires no sibling package and references none of their classes. Other packages, aCloudflare first, use
it through a container binding and string-named events with array payloads:

- `app('aanalytics.signals')` (check `app()->bound()` and `contractVersion()`, currently 1): `record($kind, $context)`
  buffers a security signal; `humanPageviews()`, `pageStats()`, `notFoundReport()`, `vitalsSummary()` and
  `actorScore()` read the numbers.
- `event('aAnalytics.Track', [['name' => 'order.paid', 'props' => ['plan' => 'pro'], 'value' => 49.5]])` records a
  server-side event (pass the payload wrapped in an array: Laravel spreads the outer array into arguments).
- sCommerce (string events): `sCommerce.OrderCreated` becomes the event `scommerce.order` and
  `sCommerce.OrderPaymentStatusChanged` the event `scommerce.payment` (with the order total as value, the order id,
  currency and status as props) for server goals.
- aSocial: `OnSocialAuthLogin`, `OnSocialAuthLink` and `OnSocialAuthEmailVerified` become `asocial.login`,
  `asocial.link` and `asocial.email_verified` with the provider.
- aFina: `afina.WebhookRejected` and `afina.PaymentAttemptRefused` become security signals;
  `Integrations\AFina::consume()` maps outbox messages (`PaymentCaptured` adds value, `PaymentRefunded` lowers it,
  `PaymentFailed` is a signal).
- From aCloudflare: `aCloudflare.CollectBypass` gets the collector and script paths, `aCloudflare.Purged` becomes a
  chart annotation, `aCloudflare.IpActioned` marks the actor as handled at the edge.
- Without aCloudflare everything works: the country comes from GeoIP (when configured), server hits count as usual,
  and annotations are manual.

# Privacy

## Privacy

Visitors are counted with a hash of the daily salt, the site key, the IP and the user agent, truncated to 64 bits. The
salt is random, and `aa:salt` deletes it the next day, so a hash cannot be turned back into an IP or linked to the same
visitor on another day. The CMS scheduler runs `aa:salt` every hour; it only acts when the day has changed. The site's
`schedule:run` cron line must be active. A session ends after 30 minutes of inactivity, and at midnight.

What is stored: the page path (query strings redacted), the referrer host and path, UTM tags, device class, browser,
OS, country, language, screen class, engaged time and scroll depth, against the daily visitor hash. Raw IPs appear
only in the security tables (`aa_signals`, and as keys of `aa_actors` and `aa_bot_checks`), which are pruned after
`retention.security_days` (14). Raw analytics rows go after `retention.raw_days` (60); the daily rollups that remain
hold no visitor-level data.

**Legitimate interest.** In the default mode nothing is stored on or read from the visitor's device and no visitor can
be followed from one day to the next, which is the setup under which many sites measure their audience on the basis of
legitimate interest (GDPR Art. 6(1)(f)) without a consent banner, and under which several EU regulators exempt
audience measurement from consent. The security layer processes IP addresses to keep the site secure (Recital 49). Mention
both in your privacy notice; Do Not Track and Global Privacy Control are honoured by default (`privacy.dnt`,
`privacy.gpc`). The opt-in cookie mode (`privacy.cookies`) does store an identifier and needs consent where the
ePrivacy rules apply. This is a description of the design, not legal advice: your own assessment decides.

The collector endpoint is registered outside the CMS session middleware and sets no cookie itself. It answers `204` before anything
is written: the hits of a request are written in one batch after the response has been sent. Request bodies are never
stored, and query strings are stored only after redaction.

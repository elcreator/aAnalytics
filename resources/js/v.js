/* aAnalytics web vitals; loaded by e.js; wire format: Collect\BeaconPayload `vi` */
(function (w, d, n, P) {
  var s = d.querySelector('script[data-e]'), V = {}, A = {}, done, c = 0, cw = 0, cf = 0, cl = 0, t;
  // A load that started in a background tab paints when shown: its LCP/FCP would mislead.
  if (!s || !w.PerformanceObserver || d.visibilityState == 'hidden') return;

  function o(type, f, x) {
    try {
      new PerformanceObserver(function (l) {
        l.getEntries().forEach(f);
      }).observe(Object.assign({ type: type, buffered: true }, x));
    } catch (e) {}
  }

  // tag#id, else tag.class, up to three levels: enough to find the element, no text content.
  function sel(e) {
    for (var r = [], i = 0; e && e.tagName && i < 3; i++, e = e.parentElement) {
      r.unshift(e.tagName.toLowerCase() + (e.id ? '#' + e.id : e.classList[0] ? '.' + e.classList[0] : ''));
      if (e.id) break;
    }
    return r.join('>');
  }

  o('paint', function (e) {
    if (e.name == 'first-contentful-paint') V.FCP = e.startTime;
  });
  o('largest-contentful-paint', function (e) {
    var el = e.element, b = el && el.getBoundingClientRect(), r = e.url && P.getEntriesByName(e.url)[0];
    V.LCP = e.startTime;
    A.LCP = { el: el ? el.tagName.toLowerCase() : '', url: e.url || '' };
    if (b) A.LCP.w = Math.round(b.width), A.LCP.h = Math.round(b.height);
    if (el && el.naturalWidth) A.LCP.nw = el.naturalWidth;
    if (r) A.LCP.bytes = r.transferSize || r.encodedBodySize || 0;
  });
  // Largest session window: gaps under 1 s, windows up to 5 s.
  o('layout-shift', function (e) {
    if (e.hadRecentInput) return;
    t = e.startTime;
    if (cw && t - cl < 1e3 && t - cf < 5e3) cw += e.value;
    else cw = e.value, cf = t;
    cl = t;
    if (cw > c) V.CLS = c = cw;
  });
  // The slowest interaction (INP for pages with fewer than 50 interactions).
  o('event', function (e) {
    if (e.interactionId && !(V.INP >= e.duration)) {
      V.INP = e.duration;
      A.INP = { sel: sel(e.target), ev: e.name };
    }
  }, { durationThreshold: 40 });

  t = P.getEntriesByType('navigation')[0];
  if (t) V.TTFB = Math.max(t.responseStart - (t.activationStart || 0), 0);

  function send() {
    if (done) return;
    done = 1;
    var b = [], m, i = 0;
    for (m in V) {
      b.push({ id: Date.now().toString(36) + (i++) + Math.random().toString(36).slice(2, 10), k: 'vi',
        d: +s.getAttribute('data-d') || 0, u: location.pathname, m: m, v: Math.round(V[m] * 1e4) / 1e4, at: A[m],
        dnt: n.doNotTrack == '1', gpc: n.globalPrivacyControl === true });
    }
    if (b.length && n.sendBeacon) n.sendBeacon(s.getAttribute('data-e'), JSON.stringify(b));
  }

  // Hidden is the last moment mobile browsers reliably run code; pagehide covers the rest.
  d.addEventListener('visibilitychange', function () {
    if (d.visibilityState == 'hidden') send();
  });
  w.addEventListener('pagehide', send);
})(window, document, navigator, performance);

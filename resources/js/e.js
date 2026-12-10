/* aAnalytics beacon; wire format: Collect\BeaconPayload */
(function (w, d, n) {
  var s = d.currentScript;
  if (!s || w.__aa) return;
  w.__aa = 1;
  var E = s.getAttribute('data-e') || '/_e',
    D = +s.getAttribute('data-d') || 0,
    X = (s.getAttribute('data-dl') || '').split(' '),
    A = !s.hasAttribute('data-na'),
    dnt = n.doNotTrack == '1' || w.doNotTrack == '1',
    gpc = n.globalPrivacyControl === true,
    hb = (n.webdriver ? 1 : 0) | ((n.languages || []).length ? 0 : 2) | (screen.width ? 0 : 4),
    pid, ms, since, top, sent, here, ref = d.referrer;

  function rid() {
    var a = new Uint8Array(12), c = w.crypto, r = '', i;
    if (c && c.getRandomValues) c.getRandomValues(a);
    else for (i = 0; i < 12; i++) a[i] = Math.random() * 256;
    for (i = 0; i < 12; i++) r += (a[i] + 256).toString(16).slice(1);
    return r;
  }

  // DNT/GPC policy is the server's; the flags (and headless bits) go with every item.
  function send(o) {
    o.id = rid();
    if (dnt) o.dnt = true;
    if (gpc) o.gpc = true;
    if (hb) o.h = hb;
    var b = JSON.stringify(o);
    try {
      if (n.sendBeacon && n.sendBeacon(E, b)) return o.id;
    } catch (e) {}
    try {
      fetch(E, { method: 'POST', body: b, keepalive: true, credentials: 'omit' });
    } catch (e) {}
    return o.id;
  }

  // Click ids: presence only, never the value.
  function url() {
    var u = new URL(location.href);
    'gclid fbclid msclkid yclid dclid ttclid'.split(' ').forEach(function (k) {
      if (u.searchParams.has(k)) u.searchParams.set(k, '1');
    });
    u.hash = '';
    return u.href;
  }

  function vis() {
    return d.visibilityState == 'visible';
  }

  function scroll() {
    var e = d.documentElement,
      h = Math.max(e.scrollHeight, d.body ? d.body.scrollHeight : 0),
      p = h ? Math.round(((w.scrollY || e.scrollTop) + w.innerHeight) / h * 100) : 100;
    if (p > top) top = Math.min(p, 100);
  }

  function pv() {
    var x = screen.width, h = n.userAgentData,
      o = { k: 'pv', d: D, u: here = url(), r: ref, l: n.language || '',
        s: x < 576 ? 'xs' : x < 768 ? 'sm' : x < 992 ? 'md' : x < 1200 ? 'lg' : 'xl' };
    if (h) o.ch = { m: !!h.mobile, p: h.platform || '' };
    pid = send(o);
    ms = sent = top = 0;
    since = vis() ? Date.now() : 0;
    scroll();
  }

  // Cumulative visible ms and deepest scroll; the server keeps the highest.
  function en() {
    if (since) ms += Date.now() - since;
    since = 0;
    if (pid && ms > sent) {
      sent = ms;
      send({ k: 'en', pid: pid, e: ms, p: top });
    }
  }

  function ev(n, p, v) {
    var o = { k: 'ev', d: D, u: here || url(), n: n };
    if (p) o.pr = p;
    if (typeof v == 'number') o.v = v;
    send(o);
  }

  // Never a query string, mail address or phone number.
  d.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href]'), p, x, h;
    if (!a) return;
    p = a.protocol;
    if (p == 'mailto:' || p == 'tel:') return A && ev(p.slice(0, -1));
    if (!p || p.indexOf('http')) return;
    h = a.host != location.host;
    x = (a.pathname.match(/\.(\w+)$/) || [])[1];
    x = x && x.toLowerCase();
    if (x && X.indexOf(x) > -1) ev('download', { url: (h ? a.host : '') + a.pathname, ext: x });
    else if (A && h) ev('outbound', { url: a.host + a.pathname });
  }, true);
  d.addEventListener('submit', function (e) {
    var f = e.target.getAttribute('data-aa-form');
    if (A && f != null) ev('form', { form: f || e.target.id });
  }, true);

  w.addEventListener('scroll', scroll, { passive: true });
  d.addEventListener('visibilitychange', function () {
    if (vis()) since = since || Date.now();
    else en();
  });
  w.addEventListener('pagehide', en);

  if (s.hasAttribute('data-spa')) {
    var H = history, cur = location.pathname + location.search,
      nav = function () {
        var now = location.pathname + location.search;
        if (now == cur) return;
        en();
        ref = here;
        cur = now;
        D = 0;
        pv();
      };
    ['pushState', 'replaceState'].forEach(function (m) {
      var f = H[m];
      H[m] = function () {
        var r = f.apply(this, arguments);
        nav();
        return r;
      };
    });
    w.addEventListener('popstate', nav);
  }

  if (d.prerendering) d.addEventListener('prerenderingchange', pv, { once: true });
  else pv();

  // Web vitals (v.js) on a sampled share of page loads, once the browser is idle.
  var V = s.getAttribute('data-v');
  if (V && Math.random() < s.getAttribute('data-vs')) (w.requestIdleCallback || setTimeout)(function () {
    var x = d.createElement('script');
    x.src = V;
    d.head.appendChild(x);
  });

  // aa('event', name, props, value); replays the stub's queue.
  var q = (w.aa && w.aa.q) || [];
  w.aa = function (c, n, p, v) {
    if (c == 'event') ev(n, p, v);
  };
  for (var i = 0; i < q.length; i++) w.aa.apply(w, q[i]);
})(window, document, navigator);

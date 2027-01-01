# Changelog

## Unreleased

- The Doctor tab warns when the beacon rate limit is on and APCu is off in the web server's PHP, and when the request
  rate counter has neither APCu nor a Redis or Memcached cache. `aa:doctor` says that APCu cannot be told from the
  console.
- The request rate counter now uses a Redis or Memcached cache when APCu is off. Before, it did not recognise the
  CMS cache and always counted per PHP worker.

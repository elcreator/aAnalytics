# Development

## Development

The tests borrow an Evolution core's autoloader, so the package has no vendor directory of its own:

```
EVO_CORE_PATH_TEST=<core with dev deps> php <core>/vendor/pestphp/pest/bin/pest --no-coverage
```

`ci/` builds a real Evolution CMS with the package installed, the same way in GitHub Actions and in Docker (on Windows
call `docker.exe`); see [ci/README.md](../ci/README.md):

```
docker compose -f ci/compose.yaml run --rm test     # the unit suite inside a CMS build
docker compose -f ci/compose.yaml run --rm build    # install, smoke test, zip into ./dist
ci/demo.sh                                          # seeded demo on http://localhost:8082 (admin / Passw0rd123)
```

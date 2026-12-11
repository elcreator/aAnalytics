#!/usr/bin/env bash
#
# Start the aAnalytics demo (CMS with the plugin), seed 30 days of demo data,
# print the URL.
#
# Usage: ci/demo.sh [--no-build]
#
# Env: PORT (CMS, default 8082), EVO_SRC, PHP_VERSION
#      WAIT_SECONDS (how long to wait for the CMS to be built, default 900)
#      DOCKER (docker binary; default docker.exe when present, else docker)
#
set -euo pipefail

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
if [ -z "${DOCKER:-}" ]; then
    if command -v docker.exe > /dev/null 2>&1; then DOCKER=docker.exe; else DOCKER=docker; fi
fi
compose=("$DOCKER" compose -f "$here/compose.demo.yaml")
port=${PORT:-8082}
wait_seconds=${WAIT_SECONDS:-900}

step() { printf '\n==> %s\n' "$*"; }

step "Build and start the stack"
if [ "${1:-}" = "--no-build" ]; then
    "${compose[@]}" up -d
else
    "${compose[@]}" up -d --build
fi

step "Wait for the CMS (it is installed on first start)"
ready=0
for _ in $(seq 1 "$((wait_seconds / 3))"); do
    code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept-Language: en-US,en;q=0.9' "http://localhost:$port/manager/index.php" || true)
    if [ "$code" = "200" ]; then ready=1; break; fi
    sleep 3
done
[ "$ready" = "1" ] || { echo "demo.sh: the CMS did not come up in ${wait_seconds}s; see: ${compose[*]} logs serve" >&2; exit 1; }

step "Seed demo data (aa:demo --run: raw rows, then aa:score and aa:rollup)"
"${compose[@]}" exec -T serve sh -c 'cd /build && php core/artisan aa:demo --run --fresh'

step "Start the queue worker and the scheduler (what cron + supervisor do on a real server)"
# schedule:run fires aa:salt, aa:rollup, aa:score, aa:prune and the other
# aa:* passes; system:task-worker --once takes one queued aanalytics.job.
"${compose[@]}" exec -T -d serve sh -c 'cd /build && while true; do php core/artisan system:task-worker --once --silent; php core/artisan schedule:run --quiet; sleep 3; done'

cat <<OUT

aAnalytics demo is up.

  Site           http://localhost:$port/                (the beacon is in every page)
  Manager        http://localhost:$port/manager/      admin / Passw0rd123
  Module         Modules -> aAnalytics

Stop and wipe:   $DOCKER compose -f ci/compose.demo.yaml down -v
OUT

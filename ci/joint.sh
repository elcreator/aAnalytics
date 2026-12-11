#!/usr/bin/env bash
#
# Start the joint stand (one CMS with aAnalytics and aCloudflare from the
# sibling checkout, Cloudflare simulated), seed both demos, print the URL.
#
# Usage: ci/joint.sh [--no-build]
#
# Env: PORT (CMS, default 8083), EVO_SRC, ACLOUDFLARE_SRC, PHP_VERSION
#      WAIT_SECONDS (how long to wait for the CMS to be built, default 900)
#      DOCKER (docker binary; default docker.exe when present, else docker)
#
set -euo pipefail

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
if [ -z "${DOCKER:-}" ]; then
    if command -v docker.exe > /dev/null 2>&1; then DOCKER=docker.exe; else DOCKER=docker; fi
fi
compose=("$DOCKER" compose -f "$here/compose.joint.yaml")
port=${PORT:-8083}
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
[ "$ready" = "1" ] || { echo "joint.sh: the CMS did not come up in ${wait_seconds}s; see: ${compose[*]} logs serve" >&2; exit 1; }

# aAnalytics in `suggest` mode: a manual block in its Security tab is enforced and goes to
# the edge as `aAnalytics.ThreatDetected` (aCloudflare's auto-respond is off, so its
# canBlock() is false), which aCloudflare lists as a suggestion. The override is the
# package config with that one value changed; the core's config snapshot is dropped.
step "aAnalytics security.mode = suggest (site override)"
"${compose[@]}" exec -T serve sh -c "cd /build/core && sed \"0,/'mode' => 'observe'/s//'mode' => 'suggest'/\" vendor/elcreator/aanalytics/config/aAnalytics.php > custom/config/cms/settings/aAnalytics.php && grep -q \"'mode' => 'suggest'\" custom/config/cms/settings/aAnalytics.php && rm -f storage/cache/env.php"

# aAnalytics first: its --fresh empties aa_annotations, so the live purge of the
# aCloudflare seed, which aAnalytics records as an annotation, must come after.
step "Seed aAnalytics (aa:demo --run: raw rows, then aa:score and aa:rollup)"
"${compose[@]}" exec -T serve sh -c 'cd /build && php core/artisan aa:demo --run --fresh'

step "Seed aCloudflare (cloudflare:demo --seed: simulator on, zone, purges, IP rules)"
"${compose[@]}" exec -T serve sh -c 'cd /build && php core/artisan cloudflare:demo --seed'

step "Start the queue worker and the scheduler (what cron + supervisor do on a real server)"
# schedule:run fires the aa:* and cloudflare:* passes; system:task-worker
# --once takes one queued job of either plugin.
"${compose[@]}" exec -T -d serve sh -c 'cd /build && while true; do php core/artisan system:task-worker --once --silent; php core/artisan schedule:run --quiet; sleep 3; done'

cat <<OUT

The joint stand is up (aAnalytics + aCloudflare, Cloudflare simulated).

  Site           http://localhost:$port/
  Manager        http://localhost:$port/manager/      admin / Passw0rd123
  Modules        Modules -> aAnalytics, Modules -> aCloudflare

Stop and wipe:   $DOCKER compose -f ci/compose.joint.yaml down -v
OUT

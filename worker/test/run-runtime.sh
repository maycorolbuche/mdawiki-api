#!/usr/bin/env bash
set -euo pipefail

: "${WORKER_MYSQL_FIXTURE:?Use an empty disposable schema mdawiki_worker_fixture on loopback}"
node --import tsx test/page-write-mysql.ts

state=$(mktemp -d)
port=${WORKER_FIXTURE_PORT:-8799}
base_url="http://127.0.0.1:$port"
export CLOUDFLARE_HYPERDRIVE_LOCAL_CONNECTION_STRING_HYPERDRIVE="$WORKER_MYSQL_FIXTURE"
export WRANGLER_SEND_METRICS=false
./node_modules/.bin/wrangler dev --env staging --ip 127.0.0.1 --port "$port" \
  --persist-to "$state/storage" --var SESSION_SECURE:false \
  --var APP_KEY:test-secret-test-secret-test-secret-1 >"$state/worker.log" 2>&1 &
worker_pid=$!
cleanup() {
  local status=$?
  if (( status != 0 )); then cat "$state/worker.log"; fi
  kill "$worker_pid" 2>/dev/null || true
  wait "$worker_pid" 2>/dev/null || true
  rm -rf "$state"
}
trap cleanup EXIT
for ((attempt = 0; attempt < 60; attempt++)); do
  kill -0 "$worker_pid"
  if curl --noproxy 127.0.0.1 -fsS "$base_url/health" >/dev/null 2>&1; then
    WORKER_FIXTURE_URL="$base_url" node --import tsx test/runtime-mysql.ts
    exit
  fi
  sleep 1
done
exit 1

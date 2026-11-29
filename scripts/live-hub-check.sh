#!/usr/bin/env bash
# live-hub-check.sh — run Realtime's suite against a real, throwaway joist-events hub.
#
# Builds joist-events from JOIST_SRC into a temp dir (offline, read-only source), starts it on
# private unix sockets in that dir, runs the suite with REALTIME_LIVE_CONTROL/STREAM set (so
# Test/LiveHubTicketTest.php runs instead of skipping), then stops the hub and removes the dir.
# No ports, no containers, nothing outside the temp dir.
#
#   scripts/live-hub-check.sh [runner]   # runner defaults to ./testing/run-plugin-tests.sh
set -euo pipefail

JOIST_SRC="${JOIST_SRC:-$HOME/Projects/Kanboard/floorboard-proto-events/joist}"
RUNNER="${1:-./testing/run-plugin-tests.sh}"
WORK="$(mktemp -d)"
HUB_PID=""
cleanup() {
  [[ -n "$HUB_PID" ]] && kill "$HUB_PID" 2>/dev/null && wait "$HUB_PID" 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

( cd "$JOIST_SRC" && GOFLAGS=-mod=readonly go build -o "$WORK/joist-events" ./cmd/joist-events )
"$WORK/joist-events" -control "$WORK/control.sock" -stream "$WORK/stream.sock" &
HUB_PID=$!
for _ in $(seq 50); do [[ -S "$WORK/stream.sock" ]] && break; sleep 0.1; done
[[ -S "$WORK/control.sock" && -S "$WORK/stream.sock" ]] || { echo "joist-events did not start"; exit 1; }
echo "joist-events pid $HUB_PID on $WORK"

REALTIME_LIVE_CONTROL="$WORK/control.sock" REALTIME_LIVE_STREAM="$WORK/stream.sock" "$RUNNER" Realtime

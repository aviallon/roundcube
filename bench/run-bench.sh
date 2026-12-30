#!/usr/bin/env bash
# Roundcube CardDAV benchmark orchestrator.
#
# Mock scenarios: run.php starts and owns a private mock DAV server per run (no contamination).
# Real scenarios: a sabre/dav 4.7.1 container is started per latency via start_real().
#
# Usage: ./run-bench.sh [--quick]
set -u

BENCH_DIR="$(cd "$(dirname "$0")" && pwd)"
RESULTS="$BENCH_DIR/results"
REAL_PORT=8900
QUICK=0
[[ "${1:-}" == "--quick" ]] && QUICK=1

mkdir -p "$RESULTS"
: > "$RESULTS/run.log"
: > "$RESULTS/all.jsonl"

LATENCIES="${LATENCIES:-0 50 200 500}"
CONTACTS="${CONTACTS:-500}"
if [[ $QUICK == 1 ]]; then
    LATENCIES="50"
    CONTACTS=200
fi

cleanup_ports() {
    podman rm -f rc-real-dav >/dev/null 2>&1 || true
    fuser -k ${REAL_PORT}/tcp >/dev/null 2>&1 || true
    sleep 0.5
}

wait_for_dav_admin() {
    for i in $(seq 1 60); do
        if php -r 'echo @file_get_contents("http://127.0.0.1:'"${REAL_PORT}"'/__admin/state") === false ? 1 : 0;' 2>/dev/null | grep -q '^0$'; then
            return 0
        fi
        sleep 0.5
    done
    echo "Real DAV server failed to come up; container logs:" >&2
    podman logs rc-real-dav 2>&1 | tail -10 >&2
    exit 1
}

start_real() {
    # $1: latency ms
    local lat=$1
    podman rm -f rc-real-dav >/dev/null 2>&1 || true
    fuser -k ${REAL_PORT}/tcp >/dev/null 2>&1 || true
    sleep 0.5
    if ! podman image exists localhost/rcbench-real-dav 2>/dev/null; then
        echo "Building real-dav image..." >&2
        podman build -t localhost/rcbench-real-dav "$BENCH_DIR/real-dav" >>"$RESULTS/run.log" 2>&1 || { echo "Image build failed" >&2; exit 1; }
    fi
    podman run -d --name rc-real-dav -p "127.0.0.1:${REAL_PORT}:${REAL_PORT}" \
        -e SABRE_LATENCY_MS="$lat" -e SEED_CONTACTS="$CONTACTS" \
        localhost/rcbench-real-dav >>"$RESULTS/run.log" 2>&1 || { echo "Container start failed" >&2; exit 1; }
    wait_for_dav_admin
}

run_scenario() {
    # $1: server (mock|real), $2: scenario, rest: run.php args
    local server="$1" scen="$2"; shift 2
    echo "--- scenario: $server/$scen : $*" >&2
    php "$BENCH_DIR/run.php" --server="$server" --scenario="$scen" "$@" 2>>"$RESULTS/run.log" >>"$RESULTS/all.jsonl"
}

cleanup_ports
trap cleanup_ports EXIT

for LAT in $LATENCIES; do
    echo "===== latency ${LAT}ms, contacts=${CONTACTS} =====" >&2

    # ---------- Mock: modern server (sync-collection + multiget advertised) ----------
    for S in full incremental nochange pageload; do
        run_scenario mock $S --mode=synccollection --multiget=1 --latency=$LAT --contacts=$CONTACTS
    done

    # ---------- Mock: etag fallback, multiget available ----------
    for S in full incremental nochange; do
        run_scenario mock $S --mode=etag --multiget=1 --latency=$LAT --contacts=$CONTACTS
    done

    # ---------- Mock: etag fallback, NO multiget (card-by-card; parallelization applies) ----------
    run_scenario mock parallel --mode=etag --multiget=0 --latency=$LAT --card-latency=$LAT --contacts=$CONTACTS --parallel=0
    run_scenario mock parallel --mode=etag --multiget=0 --latency=$LAT --card-latency=$LAT --contacts=$CONTACTS --parallel=1

    # ---------- Real: sabre/dav 4.7.1 ----------
    start_real $LAT
    for S in full incremental nochange pageload; do
        run_scenario real $S --latency=$LAT --contacts=$CONTACTS
    done
done

cleanup_ports
echo "Results written to $RESULTS/all.jsonl" >&2
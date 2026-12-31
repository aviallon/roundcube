# CardDAV Benchmark Harness

Measures Roundcube + RCMCardDAV + carddavclient sync performance against:

1. **Mock CardDAV server** (`mock-dav.php`, PHP built-in server) — fully controllable:
   per-request latency, sync-collection/multiget support toggles (including runtime toggling
   via `/__admin/set`), deterministic contact seeding, JSONL request log.
2. **Real sabre/dav 4.7.1** (`real-dav/`, podman container) — the same DAV implementation
   Nextcloud runs. Latency injected via a middleware-style delay in the router
   (`SABRE_LATENCY_MS`). Managed via Testcontainers-PHP (`real-run.php`).

## Usage

```bash
# One-time setup (composer deps for roundcube + submodules, wires rcmcarddav
# to the forked carddavclient checkout):
./setup.sh

# Full sweep (latencies 0/50/200/500 ms, 500 contacts):
./run-bench.sh

# Quick sanity run:
./run-bench.sh --quick

# Deferred-sync integration check (no IMAP, no browser):
php deferred-check.php

# Single scenario:
php run.php --scenario=parallel --mode=etag --multiget=0 --latency=200 --card-latency=200 --parallel=1

# Real server only (container must be buildable):
php real-run.php --latency=50 --contacts=500 --scenarios=full,incremental,nochange,pageload

# Format results:
php format-results.php results/all.jsonl          # table
php format-results.php results/all.jsonl markdown # markdown table
```

The repo ships RCMCardDAV and carddavclient as **submodules** pinned to the fork
branches carrying the experiment changes (see `.gitmodules` / ANALYSIS.md §4).
`bench/setup.sh` additionally wires rcmcarddav's composer to the sibling carddavclient
checkout (working-tree-only change inside the submodule; the fork branches keep
upstream's composer.json).

## Scenario definitions

| Scenario | What it measures |
|---|---|
| `full` | Cold full sync of N contacts (empty local cache) |
| `incremental` | Sync after 5 added / 10 modified / 3 deleted cards |
| `nochange` | Sync with no server-side changes (skip-cost) |
| `pageload` | Contacts-page time-to-view: blocking sync vs deferred (cache-only render) + background sync duration |
| `parallel` | 100 modified cards fetched card-by-card (etag fallback, no multiget): sequential (`--parallel=0`) vs parallel (`--parallel=1`, carddavclient `parallel_card_fetch`) |

`--mode=synccollection|etag` selects the server capability profile (mock only; the real
sabre server advertises both fast reports and takes that path automatically).

## Notes / gotchas discovered while building this

- PHP's `getenv()`-based config: **empty-string env values get dropped** when spawning
  `php -S` via some runtimes — use non-empty sentinels (e.g. prefix `/`).
- Guzzle `Pool` accepts callables/RequestInterface, **not** pre-made promises.
- sabre/dav only advertises `supported-report-set` when the client requests it; clients
  that probe with an empty PROPFIND body wrongly conclude "not supported".
- Roundcube 1.7 must be served from `public_html/`; `_task=addressbook` is normalized to
  `contacts` internally; plugin actions (`_action=plugin.…`) run after the task index.
- The mock logs every request (method/path/depth/status/resp_len/resp_head) to a JSONL
  file; the harness counts requests via deltas so warm-up syncs don't pollute measurements.

## Files

| File | Purpose |
|---|---|
| `setup.sh` | One-time dependency setup (composer + submodule wiring) |
| `mock-dav.php` | Mock CardDAV server (router for `php -S`) |
| `bootstrap.php` | Roundcube+RCMCardDAV environment bootstrap, mock lifecycle, verified reset |
| `run.php` | Scenario runner (mock: self-contained per run; real: external server) |
| `real-run.php` | Testcontainers-PHP lifecycle for the sabre container |
| `real-dav/` | sabre/dav 4.7.1 container (Dockerfile, server.php, init-db.php) |
| `run-bench.sh` | Orchestrator (latency sweep) |
| `format-results.php` | Results → table/markdown |
| `results/` | Generated `all.jsonl`, `run.log` |
# Roundcube + CalDAV/CardDAV: Performance & Usability Analysis

**Date:** 2026-12-30 · **Author:** automated investigation (pi coding agent)
**Scope:** Roundcube 1.7 (release branch), RCMCardDAV plugin, carddavclient library, real sabre/dav 4.7.1 server
**Context:** the production DAV server is **Nextcloud** (which runs SabreDAV under the hood) and is known to be slow.

---

## 1. Where Roundcube's DAV support lives

Roundcube core no longer ships CalDAV/CardDAV support. It is provided by plugins:

| Component | Repo | Role |
|---|---|---|
| **RCMCardDAV** | github.com/mstilkerich/rcmcarddav | actively maintained CardDAV *contacts* plugin (the de-facto standard) |
| **carddavclient** | github.com/mstilkerich/carddavclient | PHP library doing the actual DAV protocol work (used by RCMCardDAV) |
| Kolab plugins | git.kolab.org (roundcubemail-plugins-kolab) | calendar (CalDAV) + alternative addressbook; much larger codebase, not covered here |

Verified setup used for this investigation (this branch):
- Roundcube `release-1.7` tip, composer deps installed (PHP 8.2.37, SQLite)
- **RCMCardDAV + carddavclient as git submodules**, pinned to fork branches
  (`aviallon/rcmcarddav@caldav-perf-deferred-sync`,
  `aviallon/carddavclient@parallel-fetch-and-timeouts`) carrying the changes from §4
- **Real sabre/dav 4.7.1** in a podman container (built from `bench/real-dav/`)
- **Baseline regression: 382/382 RCMCardDAV unit tests pass, 185/185 carddavclient unit tests pass**

Run `bench/setup.sh` once to install dependencies (composer + submodules).

## 2. How contact sync works today (RCMCardDAV + carddavclient)

On every page that needs the addressbook, Roundcube calls the `addressbook_get` hook.
RCMCardDAV then **synchronously** runs a resync if the refresh interval expired:

1. `PROPFIND` (Depth 0) on the collection → cached properties: `resourcetype`, `sync-token`,
   `supported-report-set`, `displayname`, …
2. If the server **advertises** `sync-collection` (RFC 6578) in `supported-report-set`:
   `REPORT sync-collection` → changed/deleted card URIs + new sync-token →
   `REPORT addressbook-multiget` (RFC 6352) → card bodies in one response.
3. Otherwise (fallback): `PROPFIND` Depth 1 (all member ETags) → compare with local cache →
   fetch changed cards **one GET per card** (sequential), unless multiget is available.
4. Changes are written to Roundcube's local DB; listing/searching reads only from the DB (fast).

**Key gating fact:** the library decides which path to take *purely from the server's
`supported-report-set` advertisement* (`WebDavCollection::supportsReport()`).

## 3. What was measured

### 3.1 Real sabre/dav 4.7.1 (podman container, latency injected per request)

- sabre **supports** sync-collection + addressbook-multiget and **advertises them when the
  client requests `supported-report-set`** (which carddavclient always does).
  → On stock sabre the library takes the fast path: ~3 requests per sync regardless of book size.
- sabre does **not** provide `getctag` (404 in propstat); the library falls back to `sync-token`.
- Nextcloud note: the official docs confirm the same `addressbookchanges`-based differential
  sync; Nextcloud prunes sync tokens after ~10 000 entries by default — a too-low value can
  cause client sync problems (occasionally full re-syncs). Worth checking on the production server:
  `occ config:app:get totalNumberOfSyncTokensToKeep`.

### 3.2 Where the pain actually is (confirmed by benchmark, see §5)

| Pain point | Impact | Status |
|---|---|---|
| **Blocking sync on page load** | Contacts page blocked for the whole sync (seconds on slow servers) | fixed: deferred mode |
| **Sequential per-card GETs** (servers without multiget, or multiget failing) | N changed cards ≈ N × round-trip latency (100 cards @100ms ≈ 10s) | fixed: parallel fetch (5.5× measured) |
| **No HTTP timeout anywhere** | hung server blocks Roundcube indefinitely | fixed: 30s/10s defaults + admin override |
| **No-change sync still costs 1–2 round trips per page view** | 100–300ms added to every view on slow servers | mitigated by deferred mode |
| **Initial full sync = one huge multiget response** | slow on very slow servers; no batching used | documented; `Sync` supports `limit` batching (not wired by plugin yet) |
| Photos | already lazy-loaded + cached by RCMCardDAV | no action needed |

### 3.3 Core Roundcube usability bugs found & fixed

- **#10424** (open, 5 reactions): contact photos referenced as URLs (`PHOTO;VALUE=uri`, e.g.
  iCloud/CalDAV-synced vCards) are fetched by the browser via 302 **even with remote content
  blocked** (`show_images=0`) — privacy leak (IP/browser/timestamp to the remote server) and,
  on a slow DAV server, a delay on every message view.
  → **Fixed** in `program/actions/contacts/photo.php`: no redirect when `show_images=0`;
  blank-image fallback is served instead (the action already had that fallback path).
- **#10403** (open): the "send without subject" warning appears only once; after cancelling,
  subsequent sends go through without warning.
  → **Fixed** in `program/js/app.js`: the warning flag is only set when the user confirms;
  cancelled attempts re-warn on the next send.
- **#10082** (Elastic dialogs hidden at fractional zoom): already fixed in release-1.7
  (`clear: both` in `skins/elastic/styles/widgets/jqueryui.less`) — no action needed.

## 4. Improvements implemented

### 4.1 carddavclient (library) — fork branch `parallel-fetch-and-timeouts`

1. **HTTP timeouts** — `Config::$options['timeout']=30`, `['connect_timeout']=10`, applied in
   `HttpClientAdapterGuzzle::prepareGuzzleOptions()` unless overridden per request/account.
2. **Parallel card fetching** — new `CardDavClient::fetchCardsParallel()` (Guzzle `Pool`,
   bounded concurrency, default 8) used by `Sync::fetchAndReportChanges()` when multiget is
   unavailable/fails and the option `parallel_card_fetch` is enabled. Gated by option so the
   conservative sequential behaviour stays the default.
3. New library options documented in `Config` (`parallel_card_fetch`, `max_parallel_card_fetch`).

### 4.2 RCMCardDAV (plugin) — fork branch `caldav-perf-deferred-sync`

1. **Deferred sync mode** — new admin setting `sync_mode` (`blocking` | `deferred`, default
   `blocking`): contacts render immediately from the local cache; the sync runs in the
   background via a new AJAX action `plugin.carddav.DeferredSync` + small JS toast
   (`carddav_deferred_sync.js`). First-time users (empty cache) still get a blocking sync.
2. **Timeout wiring** — new admin setting `dav_timeout` (default 30s) passed to the
   carddavclient library.
3. Docs in `config.inc.php.dist`; labels in `localization/en_US.inc`.

### 4.3 Roundcube core

See §3.3 (#10424, #10403 fixes + CHANGELOG entries).

## 5. Benchmark results

Full sweep: latencies 0/50/200/500 ms, 500 contacts, 1 run each
(raw data: `bench/results/all.jsonl`, reproducible via `bench/run-bench.sh`).

### 5.1 Parallel card fetching (worst-case path: etag fallback, no multiget, 100 changed cards)

| Latency/card | Sequential (`parallel=0`) | Parallel-8 (`parallel=1`) | Speedup |
|---:|---:|---:|---:|
| 0 ms | 382 ms | 616 ms | 0.6× (async overhead dominates — keep off) |
| 50 ms | 12 313 ms | 2 268 ms | **5.4×** |
| 200 ms | 46 158 ms | 7 545 ms | **6.1×** |
| 500 ms | 108 440 ms | 18 071 ms | **6.0×** |

Take-away: enable `parallel_card_fetch` only when the server is known-slow; at low latency
the Pool overhead makes it slightly slower.

### 5.2 Contacts-page load time (warm cache, 3 cards changed server-side)

| Latency | Real sabre: blocking | Real sabre: deferred | Mock: blocking | Mock: deferred |
|---:|---:|---:|---:|---:|
| 0 ms | 774 ms | **2.0 ms** | 26 ms | 2.5 ms |
| 50 ms | 746 ms | **2.0 ms** | 419 ms | 3.0 ms |
| 200 ms | 1 630 ms | **2.1 ms** | 628 ms | 2.4 ms |
| 500 ms | 2 696 ms | **2.0 ms** | 1 528 ms | 2.4 ms |

Deferred mode renders contacts ~300–1300× faster; the sync continues in the background
(background duration ≈ blocking duration, as expected — same work, just not blocking).

### 5.3 Sync cost per scenario (500 contacts)

| Scenario | Lat 0 | Lat 50 | Lat 200 | Lat 500 | Requests |
|---|---:|---:|---:|---:|---|
| full sync, sync-collection+multiget (mock & real) | 1.8–1.9 s | 2.1–2.6 s | 2.9–3.1 s | 3.7 s | 3 |
| full sync, etag fallback + multiget | 2.2 s | 1.8 s | 2.2 s | 3.5 s | 3 |
| incremental (15 changed) | 67–576 ms | 227–789 ms | 674–1678 ms | 1.8 s | 3 |
| no-change | 3–122 ms | 54–275 ms | 205–723 ms | 0.5–1.0 s | 1–2 |

Observations:
- On sabre (and any server advertising the reports), sync is already request-efficient
  (3 requests regardless of book size); the remaining cost is server-side processing +
  latency × 3.
- Even a *no-change* sync costs 1–2 round trips per page view on every server — on a
  500 ms-server that is ~0.5–1 s added to every contacts-page view. Deferred mode removes
  this from the critical path.
- The initial full sync is a single large multiget response; `Sync` supports batching via
  `limit` (RFC 6578 DAV:limit) but RCMCardDAV does not wire it yet — a candidate for
  very large books on very slow servers.

### 5.4 Deferred-sync integration check

`bench/deferred-check.php` (unit-level, real plugin class + real sync stack): **ALL PASS** —
deferred mode issues 0 sync requests during page load, `actionDeferredSync()` syncs
(3 requests, DB catches up 500→503, success message queued), blocking control syncs
synchronously.

## 6. Recommendations for the production (Nextcloud) setup

1. **Enable deferred sync** (`sync_mode = 'deferred'`) — removes the blocking page load.
2. **Set sane timeouts** (`dav_timeout`, library defaults 30s/10s).
3. **Check Nextcloud sync-token retention** (`totalNumberOfSyncTokensToKeep`, default 10000) —
   too-low values force full re-syncs.
4. If any DAV server in the stack does *not* advertise multiget/sync-collection (older/modified
   SabreDAV, proxies), enable `parallel_card_fetch` in carddavclient.
5. Watch the Roundcube logs for `sync-collection REPORT produced exception` /
   `addressbook-multiget REPORT produced exception` — they indicate a server that claims
   support but fails, silently degrading to the slow path.
6. For calendars (Kolab libcalendaring plugin): not covered by this investigation; the same
   principles (incremental sync via sync-token, non-blocking refresh, timeouts) apply.

## 7. Reproducing

See `bench/README.md` (incl. `bench/setup.sh`). Everything runs offline against the mock
DAV server and a locally built sabre/dav container (podman). The plugin/library changes
live in the fork branches pinned as submodules; §4 describes them.
## 8. Real-server measurements: Nextcloud 34.0.6.2 (aviallon/contacts, ~900 cards)

Measured 2026-12-31 against `https://nextcloud.lesviallon.fr/remote.php/dav/addressbooks/users/aviallon/contacts/`
(read-only; no contacts were modified). Raw traces: HTTP + plugin logs kept locally
(not committed, they contain no secrets but are verbose).

### 8.1 Observed server behavior

| Observation | Value |
|---|---|
| Per-request latency (PROPFIND D0, single-card GET) | ~700–950 ms |
| `sync-collection` REPORT | ✅ 207 (works) |
| `addressbook-multiget` REPORT | ❌ **500 on every attempt** → permanent fallback to per-card GETs |
| Per-card GET failures | **~15% return 500** (132/911 in the instrumented run) |
| Bounded retry (1×, 500 ms backoff) | recovered **0/44** retried cards in the observed run |
| Duplicate UIDs in the book | 1 hit → local cuid UNIQUE violation → **contact dropped** (pre-fix) |
| Auth | 401 challenge on first request → +0.7–1 s per sync (preemptive basic auth avoids it) |
| sync-token / getctag | `http://sabre.io/ns/sync/2654` / `2654` |
| Advertised reports | sync-collection, addressbook-multiget, addressbook-query ✅ |

### 8.2 Sync timings (same book, same day)

| Phase | Sequential (pre-fix) | Parallel-8 + retry (post-fix) |
|---|---:|---:|
| Full sync (~900 cards) | 613 s | **345 s** (1.8×) |
| No-change resync (page-load, blocking) | — | **~1.7–2.0 s** |
| No-change sync in background | — | ~1 s |
| Deferred page-load (cache render) | — | **~ms** (local SQLite) |

Parallel fetching gives only 1.8× here (vs 5–6× on the mock) — the server does not scale
linearly under 8 concurrent requests; per-request latency grows under load and the 500-retries
add back. Lower concurrency (4) might match better; not tuned further.

### 8.3 What this means for the production setup

1. **Deferred sync is the big win**: today every contacts-page view costs ~2 s (no-change)
   to ~6 min (full sync); with `sync_mode=deferred` it is ~ms + a background toast.
2. **The multiget 500 is a server-side bug/limitation** (Nextcloud 34 / SabreDAV): worth
   reporting upstream with the trace; until fixed, RCMCardDAV falls back to per-card GETs,
   which is what the parallel-fetch option accelerates.
3. **~15% of card GETs 500ing silently drops contacts** — the bounded retry did not help in
   the observed run, so those contacts are missing from Roundcube until the next successful
   sync. Check Roundcube logs for `Could not retrieve … via GET`; consider reporting to
   Nextcloud as well.
4. **Enable preemptive basic auth** on the account (saves the 401 round-trip) and keep
   `dav_timeout` sane (30 s).
5. **Sync-token retention**: NC keeps 10 000 sync tokens by default; with ~900-card books
   and frequent syncs this is fine, but verify `occ config:app:get totalNumberOfSyncTokensToKeep`
   if full re-syncs ever appear.
6. Book size ~900 cards makes full syncs inherently minutes-scale on this server — the
   incremental path (sync-collection) is what keeps day-to-day cost at ~2 s.

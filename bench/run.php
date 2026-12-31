<?php

/**
 * Roundcube CardDAV benchmark runner.
 *
 * For --server=mock, a private mock DAV server instance is started per run (unique state/log
 * files, random port) so runs can never contaminate each other. For --server=real, an
 * externally managed server (e.g. the sabre/dav container started by real-run.php) is used.
 *
 * Usage:
 *   php run.php --scenario=full --mode=synccollection --multiget=1 --contacts=500 --latency=200
 *   php run.php --scenario=all --server=real --dav-base=http://.../addressbooks/bench/bench/
 *
 * Prints one pretty-printed JSON object per scenario run to stdout (and appends to --out).
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$opts = getopt('', [
    'scenario:', 'contacts:', 'latency:', 'card-latency:', 'mode:', 'multiget:',
    'parallel:', 'limit:', 'dav-base:', 'dav-admin-base:', 'out:', 'runs:', 'server:',
]);

$SERVER = $opts['server'] ?? 'mock'; // mock | real
$CONTACTS = (int) ($opts['contacts'] ?? 500);
$LATENCY = (int) ($opts['latency'] ?? 0);
$CARD_LATENCY = (int) ($opts['card-latency'] ?? 0);
$MODE = $opts['mode'] ?? 'synccollection'; // synccollection | etag
$MULTIGET = (int) ($opts['multiget'] ?? 1);
$PARALLEL = (int) ($opts['parallel'] ?? 0);
$SYNC_LIMIT = (int) ($opts['limit'] ?? 0);
$RUNS = max(1, (int) ($opts['runs'] ?? 1));
$OUTFILE = $opts['out'] ?? '';

$scenarios = $opts['scenario'] ?? 'all';
if ($scenarios === 'all') {
    $scenarios = $SERVER === 'real'
        ? 'full,incremental,nochange,pageload'
        : 'full,incremental,nochange,pageload,parallel';
}
$scenarios = array_map('trim', explode(',', $scenarios));

$TMPDIR = sys_get_temp_dir() . '/rcbench-' . getmypid();
@mkdir($TMPDIR, 0777, true);
$sqliteFile = "$TMPDIR/bench.sqlite";
$pluginLog = "$TMPDIR/plugin.jsonl";

// Configure the library-level options this run needs; HTTP traffic is logged to a
// file so real-server runs can be analyzed per-request (the mock has its own log).
\MStilkerich\CardDavClient\Config::init(
    new BenchLogger($pluginLog, false),
    $SERVER === 'real' ? new BenchLogger($TMPDIR . '/real-http.log', false) : null,
    [
        'parallel_card_fetch' => $SERVER === 'real' ? true : ($PARALLEL === 1),
        'max_parallel_card_fetch' => 8,
        'timeout' => 30,
        'connect_timeout' => 15,
        // real servers observed 5xx-ing on single-card GETs; retry recovers them
        'card_fetch_retries' => $SERVER === 'real' ? 1 : 0,
        'card_fetch_retry_delay_ms' => 500,
    ]
);

function emit(array $row): void
{
    global $OUTFILE;
    $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    fwrite(STDOUT, $line . "\n");
    if ($OUTFILE !== '') {
        file_put_contents($OUTFILE, $line . "\n", FILE_APPEND);
    }
    $kinds = [];
    foreach ($row['requests_by_kind'] ?? [] as $k => $v) {
        $kinds[] = "$k=$v";
    }
    fwrite(STDERR, sprintf(
        "  => %s: %.0f ms, %d requests [%s]\n",
        $row['scenario'],
        $row['duration_ms'] ?? ($row['time_to_contacts_blocking_ms'] ?? 0),
        $row['requests'] ?? 0,
        implode(', ', $kinds)
    ));
}

function server_mutate(string $adminBase, array $spec): array
{
    return bench_admin($adminBase, '/__admin/mutate', $spec);
}

/**
 * Runs a resync and collects timing + mock-server request statistics.
 * Only meaningful for --server=mock (the real server has no accessible request log).
 */
function bench_sync(string $abookId, string $davLog): array
{
    // Delta-based counting: the mock is private per run, so its log accumulates; only count
    // entries added by this sync call.
    $before = is_file($davLog) ? count(file($davLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;

    $abMgr = new \MStilkerich\RCMCardDAV\Frontend\AddressbookManager();
    $abook = $abMgr->getAddressbook($abookId);

    $t0 = hrtime(true);
    $dur = $abook->resync();
    $t1 = hrtime(true);

    $lines = is_file($davLog) ? array_slice(file($davLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), $before) : [];
    $requests = 0;
    $byKind = [];
    $bytes = 0;
    foreach ($lines as $line) {
        $e = json_decode($line, true);
        if (!is_array($e)) {
            continue;
        }
        $requests++;
        $kind = $e['method'];
        if ($kind === 'REPORT') {
            $kind = 'report:' . ($e['report'] ?? 'unknown');
        } elseif ($kind === 'PROPFIND') {
            $kind = 'propfind:' . ($e['depth'] ?? '0');
        }
        $byKind[$kind] = ($byKind[$kind] ?? 0) + 1;
        $bytes += (int) ($e['resp_len'] ?? 0);
        if (($e['status'] ?? 200) >= 400) {
            fwrite(STDERR, sprintf("  !! mock request %s %s -> %s %s\n",
                $e['method'], $e['path'], $e['status'], substr($e['resp_head'] ?? '', 0, 150)));
        }
    }

    return [
        'duration_ms' => round(($t1 - $t0) / 1e6, 1),
        'duration_sec_plugin' => $dur,
        'requests' => $requests,
        'requests_by_kind' => $byKind,
        'resp_bytes' => $bytes,
    ];
}

foreach ($scenarios as $scenario) {
    fwrite(STDERR, sprintf(
        "== scenario %s (server=%s contacts=%d latency=%dms card-latency=%dms mode=%s multiget=%d parallel=%d)\n",
        $scenario, $SERVER, $CONTACTS, $LATENCY, $CARD_LATENCY, $MODE, $MULTIGET, $PARALLEL));

    $results = [];
    for ($run = 1; $run <= $RUNS; $run++) {
        // Fresh environment per run
        @unlink($sqliteFile);
        @unlink($pluginLog);

        // --- server setup ---
        $mock = null;
        if ($SERVER === 'mock') {
            $mockEnv = [
                // NOTE: env values must not be empty strings (they get dropped by the runtime);
                // '/' makes the mock serve at the root (prefix check: strpos($uri, '/') === 0)
                'MOCK_DAV_PREFIX' => '/',
                'MOCK_DAV_SUPPORT_SYNCCOLLECTION' => $MODE === 'synccollection' ? '1' : '0',
                // parallel scenario: start with multiget ON for a fast warm-up, then toggle it
                // off via /__admin/set before the measured sync (forces the card-by-card path)
                'MOCK_DAV_SUPPORT_MULTIGET' => $scenario === 'parallel' ? '1' : (string) $MULTIGET,
                'MOCK_DAV_LATENCY_MS' => (string) $LATENCY,
                'MOCK_DAV_CARD_LATENCY_MS' => (string) $CARD_LATENCY,
                'MOCK_DAV_CONTACTS' => (string) $CONTACTS,
            ];
            $mock = bench_start_mock($mockEnv, $scenario . '-' . $run);
            $DAV_BASE = $mock['base'] . '/contacts/';
            $ADMIN_BASE = $mock['base'];
            $davLog = $mock['log'];
        } else {
            // externally managed real server
            $DAV_BASE = rtrim($opts['dav-base'] ?? getenv('REAL_DAV_BASE') ?: 'http://127.0.0.1:8900/addressbooks/bench/bench/', '/');
            $ADMIN_BASE = rtrim($opts['dav-admin-base'] ?? getenv('REAL_DAV_ADMIN') ?: 'http://127.0.0.1:8900', '/');
            $davLog = $TMPDIR . '/dav-unused.jsonl';
        }

        try {
            $ids = bench_init($sqliteFile, $DAV_BASE, $pluginLog);
            $abookId = $ids['abookId'];

            switch ($scenario) {
                case 'full':
                    if ($SERVER === 'mock') {
                        bench_reset_verified($ADMIN_BASE, $DAV_BASE, $CONTACTS);
                    }
                    $r = bench_sync($abookId, $davLog);
                    $r['scenario'] = "full-sync($MODE,multiget=$MULTIGET,lat={$LATENCY}ms,server=$SERVER,run$run)";
                    if ($SERVER === 'mock') {
                        $r['contacts_expected'] = $CONTACTS;
                    }
                    $r['contacts_synced'] = bench_db_count($abookId);
                    $results[] = $r;
                    break;

                case 'incremental':
                    if ($SERVER === 'real') {
                        fwrite(STDERR, "  !! incremental skipped on real server (would mutate contacts)\n");
                        break;
                    }
                    bench_reset_verified($ADMIN_BASE, $DAV_BASE, $CONTACTS);
                    bench_sync($abookId, $davLog); // warm-up (not measured)
                    // mutate: add 5, modify 10, delete 3 (deterministic uids)
                    $modSpec = ['add' => 5, 'modify' => [], 'delete' => []];
                    for ($i = 0; $i < 10; $i++) {
                        $modSpec['modify'][] = ['uid' => 'card-' . (($i * 37) % $CONTACTS) . '.vcf'];
                    }
                    for ($i = 0; $i < 3; $i++) {
                        $modSpec['delete'][] = 'card-' . (($i * 53 + 7) % $CONTACTS) . '.vcf';
                    }
                    $mut = server_mutate($ADMIN_BASE, $modSpec);
                    $r = bench_sync($abookId, $davLog);
                    $r['scenario'] = "incremental($MODE,multiget=$MULTIGET,lat={$LATENCY}ms,run$run)";
                    $r['contacts_expected'] = $CONTACTS + ($mut['added'] ?? 0) - ($mut['deleted'] ?? 0);
                    $r['contacts_synced'] = bench_db_count($abookId);
                    $r['mutate'] = $mut;
                    $results[] = $r;
                    break;

                case 'nochange':
                    if ($SERVER === 'mock') {
                        bench_reset_verified($ADMIN_BASE, $DAV_BASE, $CONTACTS);
                    }
                    bench_sync($abookId, $davLog); // warm-up
                    $r = bench_sync($abookId, $davLog);
                    $r['scenario'] = "nochange($MODE,multiget=$MULTIGET,lat={$LATENCY}ms,server=$SERVER,run$run)";
                    $results[] = $r;
                    break;

                case 'pageload':
                    // Simulates opening the contacts page with a warm cache:
                    //  - "blocking": current behavior, resync before rendering
                    //  - "deferred": render immediately from cache, sync in background
                    if ($SERVER === 'mock') {
                        bench_reset_verified($ADMIN_BASE, $DAV_BASE, $CONTACTS);
                        bench_sync($abookId, $davLog); // warm-up
                        server_mutate($ADMIN_BASE, ['add' => 3, 'modify' => [], 'delete' => []]);
                    } else {
                        // real server: no mutation; warm-up is the first sync
                        bench_sync($abookId, $davLog);
                    }

                    // blocking: addressbook_get hook triggers resync, then page renders
                    $t0 = hrtime(true);
                    $abMgr = new \MStilkerich\RCMCardDAV\Frontend\AddressbookManager();
                    $abook = $abMgr->getAddressbook($abookId);
                    $abook->resync();
                    $abook->list_records();
                    $t1 = hrtime(true);
                    $blocking = round(($t1 - $t0) / 1e6, 1);

                    // deferred: render from cache only
                    $t0 = hrtime(true);
                    $abook2 = $abMgr->getAddressbook($abookId);
                    $abook2->list_records();
                    $t1 = hrtime(true);
                    $deferred = round(($t1 - $t0) / 1e6, 1);

                    // background sync duration (what the user would see as "syncing..." notification)
                    $bg = bench_sync($abookId, $davLog);

                    $results[] = [
                        'scenario' => "pageload($MODE,multiget=$MULTIGET,lat={$LATENCY}ms,server=$SERVER,run$run)",
                        'time_to_contacts_blocking_ms' => $blocking,
                        'time_to_contacts_deferred_ms' => $deferred,
                        'background_sync_ms' => $bg['duration_ms'],
                        'background_requests' => $bg['requests'],
                        'contacts_synced' => bench_db_count($abookId),
                    ];
                    break;

                case 'parallel':
                    if ($SERVER === 'real') {
                        fwrite(STDERR, "  !! parallel skipped on real server (would mutate contacts)\n");
                        break;
                    }
                    // etag-fallback + no multiget + many changed cards + per-card latency:
                    // compare sequential vs parallel card fetching
                    $N = max($CONTACTS, 150);
                    bench_reset_verified($ADMIN_BASE, $DAV_BASE, $N);
                    // fast warm-up sync (multiget still enabled for this phase)
                    bench_sync($abookId, $davLog);
                    // force the measured sync onto the card-by-card path
                    bench_admin($ADMIN_BASE, '/__admin/set?multiget=0');
                    $modSpec = ['add' => 0, 'modify' => [], 'delete' => []];
                    for ($i = 0; $i < 100; $i++) {
                        $modSpec['modify'][] = ['uid' => 'card-' . (($i * 13) % $N) . '.vcf'];
                    }
                    server_mutate($ADMIN_BASE, $modSpec);
                    $r = bench_sync($abookId, $davLog);
                    $r['scenario'] = "parallel-cardfetch(parallel=$PARALLEL,cardlat={$CARD_LATENCY}ms,run$run)";
                    $r['changed_cards'] = 100;
                    $results[] = $r;
                    break;

                default:
                    fwrite(STDERR, "Unknown scenario: $scenario\n");
                    exit(1);
            }
        } finally {
            if ($mock !== null) {
                bench_stop_mock($mock);
            }
        }
    }

    foreach ($results as $r) {
        emit($r);
    }
}

fwrite(STDERR, "Bench complete.\n");
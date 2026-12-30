<?php

/**
 * Real-server benchmark runner: manages a sabre/dav 4.7.1 CardDAV container via
 * Testcontainers-PHP (podman/docker socket), runs the benchmark scenarios against
 * it, and appends results to the output file.
 *
 * Usage:
 *   php real-run.php --latency=0 --contacts=500 --scenarios=full,incremental,nochange,pageload,parallel --out=results/all.jsonl
 *
 * Environment:
 *   REAL_DAV_IMAGE  image to use (default localhost/rcbench-real-dav)
 *   DOCKER_HOST     container runtime socket (auto-detected: podman, then docker)
 */

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Testcontainers\Container\GenericContainer;
use Testcontainers\Wait\WaitForHttp;

$opts = getopt('', ['latency:', 'contacts:', 'scenarios:', 'out:', 'keep-container:', 'image:']);

$LATENCY = (int) ($opts['latency'] ?? 0);
$CONTACTS = (int) ($opts['contacts'] ?? 500);
$SCENARIOS = array_map('trim', explode(',', $opts['scenarios'] ?? 'full,incremental,nochange,pageload'));
$OUTFILE = $opts['out'] ?? '';
$KEEP = (bool) ($opts['keep-container'] ?? false);
$IMAGE = $opts['image'] ?? getenv('REAL_DAV_IMAGE') ?: 'localhost/rcbench-real-dav';

// --- container runtime socket auto-detection ---
foreach (['/run/podman/podman.sock', '/var/run/docker.sock'] as $sock) {
    if (file_exists($sock)) {
        putenv("DOCKER_HOST=unix://$sock");
        fwrite(STDERR, "Using container socket: $sock\n");
        break;
    }
}

// --- start the container ---
fwrite(STDERR, sprintf("Starting %s (latency=%dms, contacts=%d)\n", $IMAGE, $LATENCY, $CONTACTS));
try {
    $container = (new GenericContainer($IMAGE))
        ->withName('rcbench-real-' . getmypid())
        ->withEnvironment([
            'SABRE_LATENCY_MS' => (string) $LATENCY,
            'SEED_CONTACTS' => (string) $CONTACTS,
        ])
        ->withExposedPorts(8900)
        ->withWait((new WaitForHttp(8900, 90000, 500))->withPath('/__admin/state'))
        ->start();
} catch (Throwable $e) {
    fwrite(STDERR, "Container start failed: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Hint: build the image first: podman build -t localhost/rcbench-real-dav " . __DIR__ . "/real-dav\n");
    exit(1);
}

$host = $container->getHost();
$port = $container->getMappedPort(8900);
$serverBase = "http://$host:$port";
// On this server the addressbook collection lives at /addressbooks/{principal}/{uri}/
$abookUrl = $serverBase . '/addressbooks/bench/bench/';
fwrite(STDERR, "Container ready at $serverBase (addressbook: $abookUrl)\n");

// Sanity check the server
$state = @json_decode((string) @file_get_contents($serverBase . '/__admin/state'), true);
if (!is_array($state)) {
    fwrite(STDERR, "Admin endpoint not reachable at $serverBase\n");
    $container->stop();
    exit(1);
}
fwrite(STDERR, sprintf("Server state: version=%s active=%s\n", $state['version'] ?? '?', $state['active'] ?? '?'));

$runPhp = __DIR__ . '/run.php';
$failed = 0;

try {
    foreach ($SCENARIOS as $scen) {
        // Scale the scenario load sensibly with latency: full syncs of 500 cards at 500ms
        // per request would take minutes; keep full syncs to low-latency runs.
        if ($scen === 'full' && $LATENCY > 50) {
            fwrite(STDERR, "-- skipping full scenario at latency {$LATENCY}ms (too slow); covered at lower latencies\n");
            continue;
        }

        $parallels = [$scen === 'parallel' ? 0 : null, $scen === 'parallel' ? 1 : null];
        $parallels = array_filter($parallels, fn($v) => $v !== null);
        if ($parallels === []) {
            $parallels = [null];
        }

        foreach ($parallels as $par) {
            $cmd = sprintf(
                'php %s --server=real --scenario=%s --latency=%d --contacts=%d%s --dav-base=%s --dav-admin-base=%s --out=%s',
                escapeshellarg($runPhp),
                escapeshellarg($scen),
                $LATENCY,
                $CONTACTS,
                $par !== null ? ' --parallel=' . $par : '',
                escapeshellarg($abookUrl),
                escapeshellarg($serverBase),
                escapeshellarg($OUTFILE)
            );
            fwrite(STDERR, sprintf("-- %s %s\n", $scen, $par !== null ? "(parallel=$par)" : ''));
            passthru($cmd . ' 2>>' . escapeshellarg($OUTFILE . '.log'), $rc);
            if ($rc !== 0) {
                $failed++;
                fwrite(STDERR, "   !! scenario $scen failed (rc=$rc)\n");
            }
        }
    }
} finally {
    if (!$KEEP) {
        $container->stop();
        fwrite(STDERR, "Container stopped.\n");
    } else {
        fwrite(STDERR, "Container kept running (id " . $container->getId() . ").\n");
    }
}

fwrite(STDERR, sprintf("Real-server bench complete (%d failures).\n", $failed));
exit($failed > 0 ? 1 : 0);
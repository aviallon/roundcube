<?php

/**
 * Integration check for the RCMCardDAV deferred-sync mode (unit-level, no IMAP, no browser).
 *
 * Instantiates the actual carddav plugin class directly (bypassing Roundcube's full request
 * pipeline, which needs IMAP), seeds a warm cache, mutates the DAV server, then verifies:
 *   1. getAddressbook() does NOT resync in deferred mode with a non-empty cache
 *   2. actionDeferredSync() performs the sync and the DB catches up
 *   3. blocking mode (control) still syncs synchronously
 *
 * The full HTTP/plugin-API wiring is covered separately by the routing smoke test
 * (plugin loads, action dispatches, auth-gated) and code review.
 *
 * Run: php deferred-check.php
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use MStilkerich\RCMCardDAV\Config;
use MStilkerich\Tests\RCMCardDAV\RcmAdapterStub;

$CONTACTS = 500;

$mock = bench_start_mock([
    'MOCK_DAV_PREFIX' => '/',
    'MOCK_DAV_SUPPORT_SYNCCOLLECTION' => '1',
    'MOCK_DAV_SUPPORT_MULTIGET' => '1',
    'MOCK_DAV_LATENCY_MS' => '20',
    'MOCK_DAV_CONTACTS' => (string) $CONTACTS,
], 'deferred-check');

$sqliteFile = sys_get_temp_dir() . '/rcbench-deferred.sqlite';
$pluginLog = sys_get_temp_dir() . '/rcbench-deferred-plugin.jsonl';
$davLog = $mock['log'];

@unlink($sqliteFile);
@unlink($pluginLog);

function count_log(string $file): int
{
    return is_file($file) ? count(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
}

function log_since(string $file, int $before): array
{
    if (!is_file($file)) {
        return [];
    }
    return array_slice(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), $before);
}

$failures = 0;
function check(bool $cond, string $what): void
{
    global $failures;
    if ($cond) {
        echo "  PASS: $what\n";
    } else {
        echo "  FAIL: $what\n";
        $failures++;
    }
}

try {
    // --- warm cache: full sync ---
    bench_reset_verified($mock['base'], $mock['base'] . '/contacts/', $CONTACTS);
    $ids = bench_init($sqliteFile, $mock['base'] . '/contacts/', $pluginLog);
    $abookId = $ids['abookId'];
    $abMgr = new \MStilkerich\RCMCardDAV\Frontend\AddressbookManager();
    $abook = $abMgr->getAddressbook($abookId);
    $abook->resync();
    check(bench_db_count($abookId) === $CONTACTS, "warm cache has $CONTACTS contacts");

    // --- mutate server: +3 cards ---
    $mut = bench_admin($mock['base'], '/__admin/mutate', ['add' => 3, 'modify' => [], 'delete' => []]);
    check(($mut['added'] ?? 0) === 3, 'server mutated (+3)');

    // Force the resync to be due (the bench config uses a huge refresh_time)
    $abMgr->updateAddressbook($abookId, ['last_updated' => '0']);

    // --- plugin instance (direct construction; rcube_plugin ctor needs api->dir/url) ---
    $fakeApi = new class {
        public $dir = '/home/pi/workspace/roundcube-experiments/rcmcarddav/';
        public $url = '/plugins/carddav/';
    };
    $plugin = new carddav($fakeApi);

    // rc adapter: the bench bootstrap installed RcmAdapterStub via Config::$inst->rc()
    $stub = Config::inst()->rc();
    check($stub instanceof RcmAdapterStub, 'roundcube adapter stub active');

    // --- 1. deferred mode: getAddressbook must NOT resync ---
    Config::inst()->admPrefs()->syncMode = 'deferred';
    $before = count_log($davLog);
    $p = $plugin->getAddressbook(['id' => 'carddav_' . $abookId]);
    $requestsDuringPage = count_log($davLog) - $before;
    check(isset($p['instance']), 'addressbook instance returned');
    check($requestsDuringPage === 0, "deferred mode issued no sync requests during page load (got $requestsDuringPage)");

    // --- 2. background sync via the action ---
    $stub->postInputs['abookid'] = (string) $abookId; // RcmAdapterStub reads postInputs, not $_POST
    $stubReflection = new ReflectionClass($stub);
    $shownProp = $stubReflection->getProperty('shownMessages');
    $shownProp->setAccessible(true);
    $beforeShown = count($shownProp->getValue($stub));
    $before = count_log($davLog);
    try {
        $plugin->actionDeferredSync();
    } catch (Throwable $e) {
        echo "  note: actionDeferredSync threw: " . $e->getMessage() . "\n";
    }
    $syncRequests = log_since($davLog, $before);
    check(count($syncRequests) > 0, 'actionDeferredSync performed DAV requests (' . count($syncRequests) . ')');
    check(bench_db_count($abookId) === $CONTACTS + 3, 'local DB caught up with server (' . bench_db_count($abookId) . ')');
    $newMessages = array_slice($shownProp->getValue($stub), $beforeShown);
    $okMsg = false;
    foreach ($newMessages as [$mType, $m]) {
        if ($mType === 'notice' && str_contains($m, 'DeferredSync_msg_ok')) {
            $okMsg = true;
        }
    }
    check($okMsg, 'success message queued (DeferredSync_msg_ok)');

    // --- 3. blocking mode (control): syncs synchronously ---
    Config::inst()->admPrefs()->syncMode = 'blocking';
    $abMgr->updateAddressbook($abookId, ['last_updated' => '0']); // make due again
    $before = count_log($davLog);
    $p2 = $plugin->getAddressbook(['id' => 'carddav_' . $abookId]);
    $blockingRequests = count_log($davLog) - $before;
    check($blockingRequests > 0, "blocking mode synced during page load ($blockingRequests requests)");
    check(bench_db_count($abookId) === $CONTACTS + 3, 'blocking sync left DB consistent');
} catch (Throwable $e) {
    echo "  FATAL: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    echo substr($e->getTraceAsString(), 0, 800) . "\n";
    $failures++;
} finally {
    bench_stop_mock($mock);
    @unlink($sqliteFile);
    @unlink($pluginLog);
}

echo $failures === 0 ? "\nDEFERRED-SYNC CHECK: ALL PASS\n" : "\nDEFERRED-SYNC CHECK: $failures FAILURES\n";
exit($failures === 0 ? 0 : 1);
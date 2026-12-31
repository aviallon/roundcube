<?php

/**
 * Bootstrap for the Roundcube CardDAV benchmark harness.
 *
 * Sets up a Roundcube + RCMCardDAV environment backed by a fresh SQLite database,
 * exactly like the RCMCardDAV unit tests do, but with a configurable DAV server
 * (the mock-dav.php server) and a file-based request log.
 */

declare(strict_types=1);

// Benchmark helpers resolve some paths relative to the CWD (e.g. RCMCardDAV's TestLogger
// writes testreports/<run>/test.log); run everything from the bench directory.
chdir(__DIR__);
if (!is_dir(__DIR__ . '/testreports/bench')) {
    @mkdir(__DIR__ . '/testreports/bench', 0777, true);
}

// RCMCardDAV's tests/autoload.php immediately requires roundcube's iniset.php via a
// roundcubemail/ symlink next to the plugin; create it before loading anything.
$rcLink = __DIR__ . '/../rcmcarddav/roundcubemail';
if (!file_exists($rcLink) && !is_dir($rcLink)) {
    @symlink('..', $rcLink);
}

// Load Roundcube + RCMCardDAV autoloading first (tests/autoload.php requires iniset.php)
require_once __DIR__ . '/../rcmcarddav/tests/autoload.php';

use MStilkerich\Tests\RCMCardDAV\{TestInfrastructure, TestLogger, RcmAdapterStub};
use MStilkerich\RCMCardDAV\{Config, Db\Database, Frontend\AddressbookManager, Frontend\AdminSettings};
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

const BENCH_ROOT = __DIR__ . '/..';

$GLOBALS['TEST_TESTRUN'] = 'bench';

/**
 * PSR-3 logger that appends structured entries to a JSONL file and optionally echoes to stderr.
 */
final class BenchLogger extends AbstractLogger
{
    public function __construct(private string $file, private bool $echo = false)
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $entry = [
            't' => microtime(true),
            'level' => (string) $level,
            'msg' => (string) $message,
        ];
        // keep the log compact but informative
        $interesting = [];
        foreach ($context as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $interesting[$k] = $v;
            }
        }
        if ($interesting !== []) {
            $entry['ctx'] = $interesting;
        }
        $fh = fopen($this->file, 'a');
        if ($fh !== false) {
            fwrite($fh, json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n");
            fclose($fh);
        }
        if ($this->echo && in_array($level, [LogLevel::ERROR, LogLevel::WARNING], true)) {
            fwrite(STDERR, sprintf("[%s] %s %s\n", $level, $message, json_encode($interesting)));
        }
    }
}

/**
 * Initializes the full plugin environment against a fresh SQLite database.
 *
 * @param string $sqliteFile Path of the (fresh) SQLite database file
 * @param string $davBase    Base URL of the mock DAV server, e.g. http://127.0.0.1:8899/dav
 * @param string $logFile    Path of the plugin log (JSONL)
 * @return array{accountId: string, abookId: string}
 */
function bench_init(string $sqliteFile, string $davBase, string $logFile): array
{
    // Initialize the carddavclient library config (required before any library call)
    if (!isset(\MStilkerich\CardDavClient\Config::$logger)) {
        \MStilkerich\CardDavClient\Config::init(null, null);
    }

    // Fresh database
    if (file_exists($sqliteFile)) {
        unlink($sqliteFile);
    }
    $dsn = 'sqlite:' . $sqliteFile;
    $rcDsn = 'sqlite:////' . $sqliteFile; // roundcube sqlite driver expects 4 slashes for absolute paths
    $rc = rcube::get_instance();
    $rc->config->set('db_dsnw', $rcDsn, false);
    $rc->config->set('db_prefix', '', false);

    $_SESSION['user_id'] = '1';
    $_SESSION['username'] = 'bench@example.com';

    // Roundcube core schema (carddav_accounts has a FK to users) - apply via raw PDO
    $rcSql = file_get_contents(BENCH_ROOT . '/SQL/sqlite.initial.sql');
    if ($rcSql === false) {
        throw new RuntimeException("Cannot read roundcube SQL/sqlite.initial.sql at " . BENCH_ROOT . '/SQL/sqlite.initial.sql');
    }
    $setupPdo = new PDO($dsn);
    $setupPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $setupPdo->exec($rcSql);
    $setupPdo->exec("INSERT INTO users (user_id, username, mail_host, created) VALUES (1, 'bench@example.com', 'localhost', '2026-01-01 00:00:00')");
    unset($setupPdo);

    $dbh = rcube_db::factory($rcDsn);
    $logger = new BenchLogger($logFile, true);
    $db = new Database($logger, $dbh);
    $db->checkMigrations('', BENCH_ROOT . '/rcmcarddav/dbmigrations');

    // Config::inst() builds itself from rcube config; TestInfrastructure::init() sets the singleton
    TestInfrastructure::init($db);
    // Swap in our file logger + a roundcube adapter stub (Config::__construct ignores extra ctor args)
    $inst = Config::inst();
    $ref = new ReflectionClass($inst);
    foreach (['logger', 'httpLogger'] as $prop) {
        $p = $ref->getProperty($prop);
        $p->setAccessible(true);
        $p->setValue($inst, new BenchLogger($logFile, false));
    }
    // Benchmark-only admin settings: allow the local mock DAV server (default policy blocks internal IPs)
    $p = $ref->getProperty('admPrefs');
    $p->setAccessible(true);
    $p->setValue($inst, new AdminSettings(__DIR__ . '/allow-local.inc.php', new BenchLogger($logFile, false), new BenchLogger($logFile, false)));
    $inst->rc(new RcmAdapterStub());

    // Create account + addressbook pointing at the configured DAV server.
    // Credentials come from RCBENCH_DAV_USER/RCBENCH_DAV_PASS (never hardcoded/committed);
    // default bench/bench only works against the local mock.
    $davUser = getenv('RCBENCH_DAV_USER') ?: 'bench';
    $davPass = getenv('RCBENCH_DAV_PASS') ?: 'bench';
    $abMgr = new AddressbookManager();
    $accountId = $abMgr->insertAccount([
        'accountname' => 'bench',
        'username' => $davUser,
        'password' => $davPass,
    ]);
    $abookId = $abMgr->insertAddressbook([
        'account_id' => $accountId,
        'name' => 'Bench Addressbook',
        'url' => $davBase, // full collection URL, as provided by the caller
        'sync_token' => '',
        'refresh_time' => '999999999', // never auto-resync; the bench syncs explicitly
        'active' => '1',
        'readonly' => '0',
        'use_categories' => '1',
    ]);

    return ['accountId' => $accountId, 'abookId' => $abookId];
}

/** Counts contacts currently in the local Roundcube DB. */
function bench_db_count(string $abookId): int
{
    $db = Config::inst()->db();
    $rows = $db->get(['abook_id' => $abookId], ['id'], 'contacts');
    return count($rows);
}

/** Fetches a single contact row by UID from the local DB. */
function bench_db_get_by_uid(string $abookId, string $uid): ?array
{
    $db = Config::inst()->db();
    $rows = $db->get(['abook_id' => $abookId, 'uri' => $uid], [], 'contacts');
    return $rows[0] ?? null;
}

/** Mock-server admin helpers (called over HTTP). */
function bench_admin(string $davBase, string $path, ?array $body = null): array
{
    $url = $davBase . $path;
    $opts = ['http' => ['header' => "Content-Type: application/json\r\n", 'ignore_errors' => true]];
    if ($body !== null) {
        $opts['http']['content'] = json_encode($body);
        $opts['http']['method'] = 'POST';
    }
    $ctx = stream_context_create($opts);
    $resp = @file_get_contents($url, false, $ctx);
    $json = json_decode((string) $resp, true);
    return is_array($json) ? $json : ['raw' => (string) $resp];
}

/**
 * Starts a private mock DAV server instance (unique state/log files, random port).
 *
 * @return array{pid: int, port: int, base: string, state: string, log: string}
 */
function bench_start_mock(array $env, string $tag): array
{
    $port = 0;
    for ($try = 0; $try < 30; $try++) {
        $candidate = 9100 + random_int(0, 799);
        $sock = @fsockopen('127.0.0.1', $candidate, $errno, $errstr, 0.2);
        if (!$sock) {
            $port = $candidate;
            break;
        }
        fclose($sock);
    }
    if ($port === 0) {
        throw new RuntimeException("No free port found for mock server");
    }

    $state = sys_get_temp_dir() . "/rcbench-mock-$tag.sqlite";
    $log = sys_get_temp_dir() . "/rcbench-mock-$tag.jsonl";
    $srvLog = sys_get_temp_dir() . "/rcbench-mock-$tag-server.log";
    @unlink($state);
    @unlink($log);
    @unlink($srvLog);

    $cmdline = sprintf('php -S 127.0.0.1:%d %s/mock-dav.php', $port, escapeshellarg(__DIR__));
    $descriptors = [
        1 => ['file', $srvLog, 'a'],
        2 => ['file', $srvLog, 'a'],
    ];
    $env = $env + [
        'MOCK_DAV_STATE' => $state,
        'MOCK_DAV_LOG' => $log,
        'PHP_CLI_SERVER_WORKERS' => '8',
    ];
    $proc = @proc_open($cmdline, $descriptors, $pipes, __DIR__, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException("Failed to start mock server (proc_open): " . @file_get_contents($srvLog));
    }
    $status = proc_get_status($proc);
    $pid = (int) $status['pid'];
    if ($pid <= 0 || $status['running'] === false) {
        throw new RuntimeException("Failed to start mock server: " . @file_get_contents($srvLog));
    }

    $base = "http://127.0.0.1:$port";
    // wait until the admin endpoint answers
    for ($i = 0; $i < 100; $i++) {
        $st = bench_admin($base, '/__admin/state');
        if (isset($st['version'])) {
            return ['pid' => $pid, 'port' => $port, 'base' => $base, 'state' => $state, 'log' => $log];
        }
        usleep(200000);
    }
    // cleanup on failure
    posix_kill($pid, SIGKILL);
    throw new RuntimeException("Mock server did not become ready: " . @file_get_contents($srvLog));
}

function bench_stop_mock(array $mock): void
{
    if (!empty($mock['pid'])) {
        @posix_kill($mock['pid'], SIGKILL);
        // kill any remaining workers of the php -S process group
        @shell_exec(sprintf('pkill -P %d 2>/dev/null; pkill -f "php -S 127.0.0.1:%d" 2>/dev/null', $mock['pid'], $mock['port']));
    }
    // Preserve the request log for debugging (rename to a .keep file); drop the state db
    if (!empty($mock['log']) && is_file($mock['log'])) {
        $tag = basename($mock['log'], '.jsonl');
        @rename($mock['log'], __DIR__ . '/.keep-' . $tag . '.jsonl');
    }
    if (!empty($mock['state'])) {
        @unlink($mock['state']);
    }
}

/**
 * Resets the DAV server and verifies the seed took effect; retries once on mismatch.
 */function bench_reset_verified(string $adminBase, string $davBase, int $contacts): array
{
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        bench_admin($adminBase, '/__admin/reset?contacts=' . $contacts);
        $st = bench_admin($adminBase, '/__admin/state');
        if (($st['active'] ?? 0) >= $contacts) {
            return $st;
        }
        if ($attempt === 2) {
            throw new RuntimeException(sprintf("DAV server seed failed: expected %d contacts, got %s", $contacts, json_encode($st)));
        }
        usleep(500000);
    }
    return [];
}
<?php

/**
 * Router script for the real sabre/dav CardDAV server container.
 *
 * - Injects configurable artificial latency (SABRE_LATENCY_MS) into every request.
 * - Serves a small admin API (reset/state/mutate) for the benchmark harness.
 * - Otherwise dispatches to a full sabre/dav server (CardDAV + DAVACL + Sync plugins),
 *   wired exactly like the official sabre/dav examples/addressbookserver.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/init-db.php';

// --- artificial latency (simulates a slow server) ---
$latencyMs = (int) (getenv('SABRE_LATENCY_MS') ?: 0);
if ($latencyMs > 0) {
    usleep($latencyMs * 1000);
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// --- benchmark admin API ---
if (strpos($uri, '/__admin/') === 0) {
    header('Content-Type: application/json');
    try {
        if ($uri === '/__admin/reset') {
            $n = isset($_GET['contacts']) ? (int) $_GET['contacts'] : (int) (getenv('SEED_CONTACTS') ?: 500);
            seed_db($n);
            echo json_encode(['reset' => true, 'contacts' => $n]);
            return;
        }
        if ($uri === '/__admin/state') {
            $pdo = new PDO('sqlite:' . DAV_DB_FILE);
            echo json_encode(seed_state($pdo));
            return;
        }
        if ($uri === '/__admin/mutate' && $method === 'POST') {
            $pdo = new PDO('sqlite:' . DAV_DB_FILE);
            $body = json_decode(file_get_contents('php://input') ?: '', true);
            if (!is_array($body)) {
                http_response_code(400);
                echo json_encode(['error' => 'invalid JSON']);
                return;
            }
            echo json_encode(seed_mutate($pdo, $body));
            return;
        }
        http_response_code(404);
        echo json_encode(['error' => 'unknown admin endpoint']);
        return;
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
        return;
    }
}

// --- real sabre/dav server ---
require_once __DIR__ . '/vendor/autoload.php';

$pdo = new PDO('sqlite:' . DAV_DB_FILE);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$authBackend = new Sabre\DAV\Auth\Backend\PDOBasicAuth($pdo, ['digestColumn' => 'digest']);
$principalBackend = new Sabre\DAVACL\PrincipalBackend\PDO($pdo);
$carddavBackend = new Sabre\CardDAV\Backend\PDO($pdo);

$nodes = [
    new Sabre\DAVACL\PrincipalCollection($principalBackend),
    new Sabre\CardDAV\AddressBookRoot($principalBackend, $carddavBackend),
];

$server = new Sabre\DAV\Server($nodes);
$server->setBaseUri('/');

$server->addPlugin(new Sabre\DAV\Auth\Plugin($authBackend));
$server->addPlugin(new Sabre\CardDAV\Plugin());
$server->addPlugin(new Sabre\DAVACL\Plugin());
$server->addPlugin(new Sabre\DAV\Sync\Plugin());

$server->start();
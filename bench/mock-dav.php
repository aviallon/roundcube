<?php

/**
 * Mock CardDAV server for Roundcube performance benchmarks.
 *
 * Intended to be started with the PHP built-in web server:
 *   MOCK_DAV_STATE=/tmp/dav.sqlite MOCK_DAV_LOG=/tmp/dav.jsonl \
 *   PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8899 mock-dav.php
 *
 * Environment variables:
 *   MOCK_DAV_PREFIX              Path prefix the DAV tree is mounted at (default /dav)
 *   MOCK_DAV_LATENCY_MS          Artificial latency added to every request (default 0)
 *   MOCK_DAV_CARD_LATENCY_MS     Additional latency added to card GET responses (default 0)
 *   MOCK_DAV_SUPPORT_SYNCCOLLECTION  "1" (default) or "0"
 *   MOCK_DAV_SUPPORT_MULTIGET        "1" (default) or "0"
 *   MOCK_DAV_CONTACTS            Number of contacts to seed on reset (default 500)
 *   MOCK_DAV_LOG                 JSONL file to log every request to
 *   MOCK_DAV_STATE               SQLite file used for persistent server state
 *
 * Admin endpoints (not part of DAV):
 *   GET  /__admin/reset?contacts=N   Re-seed the server state
 *   POST /__admin/mutate             JSON body {"add":N,"modify":[{"uid":..,"append":".."}],"delete":["uid",..]}
 *   GET  /__admin/state              JSON state summary
 *
 * The server implements the subset of CardDAV/WebDAV that the mstilkerich/carddavclient library
 * uses: PROPFIND (Depth 0/1), REPORT sync-collection (RFC 6578), REPORT addressbook-multiget
 * (RFC 6352), GET address objects (with ETag), PUT/DELETE.
 */

declare(strict_types=1);

const NSDAV = 'DAV:';
const NSCARDDAV = 'urn:ietf:params:xml:ns:carddav';
const NSCS = 'http://calendarserver.org/ns/';

function dav_env(string $name, string $default): string
{
    $v = getenv($name);
    // getenv() returns false only when the variable is unset; an empty-string value is intentional
    return $v === false ? $default : $v;
}

function dav_int(string $name, int $default): int
{
    return (int) dav_env($name, (string) $default);
}

function dav_lat(): void
{
    $ms = dav_int('MOCK_DAV_LATENCY_MS', 0);
    if ($ms > 0) {
        usleep($ms * 1000);
    }
}

function dav_card_lat(): void
{
    $ms = dav_int('MOCK_DAV_CARD_LATENCY_MS', 0);
    if ($ms > 0) {
        usleep($ms * 1000);
    }
}

function dav_log(array $entry): void
{
    $file = dav_env('MOCK_DAV_LOG', '');
    if ($file === '') {
        return;
    }
    $entry['t'] = microtime(true);
    $fh = fopen($file, 'a');
    if ($fh !== false) {
        flock($fh, LOCK_EX);
        fwrite($fh, json_encode($entry) . "\n");
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function dav_state(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $file = dav_env('MOCK_DAV_STATE', sys_get_temp_dir() . '/mock-dav.sqlite');
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('CREATE TABLE IF NOT EXISTS cards (
            uid TEXT PRIMARY KEY,
            vcf TEXT NOT NULL,
            etag TEXT NOT NULL,
            version INTEGER NOT NULL,
            deleted_at INTEGER
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    }
    return $pdo;
}

function dav_meta(string $key, ?string $default = null): ?string
{
    $stmt = dav_state()->prepare('SELECT value FROM meta WHERE key = ?');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? $default : (string) $v;
}

function dav_set_meta(string $key, string $value): void
{
    $stmt = dav_state()->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    $stmt->execute([$key, $value]);
}

function dav_current_version(): int
{
    return (int) dav_meta('version', '0');
}

/** Whether addressbook-multiget is currently supported (admin toggle overrides the env). */
function dav_supports_multiget(): bool
{
    $cfg = dav_meta('cfg_multiget');
    if ($cfg !== null) {
        return $cfg === '1';
    }
    return dav_env('MOCK_DAV_SUPPORT_MULTIGET', '1') === '1';
}

/** Whether sync-collection is currently supported (admin toggle overrides the env). */
function dav_supports_synccollection(): bool
{
    $cfg = dav_meta('cfg_synccollection');
    if ($cfg !== null) {
        return $cfg === '1';
    }
    return dav_env('MOCK_DAV_SUPPORT_SYNCCOLLECTION', '1') === '1';
}

function dav_bump_version(): int
{
    $v = dav_current_version() + 1;
    dav_set_meta('version', (string) $v);
    return $v;
}

/** Deterministic, realistic vCard generator. */
function dav_make_vcard(int $i): string
{
    mt_srand(1000 + $i);
    $firsts = ['Alice', 'Bob', 'Carol', 'David', 'Eve', 'Frank', 'Grace', 'Heidi', 'Ivan', 'Judy',
        'Ken', 'Linda', 'Mallory', 'Niaj', 'Oscar', 'Peggy', 'Quentin', 'Rupert', 'Sybil', 'Trent'];
    $lasts = ['Anderson', 'Brown', 'Clark', 'Davis', 'Evans', 'Foster', 'Garcia', 'Harris', 'Ives', 'Jones',
        'King', 'Lopez', 'Miller', 'Nguyen', 'Ortiz', 'Patel', 'Quinn', 'Roberts', 'Smith', 'Turner'];
    $cities = ['Springfield', 'Riverside', 'Fairview', 'Clinton', 'Greenville', 'Salem', 'Franklin', 'Madison'];
    $fi = $firsts[$i % count($firsts)];
    $li = $lasts[intdiv($i, count($firsts)) % count($lasts)];
    $uid = sprintf('urn:uuid:%04x%04x-0000-4000-8000-%012x', $i * 7919 & 0xffff, ($i * 104729) & 0xffff, $i);
    $cats = (mt_rand(0, 9) < 3) ? 'CATEGORIES:Work,Important' : '';
    $ts = date('Y-m-d\TH:i:s\Z', 1600000000 + $i * 3600);

    $lines = [
        'BEGIN:VCARD',
        'VERSION:4.0',
        "UID:$uid",
        "FN:$fi $li ($i)",
        "N:$li;$fi;;;",
        "EMAIL;TYPE=INTERNET;TYPE=PREF:$fi.$li$i@example.com",
        "TEL;TYPE=CELL:+1-555-01" . sprintf('%02d', $i % 100),
        "ADR;TYPE=HOME:;;" . (100 + $i) . " Main St;" . $cities[$i % count($cities)] . ";NY;10001;USA",
        "ORG:Example Corp. Dept. " . ($i % 20),
        "NOTE:Auto-generated benchmark contact #$i",
        "REV:$ts",
    ];
    if ($cats !== '') {
        array_splice($lines, 10, 0, [$cats]);
    }
    $lines[] = 'END:VCARD';
    return implode("\r\n", $lines) . "\r\n";
}

function dav_seed(int $n): void
{
    $pdo = dav_state();
    $pdo->exec('DELETE FROM cards');
    $pdo->exec('DELETE FROM meta');
    $ins = $pdo->prepare('INSERT INTO cards (uid, vcf, etag, version, deleted_at) VALUES (?, ?, ?, ?, NULL)');
    for ($i = 0; $i < $n; $i++) {
        $v = $i + 1; // each card gets its own version
        $vcf = dav_make_vcard($i);
        $uid = 'card-' . $i . '.vcf';
        $ins->execute([$uid, $vcf, '"' . $v . ':' . md5($vcf) . '"', $v]);
    }
    dav_set_meta('version', (string) $n);
    dav_set_meta('seeded', (string) $n);
}

function dav_send(int $status, string $ctype, string $body): void
{
    global $DAV_RESP_LEN, $DAV_RESP_BODY;
    $DAV_RESP_LEN = strlen($body);
    $DAV_RESP_BODY = $body;
    http_response_code($status);
    header('Content-Type: ' . $ctype);
    header('Content-Length: ' . strlen($body));
    echo $body;
}

$DAV_RESP_LEN = 0;
$DAV_RESP_BODY = '';

function dav_xml_header(): string
{
    return '<?xml version="1.0" encoding="utf-8"?>' . "\n"
        . '<d:multistatus xmlns:d="' . NSDAV . '" xmlns:c="' . NSCARDDAV . '" xmlns:cs="' . NSCS . '">';
}

function dav_xml_footer(): string
{
    return '</d:multistatus>';
}

function dav_propstat(string $href, string $propsXml, string $status = 'HTTP/1.1 200 OK'): string
{
    return "<d:response><d:href>$href</d:href><d:propstat><d:prop>$propsXml</d:prop>"
        . "<d:status>$status</d:status></d:propstat></d:response>";
}

function dav_status_resp(string $href, string $status): string
{
    return "<d:response><d:href>$href</d:href><d:status>$status</d:status></d:response>";
}

function dav_collection_props_xml(bool $includeToken): string
{
    $prefix = dav_env('MOCK_DAV_PREFIX', '/dav');
    $x = '<d:resourcetype><d:collection/><c:addressbook/></d:resourcetype>'
        . '<d:displayname>Bench Addressbook</d:displayname>'
        . '<cs:getctag>' . dav_current_version() . '</cs:getctag>'
        . '<c:addressbook-description>Benchmark addressbook</c:addressbook-description>'
        . '<c:max-resource-size>1048576</c:max-resource-size>';
    if (dav_supports_synccollection() || dav_supports_multiget()) {
        $x .= '<d:supported-report-set>';
        if (dav_supports_synccollection()) {
            $x .= '<d:supported-report><d:report><d:sync-collection/></d:report></d:supported-report>';
        }
        if (dav_supports_multiget()) {
            $x .= '<d:supported-report><d:report><c:addressbook-multiget/></d:report></d:supported-report>';
        }
        $x .= '</d:supported-report-set>';
    }
    if ($includeToken) {
        $x .= '<d:sync-token>v' . dav_current_version() . '</d:sync-token>';
    }
    return $x;
}

/** Absolute href of the collection as seen by the client (matches the request path). */
function dav_collection_href(): string
{
    $prefix = rtrim(dav_env('MOCK_DAV_PREFIX', '/dav'), '/');
    return ($prefix === '' ? '' : $prefix) . '/contacts/';
}

/** Parse the body of a sync-collection REPORT. Returns [syncToken, limit]. */
function dav_parse_sync_request(string $body): array
{
    $token = '';
    $limit = 0;
    // the client library uses DAV:-prefixed element names; match any prefix
    if (preg_match('/<[\w:-]*sync-token>([^<]*)<\/[\w:-]*sync-token>/', $body, $m)) {
        $token = trim($m[1]);
    }
    if (preg_match('/<[\w:-]*nresults>(\d+)<\/[\w:-]*nresults>/', $body, $m)) {
        $limit = (int) $m[1];
    }
    return [$token, $limit];
}

function dav_handle_sync_collection(): void
{
    $body = file_get_contents('php://input') ?: '';
    [$prevToken, $limit] = dav_parse_sync_request($body);
    $prevVer = preg_match('/^v(\d+)$/', $prevToken, $m) ? (int) $m[1] : 0;
    $curVer = dav_current_version();

    $pdo = dav_state();
    // changed cards (added or modified) after prev version, oldest first
    $stmt = $pdo->prepare('SELECT uid, etag, version FROM cards WHERE deleted_at IS NULL AND version > ? ORDER BY version, uid');
    $stmt->execute([$prevVer]);
    $changes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // deleted cards after prev version
    $stmt = $pdo->prepare('SELECT uid FROM cards WHERE deleted_at IS NOT NULL AND deleted_at > ? ORDER BY deleted_at, uid');
    $stmt->execute([$prevVer]);
    $deletes = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'uid');

    $total = count($changes) + count($deletes);
    $truncated = false;
    $newTokenVer = $curVer;

    if ($limit > 0 && $total > $limit) {
        // process the first $limit changes (deletes are cheap, take them first)
        $takeDel = array_splice($changes, 0, max(0, min($limit, count($changes))));
        $deletes = array_slice($deletes, 0, max(0, $limit - count($takeDel)));
        $changes = array_slice($changes, 0, max(0, $limit - count($deletes)));
        $truncated = true;
        // token after the batch we just reported: highest version included
        $maxV = $prevVer;
        foreach (array_merge($changes, $deletes) as $c) {
            if (isset($c['version'])) {
                $maxV = max($maxV, (int) $c['version']);
            }
        }
        $newTokenVer = $maxV;
    }

    $xml = dav_xml_header();
    // Collection response: new sync token. NOTE: sync-collection hrefs are used verbatim by the
    // client (no resolution against the base URL), so they must be full paths.
    $colHref = dav_collection_href();
    $xml .= dav_propstat($colHref, '<d:sync-token>v' . $newTokenVer . '</d:sync-token>');
    if ($truncated) {
        $xml .= dav_status_resp($colHref, 'HTTP/1.1 507 Insufficient Storage');
    }
    foreach ($changes as $c) {
        $xml .= dav_propstat($colHref . $c['uid'], '<d:getetag>' . $c['etag'] . '</d:getetag>');
    }
    foreach ($deletes as $uid) {
        $xml .= dav_status_resp($colHref . $uid, 'HTTP/1.1 404 Not Found');
    }
    // RFC 6578: the sync-token is a direct child of the multistatus element, after the responses
    $xml .= '<d:sync-token>v' . $newTokenVer . '</d:sync-token>';
    $xml .= dav_xml_footer();

    dav_send(207, 'application/xml; charset=utf-8', $xml);
}

function dav_handle_multiget(): void
{
    $body = file_get_contents('php://input') ?: '';
    // hrefs may appear with any namespace prefix (d:href, DAV:href, ...)
    preg_match_all('/<[\w:-]*href>([^<]+)<\/[\w:-]*href>/', $body, $hm);
    $hrefs = array_map('trim', $hm[1] ?? []);

    $pdo = dav_state();
    $xml = dav_xml_header();
    foreach ($hrefs as $href) {
        $uid = basename($href);
        $stmt = $pdo->prepare('SELECT vcf, etag FROM cards WHERE uid = ? AND deleted_at IS NULL');
        $stmt->execute([$uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $xml .= dav_propstat(
                $href,
                '<d:getetag>' . $row['etag'] . '</d:getetag>'
                . '<c:address-data>' . htmlspecialchars($row['vcf'], ENT_NOQUOTES | ENT_XML1) . '</c:address-data>'
            );
        } else {
            $xml .= dav_status_resp($href, 'HTTP/1.1 404 Not Found');
        }
    }
    $xml .= dav_xml_footer();
    dav_send(207, 'application/xml; charset=utf-8', $xml);
}

function dav_handle_propfind(string $depth): void
{
    $body = file_get_contents('php://input') ?: '';
    $curVer = dav_current_version();
    $xml = dav_xml_header();

    // The collection itself (href resolved by the client against the request location)
    $xml .= dav_propstat(dav_collection_href(), dav_collection_props_xml($depth !== '1'));

    if ($depth === '1') {
        $pdo = dav_state();
        $stmt = $pdo->query('SELECT uid, etag FROM cards WHERE deleted_at IS NULL ORDER BY uid');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // relative href: resolved by the client against the collection location
            $xml .= dav_propstat($row['uid'], '<d:getetag>' . $row['etag'] . '</d:getetag>');
        }
    }
    $xml .= dav_xml_footer();
    dav_send(207, 'application/xml; charset=utf-8', $xml);
}

function dav_handle_get_card(string $uid): void
{
    dav_card_lat();
    $pdo = dav_state();
    $stmt = $pdo->prepare('SELECT vcf, etag FROM cards WHERE uid = ? AND deleted_at IS NULL');
    $stmt->execute([$uid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        dav_send(404, 'text/plain', "Not Found");
        return;
    }
    $etag = $row['etag'];
    $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
    if ($inm !== '' && trim($inm, '" ') === trim($etag, '" ')) {
        http_response_code(304);
        header('ETag: ' . $etag);
        return;
    }
    header('ETag: ' . $etag);
    dav_send(200, 'text/vcard; charset=utf-8', $row['vcf']);
}

function dav_handle_put_card(string $uid): void
{
    $body = file_get_contents('php://input') ?: '';
    $pdo = dav_state();
    $v = dav_bump_version();
    $etag = '"' . $v . ':' . md5($body) . '"';
    $stmt = $pdo->prepare('INSERT INTO cards (uid, vcf, etag, version, deleted_at) VALUES (?, ?, ?, ?, NULL)
        ON CONFLICT(uid) DO UPDATE SET vcf = excluded.vcf, etag = excluded.etag, version = excluded.version, deleted_at = NULL');
    $stmt->execute([$uid, $body, $etag, $v]);
    header('ETag: ' . $etag);
    dav_send(201, 'text/plain', 'Created');
}

function dav_handle_delete_card(string $uid): void
{
    $pdo = dav_state();
    $v = dav_bump_version();
    $stmt = $pdo->prepare('UPDATE cards SET deleted_at = ? WHERE uid = ? AND deleted_at IS NULL');
    $stmt->execute([$v, $uid]);
    if ($stmt->rowCount() === 0) {
        dav_send(404, 'text/plain', 'Not Found');
        return;
    }
    dav_send(204, 'text/plain', '');
}

function dav_handle_admin(string $path): void
{
    $method = $_SERVER['REQUEST_METHOD'];
    $prefix = dav_env('MOCK_DAV_PREFIX', '/dav');

    if ($path === '/__admin/reset') {
        $n = isset($_GET['contacts']) ? (int) $_GET['contacts'] : dav_int('MOCK_DAV_CONTACTS', 500);
        dav_seed($n);
        dav_send(200, 'application/json', json_encode(['reset' => true, 'contacts' => $n]));
        return;
    }
    if ($path === '/__admin/state') {
        $pdo = dav_state();
        $stmt = $pdo->query('SELECT COUNT(*) FROM cards WHERE deleted_at IS NULL');
        $active = (int) $stmt->fetchColumn();
        $stmt = $pdo->query('SELECT COUNT(*) FROM cards WHERE deleted_at IS NOT NULL');
        $deleted = (int) $stmt->fetchColumn();
        dav_send(200, 'application/json', json_encode([
            'version' => dav_current_version(),
            'active' => $active,
            'deleted' => $deleted,
        ]));
        return;
    }
    if ($path === '/__admin/set') {
        // runtime capability toggle for benchmarks: /__admin/set?multiget=0|1&synccollection=0|1
        $pdo = dav_state();
        $applied = [];
        foreach (['multiget' => 'cfg_multiget', 'synccollection' => 'cfg_synccollection'] as $k => $metaKey) {
            if (isset($_GET[$k]) && in_array($_GET[$k], ['0', '1'], true)) {
                $stmt = $pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
                $stmt->execute([$metaKey, $_GET[$k]]);
                $applied[$k] = $_GET[$k];
            }
        }
        echo json_encode(['applied' => $applied]);
        return;
    }
    if ($path === '/__admin/mutate' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) {
            dav_send(400, 'application/json', json_encode(['error' => 'invalid JSON']));
            return;
        }
        $pdo = dav_state();
        $v = dav_bump_version();
        $added = 0;
        foreach (range(1, (int) ($body['add'] ?? 0)) as $k) {
            // find next free uid
            $i = $pdo->query('SELECT COUNT(*) FROM cards')->fetchColumn() + $added + 1;
            $uid = 'card-new-' . $v . '-' . $k . '.vcf';
            $vcf = dav_make_vcard(90000 + $v * 100 + $k);
            $stmt = $pdo->prepare('INSERT INTO cards (uid, vcf, etag, version, deleted_at) VALUES (?, ?, ?, ?, NULL)');
            $stmt->execute([$uid, $vcf, '"' . $v . ':' . md5($vcf) . '"', $v]);
            $added++;
        }
        $modified = 0;
        foreach ($body['modify'] ?? [] as $m) {
            $uid = $m['uid'] ?? '';
            $stmt = $pdo->prepare('SELECT vcf FROM cards WHERE uid = ? AND deleted_at IS NULL');
            $stmt->execute([$uid]);
            $vcf = $stmt->fetchColumn();
            if ($vcf === false) {
                continue;
            }
            $vcf = str_replace("NOTE:Auto-generated", "NOTE:Modified@$v ", (string) $vcf);
            $etag = '"' . $v . ':' . md5($vcf) . '"';
            $stmt = $pdo->prepare('UPDATE cards SET vcf = ?, etag = ?, version = ? WHERE uid = ?');
            $stmt->execute([$vcf, $etag, $v, $uid]);
            $modified++;
        }
        $deleted = 0;
        foreach ($body['delete'] ?? [] as $uid) {
            $stmt = $pdo->prepare('UPDATE cards SET deleted_at = ? WHERE uid = ? AND deleted_at IS NULL');
            $stmt->execute([$v, $uid]);
            $deleted += $stmt->rowCount();
        }
        dav_send(200, 'application/json', json_encode(['version' => $v, 'added' => $added, 'modified' => $modified, 'deleted' => $deleted]));
        return;
    }
    dav_send(404, 'text/plain', 'Unknown admin endpoint');
}

// ---------------------------------------------------------------------------
// Request routing
// ---------------------------------------------------------------------------

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$prefix = dav_env('MOCK_DAV_PREFIX', '/dav');

$logged = ['method' => $method, 'path' => $uri, 'depth' => $_SERVER['HTTP_DEPTH'] ?? null];

if (strpos($uri, '/__admin/') === 0) {
    dav_lat();
    dav_handle_admin($uri);
    $logged['status'] = http_response_code();
    dav_log($logged);
    return;
}

// strip the mount prefix
if (strpos($uri, $prefix) !== 0) {
    dav_lat();
    dav_send(404, 'text/plain', 'Not Found');
    $logged['status'] = 404;
    dav_log($logged);
    return;
}
// strip the mount prefix and normalize to an absolute path
$path = '/' . ltrim(substr($uri, strlen($prefix)), '/');

if ($path === '/contacts/' || $path === '/contacts') {
    dav_lat();
    if ($method === 'PROPFIND') {
        $depth = $_SERVER['HTTP_DEPTH'] ?? '0';
        dav_handle_propfind($depth === '1' ? '1' : '0');
    } elseif ($method === 'REPORT') {
        $body = file_get_contents('php://input') ?: '';
        $logged['body_head'] = substr(preg_replace('/\s+/', ' ', $body), 0, 300);
        if (strpos($body, 'sync-collection') !== false) {
            $logged['report'] = 'sync-collection';
            if (!dav_supports_synccollection()) {
                dav_send(403, 'text/plain', 'sync-collection not supported');
            } else {
                dav_handle_sync_collection();
            }
        } elseif (strpos($body, 'addressbook-multiget') !== false) {
            $logged['report'] = 'addressbook-multiget';
            if (!dav_supports_multiget()) {
                dav_send(403, 'text/plain', 'addressbook-multiget not supported');
            } else {
                dav_handle_multiget();
            }
        } else {
            $logged['report'] = 'unknown';
            dav_send(415, 'text/plain', 'Unsupported report');
        }
    } elseif ($method === 'OPTIONS') {
        header('Allow: OPTIONS, GET, HEAD, PROPFIND, REPORT, PUT, DELETE');
        dav_send(200, 'text/plain', '');
    } else {
        dav_send(405, 'text/plain', 'Method Not Allowed');
    }
} elseif (preg_match('#^/contacts/([^/]+)$#', $path, $m)) {
    $uid = $m[1];
    dav_lat();
    if ($method === 'GET' || $method === 'HEAD') {
        dav_handle_get_card($uid);
    } elseif ($method === 'PUT') {
        dav_handle_put_card($uid);
    } elseif ($method === 'DELETE') {
        dav_handle_delete_card($uid);
    } else {
        dav_send(405, 'text/plain', 'Method Not Allowed');
    }
} else {
    dav_lat();
    dav_send(404, 'text/plain', 'Not Found');
}

$logged['status'] = http_response_code();
$logged['resp_len'] = $DAV_RESP_LEN ?? 0;
if (($logged['status'] ?? 200) >= 400) {
    // capture the error body for debugging
    $logged['resp_head'] = substr(preg_replace('/\s+/', ' ', $DAV_RESP_BODY ?? ''), 0, 200);
}
dav_log($logged);
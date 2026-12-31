<?php

/**
 * Initializes (rebuilds) the SQLite database of the real sabre/dav CardDAV server
 * and seeds it with deterministic benchmark contacts.
 *
 * Schema follows the official sabre/dav examples (sqlite.*.sql), adapted where needed:
 * the users table uses a password-hash column compatible with Sabre\DAV\Auth\Backend\PDOBasicAuth.
 *
 * Seed semantics mirror Sabre\CardDAV\Backend\PDO:
 *   - etag = md5(carddata) (stored unquoted, quoted on output)
 *   - changes recorded in addressbookchanges at the current synctoken, then synctoken bumped
 *
 * Run standalone to (re)create the DB, or include from server.php for the helper functions.
 */

declare(strict_types=1);

const DAV_DB_FILE = __DIR__ . '/data/db.sqlite';

/** Deterministic, realistic vCard generator (identical to the mock server's). */
function seed_make_vcard(int $i): string
{
    mt_srand(1000 + $i);
    $firsts = ['Alice', 'Bob', 'Carol', 'David', 'Eve', 'Frank', 'Grace', 'Heidi', 'Ivan', 'Judy',
        'Ken', 'Linda', 'Mallory', 'Niaj', 'Oscar', 'Peggy', 'Quentin', 'Rupert', 'Sybil', 'Trent'];
    $lasts = ['Anderson', 'Brown', 'Clark', 'Davis', 'Evans', 'Foster', 'Garcia', 'Harris', 'Ives', 'Jones',
        'King', 'Lopez', 'Miller', 'Nguyen', 'Ortiz', 'Patel', 'Quinn', 'Roberts', 'Smith', 'Turner'];
    $cities = ['Springfield', 'Riverside', 'Fairview', 'Clinton', 'Greenville', 'Salem', 'Franklin', 'Madison'];
    $fi = $firsts[$i % count($firsts)];
    $li = $lasts[intdiv($i, count($firsts)) % count($lasts)];
    $uid = sprintf('urn:uuid:%04x%04x-0000-4000-8000-%012x', ($i * 7919) & 0xffff, ($i * 104729) & 0xffff, $i);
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

function seed_db(int $contacts): PDO
{
    @unlink(DAV_DB_FILE);
    $pdo = new PDO('sqlite:' . DAV_DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');

    // --- schema (adapted from sabre/dav examples/sql/sqlite.*.sql) ---
    $pdo->exec('CREATE TABLE users (
        id integer primary key asc NOT NULL,
        username TEXT NOT NULL UNIQUE,
        digest TEXT NOT NULL
    )');
    $pdo->exec('CREATE TABLE principals (
        id INTEGER PRIMARY KEY ASC NOT NULL,
        uri TEXT NOT NULL UNIQUE,
        email TEXT,
        displayname TEXT
    )');
    $pdo->exec('CREATE TABLE addressbooks (
        id integer primary key asc NOT NULL,
        principaluri text NOT NULL,
        displayname text,
        uri text NOT NULL,
        description text,
        synctoken integer DEFAULT 1 NOT NULL,
        UNIQUE(principaluri, uri)
    )');
    $pdo->exec('CREATE TABLE cards (
        id integer primary key asc NOT NULL,
        addressbookid integer NOT NULL,
        carddata blob,
        uri text NOT NULL,
        lastmodified integer,
        etag text,
        size integer,
        UNIQUE(addressbookid, uri)
    )');
    $pdo->exec('CREATE TABLE addressbookchanges (
        id integer primary key asc NOT NULL,
        uri text,
        synctoken integer NOT NULL,
        addressbookid integer NOT NULL,
        operation integer NOT NULL
    )');
    $pdo->exec('CREATE INDEX addressbookid_synctoken ON addressbookchanges (addressbookid, synctoken)');
    $pdo->exec('CREATE TABLE propertystorage (
        id integer primary key asc NOT NULL,
        path text NOT NULL,
        name text NOT NULL,
        valuetype integer NOT NULL,
        value string
    )');
    $pdo->exec('CREATE UNIQUE INDEX path_property ON propertystorage (path, name)');
    $pdo->exec("CREATE TABLE locks (
        id integer primary key asc NOT NULL,
        owner text,
        timeout integer,
        created integer,
        token text,
        scope integer,
        depth integer,
        uri text
    )");
    $pdo->exec('CREATE INDEX idx_locks_uri ON locks (uri)');

    // --- seed ---
    $pdo->exec("INSERT INTO users (username, digest) VALUES ('bench', '" . password_hash('bench', PASSWORD_DEFAULT) . "')");
    $pdo->exec("INSERT INTO principals (uri, email, displayname) VALUES ('principals/bench', 'bench@example.com', 'Bench User')");
    $pdo->exec("INSERT INTO addressbooks (principaluri, displayname, uri, description, synctoken)
        VALUES ('principals/bench', 'Bench Addressbook', 'bench', 'Benchmark addressbook', 1)");
    $abookId = (int) $pdo->lastInsertId();

    $insCard = $pdo->prepare('INSERT INTO cards (addressbookid, carddata, uri, lastmodified, etag, size) VALUES (?, ?, ?, ?, ?, ?)');
    $insChange = $pdo->prepare('INSERT INTO addressbookchanges (uri, synctoken, addressbookid, operation) VALUES (?, 1, ?, 1)');
    for ($i = 0; $i < $contacts; $i++) {
        $vcf = seed_make_vcard($i);
        $insCard->execute([$abookId, $vcf, 'card-' . $i . '.vcf', 1600000000 + $i * 3600, md5($vcf), strlen($vcf)]);
        $insChange->execute(['card-' . $i . '.vcf', $abookId]);
    }

    return $pdo;
}

/** Apply a mutation exactly like Sabre\CardDAV\Backend\PDO does on create/update/delete. */
function seed_mutate(PDO $pdo, array $spec): array
{
    $abookId = (int) $pdo->query('SELECT id FROM addressbooks WHERE uri = \'bench\'')->fetchColumn();
    $added = $modified = $deleted = 0;

    foreach (range(1, (int) ($spec['add'] ?? 0)) as $k) {
        $uid = 'card-new-' . (time()) . '-' . $k . '-' . $added . '.vcf';
        $vcf = seed_make_vcard(90000 + $added);
        $pdo->prepare('INSERT INTO cards (addressbookid, carddata, uri, lastmodified, etag, size) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$abookId, $vcf, $uid, time(), md5($vcf), strlen($vcf)]);
        // addChange: record at current synctoken, then bump
        $pdo->prepare('INSERT INTO addressbookchanges (uri, synctoken, addressbookid, operation)
            SELECT ?, synctoken, ?, 1 FROM addressbooks WHERE id = ?')->execute([$uid, $abookId, $abookId]);
        $pdo->prepare('UPDATE addressbooks SET synctoken = synctoken + 1 WHERE id = ?')->execute([$abookId]);
        $added++;
    }

    foreach ($spec['modify'] ?? [] as $m) {
        $stmt = $pdo->prepare('SELECT carddata FROM cards WHERE addressbookid = ? AND uri = ?');
        $stmt->execute([$abookId, $m['uid'] ?? '']);
        $vcf = $stmt->fetchColumn();
        if ($vcf === false) {
            continue;
        }
        $vcf = str_replace('NOTE:Auto-generated', 'NOTE:Modified', (string) $vcf);
        $pdo->prepare('UPDATE cards SET carddata = ?, lastmodified = ?, size = ?, etag = ? WHERE addressbookid = ? AND uri = ?')
            ->execute([$vcf, time(), strlen($vcf), md5($vcf), $abookId, $m['uid']]);
        $pdo->prepare('INSERT INTO addressbookchanges (uri, synctoken, addressbookid, operation)
            SELECT ?, synctoken, ?, 2 FROM addressbooks WHERE id = ?')->execute([$m['uid'], $abookId, $abookId]);
        $pdo->prepare('UPDATE addressbooks SET synctoken = synctoken + 1 WHERE id = ?')->execute([$abookId]);
        $modified++;
    }

    foreach ($spec['delete'] ?? [] as $uid) {
        $stmt = $pdo->prepare('DELETE FROM cards WHERE addressbookid = ? AND uri = ?');
        $stmt->execute([$abookId, $uid]);
        if ($stmt->rowCount() === 0) {
            continue;
        }
        $pdo->prepare('INSERT INTO addressbookchanges (uri, synctoken, addressbookid, operation)
            SELECT ?, synctoken, ?, 3 FROM addressbooks WHERE id = ?')->execute([$uid, $abookId, $abookId]);
        $pdo->prepare('UPDATE addressbooks SET synctoken = synctoken + 1 WHERE id = ?')->execute([$abookId]);
        $deleted++;
    }

    return ['added' => $added, 'modified' => $modified, 'deleted' => $deleted];
}

function seed_state(PDO $pdo): array
{
    $active = (int) $pdo->query('SELECT COUNT(*) FROM cards')->fetchColumn();
    $synctoken = (int) $pdo->query('SELECT synctoken FROM addressbooks WHERE uri = \'bench\'')->fetchColumn();
    return ['version' => $synctoken, 'active' => $active, 'deleted' => 0];
}

// Standalone run: (re)create the database
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $n = (int) (getenv('SEED_CONTACTS') ?: 500);
    seed_db($n);
    fwrite(STDERR, sprintf("Initialized real-dav DB with %d contacts\n", $n));
}
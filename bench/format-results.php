<?php
/** Format bench results (JSONL) into a readable table / markdown. */
declare(strict_types=1);

$file = $argv[1] ?? __DIR__ . '/results/all.jsonl';
$format = $argv[2] ?? 'table'; // table | markdown

$rows = [];
$buffer = '';
foreach (file($file, FILE_IGNORE_NEW_LINES) as $l) {
    $buffer .= $l . "\n";
    $r = json_decode($buffer, true);
    if (is_array($r)) {
        $rows[] = $r;
        $buffer = '';
    }
    // guard against runaway buffers
    if (strlen($buffer) > 100000) {
        $buffer = '';
    }
}

function fmt_kinds(array $r): string
{
    if (empty($r['requests_by_kind'])) {
        return '-';
    }
    $parts = [];
    foreach ($r['requests_by_kind'] as $k => $v) {
        $parts[] = "$k:$v";
    }
    return implode(', ', $parts);
}

function ms_of(array $r): float
{
    return (float) ($r['duration_ms'] ?? $r['time_to_contacts_blocking_ms'] ?? 0);
}

if ($format === 'markdown') {
    echo "| Scenario | Time (ms) | Requests | Synced contacts | Request mix |\n";
    echo "|---|---:|---:|---:|---|\n";
    foreach ($rows as $r) {
        printf("| %s | %.0f | %s | %s | %s |\n",
            $r['scenario'], ms_of($r), $r['requests'] ?? '-', $r['contacts_synced'] ?? '-', fmt_kinds($r));
    }
    exit;
}

printf("%-58s %9s %6s %8s  %s\n", 'scenario', 'ms', 'reqs', 'synced', 'request mix');
echo str_repeat('-', 130), "\n";
foreach ($rows as $r) {
    printf("%-58s %9.0f %6s %8s  %s\n",
        $r['scenario'], ms_of($r), $r['requests'] ?? '-', $r['contacts_synced'] ?? '-', substr(fmt_kinds($r), 0, 58));
}
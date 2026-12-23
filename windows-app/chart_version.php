<?php
/**
 * chart_version.php  → upload to windows-app/
 *
 * Two modes:
 *   GET  ?action=poll   → app asks "did anything change?" — reads ONE tiny file, near-zero cost
 *   GET  ?action=bump   → you call this once after finishing an upload — writes the new version
 *
 * No full directory scan on every poll. Fast + cheap on shared hosting.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Where the version token is stored — writable, outside the web root is ideal but this works too
$versionFile = __DIR__ . '/.chart_version';

$action = $_GET['action'] ?? 'poll';

// ── BUMP: called by you (or a deploy script) after uploading files ────────────
if ($action === 'bump') {
    $newV = time() . '-' . bin2hex(random_bytes(4));   // unique every call
    file_put_contents($versionFile, $newV, LOCK_EX);
    echo json_encode(['ok' => true, 'v' => $newV, 'action' => 'bumped']);
    exit;
}

// ── POLL: called by the app every 10 s — just reads one file ─────────────────
if (!file_exists($versionFile)) {
    // First run: create it
    $v = time() . '-init';
    file_put_contents($versionFile, $v, LOCK_EX);
} else {
    $v = trim(file_get_contents($versionFile));
}

echo json_encode(['ok' => true, 'v' => $v]);
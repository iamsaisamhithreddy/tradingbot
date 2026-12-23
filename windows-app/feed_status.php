<?php
/**
 * feed_status.php: candle feed health for the desktop app toolbar
 * URL : https://tradeedify.in/windows-app/feed_status.php?key=APP_KEY
 * source: primary (live) | delayed (primary silent, backup not started yet) | backup | down | closed
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
require __DIR__ . '/config.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');

const TAKEOVER_SEC = 900;   // keep the same as PRIMARY_TIMEOUT_SEC in feed_backup.php

function rj(string $f): array { $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; return is_array($d) ? $d : []; }

$hbFile = null;
foreach (array_filter([
    ($_SERVER['DOCUMENT_ROOT'] ?? '') ? $_SERVER['DOCUMENT_ROOT'] . '/esp_status.json' : '',
    dirname(__DIR__) . '/esp_status.json',
]) as $f) { if (is_file($f)) { $hbFile = $f; break; } }

$now      = time();
$hb       = $hbFile ? rj($hbFile) : [];
$lastSeen = (int)($hb['last_seen'] ?? 0);
$silent   = $lastSeen ? $now - $lastSeen : null;
$bk       = rj(DATA_DIR . '/feed_backup_state.json');
$bkRun    = rj(DATA_DIR . '/feed_status.json');          // written by feed_backup.php each minute

$dow = (int)date('N', $now); $hm = date('H:i', $now);
$weekend = ($dow === 6 && $hm >= '04:00') || $dow === 7 || ($dow === 1 && $hm < '03:00');

$lastOk = (int)($bk['last_ok'] ?? 0);
if ($weekend)                                    $source = 'closed';
elseif ($silent !== null && $silent <= 45)       $source = 'primary';
elseif ($silent !== null && $silent <= TAKEOVER_SEC) $source = 'delayed';
elseif (!empty($bk['active']) && $lastOk && $now - $lastOk < 600) $source = 'backup';
else                                             $source = 'down';

echo json_encode([
    'ok'            => true,
    'source'        => $source,
    'primary_silent'=> $silent,
    'takeover_in'   => $source === 'delayed' ? TAKEOVER_SEC - $silent : null,
    'backup_since'  => $bk['since'] ?? null,
    'last_candles'  => ($bk['last_scan'] ?? 0) ?: null,
    'last_prices'   => ($bk['last_price'] ?? 0) ?: null,
    'backup_cron_age' => isset($bkRun['updated_ts']) ? $now - (int)$bkRun['updated_ts'] : null,   // > 120 = cron not running
    'error'         => $bk['last_err'] ?? null,
    'server_ts'     => $now,
]);

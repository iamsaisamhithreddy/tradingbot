<?php
/**
 * candles.php: today's 5-minute candles for one pair, for the app's setup chart window
 * URL      : https://tradeedify.in/windows-app/candles.php?key=APP_KEY&pair=EURUSD[&date=2026-10-19]
 * Source   : dataset/dataset/{PAIR}/FX_{PAIR}-{IST date}.csv (same files the alert engine reads)
 *            via history.php: current week = hosting's live folder, older days = GitHub (2016 →)
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require __DIR__ . '/config.php';
require __DIR__ . '/history.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');

function out(array $d): void { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

$pair = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_GET['pair'] ?? '')));
if (!preg_match('/^[A-Z]{6}$/', $pair)) out(['ok' => false, 'error' => 'Bad pair']);

$now = time();
$candles = [];
$fileDate = null;
// ?date=YYYY-MM-DD (simulator) or today's IST file; before the first candle of the day, fall back to yesterday's.
// history.php decides the source: current week -> hosting's live folder, older days -> GitHub (not kept on the hosting).
$want = (string)($_GET['date'] ?? '');
$days = preg_match('/^\d{4}-\d{2}-\d{2}$/', $want) ? [$want] : [date('Y-m-d', $now), date('Y-m-d', $now - 86400)];
foreach ($days as $day) {
    $h = hist_day($pair, $day);
    if (!$h) continue;
    ksort($h);
    foreach ($h as $t => $c) $candles[] = ['t' => $t] + $c;
    $fileDate = $day;
    break;
}
$source = $fileDate && hist_is_current_week($fileDate) ? 'hosting' : 'github';
if (!$candles) out(['ok' => false, 'error' => "No candle file for $pair " . ($want ?: 'today')]);

out(['ok' => true, 'pair' => $pair, 'date' => $fileDate, 'source' => $source, 'server_ts' => $now, 'candles' => $candles]);

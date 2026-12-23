<?php
/**
 * strength.php: currency strength from your 20 pairs' 5-minute candles
 * URL : https://tradeedify.in/windows-app/strength.php?key=APP_KEY
 * For each window (15 min, 1 hour, today) every pair's % change counts + for its base currency
 * and - for its quote currency; a currency's score is the average over the pairs it is in.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');

const PAIRS = ['AUDCAD', 'AUDCHF', 'AUDJPY', 'AUDUSD', 'CADJPY', 'CHFJPY', 'EURAUD', 'EURCAD', 'EURCHF', 'EURGBP',
               'EURJPY', 'EURUSD', 'GBPAUD', 'GBPCAD', 'GBPCHF', 'GBPJPY', 'GBPUSD', 'USDCAD', 'USDCHF', 'USDJPY'];
const WINDOWS = ['m15' => 3, 'h1' => 12, 'day' => 0];   // candles back (0 = from the day's first candle)

$base = null;
foreach (array_filter([($_SERVER['DOCUMENT_ROOT'] ?? '') ? $_SERVER['DOCUMENT_ROOT'] . '/dataset/dataset' : '',
                       __DIR__ . '/../dataset/dataset', dirname(__DIR__, 2) . '/public_html/dataset/dataset']) as $d) {
    if (is_dir($d)) { $base = rtrim($d, '/'); break; }
}
if (!$base) { echo json_encode(['ok' => false, 'error' => 'Candle folder not found']); exit; }

function day_candles(string $base, string $pair, int $now): array {
    foreach ([date('Y-m-d', $now), date('Y-m-d', $now - 86400)] as $day) {
        $f = "$base/$pair/FX_{$pair}-{$day}.csv";
        if (!is_file($f) || !($fh = fopen($f, 'r'))) continue;
        fgetcsv($fh);
        $rows = [];
        while (($r = fgetcsv($fh)) !== false) {
            if (count($r) >= 5 && is_numeric($r[0])) $rows[(int)$r[0]] = ['t' => (int)$r[0], 'o' => (float)$r[1], 'c' => (float)$r[4]];
        }
        fclose($fh);
        if ($rows) { ksort($rows); return array_values($rows); }
    }
    return [];
}

$now = time();
$pairs = [];
$cur = [];
$latest = 0;
foreach (PAIRS as $p) {
    $c = day_candles($base, $p, $now);
    if (count($c) < 2) continue;
    $last = end($c);
    $latest = max($latest, $last['t']);
    $row = ['pair' => $p, 'price' => $last['c']];
    foreach (WINDOWS as $w => $n) {
        $ref = $n === 0 ? $c[0]['o'] : $c[max(0, count($c) - 1 - $n)]['c'];
        $chg = $ref > 0 ? ($last['c'] - $ref) / $ref * 100 : 0;
        $row[$w] = round($chg, 4);
        $b = substr($p, 0, 3); $q = substr($p, 3, 3);
        $cur[$w][$b][] = $chg;
        $cur[$w][$q][] = -$chg;
    }
    $pairs[] = $row;
}

$out = [];
foreach (WINDOWS as $w => $n) {
    $list = [];
    foreach ($cur[$w] ?? [] as $ccy => $vals) $list[] = ['ccy' => $ccy, 'score' => round(array_sum($vals) / count($vals), 4), 'pairs' => count($vals)];
    usort($list, fn($a, $b) => $b['score'] <=> $a['score']);
    $out[$w] = $list;
}

echo json_encode(['ok' => true, 'server_ts' => $now, 'latest_candle' => $latest ?: null,
                  'pairs_used' => count($pairs), 'strength' => $out, 'pairs' => $pairs]);
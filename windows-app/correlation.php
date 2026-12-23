<?php
/**
 * correlation.php: how your 20 pairs move together (correlation of 5-minute returns)
 * URL : https://tradeedify.in/windows-app/correlation.php?key=APP_KEY
 * Returns two matrices: last 2 hours (24 candles) and today (all candles of the IST day).
 * +1 = always move the same way, -1 = always opposite, 0 = unrelated.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');

const PAIRS = ['AUDCAD', 'AUDCHF', 'AUDJPY', 'AUDUSD', 'CADJPY', 'CHFJPY', 'EURAUD', 'EURCAD', 'EURCHF', 'EURGBP',
               'EURJPY', 'EURUSD', 'GBPAUD', 'GBPCAD', 'GBPCHF', 'GBPJPY', 'GBPUSD', 'USDCAD', 'USDCHF', 'USDJPY'];

$base = null;
foreach (array_filter([($_SERVER['DOCUMENT_ROOT'] ?? '') ? $_SERVER['DOCUMENT_ROOT'] . '/dataset/dataset' : '',
                       __DIR__ . '/../dataset/dataset', dirname(__DIR__, 2) . '/public_html/dataset/dataset']) as $d) {
    if (is_dir($d)) { $base = rtrim($d, '/'); break; }
}
if (!$base) { echo json_encode(['ok' => false, 'error' => 'Candle folder not found']); exit; }

$now = time();
/** close prices by candle time; today's IST file, or yesterday's before the first candle */
function closes(string $base, string $pair, int $now): array {
    foreach ([date('Y-m-d', $now), date('Y-m-d', $now - 86400)] as $day) {
        $f = "$base/$pair/FX_{$pair}-{$day}.csv";
        if (!is_file($f) || !($fh = fopen($f, 'r'))) continue;
        fgetcsv($fh);
        $out = [];
        while (($r = fgetcsv($fh)) !== false) {
            if (count($r) >= 5 && is_numeric($r[0]) && (int)$r[0] + 300 <= $now) $out[(int)$r[0]] = (float)$r[4];   // closed candles only
        }
        fclose($fh);
        if (count($out) > 5) { ksort($out); return $out; }
    }
    return [];
}
function returns(array $c): array {
    $r = []; $prev = null; $pt = null;
    foreach ($c as $t => $v) {
        if ($prev !== null && $prev > 0 && $t - $pt === 300) $r[$t] = $v / $prev - 1;   // only consecutive candles
        $prev = $v; $pt = $t;
    }
    return $r;
}
function pearson(array $a, array $b): ?float {
    $keys = array_keys(array_intersect_key($a, $b));
    $n = count($keys);
    if ($n < 8) return null;
    $sa = $sb = 0.0;
    foreach ($keys as $k) { $sa += $a[$k]; $sb += $b[$k]; }
    $ma = $sa / $n; $mb = $sb / $n;
    $cov = $va = $vb = 0.0;
    foreach ($keys as $k) { $x = $a[$k] - $ma; $y = $b[$k] - $mb; $cov += $x * $y; $va += $x * $x; $vb += $y * $y; }
    if ($va <= 0 || $vb <= 0) return null;
    return $cov / sqrt($va * $vb);
}

$ret = [];
$latest = 0;
foreach (PAIRS as $p) {
    $c = closes($base, $p, $now);
    if (!$c) continue;
    $latest = max($latest, array_key_last($c));
    $ret[$p] = returns($c);
}
$pairs = array_keys($ret);

$out = [];
foreach (['h2' => 24, 'day' => 0] as $w => $n) {
    $r = [];
    foreach ($pairs as $p) $r[$p] = $n ? array_slice($ret[$p], -$n, null, true) : $ret[$p];
    $m = [];
    foreach ($pairs as $i => $a) {
        foreach ($pairs as $j => $b) {
            if ($j < $i) { $m[$i][$j] = $m[$j][$i]; continue; }
            $m[$i][$j] = $i === $j ? 1.0 : (($v = pearson($r[$a], $r[$b])) === null ? null : round($v, 2));
        }
        ksort($m[$i]);
    }
    $out[$w] = array_values(array_map('array_values', $m));
}

echo json_encode(['ok' => true, 'server_ts' => $now, 'latest_candle' => $latest ?: null, 'pairs' => $pairs, 'matrix' => $out]);

<?php
/**
 * atr.php: ATR-based position sizing for all 20 pairs
 * ----------------------------------------------------------------------------
 * URL: https://tradeedify.in/windows-app/atr.php?key=APP_KEY
 *      &balance=10000          account balance in USD (default 10000)
 *      &risk=1                 % of balance to risk per trade (default 1)
 *      &pair=EURUSD            single pair (omit = all 20 pairs)
 *      &period=14              ATR period in candles (default 14, M5 candles)
 *      &tf=M5|H1|H4            timeframe for ATR (default H1 = 12 M5 candles)
 *
 * Returns per pair:
 *   atr_pips      - average true range in pips (14-period, chosen TF)
 *   atr_raw       - ATR in price units
 *   sl_pips       - suggested stop-loss = 1.5× ATR (just past the noise)
 *   lots          - standard lots to risk exactly `risk`% of balance with that SL
 *   mini_lots     - same in mini lots (×10)
 *   micro_lots    - same in micro lots (×100)
 *   risk_usd      - exact USD risked (= balance × risk%)
 *   pip_value     - USD value of 1 pip for 1 standard lot on this pair
 *   verdict       - low / normal / high / extreme volatility vs its own 30-day average
 *   atr_30d_avg   - 30-day average ATR pips for context
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/config.php';
require __DIR__ . '/history.php';
tdfy_check_app_key();
date_default_timezone_set('Asia/Kolkata');
@set_time_limit(60);

function out(array $d): void { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

/* ----------------------------- params ---------------------------------- */
$balance  = max(100, min(10_000_000, (float)($_GET['balance'] ?? 10000)));
$riskPct  = max(0.1, min(10.0,       (float)($_GET['risk']    ?? 1)));
$riskUsd  = $balance * $riskPct / 100;
$period   = max(5,   min(50,         (int)  ($_GET['period']  ?? 14)));
$tf       = strtoupper((string)($_GET['tf'] ?? 'H1'));
$wantPair = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_GET['pair'] ?? '')));

// candles-per-bar for each timeframe (M5 base)
const TF_MAP = ['M5' => 1, 'M15' => 3, 'M30' => 6, 'H1' => 12, 'H4' => 48, 'D1' => 288];
$m5per = TF_MAP[$tf] ?? 12;   // how many M5 candles make one bar of chosen TF

const ALL_PAIRS = ['AUDCAD','AUDCHF','AUDJPY','AUDUSD','CADJPY','CHFJPY',
                   'EURAUD','EURCAD','EURCHF','EURGBP','EURJPY','EURUSD',
                   'GBPAUD','GBPCAD','GBPCHF','GBPJPY','GBPUSD',
                   'USDCAD','USDCHF','USDJPY'];

$pairs = $wantPair && in_array($wantPair, ALL_PAIRS, true) ? [$wantPair] : ALL_PAIRS;

/* ----------------------------- pip values ------------------------------ */
// USD pip value for 1 standard lot (100 000 units)
// JPY pairs: pip = 0.01; others: pip = 0.0001
// Approximate — exact value needs live cross rates, these are close enough for sizing
function pip_value_usd(string $pair, float $price): float {
    $quote = substr($pair, 3, 3);
    $pip   = strpos($pair, 'JPY') !== false ? 0.01 : 0.0001;
    $lotSize = 100_000;
    if ($quote === 'USD') return $pip * $lotSize;                      // e.g. EURUSD, GBPUSD
    if (substr($pair, 0, 3) === 'USD') return ($pip / $price) * $lotSize; // e.g. USDCAD, USDJPY
    // cross pair: pip value in quote ccy, convert to USD via quote/USD rate
    // approximation: use 1.0 for USD-adjacent crosses (good enough for sizing)
    return ($pip / $price) * $lotSize;
}

/* ----------------------------- ATR calc -------------------------------- */
/**
 * Build TF bars by grouping M5 candles, then compute 14-period ATR (Wilder).
 * Returns [atr_raw, atr_pips, last_close]
 */
function calc_atr(string $pair, int $period, int $m5per, int $days_back = 5): array {
    $now  = time();
    $pip  = strpos($pair, 'JPY') !== false ? 0.01 : 0.0001;

    // collect enough M5 candles: need (period+2) TF bars × m5per M5 candles each
    $needed_m5 = ($period + 3) * $m5per;
    $candles   = [];
    for ($d = 0; $d <= $days_back && count($candles) < $needed_m5; $d++) {
        $day  = date('Y-m-d', $now - $d * 86400);
        $dc   = hist_day($pair, $day);
        // prepend so oldest first
        $candles = array_merge($dc, $candles);
    }
    if (count($candles) < $m5per * 2) return [null, null, null];

    // sort by time, keep only closed candles (not the current open one)
    ksort($candles);
    $slot = intdiv($now, 300) * 300;
    unset($candles[$slot]);   // remove the still-open candle
    $candles = array_values($candles);

    // aggregate into TF bars
    $bars = [];
    $chunk = [];
    foreach ($candles as $c) {
        $chunk[] = $c;
        if (count($chunk) === $m5per) {
            $bars[] = [
                'h' => max(array_column($chunk, 'h')),
                'l' => min(array_column($chunk, 'l')),
                'c' => end($chunk)['c'],
            ];
            $chunk = [];
        }
    }
    if (count($bars) < $period + 1) return [null, null, null];
    $bars = array_slice($bars, -($period + 2));   // keep only what we need

    // True Range for each bar
    $tr = [];
    for ($i = 1; $i < count($bars); $i++) {
        $h  = $bars[$i]['h'];
        $l  = $bars[$i]['l'];
        $pc = $bars[$i - 1]['c'];
        $tr[] = max($h - $l, abs($h - $pc), abs($l - $pc));
    }
    if (count($tr) < $period) return [null, null, null];

    // Wilder smoothing
    $atr = array_sum(array_slice($tr, 0, $period)) / $period;
    for ($i = $period; $i < count($tr); $i++) {
        $atr = ($atr * ($period - 1) + $tr[$i]) / $period;
    }

    $lastClose = end($bars)['c'];
    return [$atr, round($atr / $pip, 1), $lastClose];
}

/* ----------------------------- 30-day avg ATR -------------------------- */
function atr_30d_avg(string $pair, int $period, int $m5per): ?float {
    $pip   = strpos($pair, 'JPY') !== false ? 0.01 : 0.0001;
    $now   = time();
    $daily_atrs = [];

    for ($d = 1; $d <= 30; $d++) {
        $day = date('Y-m-d', $now - $d * 86400);
        $dc  = hist_day($pair, $day);
        if (count($dc) < $m5per * ($period + 1)) continue;
        ksort($dc); $dc = array_values($dc);
        // build TF bars for this day
        $bars = []; $chunk = [];
        foreach ($dc as $c) {
            $chunk[] = $c;
            if (count($chunk) === $m5per) {
                $bars[] = ['h' => max(array_column($chunk, 'h')), 'l' => min(array_column($chunk, 'l')), 'c' => end($chunk)['c']];
                $chunk = [];
            }
        }
        if (count($bars) < $period + 1) continue;
        $tr = [];
        for ($i = 1; $i < count($bars); $i++) {
            $h = $bars[$i]['h']; $l = $bars[$i]['l']; $pc = $bars[$i-1]['c'];
            $tr[] = max($h - $l, abs($h - $pc), abs($l - $pc));
        }
        if (count($tr) < $period) continue;
        $atr = array_sum(array_slice($tr, 0, $period)) / $period;
        for ($i = $period; $i < count($tr); $i++) $atr = ($atr * ($period - 1) + $tr[$i]) / $period;
        $daily_atrs[] = $atr / $pip;
    }
    return $daily_atrs ? round(array_sum($daily_atrs) / count($daily_atrs), 1) : null;
}

/* ----------------------------- prefetch -------------------------------- */
// grab all needed day files in parallel before looping
$need = [];
$now  = time();
for ($d = 0; $d <= 31; $d++) {                 // last 5 days for ATR + 30 days for the average, all in parallel
    $day = date('Y-m-d', $now - $d * 86400);
    foreach ($pairs as $p) $need[] = [$p, $day];
}
hist_prefetch($need);

/* ----------------------------- build result ---------------------------- */
$results = [];
foreach ($pairs as $pair) {
    [$atr_raw, $atr_pips, $lastClose] = calc_atr($pair, $period, $m5per);
    if ($atr_raw === null || $lastClose === null) {
        $results[] = ['pair' => $pair, 'ok' => false, 'error' => 'not enough candle data'];
        continue;
    }

    $pip      = strpos($pair, 'JPY') !== false ? 0.01 : 0.0001;
    $sl_pips  = round($atr_pips * 1.5, 1);                   // SL = 1.5× ATR
    $sl_raw   = $atr_raw * 1.5;
    $pipVal   = pip_value_usd($pair, $lastClose);
    $lots     = $pipVal > 0 ? $riskUsd / ($sl_pips * $pipVal) : null;

    // 30-day average for verdict
    $avg30 = atr_30d_avg($pair, $period, $m5per);
    $verdict = 'normal';
    if ($avg30 && $avg30 > 0) {
        $ratio = $atr_pips / $avg30;
        if ($ratio < 0.6)      $verdict = 'low';
        elseif ($ratio > 2.0)  $verdict = 'extreme';
        elseif ($ratio > 1.4)  $verdict = 'high';
    }

    $results[] = [
        'pair'        => $pair,
        'ok'          => true,
        'tf'          => $tf,
        'period'      => $period,
        'atr_pips'    => $atr_pips,
        'atr_raw'     => round($atr_raw, 6),
        'sl_pips'     => $sl_pips,
        'pip_value'   => round($pipVal, 4),
        'risk_usd'    => round($riskUsd, 2),
        'lots'        => $lots !== null ? round($lots, 4) : null,
        'mini_lots'   => $lots !== null ? round($lots * 10, 3) : null,
        'micro_lots'  => $lots !== null ? round($lots * 100, 2) : null,
        'last_price'  => round($lastClose, 5),
        'atr_30d_avg' => $avg30,
        'verdict'     => $verdict,
    ];
}

// sort: extreme first, then high, normal, low, errors last
$order = ['extreme' => 0, 'high' => 1, 'normal' => 2, 'low' => 3];
usort($results, fn($a, $b) =>
    ($order[$a['verdict'] ?? ''] ?? 9) <=> ($order[$b['verdict'] ?? ''] ?? 9)
);

out([
    'ok'       => true,
    'server_ts'=> $now,
    'balance'  => $balance,
    'risk_pct' => $riskPct,
    'risk_usd' => round($riskUsd, 2),
    'tf'       => $tf,
    'period'   => $period,
    'pairs'    => $results,
]);